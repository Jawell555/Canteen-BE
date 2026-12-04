<?php

use App\Services\CanteenCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Upgrade previously stored HTTP media URLs behind TLS reverse proxies to HTTPS.
     */
    public function up(): void
    {
        $upgradeColumn = function (string $table, string $column): void {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                return;
            }

            DB::table($table)
                ->where($column, 'like', 'http://%')
                ->where($column, 'like', '%/api/v1/media/%')
                ->where($column, 'not like', 'http://localhost%')
                ->where($column, 'not like', 'http://127.0.0.1%')
                ->get(['id', $column])
                ->each(function ($row) use ($table, $column): void {
                    $upgraded = preg_replace('/^http:\/\//i', 'https://', (string) $row->{$column});
                    if ($upgraded !== null && $upgraded !== $row->{$column}) {
                        DB::table($table)
                            ->where('id', $row->id)
                            ->update([$column => $upgraded]);
                    }
                });
        };

        $upgradeColumn('menu_items', 'image_url');
        $upgradeColumn('payment_records', 'proof_image_url');

        if (Schema::hasTable('app_settings') && Schema::hasColumn('app_settings', 'value')) {
            DB::table('app_settings')
                ->where('value', 'like', 'http://%')
                ->where('value', 'like', '%/api/v1/media/%')
                ->where('value', 'not like', 'http://localhost%')
                ->where('value', 'not like', 'http://127.0.0.1%')
                ->get(['key', 'value'])
                ->each(function ($row): void {
                    $upgraded = preg_replace('/^http:\/\//i', 'https://', (string) $row->value);
                    if ($upgraded !== null && $upgraded !== $row->value) {
                        DB::table('app_settings')
                            ->where('key', $row->key)
                            ->update(['value' => $upgraded]);
                    }
                });
        }

        CanteenCache::forgetMenu();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Upgrading insecure HTTP URLs to HTTPS is safe and one-way.
    }
};
