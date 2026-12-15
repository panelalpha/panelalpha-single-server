---
name: troubleshoot-site
description: Find out why a project is down, slow, returns 502/504 or the wrong content, or why its container restarts. Use when the user reports a broken or misbehaving site.
---

# Troubleshoot a site

The Engine tools carry the `mcp_tools_` prefix in this console. Look before you change anything.

1. `project_list` (or `project_get`) – the project's state. A suspended or stopped project explains a down site.
   Judge a deploy by its `status`, never by `stage`; one still `queued` or `running` is not a failure yet.
2. `app_health_check` – what the site answers now (status code, time) and the checks that failed, each with what
   to do.
3. `container_service_logs` – the newest log lines of the app's container. Look for crashes, missing
   environment variables, failed database connections, out-of-memory kills and port errors. An app that listens
   on `127.0.0.1` instead of `0.0.0.0` runs but answers nothing from outside.
4. `deploy_log_get` – when the last deploy failed or the problem started after a deploy. A failed deploy names a
   problem `code` and `message`: quote them.
5. Find more with `search_tools` (for example usage, PHP settings, cron jobs) and run them with
   `execute_tools`.

Then tell the user, in this order: what is wrong (quote the log line), why, and the fix. A fix that changes
the project (restart, rebuild, a setting, a restore) needs the user's yes first; the console also asks them
to approve destructive calls. After a fix, run `app_health_check` again and report the result.
