<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\UserApi\Tools\EngineTool;

/**
 * `git_deploy_hook_create`: create a push-to-deploy hook, the Engine's
 * `POST /projects/{username}/git/deploy-hook`.
 */
final class GitDeployHookCreateTool extends EngineTool
{
    public const string NAME = 'git_deploy_hook_create';

    public const string TOOLSET = 'git';

    public const string METHOD = 'POST';

    public const string ACCESS = 'write';

    public const bool DELETES = true;

    public const string ENGINE_PATH = '/projects/{username}/git/deploy-hook';

    public const array BODY = [
        'path' => 'path',
        'provider' => 'provider',
        'register' => 'register',
    ];

    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'title' => 'Create a push-to-deploy hook',
            'description' => 'Create the Deploy Hook for a git-connected checkout, so a push to its tracked branch redeploys the project. Optional `path` defaults to `project` on DinD and the document root of the main domain on FPM/LiteSpeed (`project` is the Deploy-managed checkout). Returns the `url` to register in the git host and the `secret` to sign with. The secret is shown ONCE, in this response, and can never be read again: store it now, or rotate later. Asking again returns the same hook (200) without the secret and never rotates it. On the Deploy-managed checkout every push to the tracked branch force-updates it to match the repository (local changes to tracked files and untracked files that are not engine-managed are discarded before the rebuild) and the response carries a `warning` saying so. On a Site Git checkout (e.g. `public_html`) a push only fast-forwards, with no build: untracked files such as uploads are left alone, and when git refuses because of a local change, an untracked file at an incoming path or rewritten history, nothing changes and the delivery\'s result is `pull_refused`. The response\'s `tls` block says whether the engine\'s certificate is one a git host trusts outright (`state: valid`) or self-signed (`state: self_signed`); when self-signed it carries `instructions`, one paragraph per supported provider (github, gitlab, bitbucket-cloud, bitbucket-data-center) on making that provider call the hook anyway. Optional `provider` on the request narrows `instructions` to that one provider. `tls.warning` is set when the engine has no public address, so a git host on the internet could not reach the hook at all. 422 when the checkout is not connected to git. With `register: true` the engine also creates the webhook at the git provider the checkout came from, using the token the checkout itself clones with, and the response carries `registration` (`provider_hook_id` and `registered_at`; a GitLab hook made before 2.2 cannot be signed, and `registration_warning` then says to rotate it); the token needs permission to manage repository webhooks (GitHub Webhooks read and write on a fine-grained token or admin:repo_hook on a classic one, GitLab maintainer, Bitbucket admin), else 422 `provider_token_missing` or `provider_permission_denied`; a provider that cannot be reached is 502. The provider API is called only at a public address of the repository\'s host, pinned to the address checked, and a redirect is followed only on that same host; any other host is never called and the answer is 422 `host_refused`. The Engine hook is created either way, and `registration: null` with `registration_warning` says when the engine has no provider API for that host. When this call created the hook and the registration is then refused, the refusal carries the hook as a 201 would have answered it, `secret` included, in `problems[0].hook` (422) or `hook` (502): it is the only time that secret is shown.',
            'inputSchema' => self::input([
                'path' => [
                    'description' => 'Optional. Defaults to `project` (DinD) or the document root of the main domain (FPM/LiteSpeed).',
                    'type' => 'string',
                ],
                'provider' => [
                    'description' => 'Optional. Narrows `tls.instructions` to this git host, and names the provider to register at when the repository URL does not: github, gitlab, bitbucket-cloud, bitbucket-data-center.',
                    'type' => 'string',
                ],
                'register' => [
                    'description' => 'Optional, default false. Also create the webhook at the git provider with the checkout\'s own token.',
                    'type' => 'boolean',
                ],
            ], []),
            'annotations' => self::annotations(idempotent: false),
        ];
    }
}
