<?php

namespace Feeder\Core\Services\ReorderDesk;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Order\OrderAuthorizationGuard;
use Feeder\Core\Services\Referral\ReferralService;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Resolves reseller ownership for Manufacturer Reorder Desk orders.
 *
 * Original reseller is taken only from the historical order's reseller_id and
 * reseller_company_id. Phone-number matching is never used to guess ownership.
 *
 * When the original reseller cannot be identified from those records, the
 * existing referral-tree root from ReferralService::getTreeRootUser() is used.
 * That method prefers the flagged master reseller and otherwise the parent who
 * is not a child in referral_relationships.
 */
class ReorderDeskResellerResolver
{
    public function __construct(
        private readonly ReferralService $referralService,
        private readonly OrderAuthorizationGuard $authorizationGuard,
    ) {}

    /**
     * @return array{reseller: User, company_id: int, source: 'original'|'referral_root'}
     */
    public function resolveForReorder(Order $original, int $supplierId, int $marketId): array
    {
        $originalReseller = $this->identifyOriginalReseller($original);

        if ($originalReseller !== null) {
            $this->assertAssignable($originalReseller, $supplierId, $marketId, 'original');

            return [
                'reseller' => $originalReseller,
                'company_id' => (int) $originalReseller->company_id,
                'source' => 'original',
            ];
        }

        return $this->resolveReferralRoot($supplierId, $marketId);
    }

    /**
     * @return array{reseller: User, company_id: int, source: 'referral_root'}
     */
    public function resolveForNewOrder(int $supplierId, int $marketId): array
    {
        return $this->resolveReferralRoot($supplierId, $marketId);
    }

    public function identifyOriginalReseller(Order $original): ?User
    {
        if ((int) $original->reseller_id <= 0 || (int) $original->reseller_company_id <= 0) {
            return null;
        }

        $reseller = User::query()
            ->with('company.portal')
            ->find((int) $original->reseller_id);

        if ($reseller === null || $reseller->trashed()) {
            return null;
        }

        if ((int) $reseller->company_id !== (int) $original->reseller_company_id) {
            return null;
        }

        $company = $reseller->company;

        if ($company === null || $company->trashed() || ! $company->isResellerCompany()) {
            return null;
        }

        return $reseller;
    }

    /**
     * @return array{reseller: User, company_id: int, source: 'referral_root'}
     */
    private function resolveReferralRoot(int $supplierId, int $marketId): array
    {
        try {
            $root = $this->referralService->getTreeRootUser();
        } catch (QueryException) {
            $root = null;
        }

        if ($root === null) {
            throw ValidationException::withMessages([
                'reseller' => ['No eligible master reseller could be resolved from the referral chain. The order was not created.'],
            ]);
        }

        $root->loadMissing('company.portal');
        $this->assertAssignable($root, $supplierId, $marketId, 'master');

        return [
            'reseller' => $root,
            'company_id' => (int) $root->company_id,
            'source' => 'referral_root',
        ];
    }

    private function assertAssignable(User $reseller, int $supplierId, int $marketId, string $kind): void
    {
        $reseller->loadMissing('company.portal');

        $status = $reseller->status instanceof UserStatus
            ? $reseller->status
            : UserStatus::tryFrom((string) $reseller->status);

        $company = $reseller->company;
        $companyStatus = $company?->status instanceof CompanyStatus
            ? $company->status
            : CompanyStatus::tryFrom((string) ($company?->status ?? ''));

        $label = $kind === 'original' ? 'original reseller' : 'master reseller';

        if ($status !== UserStatus::ACTIVE || $company === null || $companyStatus !== CompanyStatus::ACTIVE) {
            throw ValidationException::withMessages([
                'reseller' => ['The '.$label.' account is not active. The order was not created.'],
            ]);
        }

        try {
            $context = $this->authorizationGuard->assertResellerContext(
                (int) $reseller->id,
                (int) $reseller->company_id,
            );
            $this->authorizationGuard->assertMarketAccess($context['company'], $marketId);
            $this->authorizationGuard->assertSupplierAssigned($context['reseller'], $supplierId);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'reseller' => ['The '.$label.' cannot receive this order. '.$this->firstMessage($exception)],
            ]);
        }
    }

    private function firstMessage(ValidationException $exception): string
    {
        $messages = $exception->errors();
        $first = reset($messages);

        if (is_array($first) && isset($first[0]) && is_string($first[0])) {
            return $first[0];
        }

        return 'The reseller assignment is invalid.';
    }
}
