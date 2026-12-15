<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The licence's type: the one input that decides which paid edition the panel
 * runs as and which single-server tier's limits apply.
 *
 * The types are the edition names the licence server answers: the panel
 * reads names, never the numbered tiers of 1.x. An older answer
 * (a 1.x `licensedata`, an older licence server, a source build's override)
 * is read through {@see \PanelAlpha\ClientArea\Support\LicenceTypeName}.
 *
 * A `multi-server-business` licence is what activates Multi. A release build
 * refuses the source build's environment override, so only the signed licence
 * can name a tier there.
 */
interface LicenceType
{
    /**
     * A paid image without a paid licence (1.x tier 1, the free licence): one
     * plan and the licence's project limit.
     */
    public const string COMMUNITY = 'single-server-community';

    /** Single Server Pro (1.x tier 2): one plan, projects unlimited. */
    public const string PRO = 'single-server-pro';

    /** Single Server Business (1.x tier 3). */
    public const string BUSINESS = 'single-server-business';

    /** Multi Server Business (1.x `multi-server`, `standard`). */
    public const string MULTI_SERVER_BUSINESS = 'multi-server-business';

    /**
     * @var list<string>
     */
    public const array ALL = [
        self::COMMUNITY,
        self::PRO,
        self::BUSINESS,
        self::MULTI_SERVER_BUSINESS,
    ];

    /**
     * The effective licence type: one of the constants above.
     */
    public function type(): string;
}
