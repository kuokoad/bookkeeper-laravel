<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The opening-debt journal entry (source_type OPENING_BALANCE, source_id = the supplier) is the
 * record of a supplier's opening debt, so the link column is no longer written or read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', fn (Blueprint $table) => $table->dropConstrainedForeignId('opening_entry_id'));
    }

    /** Puts the column back empty: nothing reads it, the journal still holds every opening debt. */
    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('opening_entry_id')->nullable()->constrained('journal_entries');
        });
    }
};
