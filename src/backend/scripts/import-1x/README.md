# PanelAlpha 1.x → this panel

A 1.x panel (`/opt/panelalpha/app`: the API, Client Area and Admin Area on MySQL, managing
cPanel, DirectAdmin, Plesk, WP Cloud and PanelAlpha Engine servers) cannot be updated in place.
This panel keeps its data in SQLite, manages projects as Engine projects and stores several
things differently. So the new panel is installed beside it, and the old panel's data is loaded
into it. The old panel is stopped but kept as it was, so going back is starting it again.

Move the Engines first. A 1.x panel's Engines are Engine 1.0, and this panel needs Engine 2.x:
`curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --migrate-v1` on each
(the engine repository's `scripts/migrate-v1/README.md`). It keeps every API token and its id,
so the token the old panel holds still works.

## Two layouts

| Layout | The new panel runs | The old panel's Engine server becomes |
|---|---|---|
| **On the Engine** (what we recommend) | as a project on the Engine that holds the sites | that Engine, the panel's own (`engines` row 1), matched by address |
| **Elsewhere** | on another host, or on the old panel's host once it holds an Engine of its own | a new `engines` row with the old API URL and token (Multi only) |

An Engine moved from 1.0 keeps the webserver it had (OpenLiteSpeed, Apache, Nginx or LiteSpeed) on
ports 80 and 443, in edge mode: that webserver serves the PHP sites, and nginx-proxy runs behind it
on 127.0.0.1:8099 for Docker projects and the panel. The panel installs there as it is; do not switch
the webserver first.

Matching is by the old server's API host, hostname and IP addresses against each Engine's API URL,
its stored details and, for the panel's own Engine, its system info. Name it yourself when that is
not enough: `--engine=<old server id>=<engine id>`, or `=new` to add it as a new Engine.

## Steps: the installer does it

The old panel is exported as it is, whatever 1.x it runs: nothing is installed in it or updated
first. The export only reads its database container and `.env` files and dumps every table it
finds; the import copies the columns both panels have, so a column an older 1.x does not have keeps
this panel's default.

Installing the panel with `--import-1x` deploys it and loads the old panel into it in one run:

```bash
# On the Engine that holds the sites, the old panel on another host (this root needs SSH key access to it):
curl --proto '=https' -fsSL https://get.panelalpha.com/single-server | sh -s -- --import-1x root@<old panel host>

# On the old panel's own host:
curl --proto '=https' -fsSL https://get.panelalpha.com/single-server | sh -s -- --import-1x local
```

The installer takes the export script from the Engine release it installs
(`scripts/migrate-v1/export-panel-1x.sh` in the engine repository). From another host it exports
the old panel once the new panel is deployed and stops it, its database left up. On the old panel's
own host it exports it first and sets it aside (`/opt/panelalpha/app` moved to
`/opt/panelalpha/app-1x`, its database stopped, its volumes kept), because the Engine needs its
ports. If anything fails after the old panel stopped, the installer starts it again; on its own
host that stops the Engine the run installed.

`--hub-code` is refused with `--import-1x`: the old panel's admins and users come over, and the Hub
code would create an account of its own first.

## Steps: a panel installed some other way

For a panel in a standalone Docker container or installed by hand, or to import again:

```bash
# 1. On the old panel's host: stop it (its database stays up), export, pack.
curl --proto '=https' -fsSLO https://raw.githubusercontent.com/panelalpha/engine/main/scripts/migrate-v1/export-panel-1x.sh
bash export-panel-1x.sh                 # -> /opt/panelalpha/panel-export.tar.gz
# 2. Copy the archive to where the panel runs and import it. A dry run first:
bash import-1x.sh panel-export.tar.gz --container <name> -- --dry-run
bash import-1x.sh panel-export.tar.gz --container <name>
```

`import-1x.sh` takes the panel as an Engine project (`--project`, run as root on the Engine host),
a standalone Docker container (`--container`) or an install by hand (`--backend <src/backend>`).
It streams the archive into the panel, runs `php artisan panel:import-1x` and deletes the archive
again: it holds password hashes, tokens and the old `APP_KEY`.

`--keep-running` on the export leaves the old panel up, for a trial import.

## What it does

One transaction, every id kept. A failure changes nothing.

| Old panel | This panel |
|---|---|
| tables both panels have (users, admins, groups, plans, services, notifications and their templates, activity log, DNS and e-mail servers and zones, integrations, packages, themes and plugins, SSL orders, incidents, …) | copied column for column; columns this panel does not have are left out, its new ones keep their defaults |
| `servers` of type `panelalpha` | an `engines` row (see above) |
| `server_accounts` + `applications` | the `applications` mirror row of the Engine project named after the account, with its old id |
| `servers` of type `cpanel`, `directadmin`, `plesk`, `wp-cloud` (Multi Server Business) | an `engines` row of that type; its connection fields and the onboarding domain in `connection_config`, encrypted with this panel's key; its details without the old host's WP Cloud key path and webhook key. A WP Cloud server makes and registers a new SSH key the first time it is used. `--engine=<old id>=<server id>` names an existing server of the same type |
| `server_accounts` on those servers | `control_panel_accounts`, with their ids and `details` (a WP Cloud site's `remote_id`); each site is the project of its account, and an account without a site becomes the project of its service |
| a staging site on a WP Cloud server (a site of its own account, `applications.staging` naming its live site) | the staging of its live project (`control_panel_stagings`), listed under that project as a staging made here is |
| `services` and `plans` on those servers | the service on its account's server, else the one 1.x recorded for it (`config.server_id`), its plan's server or the first of its type in the plan's server group; a plan's `server_id` becomes that server |
| `server_account_id` in SSL orders, DNS zones, e-mail domains and diagnostics | the id of the account's project, as this panel names it; a row whose account has no project is cleared, or dropped where the column needs one |
| `server_group_server` | `server_group_engine` (Multi) |
| `settings` | merged, keeping this install's `userapp.url` and `adminapp.url` |
| `system_settings` | only `licensekey`, kept as `licensekey_v1`: the Admin Area moves that 1.x licence to this install once (`POST /api/v2/claim-v1` on the licence server), then drops the key |
| `branding_settings` | the `<name>.branding` settings (`userapp.branding`) |
| `automatic_backups` | each project's Engine backup schedule, with the plan's retention |
| 2FA secrets and recovery codes, SSL order keys | decrypted with the old `APP_KEY`, encrypted with this panel's |
| DNS, e-mail and remote backup server credentials | encrypted, as this panel stores them |
| `App\Models\Admin` in notifications and tokens | this panel's admin class |

Then `integrations:sync`, `notifications:sync` and `admin-groups:sync` run, so the integrations
take this panel's class names and the templates and permissions this panel added are there.
Every copied row is read back and compared with the export; the result is in the table it prints
and in `storage/app/import-1x-report.json`.

Never imported: sessions, the queue, failed jobs, password reset and SSO tokens, the old
`tasks` (here they are the Engine's) and connection logs.

## What is not carried over, and why

| | |
|---|---|
| servers of type `cpanel`, `directadmin`, `plesk`, `wp-cloud`, with their accounts, projects and services, on a panel other than Multi Server Business | only Multi Server Business manages them; each server is refused by name and listed |
| hosting account passwords of those servers (`server_accounts.password`) | 1.x used them only to create the account; signing in goes through the control panel's SSO |
| a WP Cloud server's SSH key and webhook key | the key is a file on the old panel's host; this panel makes its own on first use and lets its address through WP Cloud's client SSH firewall |
| `control_panel_upgrades` | short-lived upgrade tokens |
| a staging copy in the account of its parent site (not on WP Cloud) | on Engine 1.0 a staging site is a second site in the parent's account, and the Engine keeps it as a domain of that project; here a staging site is a project of its own. The site keeps working, the panel does not list it as staging |
| a second site in one account | one account is one project here (on a control panel too); the site stays in the account on the server |
| rows of the above in other tables | cleared where the column allows it (activity log), dropped where it does not |
| the old panel's backups (`backups`) | its archives stay where 1.x wrote them, in each account's home under `backups`; the Engine lists only the backups it makes itself, so the panel cannot show them and each one is named in the report for a restore by hand |
| resellers' SMTP passwords | stored as the old panel kept them until the reseller saves the e-mail settings again |

## A panel imported before WP Cloud stagings were carried

Such a panel lists each WP Cloud staging site as a project of its own, and its live project offers to
create a staging. The import saved its report in the panel (`app/import-1x-report.json` in its storage, on the
data volume), and that report names each staging with its live project, so no export is needed.

The first start of a panel version that has the migration
`2026_12_21_100000_link_wp_cloud_stagings_of_an_earlier_import` links them by itself, once. Its log
(`storage/logs/`) names each linked staging, or the command to run when linking failed. On an earlier
version, or to link again, run it in the panel's container, with a dry run first:

```bash
docker exec -u www-data -w /app/backend <container> php artisan panel:import-1x --wp-cloud-stagings --dry-run
docker exec -u www-data -w /app/backend <container> php artisan panel:import-1x --wp-cloud-stagings
```

For a panel that is an Engine project, run the same inside it; on a panel the installer set up the
project is `panel` and the panel's container `project-panel-1`:
`docker exec panel docker exec -u www-data -w /app/backend project-panel-1 php artisan …`.

When the report is gone (a later import replaced it), export the old panel again (it is kept, stopped)
and name the export:

```bash
bash import-1x.sh panel-export.tar.gz --container <name> -- --wp-cloud-stagings --dry-run
bash import-1x.sh panel-export.tar.gz --container <name> -- --wp-cloud-stagings
```

Only the stagings change: each gets its `control_panel_stagings` row, and the project its account became
takes the staging's name and type and its live project. The next sync lists it under that project.

## Going back

The old panel's data is untouched. Stop the new panel first, so the two never manage the same
Engine, then:

- exported normally: `cd /opt/panelalpha/app && docker compose up -d`;
- set aside on its own host: `bash /opt/panelalpha/migration/bin/restore-panel-1x.sh /opt/panelalpha/migration/panel-1x`
  (the installer's copy of the engine's `scripts/migrate-v1/restore-panel-1x.sh`). It stops an Engine installed on the host since
  (its tree, data and images stay), turns ufw and fail2ban back off if they were off, moves the old
  panel back and starts it.

The old panel keeps its Engine tokens, so it manages its Engines again at once.
