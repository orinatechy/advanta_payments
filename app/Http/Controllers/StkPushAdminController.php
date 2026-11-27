<?php

namespace App\Http\Controllers;

use App\Http\Requests\InitiateAdminStkPushRequest;
use App\Http\Requests\StkPushAdminIndexRequest;
use App\Models\Shortcode;
use App\Models\StkPushAttempt;
use App\Services\Payments\StkPushAdminQueryService;
use App\Services\Payments\StkPushCustomerStatus;
use App\Services\Payments\StkPushInitiationWorkflow;
use App\Services\Payments\StkPushVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class StkPushAdminController extends Controller
{
    public function index(StkPushAdminIndexRequest $request, StkPushAdminQueryService $queries): Response
    {
        $filters = $request->filters();
        $result = $queries->index($filters, $request->utcBoundaries());

        return Inertia::render('StkPush/Index', [
            'filters' => $filters,
            'summary' => $result['summary'],
            'attempts' => $result['attempts'],
            'shortcodes' => Shortcode::query()->select(['id', 'name', 'shortcode', 'is_active'])->orderBy('name')->get(),
            'eligibleShortcodes' => Shortcode::query()
                ->select(['id', 'name', 'shortcode', 'consumer_key', 'consumer_secret', 'passkey', 'transaction_type', 'mpesa_environment'])
                ->where('is_active', true)
                ->where('stk_push_enabled', true)
                ->whereNotNull('consumer_key')
                ->whereNotNull('consumer_secret')
                ->whereNotNull('passkey')
                ->whereIn('transaction_type', ['CustomerPayBillOnline', 'CustomerBuyGoodsOnline'])
                ->whereIn('mpesa_environment', ['production', 'sandbox'])
                ->orderBy('name')
                ->get()
                ->filter(fn (Shortcode $shortcode): bool => filled($shortcode->consumer_key)
                    && filled($shortcode->consumer_secret)
                    && filled($shortcode->passkey))
                ->map(fn (Shortcode $shortcode): array => [
                    'id' => $shortcode->id,
                    'name' => $shortcode->name,
                    'shortcode' => $shortcode->shortcode,
                ])
                ->values(),
        ]);
    }

    public function details(StkPushAttempt $stkPushAttempt, StkPushAdminQueryService $queries): JsonResponse
    {
        return response()->json(['data' => $queries->details($stkPushAttempt)], 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function initiate(
        InitiateAdminStkPushRequest $request,
        StkPushInitiationWorkflow $workflow,
        StkPushCustomerStatus $statuses,
    ): RedirectResponse {
        $shortcode = Shortcode::query()->findOrFail((int) $request->validated('shortcode_id'));
        if (! $shortcode->canInitiateStkPush()
            || blank($shortcode->consumer_key)
            || blank($shortcode->consumer_secret)
            || blank($shortcode->passkey)
            || blank($shortcode->transaction_type)) {
            return back()->withErrors(['shortcode_id' => 'This shortcode is not eligible for STK Push.']);
        }

        $result = $workflow->initiate($shortcode, (string) $request->validated('idempotency_key'), [
            'phone_number' => (string) $request->validated('phone_number'),
            'amount' => (int) $request->validated('amount'),
            'account_reference' => (string) ($request->validated('account_reference') ?? ''),
            'description' => (string) $request->validated('description'),
        ]);

        if (! $result->persisted || $result->attempt === null) {
            Log::warning('Administrator STK Push initiation could not be persisted.', [
                'administrator_id' => $request->user()?->id,
                'shortcode_id' => $shortcode->id,
            ]);

            return back()->withErrors(['initiation' => 'The request could not be recorded. Check the request history before trying again.']);
        }

        Log::info('Administrator initiated STK Push.', [
            'administrator_id' => $request->user()?->id,
            'shortcode_id' => $shortcode->id,
            'attempt_id' => $result->attempt->id,
            'replayed' => $result->replayed,
            'status' => $result->attempt->status,
        ]);

        if ($result->conflict) {
            return back()->withErrors(['idempotency_key' => 'This submission key was already used for a different request.']);
        }

        $status = $statuses->forAttempt($result->attempt);
        $message = $status === 'PROCESSING'
            ? 'STK Push request accepted. It is processing; acceptance does not confirm payment.'
            : 'STK Push request recorded with status '.$status.'. Review its details before taking further action.';

        return redirect()->route('stk-push.index')->with('status', $message);
    }

    public function verify(
        StkPushAttempt $stkPushAttempt,
        StkPushVerificationService $verification,
    ): RedirectResponse {
        $outcome = $verification->verify((int) $stkPushAttempt->id);
        Log::info('Administrator requested STK Push verification.', [
            'administrator_id' => request()->user()?->id,
            'attempt_id' => $stkPushAttempt->id,
            'outcome' => $outcome,
        ]);

        return back()->with('status', match ($outcome) {
            'confirmed_success' => 'Provider confirmed checkout success. Reconciliation determines whether it is recorded as a payment.',
            'confirmed_failure' => 'Provider confirmed that checkout did not complete.',
            'investigation' => 'The provider response conflicts with existing evidence and requires investigation.',
            'temporary_failure' => 'Provider verification is temporarily unavailable. The request remains unresolved.',
            'exhausted' => 'Verification attempts are exhausted. The outcome remains unresolved.',
            'skipped' => 'Verification was not run because the request is not eligible or is within its cooldown.',
            default => 'Verification result: '.$outcome.'. See request details for the latest persisted state.',
        });
    }
}
