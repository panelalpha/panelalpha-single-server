<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Replace the "Undefined" label of an unrecognised browser or device with null,
 * which the user-agent parser stores for it, so the Client Area shows no such label.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['browser', 'device'] as $column) {
            DB::table('devices')->where($column, 'Undefined')->update([$column => null]);
        }
    }

    public function down(): void
    {
        // Nothing to restore: the labels were the absence of a value.
    }
};
