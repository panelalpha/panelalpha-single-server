<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

/*
 * The panel's own install id (`app_id`, a UUID v4), made once. PanelAlpha Hub
 * knows the panel by it when the owner upgrades (hub-connect-contract.md §11).
 * A panel that already has one keeps it.
 *
 * A licence is the panel's app_id tied to its IP. The Hub's install script for
 * a licence ordered there passes its app_id as PANELALPHA_APP_ID, taken instead
 * of a new one so the panel is licensed from its first boot. Read only here:
 * afterwards the `settings` row is the only source.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        Setting::query()->insertOrIgnore([
            'name' => 'app_id',
            'value' => self::given() ?? (string) Str::uuid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Setting::forget();
    }

    /**
     * PANELALPHA_APP_ID when it is a UUID, lower-case; read from the process
     * environment, as the installer passes it and a cached config would hide
     * env().
     */
    private static function given(): ?string
    {
        $value = getenv('PANELALPHA_APP_ID');
        if (! is_string($value) || $value === '') {
            $value = $_SERVER['PANELALPHA_APP_ID'] ?? $_ENV['PANELALPHA_APP_ID'] ?? null;
        }
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return Str::isUuid($value) ? $value : null;
    }

    /**
     * Kept on purpose: PanelAlpha may already know the panel by this id, and a
     * new one after a re-run would be a different panel to it.
     */
    public function down(): void {}
};
