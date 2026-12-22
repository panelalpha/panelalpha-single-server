<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Git-onboarding marker, set by a Git domain step that named no repository
 * and cleared by the first accepted deploy. The Engine reports such a project
 * as any empty container, so only this tells that it waits for a repository.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->timestamp('onboarding_git_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn('onboarding_git_at');
        });
    }
};
