<?php

namespace Feeder\Core\Services\MonthlyOrderTarget;

use Feeder\Core\Models\Market;
use Feeder\Core\Services\MarketService;
use Feeder\Core\Services\SettingsService;
use Illuminate\Validation\ValidationException;

/**
 * Market-scoped monthly eligible-order target and fine configuration.
 *
 * Amounts are native to each market currency. Never FX-converted.
 * LKR (lk) has approved seeded defaults; other markets expose a configuration gap until set.
 */
class ResellerMonthlyOrderTargetSettingsService
{
    public const KEY_TARGET = 'monthly_order_target_count';

    public const KEY_FINE = 'monthly_order_target_fine';

    public const KEY_ENFORCEMENT = 'monthly_order_target_enforcement_enabled';

    public const DEFAULT_TARGET = 1000;

    public const DEFAULT_FINE = '10000.00';

    /**
     * Approved LKR defaults. Other markets intentionally omitted.
     *
     * @var array<string, array{target: int, fine: string, enforcement_enabled: bool}>
     */
    public const MARKET_DEFAULTS = [
        'lk' => [
            'target' => self::DEFAULT_TARGET,
            'fine' => self::DEFAULT_FINE,
            'enforcement_enabled' => true,
        ],
    ];

    public function __construct(
        protected SettingsService $settingsService,
        protected MarketService $marketService,
    ) {}

    /**
     * @return array{
     *     target: int|null,
     *     fine: string|null,
     *     enforcement_enabled: bool|null,
     *     configured: bool,
     *     missing_keys: list<string>
     * }
     */
    public function getConfig(Market|string $market): array
    {
        $market = $this->resolveMarket($market);

        $target = $this->readTarget($market);
        $fine = $this->readFine($market);
        $enforcement = $this->readEnforcement($market);

        $missing = [];
        if ($target === null) {
            $missing[] = self::KEY_TARGET;
        }
        if ($fine === null) {
            $missing[] = self::KEY_FINE;
        }
        if ($enforcement === null) {
            $missing[] = self::KEY_ENFORCEMENT;
        }

        return [
            'target' => $target,
            'fine' => $fine,
            'enforcement_enabled' => $enforcement,
            'configured' => $missing === [],
            'missing_keys' => $missing,
        ];
    }

    public function hasCompleteConfig(Market|string $market): bool
    {
        return $this->getConfig($market)['configured'];
    }

    /**
     * @param  array{target?: mixed, fine?: mixed, enforcement_enabled?: mixed}  $values
     * @return array{target: int, fine: string, enforcement_enabled: bool}
     */
    public function setConfig(Market|string $market, array $values): array
    {
        $market = $this->resolveMarket($market);
        $this->assertMarketHasActiveCurrency($market);

        $target = $this->normalizeRequiredTarget($values['target'] ?? null);
        $fine = $this->normalizeRequiredMoney($values['fine'] ?? null);
        $enforcement = $this->normalizeRequiredBool($values['enforcement_enabled'] ?? null);

        $this->settingsService->setForMarket(
            self::KEY_TARGET,
            (int) $market->id,
            (string) $target,
            'financial',
            "Monthly eligible-order target for the {$market->name} market.",
        );
        $this->settingsService->setForMarket(
            self::KEY_FINE,
            (int) $market->id,
            $fine,
            'financial',
            "Monthly order-target fine for the {$market->name} market.",
        );
        $this->settingsService->setForMarket(
            self::KEY_ENFORCEMENT,
            (int) $market->id,
            $enforcement ? '1' : '0',
            'financial',
            "Monthly order-target enforcement flag for the {$market->name} market.",
        );

        return [
            'target' => $target,
            'fine' => $fine,
            'enforcement_enabled' => $enforcement,
        ];
    }

    public function seedApprovedDefaults(): void
    {
        foreach (self::MARKET_DEFAULTS as $marketCode => $defaults) {
            $market = Market::query()->where('code', $marketCode)->first();

            if ($market === null || $this->hasCompleteConfig($market)) {
                continue;
            }

            $this->setConfig($market, $defaults);
        }
    }

    protected function resolveMarket(Market|string $market): Market
    {
        if ($market instanceof Market) {
            return $market->loadMissing('currency', 'country');
        }

        $resolved = Market::query()
            ->where('uuid', $market)
            ->orWhere('code', $market)
            ->first();

        if ($resolved === null) {
            throw ValidationException::withMessages([
                'market' => 'The specified market could not be found.',
            ]);
        }

        return $resolved->loadMissing('currency', 'country');
    }

    protected function assertMarketHasActiveCurrency(Market $market): void
    {
        $currency = $market->currency;

        if ($currency === null || ! $currency->is_active || ! filled($currency->iso_code)) {
            throw ValidationException::withMessages([
                'market' => "The {$market->name} market does not have a valid active currency.",
            ]);
        }
    }

    protected function readTarget(Market $market): ?int
    {
        $value = $this->settingsService->getForMarket(self::KEY_TARGET, (int) $market->id);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (int) $value != $value) {
            return null;
        }

        $target = (int) $value;

        return $target < 0 ? null : $target;
    }

    protected function readFine(Market $market): ?string
    {
        $value = $this->settingsService->getForMarket(self::KEY_FINE, (int) $market->id);

        if ($value === null || $value === '') {
            return null;
        }

        return $this->normalizeMoneyValue((string) $value, allowNull: true);
    }

    protected function readEnforcement(Market $market): ?bool
    {
        $value = $this->settingsService->getForMarket(self::KEY_ENFORCEMENT, (int) $market->id);

        if ($value === null || $value === '') {
            return null;
        }

        return in_array((string) $value, ['1', 'true', 'TRUE', 'yes', 'on'], true);
    }

    protected function normalizeRequiredTarget(mixed $target): int
    {
        if ($target === null || $target === '') {
            throw ValidationException::withMessages([
                'target' => 'The monthly order target is required.',
            ]);
        }

        if (! is_numeric($target) || (int) $target != $target) {
            throw ValidationException::withMessages([
                'target' => 'The monthly order target must be a whole number.',
            ]);
        }

        $value = (int) $target;

        if ($value < 0) {
            throw ValidationException::withMessages([
                'target' => 'The monthly order target cannot be negative.',
            ]);
        }

        if ($value > 100000000) {
            throw ValidationException::withMessages([
                'target' => 'The monthly order target exceeds the supported maximum.',
            ]);
        }

        return $value;
    }

    protected function normalizeRequiredMoney(mixed $amount): string
    {
        $normalized = $this->normalizeMoneyValue($amount, allowNull: true);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                'fine' => 'The monthly fine amount is required.',
            ]);
        }

        return $normalized;
    }

    protected function normalizeRequiredBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || $value === '') {
            throw ValidationException::withMessages([
                'enforcement_enabled' => 'The enforcement flag is required.',
            ]);
        }

        $normalized = strtolower(trim((string) $value));

        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        throw ValidationException::withMessages([
            'enforcement_enabled' => 'The enforcement flag must be true or false.',
        ]);
    }

    protected function normalizeMoneyValue(mixed $amount, bool $allowNull = false): ?string
    {
        if ($amount === null || $amount === '') {
            return $allowNull ? null : '0.00';
        }

        $string = trim((string) $amount);

        if ($string === '') {
            return $allowNull ? null : '0.00';
        }

        if (! is_numeric($string)) {
            throw ValidationException::withMessages([
                'fine' => 'The fine amount must be a valid numeric value.',
            ]);
        }

        $value = (float) $string;

        if ($value < 0) {
            throw ValidationException::withMessages([
                'fine' => 'The fine amount cannot be negative.',
            ]);
        }

        if ($value > 100000000) {
            throw ValidationException::withMessages([
                'fine' => 'The fine amount exceeds the supported maximum.',
            ]);
        }

        return number_format($value, 2, '.', '');
    }
}
