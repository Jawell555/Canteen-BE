<?php

use App\Services\CanteenCache;
use App\Services\StockHoldService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Scheduled cleanup for expired stock holds (M-03)
Schedule::call(function () {
    if (DB::getDriverName() === 'pgsql') {
        DB::statement('CALL sp_release_expired_holds(5, true)');
        CanteenCache::forgetMenu();
    } else {
        app(StockHoldService::class)->releaseExpiredCashHolds(5);
    }
})->everyMinute()->name('canteen:release-expired-holds')->withoutOverlapping();

// Scheduled cleanup for expired OTPs, password reset tokens, and expired Sanctum tokens
Schedule::call(function () {
    if (DB::getDriverName() === 'pgsql') {
        DB::statement('CALL sp_cleanup_expired_auth_tokens()');
    } else {
        DB::table('email_otps')->where('expires_at', '<', now())->delete();
        DB::table('password_reset_tokens')->where('created_at', '<', now()->subMinutes(60))->delete();
        DB::table('personal_access_tokens')->whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
    }
})->hourly()->name('canteen:cleanup-expired-auth-tokens')->withoutOverlapping();
