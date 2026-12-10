<?php

use App\Services\CanteenCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Clear stale local development media URLs (localhost / 127.0.0.1) that cannot be reached in production.
     */
    public function up(): void
    {
        $clearColumn = function (string $table, string $column, ?string $publicIdColumn = null): void {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                return;
            }

            $updates = [$column => null];
            if ($publicIdColumn !== null && Schema::hasColumn($table, $publicIdColumn)) {
                $updates[$publicIdColumn] = null;
            }

            DB::table($table)
                ->whereNotNull($column)
                ->where(function ($query) use ($column): void {
                    $query->whereRaw("LOWER({$column}) LIKE 'http://localhost%'")
                        ->orWhereRaw("LOWER({$column}) LIKE 'https://localhost%'")
                        ->orWhereRaw("LOWER({$column}) LIKE 'http://127.0.0.1%'")
                        ->orWhereRaw("LOWER({$column}) LIKE 'https://127.0.0.1%'");
                })
                ->where(function ($query) use ($column): void {
                    $query->whereRaw("LOWER({$column}) LIKE '%/api/v1/media/%'")
                        ->orWhereRaw("LOWER({$column}) LIKE '%/storage/%'");
                })
                ->update($updates);
        };

        $clearColumn('menu_items', 'image_url', 'image_public_id');
        $clearColumn('payment_records', 'proof_image_url');
        $clearColumn('users', 'profile_photo_url', 'profile_photo_public_id');
        $clearColumn('app_settings', 'value', 'public_id');

        CanteenCache::forgetMenu();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Unreachable localhost media URLs cannot be restored meaningfully.
    }
};
