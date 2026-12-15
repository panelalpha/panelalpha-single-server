<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The console's MCP key is a user API key in `personal_access_tokens`. The
 * keys it kept are not carried over; the next turn mints one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::dropIfExists('ai_console_tokens');
        Schema::create('ai_console_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained($usersTable)->cascadeOnDelete();
            $table->foreignId('user_api_token_id')->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->text('token');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::dropIfExists('ai_console_tokens');
        Schema::create('ai_console_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained($usersTable)->cascadeOnDelete();
            $table->foreignId('user_api_token_id')->constrained('user_api_tokens')->cascadeOnDelete();
            $table->text('token');
            $table->timestamps();
        });
    }
};
