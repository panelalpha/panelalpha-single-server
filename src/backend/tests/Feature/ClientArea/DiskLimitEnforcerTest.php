<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PanelAlpha\ClientArea\Contracts\DiskLimitAdminAlerts;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\DiskLimits\DiskLimitEnforcer;
use PanelAlpha\ClientArea\DiskLimits\DiskLimitMail;
use PanelAlpha\ClientArea\DiskLimits\DiskLimitSettings;
use PanelAlpha\ClientArea\DiskLimits\DiskUse;
use PanelAlpha\ClientArea\Http\Presenters\ProjectPresenter;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotification;
use PanelAlpha\EngineClient\Events\EngineCallFailed;
use Tests\TestCase;

/**
 * Projects over their plan's disk limit, in every edition: a warning once per
 * episode, a suspension (`disk_limit`) when the grace period ends, and the
 * panel's own suspension lifted once the project is back under the limit;
 * an admin's or a billing suspension is never lifted.
 */
final class DiskLimitEnforcerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const int MB = 1048576;

    private User $user;

    private Application $project;

    /** @var list<array{string, string}> */
    private array $alerts = [];

    private ?string $serviceRefusal = null;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->user = User::factory()->create();
        $this->project = $this->syncedApplication($this->user);
        $this->alerts = [];
        $test = $this;
        $this->app->instance(DiskLimitAdminAlerts::class, new class($test) implements DiskLimitAdminAlerts
        {
            public function __construct(private readonly DiskLimitEnforcerTest $test) {}

            public function exceeded(Application $application, DiskUse $use, ?CarbonInterface $suspendAt): void
            {
                $this->test->alert('exceeded', (string) $suspendAt?->toDateString());
            }

            public function suspended(Application $application, DiskUse $use): void
            {
                $this->test->alert('suspended', '');
            }

            public function cleared(Application $application, bool $unsuspended): void
            {
                $this->test->alert('cleared', $unsuspended ? 'unsuspended' : '');
            }
        });
        $this->app->instance(ServiceStatusGate::class, new class($test) implements ServiceStatusGate
        {
            public function __construct(private readonly DiskLimitEnforcerTest $test) {}

            public function projectRefusal(Application $application): ?string
            {
                return $this->test->serviceRefusal();
            }

            public function serviceRefusal(Authenticatable $user, int $serviceId): ?string
            {
                return null;
            }
        });
        // Engine: core/app/Http/Controllers/UserController.php:1293 -> suspend, :1336 -> unsuspend (the project resource)
        Http::fake([
            'engine.example.com/api/projects/site1/suspend' => Http::response(['data' => $this->engineProject(10, 'site1', ['status' => 'suspended'])]),
            'engine.example.com/api/projects/site1/unsuspend' => Http::response(['data' => $this->engineProject(10, 'site1', ['status' => 'active'])]),
        ]);
    }

    public function alert(string $step, string $detail): void
    {
        $this->alerts[] = [$step, $detail];
    }

    public function serviceRefusal(): ?string
    {
        return $this->serviceRefusal;
    }

    /** The Engine's mirrored measurement: MB used against an MB limit (-1 unlimited), or none. */
    private function measured(?int $usedMb, int $limitMb = 1000, string $status = 'active'): void
    {
        $payload = $this->project->engine_payload ?? [];
        // Engine: core/app/Http/Resources/UserResource.php:89-103 (disk: files, Docker, total, limit, measured_at)
        $payload['disk'] = $usedMb === null ? null : [
            'files_bytes' => $usedMb * self::MB,
            'docker_bytes' => 0,
            'total_bytes' => $usedMb * self::MB,
            'limit_bytes' => $limitMb < 0 ? -1 : $limitMb * self::MB,
            'measured_at' => '2026-12-01T00:00:00Z',
        ];
        $this->project->forceFill(['engine_payload' => $payload, 'status' => $status])->save();
    }

    /** @return array{exceeded: int, suspended: int, cleared: int, unsuspended: int} */
    private function checkAt(string $at): array
    {
        $counts = app(DiskLimitEnforcer::class)->run(CarbonImmutable::parse($at));
        $this->project->refresh();

        return $counts;
    }

    /** @return list<array{string, int|null, mixed, mixed, mixed}> the project's activity: action, user, reason, use, limit */
    private function activity(): array
    {
        return ActivityLog::query()->where('application_id', $this->project->id)->orderBy('id')->get()
            ->map(static fn (ActivityLog $log): array => [$log->action, $log->user_id, $log->payload['reason'] ?? null, $log->payload['usage_bytes'] ?? null, $log->payload['limit_bytes'] ?? null])
            ->all();
    }

    private function suspendCalls(string $verb): int
    {
        return Http::recorded(static fn (HttpRequest $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/projects/site1/'.$verb))->count();
    }

    public function test_an_episode_warns_once_and_waits_out_the_grace_period(): void
    {
        $this->measured(1200);

        $this->assertSame(1, $this->checkAt('2026-12-01 10:00')['exceeded']);
        $this->assertSame('2026-12-01 10:00:00', $this->project->disk_over_since?->toDateTimeString());
        Notification::assertSentTo($this->user, DiskLimitMail::class, fn (DiskLimitMail $mail): bool => $mail->step === DiskLimitMail::EXCEEDED
            && $mail->usageBytes === 1200 * self::MB && $mail->limitBytes === 1000 * self::MB
            && $mail->suspendAt?->toDateTimeString() === '2026-12-08 10:00:00');
        Notification::assertSentTo($this->user, ApplicationNotification::class, fn (ApplicationNotification $n): bool => $n->type === DiskLimitEnforcer::EXCEEDED_TYPE);
        $this->assertSame([['exceeded', '2026-12-08']], $this->alerts);

        // Still over, inside the grace period: nothing more is sent or done.
        $this->assertSame(['exceeded' => 0, 'suspended' => 0, 'cleared' => 0, 'unsuspended' => 0], $this->checkAt('2026-12-05 10:00'));
        Notification::assertSentToTimes($this->user, DiskLimitMail::class, 1);
        $this->assertSame(0, $this->suspendCalls('suspend'));

        // The warning the Client and Admin Areas show.
        $this->assertSame([
            'over_since' => '2026-12-01T10:00:00Z',
            'suspend_at' => '2026-12-08T10:00:00Z',
            'suspended' => false,
            'reason' => null,
            'usage_bytes' => 1200 * self::MB,
            'limit_bytes' => 1000 * self::MB,
        ], ProjectPresenter::diskLimit($this->project));
    }

    /**
     * The measurement can be back under the limit before the enforcer's next
     * run ends the episode. The project page shows no warning
     * and no suspend date for that figure; a suspension the panel made still
     * shows until it is lifted.
     */
    public function test_no_warning_is_shown_for_a_measurement_back_under_the_limit(): void
    {
        $this->measured(1000 + 1);
        $this->checkAt('2026-12-01 10:00');
        $this->assertNotNull(ProjectPresenter::diskLimit($this->project));

        // The files were deleted; the Engine measured again, the enforcer has not run yet.
        $this->measured(185);
        $this->assertNotNull($this->project->disk_over_since);
        $this->assertNull(ProjectPresenter::diskLimit($this->project));

        // The panel's own suspension stays visible until the enforcer lifts it.
        $this->measured(1200);
        $this->checkAt('2026-12-08 10:15');
        $this->measured(185, status: 'suspended');
        $this->assertTrue(ProjectPresenter::diskLimit($this->project)['suspended'] ?? false);
    }

    public function test_the_project_is_suspended_when_the_grace_period_ends_and_brought_back_once_under(): void
    {
        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');

        $this->assertSame(1, $this->checkAt('2026-12-08 10:15')['suspended']);
        $this->assertSame(1, $this->suspendCalls('suspend'));
        $this->assertNotNull($this->project->disk_suspended_at);
        $this->assertSame('suspended', $this->project->status);
        Notification::assertSentTo($this->user, DiskLimitMail::class, fn (DiskLimitMail $mail): bool => $mail->step === DiskLimitMail::SUSPENDED);
        $this->assertTrue(ProjectPresenter::diskLimit($this->project)['suspended'] ?? false);
        // Support tells it from an admin's or a billing suspension: the API and the activity say why.
        $this->assertSame(DiskLimitEnforcer::REASON, ProjectPresenter::diskLimit($this->project)['reason'] ?? null);
        $this->assertSame([[DiskLimitEnforcer::SUSPENDED_ACTION, $this->user->id, 'disk_limit', 1200 * self::MB, 1000 * self::MB]], $this->activity());

        // A second run suspends nothing again.
        $this->measured(1200, status: 'suspended');
        $this->checkAt('2026-12-08 10:30');
        $this->assertSame(1, $this->suspendCalls('suspend'));

        // Back under: the panel's own suspension is lifted and the warning goes.
        $this->measured(800, status: 'suspended');
        $this->assertSame(['exceeded' => 0, 'suspended' => 0, 'cleared' => 1, 'unsuspended' => 1], $this->checkAt('2026-12-09 09:00'));
        $this->assertSame(1, $this->suspendCalls('unsuspend'));
        $this->assertSame('active', $this->project->status);
        $this->assertNull($this->project->disk_over_since);
        $this->assertNull($this->project->disk_suspended_at);
        $this->assertNull(ProjectPresenter::diskLimit($this->project));
        Notification::assertSentTo($this->user, DiskLimitMail::class, fn (DiskLimitMail $mail): bool => $mail->step === DiskLimitMail::CLEARED && $mail->unsuspended);
        $this->assertSame(DiskLimitEnforcer::UNSUSPENDED_ACTION, $this->activity()[1][0] ?? null);
        $this->assertCount(2, $this->activity());
        $this->assertSame([['exceeded', '2026-12-08'], ['suspended', ''], ['cleared', 'unsuspended']], $this->alerts);
    }

    public function test_an_admin_suspension_is_never_marked_or_lifted(): void
    {
        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');

        // An admin suspended the project during the episode: the panel leaves it.
        $this->measured(1200, status: 'suspended');
        $this->checkAt('2026-12-09 10:00');
        $this->assertSame(0, $this->suspendCalls('suspend'));
        $this->assertNull($this->project->disk_suspended_at);

        $this->measured(800, status: 'suspended');
        $this->assertSame(0, $this->checkAt('2026-12-10 10:00')['unsuspended']);
        $this->assertSame(0, $this->suspendCalls('unsuspend'));
        $this->assertSame('suspended', $this->project->status);
        $this->assertNull($this->project->disk_over_since);
        $this->assertSame([], $this->activity(), 'The admin\'s suspension is not the panel\'s to record.');
    }

    public function test_a_billing_suspension_of_the_service_is_kept(): void
    {
        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');
        $this->checkAt('2026-12-08 10:00');
        $this->assertSame(1, $this->suspendCalls('suspend'));

        // The service was suspended for billing meanwhile: back under, the project stays suspended.
        $this->serviceRefusal = ServiceStatusGate::SUSPENDED;
        $this->measured(800, status: 'suspended');
        $this->assertSame(['exceeded' => 0, 'suspended' => 0, 'cleared' => 1, 'unsuspended' => 0], $this->checkAt('2026-12-09 10:00'));
        $this->assertSame(0, $this->suspendCalls('unsuspend'));
        $this->assertSame('suspended', $this->project->status);
        $this->assertNull($this->project->disk_suspended_at);
    }

    public function test_an_admin_who_unsuspends_during_the_episode_overrides_it(): void
    {
        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');
        $this->checkAt('2026-12-08 10:00');

        $this->measured(1200, status: 'active');
        $this->checkAt('2026-12-08 11:00');
        $this->assertSame(1, $this->suspendCalls('suspend'));
    }

    public function test_warn_only_never_suspends(): void
    {
        app(DiskLimitSettings::class)->update(3, false);
        $this->measured(1200);

        $this->checkAt('2026-12-01 10:00');
        Notification::assertSentTo($this->user, DiskLimitMail::class, fn (DiskLimitMail $mail): bool => $mail->suspendAt === null);
        $this->assertSame([['exceeded', '']], $this->alerts);

        $this->checkAt('2026-12-30 10:00');
        $this->assertSame(0, $this->suspendCalls('suspend'));
        $warning = ProjectPresenter::diskLimit($this->project);
        $this->assertNotNull($warning);
        $this->assertNull($warning['suspend_at']);
    }

    public function test_the_grace_period_is_the_admins_setting(): void
    {
        app(DiskLimitSettings::class)->update(2, true);
        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');

        $this->checkAt('2026-12-03 09:59');
        $this->assertSame(0, $this->suspendCalls('suspend'));
        $this->checkAt('2026-12-03 10:00');
        $this->assertSame(1, $this->suspendCalls('suspend'));
        $this->assertSame('2', app(PanelSettings::class)->get(DiskLimitSettings::GRACE_DAYS));
    }

    public function test_a_missing_measurement_or_no_limit_changes_nothing(): void
    {
        $this->measured(null);
        $this->assertSame(['exceeded' => 0, 'suspended' => 0, 'cleared' => 0, 'unsuspended' => 0], $this->checkAt('2026-12-01 10:00'));

        // An episode is not ended by a missing figure either.
        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');
        $this->measured(null);
        $this->checkAt('2026-12-02 10:00');
        $this->assertNotNull($this->project->disk_over_since);

        // An unlimited plan is never over.
        $this->project->forceFill(['disk_over_since' => null, 'disk_warned_at' => null])->save();
        $this->measured(999999, -1);
        $this->assertSame(0, $this->checkAt('2026-12-03 10:00')['exceeded']);
        Notification::assertSentToTimes($this->user, DiskLimitMail::class, 1);
    }

    public function test_the_mail_tells_the_use_the_limit_and_the_date(): void
    {
        $mail = (new DiskLimitMail($this->project, DiskLimitMail::EXCEEDED, 1200 * self::MB, 1000 * self::MB, CarbonImmutable::parse('2026-12-08 10:00')))->toMail($this->user);
        $text = implode("\n", [$mail->subject, ...$mail->introLines]);

        $this->assertStringContainsString('1.2 GB', $text);
        $this->assertStringContainsString('1000.0 MB', $text);
        $this->assertStringContainsString('Dec 8, 2026', $text);
    }

    public function test_a_failed_suspend_tells_no_admin_is_logged_once_and_is_tried_again(): void
    {
        // The enforcer handles its own failures (e.g. a slow Engine suspend): no connection-error notice, one log line.
        Http::swap(new HttpFactory);
        // Engine: core/app/Http/Controllers/UserController.php:1293 -> suspend (the project resource; a 503 with the Laravel `message` while it is busy)
        Http::fake([
            'engine.example.com/api/projects/site1/suspend' => Http::sequence()
                ->push(['message' => 'Engine busy'], 503)
                ->push(['message' => 'Engine busy'], 503)
                ->push(['data' => $this->engineProject(10, 'site1', ['status' => 'suspended'])]),
        ]);
        $failures = [];
        Event::listen(EngineCallFailed::class, static function (EngineCallFailed $event) use (&$failures): void {
            $failures[] = $event;
        });
        Log::spy();

        $this->measured(1200);
        $this->checkAt('2026-12-01 10:00');

        $this->assertSame(0, $this->checkAt('2026-12-08 10:15')['suspended']);
        $this->assertSame(0, $this->checkAt('2026-12-08 10:16')['suspended']);
        $this->assertNull($this->project->disk_suspended_at);

        // Both failures reached the listeners marked as reported by the caller, so the paid edition's
        // ProjectConnectionErrors stays quiet while its incident log still records them.
        $this->assertCount(2, $failures);
        $this->assertTrue($failures[0]->callerReports && $failures[1]->callerReports);
        $prefix = "Disk limit: project #{$this->project->id} was not checked:";
        Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message): bool => str_starts_with($message, $prefix));

        // The next run suspends it.
        $this->assertSame(1, $this->checkAt('2026-12-08 10:17')['suspended']);
        $this->assertNotNull($this->project->disk_suspended_at);
        $this->assertSame(3, $this->suspendCalls('suspend'));
        $this->assertSame([['exceeded', '2026-12-08'], ['suspended', '']], $this->alerts);
    }
}
