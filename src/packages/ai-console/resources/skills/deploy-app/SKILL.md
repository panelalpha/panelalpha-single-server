---
name: deploy-app
description: Create a project from a Git repository and deploy it, or redeploy an existing project from its repository or an archive URL, then check that it answers. Use when the user asks to create, deploy, redeploy or publish an app that already has code somewhere.
---

# Deploy an app

The Engine tools carry the `mcp_tools_` prefix in this console (`task_get` is `mcp_tools_task_get`).
Tools not in your list are reached with `search_tools` (find) and `execute_tools` (run). The panel's own tools
carry the `panel_` prefix.

1. **Look first.** `project_list`: never reuse a name that exists, and never touch a project that runs a panel.
   Call `panel_services_list` when you do not know which service to use.
2. **Create and deploy.**
   - A new app from a public repository: `panel_project_create_git` with `repo_url` (and `branch` or `env_vars`
     when the user named them). The panel tests the repository, creates the project and starts its deploy.
     Never `project_create`: your Engine token cannot create projects.
   - A private repository: the user creates the project in the panel (Add New > Deploy from Git, with an access
     token or a deploy key). Never ask for the token in the chat. You can work on the project once it exists.
   - An existing project from an archive URL: `project_deploy_archive`; from its repository again: `project_rebuild`.
   Each answers at once with a task `id`.
3. **Follow the task.** Call `task_wait` with that id (it waits until the task is `completed`, `failed` or `cancelled`; call it again if it answers `still_running`).
   Never start another deploy of the same project while one runs. Tell the user it is running.
4. **On failure**, read `deploy_log_get` and quote the lines that explain it. Suggest the fix (a missing
   start command, a wrong port, a build error) and ask before you redeploy with `project_rebuild`.
5. **Verify.** `app_health_check` must answer with the real app, not an error page. Report the address
   from `domain_list`.
6. **Show it.** `panel_site_preview` with the project's name puts a screenshot of the live page in the chat.
   When its note says the image is attached for you, look at it; otherwise ask the user how it looks.

Report what the Engine answered, not what you asked for.
