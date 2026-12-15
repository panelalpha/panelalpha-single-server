<?php

namespace PanelAlpha\ClientArea\Support;

use PanelAlpha\ClientArea\Contracts\LicenceType;

/**
 * Reads a licence type from anywhere the panel gets one as a {@see LicenceType}
 * edition name.
 *
 * The licence server answers edition names. An older answer still carries the
 * numbered 1.x types: a `licensedata` a 1.x panel or an older licence server
 * stored, a v2 key signed before the rename, a source build's
 * `PANELALPHA_LICENSE_TYPE`. Those map to the same names the licence server
 * maps them to (its `LicenseEdition`).
 */
final class LicenceTypeName
{
    /** The free licence's name, for callers that may not name the tier ({@see LicenceType}). */
    public const string COMMUNITY = LicenceType::COMMUNITY;

    /**
     * The numbered and legacy types, by the name they are now.
     *
     * @var array<string, string>
     */
    public const array LEGACY = [
        'single-server-1' => LicenceType::COMMUNITY,
        'single-server-2' => LicenceType::PRO,
        'single-server-3' => LicenceType::BUSINESS,
        'multi-server' => LicenceType::MULTI_SERVER_BUSINESS,
        'standard' => LicenceType::MULTI_SERVER_BUSINESS,
    ];

    /**
     * The edition name of `$type`: a name passes through, a legacy type is
     * mapped, anything else (empty, unknown) is null.
     */
    public static function normalize(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $type = strtolower(trim($type));
        if (in_array($type, LicenceType::ALL, true)) {
            return $type;
        }

        return self::LEGACY[$type] ?? null;
    }

    /**
     * Whether `$type` is the free licence: `single-server-community`, or an older answer's
     * `single-server-1`.
     */
    public static function isCommunity(?string $type): bool
    {
        return self::normalize($type) === self::COMMUNITY;
    }
}
