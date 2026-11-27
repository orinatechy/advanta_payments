<?php

namespace App\Console\Commands;

use App\Services\Payments\MpesaStkPushCallbackService;
use Illuminate\Console\Command;

class ReconcileUnmatchedStkPushCallbacks extends Command
{
    protected $signature = 'payments:reconcile-stk-push-callbacks {--receipt-id=} {--attempt-id=}';

    protected $description = 'Match durable M-Pesa callbacks to attempts after initiation identifiers are saved.';

    /** Execute the command. */
    public function handle(MpesaStkPushCallbackService $service): int
    {
        $receiptId = $this->option('receipt-id');
        $attemptId = $this->option('attempt-id');

        if (($receiptId === null) !== ($attemptId === null)) {
            $this->error('Provide both --receipt-id and --attempt-id for manual matching.');

            return self::INVALID;
        }

        if ($receiptId !== null && $attemptId !== null) {
            $matched = $service->manuallyAttachUnmatchedReceipt((int) $receiptId, (int) $attemptId);
            $this->info($matched ? 'Callback receipt attached to the selected attempt.' : 'Callback remains in investigation.');

            return self::SUCCESS;
        }

        $processed = $service->reconcileAllUnmatched();
        $this->info("Matched {$processed} unmatched M-Pesa callback(s).");

        return self::SUCCESS;
    }
}
