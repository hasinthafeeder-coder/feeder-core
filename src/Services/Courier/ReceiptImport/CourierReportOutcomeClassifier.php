<?php

namespace Feeder\Core\Services\Courier\ReceiptImport;

/**
 * Normalizes a courier report status cell.
 *
 * Delivered is only the exact token DELIVERED after case and whitespace
 * normalization. Returned is only a known return token. Any other non-empty
 * status is ambiguous and is not treated as delivered or returned.
 */
class CourierReportOutcomeClassifier
{
    public const DELIVERED = 'DELIVERED';

    public const RETURNED = 'RETURNED';

    /**
     * Known courier-file return tokens. Unknown text must not become RETURNED.
     *
     * @var list<string>
     */
    public const RETURN_STATUSES = [
        'RETURNED',
        'RETURN',
        'RETURNED TO MERCHANT',
        'RETURN TO MERCHANT',
        'RTS',
    ];

    /**
     * @return array{
     *     outcome: 'DELIVERED'|'RETURNED'|null,
     *     normalized_status: string,
     *     ambiguous: bool,
     *     reason: string|null
     * }
     */
    public function classify(string $rawStatus): array
    {
        $normalized = strtoupper(trim($rawStatus));
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        if ($normalized === '') {
            return [
                'outcome' => null,
                'normalized_status' => '',
                'ambiguous' => true,
                'reason' => 'Courier status is empty. The row was not treated as delivered or returned.',
            ];
        }

        if ($normalized === self::DELIVERED) {
            return [
                'outcome' => self::DELIVERED,
                'normalized_status' => $normalized,
                'ambiguous' => false,
                'reason' => null,
            ];
        }

        if (in_array($normalized, self::RETURN_STATUSES, true)) {
            return [
                'outcome' => self::RETURNED,
                'normalized_status' => $normalized,
                'ambiguous' => false,
                'reason' => null,
            ];
        }

        return [
            'outcome' => null,
            'normalized_status' => $normalized,
            'ambiguous' => true,
            'reason' => 'Courier status is not a known delivered or returned token. The row was not treated as delivered or returned.',
        ];
    }
}
