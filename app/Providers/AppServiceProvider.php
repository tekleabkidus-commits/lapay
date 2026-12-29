<?php

declare(strict_types=1);

namespace App\Providers;

use App\Kernel\Events\EventMap;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Agents\Lifecycle;
use App\Modules\Approvals\Approvals;
use App\Modules\Authorization\Access;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Core\ApprovalActions;
use App\Modules\Core\ReopenFunding;
use App\Modules\Core\RouteWithdrawal;
use App\Modules\Core\RunProviderOperation;
use App\Modules\Files\Scanner;
use App\Modules\Fraud\Watch;
use App\Modules\Notify\Messages;
use App\Modules\Notify\Notifier;
use App\Modules\Ops\SendAlert;
use App\Modules\Providers\AdapterRegistry;
use App\Modules\Realtime\Realtime;
use App\Modules\Webhooks\Webhooks;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per request or job, so nothing about a person or company can leak into the next one.
        $this->app->scoped(Ctx::class);
        $this->app->scoped(Access::class);
        $this->app->scoped(Approvals::class, static function ($app): Approvals {
            $approvals = new Approvals($app->make(Access::class));
            ApprovalActions::register($approvals);

            return $approvals;
        });
        $this->app->singleton(AdapterRegistry::class);
        $this->app->singleton(EventMap::class, static function (): EventMap {
            $map = new EventMap;
            $map->on('provider_operation.requested', RunProviderOperation::class, 'financial');
            $map->on('withdrawal.player_balance_held', RouteWithdrawal::class, 'financial');
            $map->on('agent.status_changed', Lifecycle::class, 'financial');
            $map->on('approval.closed', ReopenFunding::class, 'financial');
            $map->on(['registry.*', 'permissions.changed', 'deposit.payment_submitted', 'manual_deposit.pending', 'withdrawal.payout_claimed'], Watch::class, 'background');
            $map->on('provider_callback.received', Callbacks::class, 'financial');
            $map->on('file.stored', Scanner::class, 'background');
            $map->on(array_keys(Webhooks::MAP), Webhooks::class);
            $map->on('ops.alert_raised', SendAlert::class, 'notifications');
            $screens = ['deposit.*', 'withdrawal.*', 'manual_deposit.*', 'agent.*', 'payment_account.*', 'pending_reversal.*', 'funding_request.*', 'tenant.*', 'emergency.*', 'fraud.*', 'approval.*', 'ops.alert_raised', 'webhook.endpoint_disabled', 'ranking.published', 'payment_search.*'];
            $map->on($screens, Realtime::class);
            $map->on(Messages::EVENTS, Notifier::class, 'notifications');

            return $map;
        });
    }
}
