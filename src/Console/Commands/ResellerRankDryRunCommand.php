<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Services\ResellerRank\ResellerRankDryRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Read-only reseller rank dry-run. Does not write rank, award, or financial rows.
 */
class ResellerRankDryRunCommand extends Command
{
    protected $signature = 'reseller-rank:dry-run
                            {--company= : Limit the report to one reseller company id}
                            {--json : Emit a machine-readable JSON report}';

    protected $description = 'Read-only reseller rank qualification dry-run. Does not assign ranks or mutate financial records.';

    public function handle(ResellerRankDryRunService $dryRun): int
    {
        $companyOption = $this->option('company');
        $companyId = null;

        if ($companyOption !== null && $companyOption !== '') {
            if (! ctype_digit((string) $companyOption) || (int) $companyOption < 1) {
                $this->error('The --company option must be a positive integer company id.');

                return self::FAILURE;
            }

            $companyId = (int) $companyOption;
        }

        try {
            $report = $dryRun->report($companyId);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Reseller rank dry-run failed. No qualification result was produced.');

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                $this->error('Reseller rank dry-run could not encode a JSON report.');

                return self::FAILURE;
            }

            $this->line($encoded);

            return self::SUCCESS;
        }

        $this->info('Reseller rank dry-run (read-only).');
        $this->line('Timezone: '.$report['timezone']);
        $this->line('Companies: '.$report['company_count']);
        $this->line('LKR companies: '.$report['lkr_company_count']);
        $this->line('Excluded companies: '.$report['excluded_company_count']);
        $this->line('Companies with warnings: '.$report['warning_company_count']);
        $this->newLine();

        foreach ($report['companies'] as $row) {
            $this->line(sprintf(
                'company=%d currency=%s orders=%d payments=%s reversals=%s net=%s candidate=%s warnings=%d',
                (int) $row['company_id'],
                (string) ($row['currency_code'] ?? 'UNRESOLVED'),
                (int) $row['eligible_delivered_orders'],
                (string) $row['payment_total'],
                (string) $row['reversal_total'],
                (string) $row['net_lkr_cash'],
                (string) ($row['candidate_rank_code'] ?? 'none'),
                count($row['warnings']),
            ));

            foreach ($row['warnings'] as $warning) {
                $this->warn(sprintf(
                    '  [%s] count=%d %s',
                    (string) $warning['code'],
                    (int) $warning['count'],
                    (string) $warning['message'],
                ));
            }
        }

        $this->newLine();
        $this->info('Dry-run complete. No rank, award, payment, order, or invoice rows were changed.');

        return self::SUCCESS;
    }
}
