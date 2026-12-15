<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Message and time of the commit the panel last deployed: the Engine's deploy
 * task carries only the hash, so `WatchDeployLogJob` reads them from `git/commits`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->string('git_last_commit_message')->nullable()->after('git_last_commit_hash');
            $table->timestamp('git_last_commit_at')->nullable()->after('git_last_commit_message');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn(['git_last_commit_message', 'git_last_commit_at']);
        });
    }
};
