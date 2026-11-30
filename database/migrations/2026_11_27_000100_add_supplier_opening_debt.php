<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

    /**
     * Refuses while any opening debt exists: its journal entry is permanent, and dropping the
     * columns would let the same debt be entered again. Roll back only before any is recorded.
     */
    public function down(): void
    {
        $recorded = DB::table('journal_entries')->where('source_type', 'OPENING_BALANCE')->whereNotNull('source_id')->exists()
            || DB::table('supplier_payments')->where('opening_paid_minor', '>', 0)->exists();
        if ($recorded) {
            throw new RuntimeException('Cannot roll back supplier opening debt: opening debts are recorded and their journal entries are permanent.');
        }

        Schema::table('supplier_payments', fn (Blueprint $table) => $table->dropColumn('opening_paid_minor'));
        // 2026_11_30_000100 drops this column; its own down() puts it back first on a normal rollback.
        if (Schema::hasColumn('suppliers', 'opening_entry_id')) {
            Schema::table('suppliers', fn (Blueprint $table) => $table->dropConstrainedForeignId('opening_entry_id'));
        }
    }
};
