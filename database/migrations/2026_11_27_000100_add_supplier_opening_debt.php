<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('opening_entry_id')->nullable()->constrained('journal_entries');
        });
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('opening_paid_minor')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('supplier_payments', fn (Blueprint $table) => $table->dropColumn('opening_paid_minor'));
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropConstrainedForeignId('opening_entry_id'));
    }
};
