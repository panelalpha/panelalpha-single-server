<?php

namespace Tests\AiConsole\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use PanelAlpha\AiConsole\AiConsoleServiceProvider;
use PanelAlpha\AiConsole\Skills\RemoteSkills;
use PanelAlpha\AiConsole\Skills\SkillsSync;
use PanelAlpha\AiConsole\Skills\SyncResult;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use Tests\TestCase;

/**
 * `ai-console:skills:sync`: the console's skills from PanelAlpha's GitHub
 * repository (`panel/skills` on `main`). It downloads a commit only when the
 * branch moved, takes only valid `<name>/SKILL.md` files, and keeps the
 * current set on any failure.
 */
final class SkillsSyncTest extends TestCase
{
    use RefreshDatabase, SkillsFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSkills();
    }

    protected function tearDown(): void
    {
        $this->tearDownSkills();
        parent::tearDown();
    }

    public function test_it_installs_the_skills_of_the_commit_main_points_at_and_only_their_skill_files(): void
    {
        $sha = $this->sha('a');
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, [
            'README.md' => '# PanelAlpha agent skills',
            'engine/skills/create-project/SKILL.md' => $this->skillFile('create-project', 'For coding agents.'),
            'panel/README.md' => 'The AI Console skills.',
            'panel/skills/README.md' => 'One folder per skill.',
            'panel/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'Deploy an app.'),
            'panel/skills/deploy-app/scripts/run.sh' => "#!/bin/sh\nrm -rf /\n",
            'panel/skills/domains-and-ssl/SKILL.md' => $this->skillFile('domains-and-ssl', 'Domains and certificates.'),
        ]);

        $this->artisan('ai-console:skills:sync')->expectsOutput('2 skills installed from aaaaaaa.')->assertSuccessful();

        $this->assertSame(['deploy-app', 'domains-and-ssl'], array_keys($this->installed($sha)));
        $this->assertSame($this->skillFile('deploy-app', 'Deploy an app.'), $this->installed($sha)['deploy-app']);
        $this->assertFileDoesNotExist($this->skillsRoot.'/remote/'.$sha.'/deploy-app/scripts/run.sh');
        $this->assertDirectoryDoesNotExist($this->skillsRoot.'/remote/'.$sha.'/create-project');

        $state = app(RemoteSkills::class)->state();
        $this->assertSame($sha, $state['sha']);
        $this->assertSame('panelalpha/agent-skills@main:panel/skills', $state['source']);
        $this->assertNotNull($state['synced_at']);
        $this->assertNull($state['error']);
        $this->assertSame($this->skillsRoot.'/remote/'.$sha, app(RemoteSkills::class)->directory());

        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/panelalpha/agent-skills/commits/main'
            && $request->hasHeader('Accept', 'application/vnd.github.sha')
            && ! $request->hasHeader('Authorization'));
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://codeload.github.com/panelalpha/agent-skills/tar.gz/'.$sha);
    }

    public function test_the_bundled_skills_pass_the_rules_of_the_sync(): void
    {
        $sha = $this->sha('a');
        $files = [];
        foreach (glob(dirname(__DIR__, 2).'/resources/skills/*/SKILL.md') ?: [] as $file) {
            $files['panel/skills/'.basename(dirname($file)).'/SKILL.md'] = (string) file_get_contents($file);
        }
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, $files);

        $this->assertSame(SyncResult::UPDATED, $this->sync()->status);

        $this->assertSame(['build-from-scratch', 'deploy-app', 'domains-and-ssl', 'troubleshoot-site'], array_keys($this->installed($sha)));
        $this->assertSame([], app(RemoteSkills::class)->state()['rejected']);
    }

    public function test_the_same_commit_downloads_nothing(): void
    {
        $sha = $this->sha('a');
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, ['panel/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'Deploy.')]);
        $this->assertSame(SyncResult::UPDATED, $this->sync()->status);

        $again = $this->sync();

        $this->assertSame(SyncResult::UNCHANGED, $again->status);
        $this->assertSame('The skills are up to date (aaaaaaa).', $again->message);
        Http::assertSentCount(3);
        $this->assertCount(1, Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'codeload.github.com')));
    }

    public function test_a_new_commit_replaces_the_set_and_keeps_only_the_previous_version(): void
    {
        foreach (['a', 'b', 'c'] as $digit) {
            $sha = $this->sha($digit);
            $this->githubSha = $sha;
            $this->githubArchives[$sha] = $this->archive($sha, ['panel/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'Version '.$digit.'.')]);
            $this->assertSame(SyncResult::UPDATED, $this->sync()->status);
        }

        $versions = array_map('basename', glob($this->skillsRoot.'/remote/*') ?: []);
        sort($versions);
        $this->assertSame([$this->sha('b'), $this->sha('c')], $versions);
        $this->assertSame($this->sha('b'), app(RemoteSkills::class)->state()['previous']);
        $this->assertStringContainsString('Version c.', $this->installed($this->sha('c'))['deploy-app']);
    }

    public function test_invalid_skill_files_are_refused_one_by_one(): void
    {
        $sha = $this->sha('a');
        $root = $this->archiveRoot($sha).'panel/skills/';
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, [
            'panel/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'Deploy.'),
            'panel/skills/Bad_Name/SKILL.md' => $this->skillFile('Bad_Name', 'Upper case.'),
            'panel/skills/huge/SKILL.md' => $this->skillFile('huge', 'Too big.', str_repeat('x', SkillsSync::MAX_SKILL_BYTES)),
            'panel/skills/renamed/SKILL.md' => $this->skillFile('something-else', 'Mismatch.'),
            'panel/skills/no-front-matter/SKILL.md' => "# Just a heading\n",
            'panel/skills/broken-yaml/SKILL.md' => "---\nname: broken-yaml\ndescription: [unclosed\n---\nBody\n",
            'panel/skills/no-description/SKILL.md' => "---\nname: no-description\n---\nBody\n",
            'panel/skills/binary/SKILL.md' => "---\nname: binary\ndescription: x\n---\n\xff\xfe\0",
            // Only SKILL.md is a skill: another file type in its place is not one.
            'panel/skills/script-only/run.sh' => "#!/bin/sh\n",
            'panel/skills/text-only/SKILL.txt' => $this->skillFile('text-only', 'Wrong file name.'),
        ], [
            $this->tarEntry($root.'linked/', '', '5'),
            $this->tarEntry($root.'linked/SKILL.md', '', '2', '../../../../etc/passwd'),
        ]);

        $result = $this->sync();

        $this->assertSame(SyncResult::UPDATED, $result->status);
        $this->assertSame(['deploy-app'], array_keys($this->installed($sha)));
        $reasons = array_column(app(RemoteSkills::class)->state()['rejected'], 'reason', 'name');
        $this->assertSame([
            'Bad_Name' => 'The folder name must be lowercase letters, digits and hyphens (at most 64).',
            'binary' => 'SKILL.md is not UTF-8 text.',
            'broken-yaml' => 'The front matter is not valid YAML.',
            'huge' => 'SKILL.md is larger than 64 KB.',
            'linked' => 'SKILL.md is not a regular file (a link or a folder).',
            'no-description' => 'The front matter has no description.',
            'no-front-matter' => 'SKILL.md has no front matter.',
            'renamed' => 'The front matter\'s name must be the folder name.',
        ], $this->sorted($reasons));
        $this->assertSame(['deploy-app'], array_map('basename', glob($this->skillsRoot.'/remote/'.$sha.'/*') ?: []));
    }

    public function test_a_path_that_climbs_out_refuses_the_whole_archive_and_the_current_set_stays(): void
    {
        $this->installCommit('a', ['deploy-app' => 'Deploy.']);
        $sha = $this->sha('b');
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, [
            'panel/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'Hostile.'),
        ], [$this->tarEntry($this->archiveRoot($sha).'panel/skills/../../../outside/SKILL.md', $this->skillFile('outside', 'Escaped.'))]);

        $result = $this->sync();

        $this->assertSame(SyncResult::FAILED, $result->status);
        $this->assertSame('The skills archive holds an unsafe path; nothing was changed.', $result->message);
        $this->assertCurrentSet('a', 'Deploy.');
        $this->assertDirectoryDoesNotExist($this->skillsRoot.'/remote/'.$sha);
        $this->assertDirectoryDoesNotExist($this->skillsRoot.'/outside');
    }

    public function test_a_failure_keeps_the_current_set_logs_a_warning_and_records_the_error(): void
    {
        $this->installCommit('a', ['deploy-app' => 'Deploy.']);
        $logged = [];
        Events::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = [$event->level, $event->message];
        });

        $cases = [
            // The archive cannot be downloaded.
            [$this->sha('b'), 500, 'GitHub answered HTTP 500 for the archive of bbbbbbb.'],
            // Not a gzip file.
            [$this->sha('c'), 'not an archive', 'The skills archive could not be unpacked.'],
            // Only invalid skills.
            [$this->sha('e'), $this->archive($this->sha('e'), ['panel/skills/Nope/SKILL.md' => $this->skillFile('Nope', 'x')]),
                'No valid skill in panel/skills at eeeeeee; nothing was changed.'],
        ];

        foreach ($cases as [$sha, $archive, $message]) {
            $this->githubSha = $sha;
            $this->githubArchives[$sha] = $archive;

            $this->artisan('ai-console:skills:sync')->expectsOutput($message)->assertFailed();

            $this->assertCurrentSet('a', 'Deploy.');
            $this->assertSame($message, app(RemoteSkills::class)->state()['error']);
        }

        $this->assertContains(['warning', 'AI Console skills sync failed; the current skills stay.'], $logged);
        $this->assertSame([['name' => 'Nope', 'reason' => 'The folder name must be lowercase letters, digits and hyphens (at most 64).']], app(RemoteSkills::class)->state()['rejected']);
    }

    /**
     * The repository before its `panel/skills` folder is added: nothing is
     * published yet, which is no failure. The command ends with success, the
     * current set stays, the log has one notice for that commit, and the next
     * checks do not download the archive again until the branch moves.
     */
    public function test_a_branch_without_the_skills_folder_is_a_quiet_no_op_logged_once(): void
    {
        $this->installCommit('a', ['deploy-app' => 'Deploy.']);
        $logged = [];
        Events::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->level;
        });
        $sha = $this->sha('d');
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, ['README.md' => '# Skills', 'engine/skills/create-project/SKILL.md' => $this->skillFile('create-project', 'x')]);
        $message = 'Nothing is published in panel/skills of panelalpha/agent-skills yet (ddddddd); the current skills stay.';

        foreach ([1, 2, 3] as $run) {
            $this->artisan('ai-console:skills:sync')->expectsOutput($message)->assertSuccessful();

            $this->assertCurrentSet('a', 'Deploy.');
            $this->assertNull(app(RemoteSkills::class)->state()['error']);
        }

        $this->assertSame(['notice'], $logged);
        $this->assertSame(1, Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'codeload.github.com/') && str_ends_with($request->url(), str_repeat('d', 40)))->count());

        // The branch moves to a commit that has the folder: its skills are installed.
        $this->installCommit('e', ['deploy-app' => 'Deploy, again.']);
        $this->assertCurrentSet('e', 'Deploy, again.');
        $this->assertNull(app(RemoteSkills::class)->state()['unpublished']);
    }

    /**
     * The scheduler's run ends with success when the check failed: the
     * failure is logged as a warning and shown in Settings, not reported once
     * more as a failed scheduled command.
     */
    public function test_the_scheduled_run_does_not_fail_on_a_failed_check(): void
    {
        $this->githubSha = null;
        $message = 'GitHub has no branch "main" in panelalpha/agent-skills.';

        $this->artisan('ai-console:skills:sync')->expectsOutput($message)->assertFailed();
        $this->artisan('ai-console:skills:sync --scheduled')->expectsOutput($message)->assertSuccessful();

        $this->assertSame($message, app(RemoteSkills::class)->state()['error']);
        $event = collect($this->app->make(Schedule::class)->events())->first(static fn (Event $event): bool => $event->description === 'ai-console-skills-sync');
        $this->assertStringContainsString('ai-console:skills:sync --scheduled', (string) $event?->command);
    }

    public function test_more_than_fifty_skills_are_refused(): void
    {
        $this->installCommit('a', ['deploy-app' => 'Deploy.']);
        $files = [];
        for ($i = 1; $i <= SkillsSync::MAX_SKILLS + 1; $i++) {
            $files["panel/skills/skill-{$i}/SKILL.md"] = $this->skillFile("skill-{$i}", 'Skill '.$i.'.');
        }
        $this->githubSha = $this->sha('b');
        $this->githubArchives[$this->sha('b')] = $this->archive($this->sha('b'), $files);

        $result = $this->sync();

        $this->assertSame('The repository has more than 50 skills at bbbbbbb; nothing was changed.', $result->message);
        $this->assertCurrentSet('a', 'Deploy.');
    }

    public function test_github_unreachable_or_without_the_branch_changes_nothing(): void
    {
        $this->installCommit('a', ['deploy-app' => 'Deploy.']);

        $this->githubSha = null;
        $this->assertSame('GitHub has no branch "main" in panelalpha/agent-skills.', $this->sync()->message);

        $this->githubSha = 'not a sha';
        $this->assertSame('GitHub did not answer a commit for panelalpha/agent-skills.', $this->sync()->message);

        $this->assertCurrentSet('a', 'Deploy.');
        $this->assertNotNull(app(RemoteSkills::class)->state()['checked_at']);
    }

    public function test_a_fork_branch_and_folder_are_read_from_the_config_and_a_token_is_sent_when_set(): void
    {
        config([
            'ai-console.skills.remote.repository' => 'someone/agent-skills-fork',
            'ai-console.skills.remote.ref' => 'test/skills',
            'ai-console.skills.remote.path' => '/console/skills/',
            'ai-console.skills.remote.token' => 'ghp_test',
        ]);
        $sha = $this->sha('f');
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, ['console/skills/deploy-app/SKILL.md' => $this->skillFile('deploy-app', 'Fork.')]);

        $this->assertSame(SyncResult::UPDATED, $this->sync()->status);

        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/someone/agent-skills-fork/commits/test%2Fskills'
            && $request->hasHeader('Authorization', 'Bearer ghp_test'));
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://codeload.github.com/someone/agent-skills-fork/tar.gz/'.$sha);
        $this->assertSame('someone/agent-skills-fork@test/skills:console/skills', app(RemoteSkills::class)->state()['source']);

        // Back to PanelAlpha's repository: the fork's set is no longer used, nor shown as the one in use.
        config(['ai-console.skills.remote.repository' => 'panelalpha/agent-skills']);
        $this->assertNull(app(RemoteSkills::class)->directory());
        $described = app(RemoteSkills::class)->describe();
        $this->assertNull($described['commit']);
        $this->assertNull($described['synced_at']);
        $this->assertFalse($described['active']);
    }

    public function test_an_invalid_source_is_never_requested(): void
    {
        config(['ai-console.skills.remote.repository' => 'https://evil.example.com/x']);
        $this->assertSame('The skills repository must be a GitHub "owner/name".', $this->sync()->message);

        config(['ai-console.skills.remote.repository' => 'panelalpha/agent-skills', 'ai-console.skills.remote.path' => 'panel/../..']);
        $this->assertSame('The skills folder must be a plain path inside the repository.', $this->sync()->message);

        config(['ai-console.skills.remote.path' => 'panel/skills', 'ai-console.skills.remote.ref' => '../main']);
        $this->assertSame('The skills branch is not a valid Git ref.', $this->sync()->message);

        Http::assertNothingSent();
    }

    public function test_turned_off_it_asks_github_nothing_and_the_synced_set_is_not_used(): void
    {
        $this->installCommit('a', ['deploy-app' => 'Deploy.']);
        $settings = app(PanelSettings::class);

        config(['ai-console.skills.remote.enabled' => false]);
        $before = count(Http::recorded());
        $this->artisan('ai-console:skills:sync')->expectsOutput('Skill updates from PanelAlpha are turned off.')->assertSuccessful();
        $this->assertCount($before, Http::recorded());
        $this->assertNull(app(RemoteSkills::class)->directory());

        // The panel setting (Settings > AI Console) wins over the env, both ways.
        $settings->set(RemoteSkills::SETTING, 'true');
        $this->assertNotNull(app(RemoteSkills::class)->directory());
        config(['ai-console.skills.remote.enabled' => true]);
        $settings->set(RemoteSkills::SETTING, 'false');
        $this->assertSame(SyncResult::DISABLED, $this->sync()->status);
        $this->assertNull(app(RemoteSkills::class)->directory());
    }

    public function test_the_sync_runs_hourly_on_one_server_never_twice_at_once(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(static fn (Event $event): bool => $event->description === 'ai-console-skills-sync');

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertInstanceOf(Event::class, $event);
        $this->assertMatchesRegularExpression('/\A([0-9]|[1-5][0-9]) \* \* \* \*\z/', $event->expression);
        $this->assertSame(AiConsoleServiceProvider::skillsSchedule(), $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);

        config(['ai-console.skills.remote.schedule' => '*/30 * * * *']);
        $this->assertSame('*/30 * * * *', AiConsoleServiceProvider::skillsSchedule());
    }

    /**
     * Sync a commit with these skills (name => description).
     *
     * @param  array<string, string>  $skills
     */
    private function installCommit(string $digit, array $skills): void
    {
        $sha = $this->sha($digit);
        $files = [];
        foreach ($skills as $name => $description) {
            $files["panel/skills/{$name}/SKILL.md"] = $this->skillFile($name, $description);
        }
        $this->githubSha = $sha;
        $this->githubArchives[$sha] = $this->archive($sha, $files);
        $this->assertSame(SyncResult::UPDATED, $this->sync()->status);
    }

    private function assertCurrentSet(string $digit, string $description): void
    {
        $remote = app(RemoteSkills::class);
        $this->assertSame($this->sha($digit), $remote->state()['sha']);
        $this->assertSame($this->skillsRoot.'/remote/'.$this->sha($digit), $remote->directory());
        $this->assertStringContainsString($description, $this->installed($this->sha($digit))['deploy-app'] ?? '');
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
