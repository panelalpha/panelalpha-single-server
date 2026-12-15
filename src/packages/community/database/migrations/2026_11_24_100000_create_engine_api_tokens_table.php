<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Engine REST API tokens the panel minted for its owner (API access). The
 * Engine owns the token (secret, operations, revocation); the panel records
 * which ones it minted, so only those are listed, changed and let through
 * `<panel>/api/engine`.
 *
 * The plain-text token is shown once and never stored, only its SHA-256
 * digest, which the pass-through checks the caller's bearer against.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('engine_api_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            $table->unsignedBigInteger('engine_id');
            $table->unsignedBigInteger('engine_token_id');
            $table->string('name');
            $table->string('token_digest', 64);
            $table->timestamps();

            $table->unique(['engine_id', 'engine_token_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engine_api_tokens');
    }
};
