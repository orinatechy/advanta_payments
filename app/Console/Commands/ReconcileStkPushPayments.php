<?php

namespace App\Console\Commands;

use App\Services\Payments\StkPushReconciliationRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payments:reconcile-stk-push {--limit= : Maximum attempts to process (1-250)}')]
#[Description('Verify and reconcile eligible M-Pesa STK Push attempts.')]
class ReconcileStkPushPayments extends Command
{
    public function handle(StkPushReconciliationRunner $runner): int
    {
        $configuredLimit = (int) config('payments.stk_push.reconciliation_batch_size', 50);
        $limit = $this->option('limit') === null ? $configuredLimit : (int) $this->option('limit');
        $limit = max(1, min($limit, 250));
        $stats = $runner->run($limit);

        $this->info(sprintf(
            'Processed up to %d attempts: %d queried, %d reconciled, %d awaiting details, %d requiring investigation.',
            $limit,
            $stats['queried'],
            $stats['reconciled'],
            $stats['awaiting_details'],
            $stats['investigated'],
        ));

        return self::SUCCESS;
    }
}
