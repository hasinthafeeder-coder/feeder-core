<?php

namespace Feeder\Core\Console\Commands;

use Feeder\Core\Models\User;
use Feeder\Core\Services\MonthlyOrderTarget\ResellerMonthlyOrderTargetEvaluationService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Evaluate the previous completed calendar month of eligible delivered orders
 * per market timezone and apply monthly-target fines / suspensions.
 */
class ProcessMonthlyOrderTargetEvaluationCommand extends Command
{
    protected $signature = 'monthly-order-target:evaluate
                            {--actor= : User id recorded as notification/suspension actor (defaults to feeder.settlement.scheduled_actor_user_id)}';

    protected $description = 'Evaluate reseller monthly eligible-order targets for the previous completed month in each market timezone';

    public function handle(ResellerMonthlyOrderTargetEvaluationService $evaluation): int
    {
        try {
            $actor = $this->resolveActor();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Starting monthly order-target evaluation.');
        $this->line('Actor user id: '.$actor->id);

        try {
            $result = $evaluation->evaluate($actor);
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($result['markets'] ?? [] as $marketResult) {
            $status = (string) ($marketResult['status'] ?? 'unknown');
            $label = strtoupper((string) ($marketResult['market_code'] ?? '?'));
            $period = (string) ($marketResult['period'] ?? 'n/a');

            if ($status === 'success') {
                $this->info(sprintf(
                    '[%s] success period=%s %s',
                    $label,
                    $period,
                    (string) ($marketResult['detail'] ?? ''),
                ));

                continue;
            }

            if ($status === 'skipped') {
                $this->warn(sprintf(
                    '[%s] skipped period=%s — %s',
                    $label,
                    $period,
                    (string) ($marketResult['detail'] ?? 'skipped'),
                ));

                continue;
            }

            $this->error(sprintf(
                '[%s] FAILED period=%s — %s',
                $label,
                $period,
                (string) ($marketResult['detail'] ?? 'unknown failure'),
            ));
        }

        $this->newLine();
        $this->line((string) ($result['message'] ?? 'Monthly order-target evaluation finished.'));

        $outcome = (string) ($result['outcome'] ?? 'failed');

        if (in_array($outcome, ['failed', 'partial'], true)) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function resolveActor(): User
    {
        $actorOption = $this->option('actor');
        $actorId = $actorOption !== null && $actorOption !== ''
            ? (int) $actorOption
            : (int) config('feeder.settlement.scheduled_actor_user_id');

        if ($actorId < 1) {
            throw new RuntimeException(
                'A settlement actor user id is required via --actor or FEEDER_SETTLEMENT_SCHEDULED_ACTOR_USER_ID.',
            );
        }

        $actor = User::query()->find($actorId);

        if ($actor === null) {
            throw new RuntimeException('Settlement actor user ['.$actorId.'] was not found.');
        }

        return $actor;
    }
}
