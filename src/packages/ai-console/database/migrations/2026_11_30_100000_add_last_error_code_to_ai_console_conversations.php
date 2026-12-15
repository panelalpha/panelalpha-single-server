<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The code of the last turn's error next to its message
 * (`ConsoleTurns::errorCode()`, e.g. `panelalpha_ai_limit_reached`), for the
 * page to act on; null when the message is all there is.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_console_conversations', 'last_error_code')) {
            return;
        }

        Schema::table('ai_console_conversations', function (Blueprint $table): void {
            $table->string('last_error_code', 64)->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_console_conversations', 'last_error_code')) {
            Schema::table('ai_console_conversations', function (Blueprint $table): void {
                $table->dropColumn('last_error_code');
            });
        }
    }
};
