<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'profile_photo_url')) {
                $table->string('profile_photo_url', 500)->nullable()->after('phone_number');
            }

            if (! Schema::hasColumn('users', 'profile_photo_public_id')) {
                $table->string('profile_photo_public_id', 255)->nullable()->after('profile_photo_url');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columnsToDrop = [];

            if (Schema::hasColumn('users', 'profile_photo_public_id')) {
                $columnsToDrop[] = 'profile_photo_public_id';
            }

            if (Schema::hasColumn('users', 'profile_photo_url')) {
                $columnsToDrop[] = 'profile_photo_url';
            }

            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
