<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Audit;
use App\Helpers\Auth;
use App\Helpers\Session;
use App\Models\UsagePause;
use App\Middleware\AuthMiddleware;

/**
 * Starts and ends a brownout pause: one global switch that stops every
 * appliance from accruing usage until it is resumed.
 */
class UsagePauseController extends BaseController
{
    private UsagePause $pauses;

    public function __construct()
    {
        AuthMiddleware::handle();
        $this->pauses = new UsagePause();
    }

    public function start(): void
    {
        $this->guardManage();
        $this->guardCsrf();

        $id = $this->pauses->start((int) Session::get('user_id'), 'Brownout');
        if ($id === null) {
            Session::flash('error', 'Usage is already paused.');
            $this->redirect('/dashboard');
        }

        Audit::record('PAUSE', 'usage_pauses', $id, 'Paused all appliance usage for a brownout');
        Session::flash(
            'success',
            'All appliance usage paused. Every live estimate stops accruing until you resume; the paused time is not counted.'
        );
        $this->redirect('/dashboard');
    }

    public function stop(): void
    {
        $this->guardManage();
        $this->guardCsrf();

        $active = $this->pauses->active();
        $pausedFor = $active !== null ? UsagePause::duration((string) $active['started_at']) : null;

        if (!$this->pauses->stop((int) Session::get('user_id'))) {
            Session::flash('error', 'Usage is not paused.');
            $this->redirect('/dashboard');
        }

        $details = 'Resumed usage after a brownout';
        if ($pausedFor !== null) {
            $details .= ' (' . $pausedFor . ')';
        }

        if ($active !== null) {
            Audit::record('RESUME', 'usage_pauses', (int) $active['id'], $details);
        }

        Session::flash(
            'success',
            'Usage resumed. The ' . ($pausedFor ?? 'paused time') . ' is excluded from the estimates.'
        );
        $this->redirect('/dashboard');
    }

    private function guardManage(): void
    {
        if (!Auth::canManage()) {
            http_response_code(403);
            exit('Access Denied: your role cannot pause usage.');
        }
    }

    private function guardCsrf(): void
    {
        if (!$this->csrfValid()) {
            Session::flash('error', 'Security token expired. Please try again.');
            $this->redirect('/dashboard');
        }
    }

    private function redirect(string $path): void
    {
        header('Location: ' . $path);
        exit;
    }
}
