<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user's own AI Console preferences, one row per user (none: the defaults).
 *
 * `auto_approve` – the agent's tool calls run without an approval card, every
 * one of them (`Support\ConsoleApprovals`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_console_preferences')) {
            return;
        }

        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('ai_console_preferences', function (Blueprint $table) use ($usersTable): void {
            $table->foreignId('user_id')->primary()->constrained($usersTable)->cascadeOnDelete();
            $table->boolean('auto_approve')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_console_preferences');
    }
};
