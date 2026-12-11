<?php

namespace Feeder\Core\Services\Storefront;

use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\SupplierCourierAccount;
use Feeder\Core\Services\Courier\CourierServiceFixedChargeService;

/**
 * Resolves the customer-facing courier fee for storefront COD orders.
 *
 * Authoritative source: Admin-configured courier service fixed charges
 * (courier_services.reseller_fixed_charge via CourierServiceFixedChargeService).
 * Storefront must not invent a fee from supplier-default CourierMarketPricing
 * first_kg_fee when a flat fixed charge is already configured.
 */
class StorefrontCourierChargeResolver
{
    public function __construct(
        private readonly CourierServiceFixedChargeService $fixedChargeService,
    ) {}

    public function resolveForSupplierMarket(int $supplierId, int $marketId, float $weightKg = 0.0): float
    {
        unset($weightKg, $marketId);

        $flat = $this->resolveConfiguredFlatCharge($supplierId);

        return $flat ?? 0.0;
    }

    /**
     * Flat-rate display params for the storefront UI.
     *
     * @return array{first_kg_fee: float, additional_kg_fee: float}|null
     */
    public function pricingParamsForSupplierMarket(int $supplierId, int $marketId): ?array
    {
        unset($marketId);

        $flat = $this->resolveConfiguredFlatCharge($supplierId);

        if ($flat === null) {
            return null;
        }

        return [
            'first_kg_fee' => $flat,
            'additional_kg_fee' => 0.0,
        ];
    }

    private function resolveConfiguredFlatCharge(int $supplierId): ?float
    {
        $configured = $this->configuredFixedCharges();

        if ($configured === []) {
            return null;
        }

        $uniqueAmounts = array_values(array_unique($configured));

        // Global flat rate when every configured service shares one amount.
        if (count($uniqueAmounts) === 1) {
            return $uniqueAmounts[0];
        }

        $preferred = $this->preferredServiceFixedCharge($supplierId);

        if ($preferred !== null) {
            return $preferred;
        }

        // Deterministic fallback among configured amounts only — never CourierMarketPricing.
        sort($uniqueAmounts);

        return $uniqueAmounts[0];
    }

    /**
     * @return list<float>
     */
    private function configuredFixedCharges(): array
    {
        return CourierService::query()
            ->active()
            ->whereNotNull('reseller_fixed_charge')
            ->orderBy('id')
            ->get()
            ->map(function (CourierService $service): ?float {
                $normalized = $this->fixedChargeService->getConfiguredCharge($service);

                return $normalized !== null ? (float) $normalized : null;
            })
            ->filter(static fn (?float $amount): bool => $amount !== null)
            ->values()
            ->all();
    }

    private function preferredServiceFixedCharge(int $supplierId): ?float
    {
        $accountQuery = SupplierCourierAccount::query()
            ->where('supplier_id', $supplierId)
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('id');

        foreach ($accountQuery->get() as $account) {
            $service = CourierService::query()
                ->where('courier_id', (int) $account->courier_id)
                ->active()
                ->whereNotNull('reseller_fixed_charge')
                ->orderBy('name')
                ->first();

            if ($service === null) {
                continue;
            }

            $normalized = $this->fixedChargeService->getConfiguredCharge($service);

            if ($normalized !== null) {
                return (float) $normalized;
            }
        }

        return null;
    }
}
