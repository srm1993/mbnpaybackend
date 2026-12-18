<?php

use Illuminate\Support\Facades\Schedule;

// Run `php artisan schedule:work` (dev) or a cron calling `php artisan schedule:run` every minute (prod).
Schedule::command('mbnpay:reconcile')->everyMinute()->withoutOverlapping();
Schedule::command('mbnpay:reconcile --ledger')->dailyAt('02:30');
Schedule::command('model:prune')->daily();
Schedule::call(fn () => \Illuminate\Support\Facades\DB::table('api_nonces')->where('created_at', '<', now()->subHour())->delete())->hourly();
