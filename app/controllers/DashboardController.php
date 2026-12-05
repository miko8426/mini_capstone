<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Auth;
use App\Helpers\Session;
use App\Helpers\View;
use App\Middleware\AuthMiddleware;
use App\Models\Appliance;
use App\Models\ConsumptionSnapshot;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\UsagePause;
use App\Services\ApplianceEstimateService;
use App\Services\CalculationService;
use App\Services\MonthlyBasisService;
use App\Services\NotificationService;

class DashboardController extends BaseController
{
    public function __construct()
    {
        AuthMiddleware::handle();
    }

    public function index(): void
    {
        $scope = Auth::scope();
        $snapshots = new ConsumptionSnapshot();
        $appliances = new Appliance();
        $organization = new Organization();
        $notifications = new Notification();

        // Consumption and cost cards are a real-time month-to-date estimate:
        // completed days count in full, today accrues second by second, and the
        // cards keep ticking between page loads.
        $estimateService = new ApplianceEstimateService($appliances);
        $live = $estimateService->live($scope);
        $periodLabel = 'Month to date · '
            . date('M j', (int) strtotime($live['period_start']))
            . ' – ' . date('M j', (int) strtotime($live['period_end']));
        $activeAppliances = $appliances->allActive($scope);

        // Burn-rate alerts: the same month-to-date estimate is projected to
        // month end and checked against every campus/office threshold in the
        // viewer's scope. The notifications table's unique key makes a repeat
        // check on the next page load a no-op, so this can run on every visit.
        (new NotificationService(null, null, null, $estimateService))->evaluateProjection($scope);

        $offices = $organization->offices();
        if ($scope !== []) {
            $offices = array_map(
                static fn (array $office): array => $office + ['office_id' => (int) $office['id']],
                $offices
            );
            $offices = array_values(array_filter($offices, static fn (array $office): bool => Auth::allows($office)));
        }

        // High-consumption appliances: estimated monthly kWh at or above the
        // 90th percentile of the active inventory in the user's scope.
        $estimates = [];
        foreach ($activeAppliances as $appliance) {
            $monthlyKwh = CalculationService::dailyKwh(
                (int) $appliance['quantity'],
                (float) $appliance['wattage'],
                (float) $appliance['daily_operating_hours']
            ) * 30;
            $estimates[] = ['appliance' => $appliance, 'monthly_kwh' => $monthlyKwh];
        }
        usort($estimates, static fn ($a, $b) => $b['monthly_kwh'] <=> $a['monthly_kwh']);
        $highCount = $estimates === [] ? 0 : max(1, (int) ceil(count($estimates) * 0.1));

        $userId = (int) Session::get('user_id');
        // The running brownout pause, if any: the header hides its "pause"
        // control while usage is already stopped.
        $usagePause = (new UsagePause())->active();

        View::render('dashboard/index', [
            'pageTitle' => 'Dashboard',
            'active' => 'dashboard',
            'stats' => [
                'total_appliances' => count($activeAppliances),
                'total_consumption' => $live['kwh'],
                'total_cost' => $live['cost'],
                'total_offices' => count($offices),
                'high_consumption' => $highCount,
                'month_label' => $periodLabel,
            ],
            'live' => $live,
            // Recorded totals for the same month, so the page can show both
            // bases side by side instead of implying they are comparable.
            'monthBasis' => (new MonthlyBasisService($snapshots, $estimateService))->summary($scope, $live),
            // Appliances whose dates are unknown, so the cards do not silently
            // leave them out.
            'estimateSkipped' => $live['skipped'],
            'highConsumers' => array_slice($estimates, 0, 5),
            'notifications' => $notifications->forUser($userId, true, 5),
            'unreadNotifications' => $notifications->unreadCount($userId),
            'trend' => $snapshots->monthlyTrend($scope),
            'recent' => $snapshots->paginate($scope, 1, 5)['items'],
            'csrfToken' => Session::generateCsrfToken(),
            'canRecord' => Auth::canManage(),
            'usagePause' => $usagePause,
        ]);
    }
}
