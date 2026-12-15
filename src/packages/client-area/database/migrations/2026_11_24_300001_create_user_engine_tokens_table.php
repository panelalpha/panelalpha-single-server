<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Engine tokens behind a user's panel-issued API tokens: one per user,
 * Engine and kind, minted when first needed and always scoped to the projects
 * the user reaches on that Engine (`projects`, as last pushed). The Engine's
 * plain text is kept encrypted, so the panel can call the Engine as that user.
 */
return new class extends Migration
{
    public function up(): void
    {
        $usersTable = (string) config('client-area.users_table', 'users');

        Schema::create('user_engine_tokens', function (Blueprint $table) use ($usersTable): void {
            $table->id();
            $table->foreignId('user_id')->constrained($usersTable)->cascadeOnDelete();
            $table->unsignedBigInteger('engine_id');
            $table->string('kind', 8);
            $table->unsignedBigInteger('engine_token_id');
            $table->text('token');
            $table->json('projects');
            $table->timestamps();

            $table->unique(['user_id', 'engine_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_engine_tokens');
    }
};
