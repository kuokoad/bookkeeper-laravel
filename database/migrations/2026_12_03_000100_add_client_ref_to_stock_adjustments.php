<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The name of the stock count screen an adjustment was posted from, so the
 * same count sent twice (a second press after a lost reply, or the page
 * brought back) is one adjustment, as sales.client_ref does for a cart.
 * New here: the old app had no stock count, so imported adjustments keep null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->string('client_ref', 64)->nullable()->unique('uq_stock_adjustments_client_ref');
        });
    }

    public function down(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropUnique('uq_stock_adjustments_client_ref');
            $table->dropColumn('client_ref');
        });
    }
};
