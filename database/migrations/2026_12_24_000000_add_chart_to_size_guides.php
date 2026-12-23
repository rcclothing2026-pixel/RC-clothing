<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Measurements behind a size guide, for the size advisor. Additive + idempotent.
 * Shape: {type, rows}; see resources/js/size-advisor-core.js for the row fields (cm).
 * Rolling back drops the column and every chart in it: export size_guides.chart first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('size_guides') && ! Schema::hasColumn('size_guides', 'chart')) {
            Schema::table('size_guides', function (Blueprint $table) {
                $table->json('chart')->nullable()->after('content');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('size_guides', 'chart')) {
            Schema::table('size_guides', function (Blueprint $table) {
                $table->dropColumn('chart');
            });
        }
    }
};
