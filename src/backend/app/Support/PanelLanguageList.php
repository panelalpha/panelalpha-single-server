<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use PanelAlpha\ClientArea\Contracts\PanelLanguages;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The panel's languages, the folders under resources/lang, and their flags:
 * what `/home` sends ({@see HomePayload}), what the account endpoints accept
 * and, behind the controller's {@see PanelLanguages} contract, what a package
 * sends.
 */
final class PanelLanguageList implements PanelLanguages
{
    public function codes(): array
    {
        return self::all();
    }

    public function flags(): array
    {
        return self::flagsOf(self::all());
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $languages = [];
        foreach (Payload::strings(File::directories(resource_path('lang'))) as $directory) {
            $languages[] = basename($directory);
        }

        return $languages;
    }

    /**
     * The two-letter flag each language's `meta.php` names; a language
     * without one is left out.
     *
     * @param  list<string>  $languages
     * @return array<string, string>
     */
    public static function flagsOf(array $languages): array
    {
        $flags = [];

        foreach ($languages as $code) {
            $metaPath = resource_path("lang/{$code}/meta.php");
            if (! File::exists($metaPath)) {
                continue;
            }

            $flag = Payload::nullableString(Payload::object(File::getRequire($metaPath))['flag'] ?? null);

            if ($flag !== null && preg_match('/^[A-Z]{2}$/', strtoupper($flag))) {
                $flags[$code] = strtoupper($flag);
            }
        }

        return $flags;
    }
}
