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
        Schema::table('menu_items', function (Blueprint $table) {
            if (Schema::hasColumn('menu_items', 'image_url')) {
                $table->string('image_url', 500)->nullable()->change();
            } else {
                $table->string('image_url', 500)->nullable()->after('price');
            }

            if (! Schema::hasColumn('menu_items', 'image_public_id')) {
                $table->string('image_public_id', 255)->nullable()->after('image_url');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            if (Schema::hasColumn('menu_items', 'image_public_id')) {
                $table->dropColumn('image_public_id');
            }
        });
    }
};
