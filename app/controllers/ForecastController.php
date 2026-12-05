<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Auth;
use App\Helpers\View;
use App\Middleware\AuthMiddleware;
use App\Models\ConsumptionSnapshot;
use App\Models\Organization;
use App\Services\ForecastService;

class ForecastController extends BaseController
{
    public function __construct()
    {
        AuthMiddleware::handle();
    }

    public function index(): void
    {
        $organization = new Organization();
        $filters = Auth::applyScope([
            'campus_id' => (int) ($_GET['campus_id'] ?? 0),
            'office_id' => (int) ($_GET['office_id'] ?? 0),
        ]);

        $horizon = (int) ($_GET['horizon'] ?? 6);
        if (!in_array($horizon, ForecastService::HORIZONS, true)) {
            $horizon = 6;
        }

        $result = (new ForecastService())->forecast(
            (new ConsumptionSnapshot())->monthlyTrend($filters),
            $horizon,
            // Recorded months are closed periods; the month in progress is
            // already projected on the Dashboard, so the forecast starts there
            // instead of re-predicting a month that is partly over.
            date('Y-m')
        );

        View::render('forecast/index', [
            'pageTitle' => 'Forecasting',
            'active' => 'forecast',
            'filters' => $filters,
            'horizon' => $horizon,
            'horizons' => ForecastService::HORIZONS,
            'history' => $result['history'],
            'forecast' => $result['forecast'],
            'monthsUsed' => $result['months_used'],
            'growthRate' => $result['growth_rate'],
            'projectedKwh' => $result['total_kwh'],
            'projectedCost' => $result['total_cost'],
            'historyStart' => $result['history_start'],
            'historyEnd' => $result['history_end'],
            'startMonth' => $result['start_month'],
            'campuses' => $organization->campuses(Auth::scope()),
            'offices' => $organization->offices(Auth::scope()),
        ]);
    }
}
