<?php

namespace Feeder\Core\Services\MonthlyOrderTarget;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\CompanySuspensionReason;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ResellerMonthlyOrderTargetObligationStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\ResellerMonthlyOrderTargetObligation;
use Feeder\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies / clears monthly-target suspensions through the existing status fields.
 *
 * Does not invent a parallel activation system. Preserves unrelated ADMIN
 * suspensions. Manual reactivation suppresses auto-re-suspend for already
 * evaluated open obligations without marking fines paid.
 */
class ResellerMonthlyOrderTargetSuspensionService
{
    public function applyForMissedObligation(
        ResellerMonthlyOrderTargetObligation $obligation,
        ?User $actor = null,
    ): ResellerMonthlyOrderTargetObligation {
        return DB::transaction(function () use ($obligation, $actor) {
            $obligation = ResellerMonthlyOrderTargetObligation::query()
                ->lockForUpdate()
                ->findOrFail($obligation->id);

            if (! $obligation->hasOpenFine()) {
                return $obligation;
            }

            if ($obligation->auto_suspend_suppressed_at !== null) {
                return $obligation;
            }

            $company = Company::query()->lockForUpdate()->findOrFail($obligation->reseller_company_id);
            $owner = $this->resolveOwner($company);

            $companyStatus = $company->status instanceof CompanyStatus
                ? $company->status
                : CompanyStatus::tryFrom((string) $company->status);

            $reason = $company->suspension_reason instanceof CompanySuspensionReason
                ? $company->suspension_reason
                : CompanySuspensionReason::tryFrom((string) ($company->suspension_reason ?? ''));

            if ($companyStatus === CompanyStatus::SUSPENDED && $reason === CompanySuspensionReason::ADMIN) {
                // Do not overwrite an unrelated admin suspension.
                $obligation->update([
                    'suspension_applied' => false,
                ]);

                return $obligation->fresh();
            }

            if ($companyStatus !== CompanyStatus::SUSPENDED) {
                $owner->update(['status' => UserStatus::SUSPENDED->value]);
                $company->update([
                    'status' => CompanyStatus::SUSPENDED->value,
                    'suspension_reason' => CompanySuspensionReason::MONTHLY_ORDER_TARGET_FINE->value,
                    'suspended_at' => now(),
                    'suspended_by' => $actor?->id,
                ]);
            } elseif ($reason !== CompanySuspensionReason::MONTHLY_ORDER_TARGET_FINE) {
                $company->update([
                    'suspension_reason' => CompanySuspensionReason::MONTHLY_ORDER_TARGET_FINE->value,
                    'suspended_at' => $company->suspended_at ?? now(),
                    'suspended_by' => $company->suspended_by ?? $actor?->id,
                ]);
            }

            $obligation->update([
                'suspension_applied' => true,
                'suspension_applied_at' => $obligation->suspension_applied_at ?? now(),
            ]);

            return $obligation->fresh();
        });
    }

    /**
     * Reactivate after receipt approval when the suspension is attributable to
     * this feature and no other open monthly-target fine remains.
     */
    public function reactivateAfterReceiptApproval(
        ResellerMonthlyOrderTargetObligation $obligation,
        User $actor,
    ): bool {
        return DB::transaction(function () use ($obligation, $actor) {
            $company = Company::query()->lockForUpdate()->findOrFail($obligation->reseller_company_id);

            $remainingOpen = ResellerMonthlyOrderTargetObligation::query()
                ->where('reseller_company_id', $company->id)
                ->where('status', ResellerMonthlyOrderTargetObligationStatus::MISSED->value)
                ->where('id', '!=', $obligation->id)
                ->exists();

            if ($remainingOpen) {
                return false;
            }

            if (! $company->isSuspendedForMonthlyOrderTargetFine()) {
                return false;
            }

            $this->activateCompany($company, $actor);

            return true;
        });
    }

    /**
     * Authorized admin manual reactivation. Does not mark fines paid.
     * Suppresses auto-re-suspend for currently open monthly-target obligations.
     */
    public function manuallyReactivate(Company $company, User $actor, ?string $reason = null): Company
    {
        return DB::transaction(function () use ($company, $actor, $reason) {
            $company = Company::query()->lockForUpdate()->findOrFail($company->id);
            $this->assertResellerCompany($company);

            if ($company->status !== CompanyStatus::SUSPENDED) {
                throw ValidationException::withMessages([
                    'company' => 'Only suspended reseller companies can be reactivated.',
                ]);
            }

            $this->activateCompany($company, $actor);

            ResellerMonthlyOrderTargetObligation::query()
                ->where('reseller_company_id', $company->id)
                ->where('status', ResellerMonthlyOrderTargetObligationStatus::MISSED->value)
                ->whereNull('auto_suspend_suppressed_at')
                ->update([
                    'auto_suspend_suppressed_at' => now(),
                    'auto_suspend_suppressed_by' => $actor->id,
                    'auto_suspend_suppressed_reason' => $reason !== null && trim($reason) !== ''
                        ? trim($reason)
                        : 'Manual reactivation by administrator',
                    'suspension_applied' => false,
                ]);

            return $company->fresh();
        });
    }

    public function recordAdminSuspension(Company $company, ?User $actor = null): void
    {
        $company->update([
            'suspension_reason' => CompanySuspensionReason::ADMIN->value,
            'suspended_at' => now(),
            'suspended_by' => $actor?->id,
        ]);
    }

    public function clearSuspensionMetadata(Company $company): void
    {
        $company->update([
            'suspension_reason' => null,
            'suspended_at' => null,
            'suspended_by' => null,
        ]);
    }

    private function activateCompany(Company $company, User $actor): void
    {
        $owner = $this->resolveOwner($company);

        $owner->update(['status' => UserStatus::ACTIVE->value]);
        $company->update([
            'status' => CompanyStatus::ACTIVE->value,
            'suspension_reason' => null,
            'suspended_at' => null,
            'suspended_by' => null,
            'approved_at' => $company->approved_at ?? now(),
        ]);
    }

    private function resolveOwner(Company $company): User
    {
        $owner = $company->owner_user_id
            ? User::query()->find($company->owner_user_id)
            : null;

        if ($owner === null) {
            throw ValidationException::withMessages([
                'company' => 'Reseller company owner was not found.',
            ]);
        }

        return $owner;
    }

    private function assertResellerCompany(Company $company): void
    {
        $company->loadMissing('portal');

        if ($company->portal?->code !== PortalCode::RESELLER->value) {
            throw ValidationException::withMessages([
                'company' => 'Only reseller companies are supported.',
            ]);
        }
    }
}
