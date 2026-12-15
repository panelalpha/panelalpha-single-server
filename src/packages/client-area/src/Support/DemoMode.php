<?php

namespace PanelAlpha\ClientArea\Support;

use Closure;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Contracts\ChangesOutsideThePanel;
use PanelAlpha\EngineClient\EngineWriteGuard;

/**
 * The demo panel switch (`client-area.demo_mode`, env `DEMO_MODE`).
 *
 * A demo panel is reset by reloading the panel itself, so what stays in the
 * panel's own database may change (settings, plans, users, labels, notes,
 * preferences) in the Client Area and the Admin Area alike. What a reload
 * would not undo is refused with {@see message()}:
 *
 * - every request that would change an Engine, at the one place they all
 *   pass: the Engine client's {@see EngineWriteGuard}, which the Client Area
 *   binds to this switch. The browser, a REST key, an MCP key, the AI
 *   Console, the Admin Area and the queue reach the Engine only through it;
 * - a new project and the other flows that would deploy one, refused up
 *   front before any panel row is made ({@see refuse()});
 * - a one-click login to a tool (WordPress, phpMyAdmin, an app's admin, a
 *   terminal, SFTP or FTP credentials), even when the Engine hands it out on a
 *   GET;
 * - a write to another outside system: a DNS zone, an e-mail server, a
 *   billing system, an outgoing webhook or e-mail test, the Hub;
 * - what would lock visitors out of the shared demo accounts: a change of an
 *   account's password, e-mail or two-factor and a password reset, a user's
 *   or an admin's alike, and removing or disabling an account. Signing in
 *   and out and the two-factor challenge stay open.
 *
 * A queued job that changes something outside the panel
 * ({@see ChangesOutsideThePanel}) ends unrun ({@see skipJobs()}), as do the
 * scheduled tasks that change an Engine or another outside system; no e-mail
 * is sent. The device list shows a random address for every device, so one
 * visitor never sees another's.
 */
final class DemoMode
{
    /** The translation key of the refusal. */
    public const string MESSAGE_KEY = 'client-area::demo.refused';

    /**
     * The tools that hand out a login or its credentials. Each runs a route
     * the demo refuses, or is an Engine read that hands out the login itself,
     * so a token's or the AI Console's call is refused before it runs.
     *
     * @var list<string>
     */
    public const array LOGIN_TOOLS = [
        'wp_user_sso_create',
        'app_user_sso_create',
        'phpmyadmin_sso_token_create',
        'app_credentials_get',
    ];

    public static function on(): bool
    {
        return config('client-area.demo_mode') === true;
    }

    /**
     * The refusal a demo visitor reads.
     */
    public static function message(): string
    {
        return Payload::string(trans(self::MESSAGE_KEY));
    }

    /**
     * Refuse what a demo panel does not do, with a 403 `{message}`; nothing
     * when the panel is no demo.
     *
     * @throws DemoModeRefusal
     */
    public static function refuse(): void
    {
        if (self::on()) {
            throw new DemoModeRefusal;
        }
    }

    /**
     * Whether a demo panel refuses this tool before it runs: one that hands
     * out a login ({@see LOGIN_TOOLS}). Every other tool runs; what it would
     * change on an Engine is refused by the Engine client.
     */
    public static function refusesTool(string $name): bool
    {
        return self::on() && in_array($name, self::LOGIN_TOOLS, true);
    }

    /**
     * The command bus pipe that runs no {@see ChangesOutsideThePanel} job on a
     * demo panel: queued or run at once, it ends without its handler.
     */
    public static function skipJobs(object $command, Closure $next): mixed
    {
        if ($command instanceof ChangesOutsideThePanel && self::on()) {
            Log::info('Demo panel: job not run.', ['job' => $command::class]);

            return null;
        }

        return $next($command);
    }

    /**
     * The Engine client's read-only switch, on while the panel is a demo.
     */
    public static function engineGuard(): EngineWriteGuard
    {
        return new EngineWriteGuard(static fn (): bool => self::on());
    }
}
