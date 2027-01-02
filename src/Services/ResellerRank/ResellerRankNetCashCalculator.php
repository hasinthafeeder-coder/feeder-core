<?php

namespace Feeder\Core\Services\ResellerRank;

use Feeder\Core\Models\ResellerPayment;
use Feeder\Core\Support\ResellerRankCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Computes net LKR cash paid to a reseller company from the payment ledger.
 *
 * Offsets are not payment rows. Invoice status, amount_paid, and line PAID
 * are not used as the rank metric. amount_paid is a consistency warning only.
 */
class ResellerRankNetCashCalculator
{
    private const CHUNK_SIZE = 500;

    /**
     * @return array{
     *     payment_total: string,
     *     reversal_total: string,
     *     net_cash: string,
     *     attribution_sources: list<string>,
     *     excluded_payment_count: int,
     *     invalid_reversal_count: int,
     *     unknown_entry_type_count: int,
     *     attribution_conflict_count: int,
     *     unresolved_attribution_count: int,
     *     mixed_currency_payment_count: int,
     *     invoice_amount_paid_total: string,
     *     ledger_amount_paid_mismatch: bool
     * }
     */
    public function calculateForCompany(int $resellerCompanyId): array
    {
        $paymentTotal = '0.00';
        $reversalTotal = '0.00';
        $sources = [];
        $excluded = 0;
        $invalidReversals = 0;
        $unknownTypes = 0;
        $conflicts = 0;
        $unresolved = 0;
        $mixedCurrency = 0;
        $includedInvoiceIds = [];
        $includedPaymentIds = [];
        $reversedPaymentIds = [];

        $candidateIds = $this->candidatePaymentIds($resellerCompanyId);

        foreach (array_chunk($candidateIds, self::CHUNK_SIZE) as $chunk) {
            $rows = DB::table('reseller_payments as payments')
                ->leftJoin('reseller_settlement_invoices as invoices', 'invoices.id', '=', 'payments.invoice_id')
                ->whereIn('payments.id', $chunk)
                ->orderBy('payments.id')
                ->get([
                    'payments.id',
                    'payments.entry_type',
                    'payments.invoice_id',
                    'payments.reseller_company_id as payment_company_id',
                    'payments.currency_code_snapshot as payment_currency',
                    'payments.amount',
                    'payments.reverses_payment_id',
                    'invoices.reseller_company_id as invoice_company_id',
                    'invoices.currency_code_snapshot as invoice_currency',
                ]);

            foreach ($rows as $row) {
                $resolution = $this->resolveCompany($row);

                if ($resolution['status'] === 'unresolved') {
                    $unresolved++;
                    $excluded++;
                    continue;
                }

                if ($resolution['status'] === 'conflict') {
                    $conflicts++;
                    $excluded++;
                    continue;
                }

                if ((int) $resolution['company_id'] !== $resellerCompanyId) {
                    continue;
                }

                $sources[$resolution['source']] = $resolution['source'];

                $paymentCurrency = strtoupper(trim((string) ($row->payment_currency ?? '')));
                $invoiceCurrency = strtoupper(trim((string) ($row->invoice_currency ?? '')));

                if ($paymentCurrency !== ResellerRankCatalog::QUALIFYING_CURRENCY
                    || ($invoiceCurrency !== '' && $invoiceCurrency !== ResellerRankCatalog::QUALIFYING_CURRENCY)
                ) {
                    $mixedCurrency++;
                    $excluded++;
                    continue;
                }

                if ($invoiceCurrency !== '' && $invoiceCurrency !== $paymentCurrency) {
                    $conflicts++;
                    $excluded++;
                    continue;
                }

                $amount = $this->positiveAmount($row->amount);
                if ($amount === null) {
                    $excluded++;
                    continue;
                }

                $entryType = (string) $row->entry_type;

                if ($entryType === ResellerPayment::ENTRY_TYPE_PAYMENT) {
                    $paymentTotal = bcadd($paymentTotal, $amount, 2);
                    $includedInvoiceIds[(int) $row->invoice_id] = (int) $row->invoice_id;
                    $includedPaymentIds[(int) $row->id] = true;
                    continue;
                }

                if ($entryType === ResellerPayment::ENTRY_TYPE_REVERSAL) {
                    $originalId = (int) ($row->reverses_payment_id ?? 0);

                    if (
                        isset($reversedPaymentIds[$originalId])
                        || ! isset($includedPaymentIds[$originalId])
                        || ! $this->reversalIsValid($row, $amount, $resellerCompanyId)
                    ) {
                        $invalidReversals++;
                        $excluded++;
                        continue;
                    }

                    $reversalTotal = bcadd($reversalTotal, $amount, 2);
                    $includedInvoiceIds[(int) $row->invoice_id] = (int) $row->invoice_id;
                    $reversedPaymentIds[$originalId] = true;
                    continue;
                }

                $unknownTypes++;
                $excluded++;
            }
        }

        $netCash = bcsub($paymentTotal, $reversalTotal, 2);
        $invoicePaid = $this->invoiceAmountPaidTotal($resellerCompanyId, array_values($includedInvoiceIds));

        return [
            'payment_total' => $paymentTotal,
            'reversal_total' => $reversalTotal,
            'net_cash' => $netCash,
            'attribution_sources' => array_values($sources),
            'excluded_payment_count' => $excluded,
            'invalid_reversal_count' => $invalidReversals,
            'unknown_entry_type_count' => $unknownTypes,
            'attribution_conflict_count' => $conflicts,
            'unresolved_attribution_count' => $unresolved,
            'mixed_currency_payment_count' => $mixedCurrency,
            'invoice_amount_paid_total' => $invoicePaid,
            'ledger_amount_paid_mismatch' => bccomp($netCash, $invoicePaid, 2) !== 0,
        ];
    }

    /**
     * @return list<int>
     */
    private function candidatePaymentIds(int $resellerCompanyId): array
    {
        $ids = [];

        $direct = DB::table('reseller_payments')
            ->where('reseller_company_id', $resellerCompanyId)
            ->orderBy('id')
            ->pluck('id');

        foreach ($direct as $id) {
            $ids[(int) $id] = (int) $id;
        }

        $viaInvoice = DB::table('reseller_payments as payments')
            ->join('reseller_settlement_invoices as invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->whereNull('payments.reseller_company_id')
            ->where('invoices.reseller_company_id', $resellerCompanyId)
            ->orderBy('payments.id')
            ->pluck('payments.id');

        foreach ($viaInvoice as $id) {
            $ids[(int) $id] = (int) $id;
        }

        $unresolvedInvoiceIds = DB::table('reseller_settlement_invoice_lines as lines')
            ->join('orders', 'orders.id', '=', 'lines.order_id')
            ->join('reseller_settlement_invoices as invoices', 'invoices.id', '=', 'lines.invoice_id')
            ->where('orders.reseller_company_id', $resellerCompanyId)
            ->whereNull('invoices.reseller_company_id')
            ->distinct()
            ->pluck('invoices.id');

        if ($unresolvedInvoiceIds->isNotEmpty()) {
            $viaOrders = DB::table('reseller_payments')
                ->whereNull('reseller_company_id')
                ->whereIn('invoice_id', $unresolvedInvoiceIds->all())
                ->orderBy('id')
                ->pluck('id');

            foreach ($viaOrders as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }

        $sorted = array_values($ids);
        sort($sorted);

        return $sorted;
    }

    /**
     * @return array{status: 'resolved'|'conflict'|'unresolved', company_id: int|null, source: string|null}
     */
    private function resolveCompany(object $row): array
    {
        $paymentCompanyId = $row->payment_company_id !== null ? (int) $row->payment_company_id : null;
        $invoiceCompanyId = $row->invoice_company_id !== null ? (int) $row->invoice_company_id : null;

        if ($paymentCompanyId !== null && $invoiceCompanyId !== null && $paymentCompanyId !== $invoiceCompanyId) {
            return ['status' => 'conflict', 'company_id' => null, 'source' => null];
        }

        if ($paymentCompanyId !== null) {
            return ['status' => 'resolved', 'company_id' => $paymentCompanyId, 'source' => 'payment'];
        }

        if ($invoiceCompanyId !== null) {
            return ['status' => 'resolved', 'company_id' => $invoiceCompanyId, 'source' => 'invoice'];
        }

        $reconstructed = $this->reconstructCompanyFromInvoice((int) $row->invoice_id);

        if ($reconstructed['status'] !== 'resolved') {
            return $reconstructed;
        }

        return [
            'status' => 'resolved',
            'company_id' => $reconstructed['company_id'],
            'source' => 'invoice_lines_orders',
        ];
    }

    /**
     * @return array{status: 'resolved'|'conflict'|'unresolved', company_id: int|null, source: string|null}
     */
    private function reconstructCompanyFromInvoice(int $invoiceId): array
    {
        if ($invoiceId < 1) {
            return ['status' => 'unresolved', 'company_id' => null, 'source' => null];
        }

        $companyIds = DB::table('reseller_settlement_invoice_lines as lines')
            ->join('orders', 'orders.id', '=', 'lines.order_id')
            ->where('lines.invoice_id', $invoiceId)
            ->whereNotNull('orders.reseller_company_id')
            ->distinct()
            ->pluck('orders.reseller_company_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($companyIds->count() === 1) {
            return [
                'status' => 'resolved',
                'company_id' => (int) $companyIds->first(),
                'source' => 'invoice_lines_orders',
            ];
        }

        if ($companyIds->count() > 1) {
            return ['status' => 'conflict', 'company_id' => null, 'source' => null];
        }

        return ['status' => 'unresolved', 'company_id' => null, 'source' => null];
    }

    private function reversalIsValid(object $row, string $reversalAmount, int $resellerCompanyId): bool
    {
        $originalId = (int) ($row->reverses_payment_id ?? 0);
        if ($originalId < 1) {
            return false;
        }

        $original = DB::table('reseller_payments')->where('id', $originalId)->first();
        if ($original === null) {
            return false;
        }

        if ((string) $original->entry_type !== ResellerPayment::ENTRY_TYPE_PAYMENT) {
            return false;
        }

        if ((int) $original->invoice_id !== (int) $row->invoice_id) {
            return false;
        }

        $originalAmount = $this->positiveAmount($original->amount);
        if ($originalAmount === null || bccomp($originalAmount, $reversalAmount, 2) !== 0) {
            return false;
        }

        $originalCurrency = strtoupper(trim((string) ($original->currency_code_snapshot ?? '')));
        if ($originalCurrency !== ResellerRankCatalog::QUALIFYING_CURRENCY) {
            return false;
        }

        $originalCompany = $original->reseller_company_id !== null ? (int) $original->reseller_company_id : null;
        if ($originalCompany !== null && $originalCompany !== $resellerCompanyId) {
            return false;
        }

        return true;
    }

    private function positiveAmount(mixed $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        $raw = trim((string) $amount);
        if ($raw === '' || ! is_numeric($raw) || str_contains($raw, 'e') || str_contains($raw, 'E')) {
            return null;
        }

        $normalized = bcadd($raw, '0', 2);

        if (bccomp($normalized, '0.00', 2) !== 1) {
            return null;
        }

        return $normalized;
    }

    /**
     * @param  list<int>  $invoiceIds
     */
    private function invoiceAmountPaidTotal(int $resellerCompanyId, array $invoiceIds): string
    {
        $query = DB::table('reseller_settlement_invoices')
            ->where('currency_code_snapshot', ResellerRankCatalog::QUALIFYING_CURRENCY)
            ->where(function ($inner) use ($resellerCompanyId, $invoiceIds): void {
                $inner->where('reseller_company_id', $resellerCompanyId);

                if ($invoiceIds !== []) {
                    $inner->orWhereIn('id', $invoiceIds);
                }
            });

        $total = $query->sum('amount_paid');

        return bcadd((string) ($total ?? '0'), '0', 2);
    }
}
