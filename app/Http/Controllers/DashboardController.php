<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardIndexRequest;
use App\Services\DashboardAnalyticsService;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class DashboardController extends Controller
{
    public function __invoke(
        DashboardIndexRequest $dashboardRequest,
        DashboardAnalyticsService $analyticsService,
    ): Response {
        $filters = $dashboardRequest->filters();
        $utcBoundaries = $dashboardRequest->utcBoundaries();
        $analytics = null;

        try {
            $analytics = $analyticsService->analytics($filters, $utcBoundaries);
        } catch (Throwable $exception) {
            Log::error('Dashboard analytics could not be loaded.', [
                'exception_class' => $exception::class,
            ]);
        }

        return Inertia::render('Dashboard', [
            'user' => $dashboardRequest->user()->only(['name', 'email']),
            'filters' => $filters,
            'analytics' => $analytics,
            'load_error' => $analytics === null ? 'Dashboard data is temporarily unavailable.' : null,
        ]);
    }
}
