<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a tool call of a console conversation ran without asking the user
 * (the Activity tab): `auto_approved` (the user's auto-approve), `allowed`
 * ("Allow for this chat") or `not_needed` (the approval policy does not ask
 * for it). One row per call, written when the call is judged
 * (`Support\ToolGrants::record()`). A call the user decided on carries its
 * decision in laravel/ai's stored message (`approval_reason`, `denied`); a
 * call from before this table has no row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_console_tool_decisions')) {
            return;
        }

        Schema::create('ai_console_tool_decisions', function (Blueprint $table): void {
            $table->id();
            $table->string('conversation_id', 36);
            $table->string('tool_call_id');
            $table->string('decision', 25);
            $table->timestamp('created_at')->nullable();

            $table->unique(['conversation_id', 'tool_call_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_console_tool_decisions');
    }
};
