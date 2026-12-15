<?php

namespace PanelAlpha\ClientArea\Access;

/**
 * The names of the Client Area's capabilities
 * ({@see \PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities}) and the map
 * of the Community panel, which every edition starts from: the Client Area's
 * look and layout are the Community panel's everywhere, so an edition changes
 * only the entries its users must not see or cannot use.
 */
final class Capability
{
    /** The first-run wizard's steps after the account (`/wizard/*`). */
    public const string SETUP_WIZARD = 'setup_wizard';

    /**
     * The panel's own Settings page: the list of its tabs this user may open
     * ({@see self::SETTINGS_TABS}), empty where the panel is set up elsewhere.
     */
    public const string SETTINGS = 'settings';

    /** The Tasks page and its user menu item. */
    public const string TASKS_PAGE = 'tasks_page';

    /** "Upgrade": the navbar button, the user menu item and the modal. */
    public const string UPGRADE = 'upgrade';

    /**
     * Pairing with PanelAlpha Hub from the Client Area: the menu's reminder,
     * the onboarding's locked PanelAlpha GO! card and its "connect" prompt.
     */
    public const string HUB_PAIRING = 'hub_pairing';

    /**
     * The Connect AI tab and page: false, or `{oauth, commands}` – whether
     * One-click connect (OAuth) is offered and whether a token's commands are
     * chosen in its dialog. Always on for the Community panel's owner; on a
     * panel with several users, on for every user whose MCP is on.
     */
    public const string CONNECT_AI = 'connect_ai';

    /**
     * My Account's API tab with the user's own REST and MCP keys:
     * {@see self::ACCOUNT_API_OWNER} (the Community panel's owner also turns
     * the panel's REST API and MCP on and off there),
     * {@see self::ACCOUNT_API_USER} (the keys of the user API, on as the
     * administrator allows them) or false (no tab).
     */
    public const string ACCOUNT_API = 'account_api';

    /** The REST reference linked from My Account's API tab (`/my-account/api/docs`). */
    public const string API_REFERENCE = 'api_reference';

    /** The user menu's dark mode switch. */
    public const string DARK_MODE_SWITCH = 'dark_mode_switch';

    /** The Admin Area dropdown and "Full server management" of the panel's own administrator. */
    public const string ADMIN_AREA = 'admin_area';

    /**
     * The panel is managed in its Admin Area: the Client Area has none of the
     * panel's own pages, and a visit to one leads to My Projects (no upsell and
     * no bare "Page Not Found" in paid editions). Off in Community, whose
     * owner's pages are the Client Area's own.
     */
    public const string ADMIN_MANAGED = 'admin_managed';

    /** `/sso-login`: an administrator signs in as a user. */
    public const string SSO_LOGIN = 'sso_login';

    /** The Reseller Area's pages exist; a user sees them with reseller settings (`user.reseller_settings`). */
    public const string RESELLER_AREA = 'reseller_area';

    /**
     * The user menu's help item: {@see self::HELP_COMMUNITY} (PanelAlpha's
     * community), {@see self::HELP_SUPPORT} (the provider's support link) or
     * false (no help item). A support link the panel sends is the item on
     * every panel.
     */
    public const string HELP = 'help';

    /** The My Plans page and its menu item. */
    public const string SERVICES_PAGE = 'services_page';

    /**
     * My Plans shows each plan's project limits (the Limits column) and the
     * plan's usage. Who may change a project's limits is the project's
     * `general.manage_limits` ({@see Privileges::SERVER_OWNER}).
     */
    public const string SERVICE_LIMITS = 'service_limits';

    /** "Open Project" on a project's card, its top bar and the installation dialog. */
    public const string OPEN_PROJECT = 'open_project';

    /**
     * How a one-click login to a project's admin opens:
     * {@see self::ADMIN_SSO_DIALOG} (the dialog that checks the domain and
     * offers the preview) or {@see self::ADMIN_SSO_DIRECT} (the link at once).
     */
    public const string ADMIN_SSO = 'admin_sso';

    /** The project preview (the Engine's preview tunnel): the Preview buttons and dialogs. */
    public const string PREVIEW = 'preview';

    /** Dropping an archive or a folder on the project list deploys it. */
    public const string DRAG_DROP_DEPLOY = 'drag_drop_deploy';

    /**
     * The server's own metrics (`GET /server/metrics/{period}`): the Usage page and the share-of-server rings.
     * Only for whoever administers the server (the Community panel's owner): a paid edition's client shares it.
     */
    public const string SERVER_METRICS = 'server_metrics';

    /** The hosting sections a project's Advanced tab may list ({@see self::HOSTING_SECTIONS}); the project's privileges still decide each. */
    public const string HOSTING_SECTIONS = 'hosting_sections';

    /** A project's page follows its certificate order live. */
    public const string SSL_LIVE_UPDATES = 'ssl_live_updates';

    /** The loading speed cards of a project's General tab. */
    public const string LOADING_SPEED = 'loading_speed';

    /**
     * Backups: `{plan_limits, store_setup}` – whether a plan limits them (the
     * usage chips, a reached limit) and whether this user sets the backup
     * store up in Settings (otherwise "Contact your provider").
     */
    public const string BACKUPS = 'backups';

    /**
     * Project monitoring (`/projects/{id}/monitoring/*`): uptime, incidents,
     * speed history and resource history. Paid plans only; Community's
     * Monitoring is visitor analytics.
     */
    public const string PROJECT_MONITORING = 'project_monitoring';

    public const string HELP_COMMUNITY = 'community';

    public const string HELP_SUPPORT = 'support';

    public const string ADMIN_SSO_DIALOG = 'dialog';

    public const string ADMIN_SSO_DIRECT = 'direct';

    public const string ACCOUNT_API_OWNER = 'owner';

    public const string ACCOUNT_API_USER = 'user';

    /**
     * The Settings tabs, in order. `ai-console` shows only once the console
     * says its model may be set here.
     *
     * @var list<string>
     */
    public const array SETTINGS_TABS = ['general', 'backups', 'ai-console'];

    /**
     * A project's hosting sections, in order.
     *
     * @var list<string>
     */
    public const array HOSTING_SECTIONS_ALL = ['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers'];

    /**
     * Every capability, in the order `/home` sends them.
     *
     * @var list<string>
     */
    public const array ALL = [
        self::SETUP_WIZARD,
        self::SETTINGS,
        self::TASKS_PAGE,
        self::UPGRADE,
        self::HUB_PAIRING,
        self::CONNECT_AI,
        self::ACCOUNT_API,
        self::API_REFERENCE,
        self::DARK_MODE_SWITCH,
        self::ADMIN_AREA,
        self::ADMIN_MANAGED,
        self::SSO_LOGIN,
        self::RESELLER_AREA,
        self::HELP,
        self::SERVICES_PAGE,
        self::SERVICE_LIMITS,
        self::OPEN_PROJECT,
        self::ADMIN_SSO,
        self::PREVIEW,
        self::DRAG_DROP_DEPLOY,
        self::SERVER_METRICS,
        self::HOSTING_SECTIONS,
        self::SSL_LIVE_UPDATES,
        self::LOADING_SPEED,
        self::BACKUPS,
        self::PROJECT_MONITORING,
    ];

    /**
     * The Community panel's map: one user who owns the panel, so its own
     * pages (Settings, Tasks, the Hub pairing) are in the Client Area and
     * nothing of a multi-user panel is.
     *
     * @return array<string, mixed>
     */
    public static function community(): array
    {
        return [
            self::SETUP_WIZARD => true,
            self::SETTINGS => self::SETTINGS_TABS,
            self::TASKS_PAGE => true,
            self::UPGRADE => true,
            self::HUB_PAIRING => true,
            self::CONNECT_AI => ['oauth' => true, 'commands' => true],
            self::ACCOUNT_API => self::ACCOUNT_API_OWNER,
            self::API_REFERENCE => true,
            self::DARK_MODE_SWITCH => true,
            self::ADMIN_AREA => false,
            self::ADMIN_MANAGED => false,
            self::SSO_LOGIN => false,
            self::RESELLER_AREA => false,
            self::HELP => self::HELP_COMMUNITY,
            self::SERVICES_PAGE => false,
            self::SERVICE_LIMITS => false,
            self::OPEN_PROJECT => true,
            self::ADMIN_SSO => self::ADMIN_SSO_DIALOG,
            self::PREVIEW => true,
            self::DRAG_DROP_DEPLOY => true,
            self::SERVER_METRICS => true,
            self::HOSTING_SECTIONS => self::HOSTING_SECTIONS_ALL,
            self::SSL_LIVE_UPDATES => true,
            self::LOADING_SPEED => true,
            self::BACKUPS => ['plan_limits' => false, 'store_setup' => true],
            self::PROJECT_MONITORING => false,
        ];
    }
}
