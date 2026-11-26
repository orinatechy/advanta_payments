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
        ]);

        $username = $this->generateUsername($validated['shortcode']);
        $password = Str::random(48);
        $shortcode = Shortcode::query()->create([
            ...$validated,
            'username' => $username,
            'password' => $password,
            'is_active' => true,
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
        ]);

        $shortcode->update($validated);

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
}
