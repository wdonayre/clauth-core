<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Deleting an organization moves it to the archive first (deleted_at); who archived it is kept for the archive list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->ulid('archived_by')->nullable()->after('deleted_at');
        });
        // Organizations already waiting out the old 30-day deletion go to the archive on the day they asked.
        DB::table('organizations')->whereNull('deleted_at')->whereNotNull('deletion_requested_at')->update([
            'deleted_at' => DB::raw('deletion_requested_at'), 'archived_by' => DB::raw('deletion_requested_by')]);
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('archived_by'));
    }
};
