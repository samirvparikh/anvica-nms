<?php

namespace App\Providers;

use App\Models\Alert;
use App\Models\Ticket;
use App\Models\User;
use App\Repositories\AlertRepository;
use App\Services\MailConfigService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        // Keep generated routes under the real public subdirectory (WAMP/local path installs).
        if (! $this->app->runningInConsole()) {
            $basePath = request()->getBasePath();
            if ($basePath !== '') {
                URL::forceRootUrl(rtrim(request()->getSchemeAndHttpHost().$basePath, '/'));
            }
        }

        MailConfigService::apply();

        View::composer('layouts.app', function ($view) {
            $user = Auth::user();
            $openAlerts = $user ? app(AlertRepository::class)->openCount($user) : 0;
            $openIncidents = 0;
            $headerIncidentNotifications = collect();

            $headerAlertNotifications = $user ? app(AlertRepository::class)->scopedQuery($user)
                ->where('status', Alert::STATUS_OPEN)
                ->with('device')
                ->latest()
                ->take(5)
                ->get()
                ->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'device_name' => $item->device?->name ?? 'Unknown',
                        'message' => $item->message,
                        'severity' => strtolower($item->severity),
                        'created_at' => $item->created_at,
                        'url' => route('alerts.index'),
                    ];
                }) : collect();

            if (Schema::hasTable('tickets')) {
                $openIncidents = Ticket::query()
                    ->where('type', 'incident')
                    ->whereNotIn('status', ['resolved', 'closed'])
                    ->count();

                $headerIncidentNotifications = Ticket::query()
                    ->with('device')
                    ->where('type', 'incident')
                    ->whereNotIn('status', ['resolved', 'closed'])
                    ->latest()
                    ->take(5)
                    ->get()
                    ->map(function ($item) {
                        return [
                            'id' => $item->id,
                            'device_name' => $item->device?->name ?? 'Unknown',
                            'message' => $item->title,
                            'severity' => strtolower($item->priority === 'critical' ? 'critical' : 'warning'),
                            'created_at' => $item->created_at,
                            'url' => route('incidents.index'),
                        ];
                    });
            }

            $view->with([
                'activeAlertsCount' => $openAlerts,
                'headerAlertNotifications' => $headerAlertNotifications,
                'activeIncidentsCount' => $openIncidents,
                'headerIncidentNotifications' => $headerIncidentNotifications,
                'headerNotifications' => $headerAlertNotifications,
            ]);

            if ($user && $user->isAdmin() && (request()->is('/') || request()->is('dashboard*'))) {
                $view->with('dashboardUsers', User::query()->customers()->orderBy('name')->get(['id', 'name']));
            }
        });
    }
}
