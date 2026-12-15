---
name: build-from-scratch
description: Build a new site or app from nothing in an empty container project - write its files, install its dependencies, deploy it and check that it answers. Use when the user wants an app or page that has no repository yet ("make me a landing page", "build a small CRM").
---

# Build an app from scratch

The Engine tools carry the `mcp_tools_` prefix in this console (`ssh_run` is `mcp_tools_ssh_run`). Tools not in
your list are reached with `search_tools` (find) and `execute_tools` (run).

1. **Plan small.** Pick the simplest stack the Engine detects from the files in `~/project` and say it in one
   sentence: static HTML (`index.html`), Node (`package.json` with a `start` script; listen on `process.env.PORT`),
   PHP (`index.php`, or `composer.json`), Python (`requirements.txt`), or a `Dockerfile` / `docker-compose.yml`
   for anything else.
2. **Create the project.** `panel_project_create_empty` with a short `name` (lowercase letters and digits). It
   answers the project (its `name` is what the Engine tools take) and a task `id`: wait for it with `task_wait`
   until it is `completed`. The Engine leaves a placeholder `index.html` in `~/project` and waits for files.
3. **Write the files** into `~/project`:
   - `file_write` with a path relative to the home, such as `project/index.html` or `project/src/server.js`.
     Replace the placeholder `index.html`, or delete it with `file_delete` when the app is not a static site.
   - `ssh_run` for scaffolding and installs. It starts in the home directory: `cd project && npm install express`.
     Chain steps with `&&`, set `timeout` (up to 900 s) for installs and builds, and read `exit_code` and the
     output. Never start the server there: the deploy starts the app.
   Keep secrets out of the files: pass them as `env_vars` of `project_rebuild`, and never print them.
4. **Deploy.** `project_rebuild` builds and starts the app from the files in `~/project`. Wait for its task
   with `task_wait`. A 409 means a deploy already runs: wait for the task it names with `task_wait`.
5. **On failure**, read `deploy_log_get`, quote the lines that explain it, fix the files and deploy again. Stop
   after three failed attempts and tell the user what is wrong.
6. **Verify.** `app_health_check` must answer with the real app, not the placeholder or an error page. Report
   the address from `domain_list`.
7. **Show it.** `panel_site_preview` with the project's name puts a screenshot of the live page in the chat (add
   `path` for another page, `viewport: mobile` for a phone). When its note says the image is attached for you,
   look at it and fix what looks broken; otherwise ask the user how it looks.

Later changes are the same loop: edit the files, `project_rebuild`, follow the task, check it, show it.
