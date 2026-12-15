<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two columns an API key has beside Sanctum's ({@see \PanelAlpha\ApiKeys\ApiKey}).
 * Either may exist already: the Engine's schema has its own `revoked_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            if (! Schema::hasColumn('personal_access_tokens', 'revoked_at')) {
                $table->timestamp('revoked_at')->nullable()->after('last_used_at');
            }
            if (! Schema::hasColumn('personal_access_tokens', 'allowed_ips')) {
                $table->json('allowed_ips')->nullable()->after('abilities');
            }
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropColumn('allowed_ips');
        });
    }
};
