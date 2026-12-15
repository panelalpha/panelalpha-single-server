<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin-forced two-factor authentication (the 1.x columns): a user created
 * while the policy is on is pending; the first sign-in starts the deadline,
 * after which the user must set up 2FA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('two_factor_required_at')->nullable()->after('password_generated');
            $table->boolean('forced_two_factor_pending')->default(false)->after('two_factor_required_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['two_factor_required_at', 'forced_two_factor_pending']);
        });
    }
};
