<?php

namespace App\Http\Controllers;

use App\Models\Shortcode;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ShortcodeController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'active', 'inactive'])],
        ]);

        $shortcodes = Shortcode::query()
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('shortcode', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            })
            ->when(($filters['status'] ?? 'all') !== 'all', function ($query) use ($filters): void {
                $query->where('is_active', ($filters['status'] ?? 'all') === 'active');
            })
            ->latest()
            ->paginate(10)
            ->withQueryString()
            ->through(fn (Shortcode $shortcode): array => [
                'id' => $shortcode->id,
                'name' => $shortcode->name,
                'shortcode' => $shortcode->shortcode,
                'username' => $shortcode->username,
                'is_active' => $shortcode->is_active,
                'stk_push_enabled' => $shortcode->stk_push_enabled,
                'mpesa_environment' => $shortcode->mpesa_environment,
                'transaction_type' => $shortcode->transaction_type,
                'party_b' => $shortcode->party_b ?? $shortcode->shortcode,
                'consumer_key_configured' => filled($shortcode->consumer_key),
                'consumer_secret_configured' => filled($shortcode->consumer_secret),
                'passkey_configured' => filled($shortcode->passkey),
                'created_at' => $shortcode->created_at?->toDateString(),
            ]);

        return Inertia::render('Shortcodes/Index', [
            'shortcodes' => $shortcodes,
            'filters' => [
                'search' => $filters['search'] ?? '',
                'status' => $filters['status'] ?? 'all',
            ],
        ]);
    }

    public function store(Request $request): HttpResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'shortcode' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/', 'unique:shortcodes,shortcode'],
            ...$this->mpesaValidationRules($request),
        ]);

        $username = $this->generateUsername($validated['shortcode']);
        $password = Str::random(48);
        $shortcode = Shortcode::query()->create([
            ...$validated,
            'username' => $username,
            'password' => $password,
            'is_active' => true,
            ...$this->mpesaAttributes($validated, $validated['shortcode']),
        ]);

        Inertia::flash('credentials', [
            'name' => $shortcode->name,
            'shortcode' => $shortcode->shortcode,
            'username' => $shortcode->username,
            'password' => $password,
        ]);

        return redirect()->route('shortcodes.index');
    }

    public function update(Request $request, Shortcode $shortcode): HttpResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            ...$this->mpesaValidationRules($request, $shortcode),
        ]);

        $shortcode->update([
            'name' => $validated['name'],
            ...$this->mpesaAttributes($validated, $shortcode->shortcode, $shortcode),
        ]);

        return redirect()->route('shortcodes.index')->with('status', 'Shortcode name updated.');
    }

    public function updateStatus(Request $request, Shortcode $shortcode): HttpResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $shortcode->update(['is_active' => $validated['is_active']]);

        return redirect()->route('shortcodes.index')->with('status', $shortcode->is_active ? 'Shortcode activated.' : 'Shortcode deactivated.');
    }

    public function regeneratePassword(Shortcode $shortcode): HttpResponse
    {
        $password = Str::random(48);
        $shortcode->update(['password' => $password]);

        Inertia::flash('credentials', [
            'name' => $shortcode->name,
            'shortcode' => $shortcode->shortcode,
            'username' => $shortcode->username,
            'password' => $password,
        ]);

        return redirect()->route('shortcodes.index');
    }

    private function generateUsername(string $shortcode): string
    {
        $baseUsername = "adv_{$shortcode}";
        $username = $baseUsername;

        while (Shortcode::query()->where('username', $username)->exists()) {
            $username = $baseUsername.'_'.Str::lower(Str::random(6));
        }

        return $username;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function mpesaValidationRules(Request $request, ?Shortcode $shortcode = null): array
    {
        $willBeEnabled = $request->has('stk_push_enabled')
            ? $request->boolean('stk_push_enabled')
            : (bool) ($shortcode->stk_push_enabled ?? false);
        $partyBDefault = $shortcode->party_b ?? $shortcode->shortcode ?? $request->input('shortcode');

        return [
            'stk_push_enabled' => ['sometimes', 'boolean'],
            'consumer_key' => [
                Rule::requiredIf($willBeEnabled && blank($shortcode?->consumer_key)),
                'nullable',
                'string',
                'max:4096',
            ],
            'consumer_secret' => [
                Rule::requiredIf($willBeEnabled && blank($shortcode?->consumer_secret)),
                'nullable',
                'string',
                'max:4096',
            ],
            'passkey' => [
                Rule::requiredIf($willBeEnabled && blank($shortcode?->passkey)),
                'nullable',
                'string',
                'max:4096',
            ],
            'transaction_type' => [
                Rule::requiredIf($willBeEnabled && blank($shortcode?->transaction_type)),
                'nullable',
                Rule::in(['CustomerPayBillOnline', 'CustomerBuyGoodsOnline']),
            ],
            'party_b' => [
                Rule::requiredIf($willBeEnabled && blank($partyBDefault)),
                'nullable',
                'string',
                'max:30',
            ],
            'mpesa_environment' => ['sometimes', 'nullable', Rule::in(['production', 'sandbox'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function mpesaAttributes(array $validated, string $shortcodeValue, ?Shortcode $shortcode = null): array
    {
        $attributes = [
            'stk_push_enabled' => (bool) ($validated['stk_push_enabled'] ?? $shortcode->stk_push_enabled ?? false),
            'mpesa_environment' => $validated['mpesa_environment'] ?? $shortcode->mpesa_environment ?? 'production',
        ];

        foreach (['consumer_key', 'consumer_secret', 'passkey'] as $credential) {
            if (filled($validated[$credential] ?? null)) {
                $attributes[$credential] = $validated[$credential];
            }
        }

        if (array_key_exists('transaction_type', $validated)) {
            $attributes['transaction_type'] = $validated['transaction_type'];
        } elseif ($shortcode === null) {
            $attributes['transaction_type'] = null;
        }

        if (array_key_exists('party_b', $validated)) {
            $attributes['party_b'] = filled($validated['party_b']) ? $validated['party_b'] : $shortcodeValue;
        } elseif ($shortcode === null || blank($shortcode->party_b)) {
            $attributes['party_b'] = $shortcodeValue;
        }

        return $attributes;
    }
}
