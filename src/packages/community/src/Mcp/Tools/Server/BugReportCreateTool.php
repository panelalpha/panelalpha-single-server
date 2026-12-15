<?php

namespace PanelAlpha\Community\Mcp\Tools\Server;

use PanelAlpha\ClientArea\UserApi\Tools\AccountEngineTool;

/**
 * `bug_report_create`: the Engine's
 * `POST /bug-reports`, on the panel's own server.
 */
final class BugReportCreateTool extends AccountEngineTool
{
    public const string NAME = 'bug_report_create';

    public const string TOOLSET = 'server';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/bug-reports';

    public const array BODY = [
        'title' => 'title',
        'description' => 'description',
        'severity' => 'severity',
        'area' => 'area',
        'project' => 'name',
        'contact' => 'contact',
        'attach_log' => 'attach_log',
        'attach_health' => 'attach_health',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'File a bug report about a deployed application',
            'description' => 'Sends a bug report to PanelAlpha through the same telemetry channel the install events use: the report is queued in the local spool and delivered by the next `telemetry:ship` run, so a 201 means "accepted and queued", not "delivered". The response carries the exact redacted report that was queued, so a caller can show what was sent. This call always files: there is no preview of a report before it is filed here, only `pae telemetry:bug-report --dry-run` on the server. A report is always about one `project`, and the engine gathers the evidence itself rather than asking anyone to paste it: `app.inspect` is the same report GET /projects/{username}/inspect answers with (what the engine detects the application to be, what it would build, which ports it would publish, and the drift between that and what the last deploy froze); `app.health` is a live probe of every published port from inside the account container, with the checks that ask whether what answered is the application at all; `deploy` is what the last deploy decided; `log_tail` is the end of its deploy log at telemetry tier 2. A PHP hosting project has no container, so its report has no `app.inspect` and no `app.health`; a project without a deploy log (PHP hosting without git, or never deployed) has an empty `log_tail`. The health probe is the only part that costs seconds and touches the container — turn it off with `attach_health: false`. Everything gathered is redacted before it leaves: tokens, credentials, email addresses, public IPs and home directory paths are masked wherever they appear, and any value under a key naming a secret is replaced outright. `contact` is the one exception and the one field that identifies a person: it is sent exactly as given, is never filled in automatically, and is omitted entirely when not supplied. Requires telemetry to be enabled (`TELEMETRY_ENABLED`, `TELEMETRY_BUG_REPORTS`) and a monitoring host to be configured; otherwise the call fails rather than dropping the report.',
            'inputSchema' => self::input([
                'title' => [
                    'description' => 'One-line headline. Reports are grouped across installs by this plus `area`, so write the symptom rather than the incident: numbers, paths and ids inside it are normalised away before grouping. Example: Next.js deploys succeed but the site answers 502.',
                    'type' => 'string',
                ],
                'description' => [
                    'description' => 'What happened, what was expected, and how to reproduce it. Redacted, and capped at 8000 bytes. Example: Deploying a stock create-next-app repo finishes green, but the domain answers 502 until the container is restarted by hand. Engine 1.0.23, Debian 12, sysbox-runc.',
                    'type' => 'string',
                ],
                'severity' => [
                    'description' => 'How badly this hurts. Anything unrecognised becomes "normal". One of: low, normal, high, critical.',
                    'type' => 'string',
                ],
                'area' => [
                    'description' => 'Which part of the engine, as a slug. An open set — the listed values are the ones worth suggesting, not the ones allowed, and anything unrecognised becomes "other". One of: deploy, domains, ssl, dns, mysql, mail, files, backup, containers, metrics, api, mcp, cli, install, panel, other. Example: deploy.',
                    'type' => 'string',
                ],
                'name' => [
                    'description' => 'The application this report is about. Required — a bug report carries that project\'s inspection, health probe, last deploy and log tail, which is what makes it reproducible. The account name itself is never transmitted: it travels as a salted hash. Example: shop. Sent to the API as `project`.',
                    'type' => 'string',
                ],
                'contact' => [
                    'description' => 'An address support can answer on. Optional, sent unredacted, and the only personal data in the report — supply it only with the reporter\'s knowledge. Example: ops@example.com.',
                    'type' => 'string',
                ],
                'attach_log' => [
                    'description' => 'Attach the tail of the project\'s deploy log. Ignored when the install runs below telemetry tier 2.',
                    'type' => 'boolean',
                ],
                'attach_health' => [
                    'description' => 'Probe the application\'s published ports while filing. Costs a few seconds and touches the account container; turn it off to file without waiting, or for a project that is deliberately stopped.',
                    'type' => 'boolean',
                ],
            ], [
                'title',
                'description',
                'name',
            ]),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
