<?php

namespace PanelAlpha\ClientArea\Contracts;

/**
 * The one answer to "which edition is this panel" (`/home` `app.edition` in
 * both SPAs, the Hub report's product); the legacy `/home` edition keys are
 * derived from it, so the Hub, the Admin Area and the Client Area cannot
 * disagree.
 *
 * The mode comes from the installed packages and `APP_EDITION`
 * ({@see \PanelAlpha\ClientArea\Access\BootedEdition}). The tier name comes
 * only from the licence server (`license.edition`); a paid panel whose licence
 * names no edition of its mode answers {@see self::SINGLE_SERVER} or
 * {@see self::MULTI_SERVER}.
 *
 * The values repeat the Hub's `PanelAlpha\Hub\Contracts\HubPanel`
 * (hub-connect-contract.md §2) because the controller does not depend on the
 * Hub package.
 */
interface PanelEdition
{
    /** Single Server Community, the free edition. */
    public const string COMMUNITY = 'single-server-community';

    /** Single Server Pro, as the licence server names it. */
    public const string PRO = 'single-server-pro';

    /** Single Server Business, as the licence server names it. */
    public const string BUSINESS = 'single-server-business';

    /** Multi Server Business, as the licence server names it. */
    public const string MULTI_SERVER_BUSINESS = 'multi-server-business';

    /** A paid single-server panel whose licence names no edition. */
    public const string SINGLE_SERVER = 'single';

    /** A paid multi-server panel whose licence names no edition. */
    public const string MULTI_SERVER = 'multi';

    /** One of the constants above. */
    public function edition(): string;
}
