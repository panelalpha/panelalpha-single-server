<?php

namespace PanelAlpha\ClientArea\DiskLimits;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\DiskLimitAdminAlerts;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Notifications\ApplicationNotifier;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Events\QuietEngineFailures;
use Throwable;

/**
 * Projects over their plan's disk limit, in every edition (the kernel quota is
 * a second layer), judged from the Engine's measurement ({@see DiskUse}):
 *
 * - Over: the episode starts; users get a notification and an e-mail, admins
 *   an alert.
 * - Still over after the grace period ({@see DiskLimitSettings}): the project
 *   is suspended (`disk_limit`) unless the admin chose to warn only or it is
 *   suspended already.
 * - Back under: the warning goes and the panel's own disk suspension is
 *   lifted, unless the service is suspended too. An admin's unsuspend during
 *   an episode holds for that episode.
 * - No measurement: nothing changes.
 *
 * The suspension and its lifting are activity entries of the project's owner
 * with reason `disk_limit`, so support can tell them from other suspensions.
 */
final class DiskLimitEnforcer
{
    public const string REASON = 'disk_limit';

    public const string EXCEEDED_TYPE = 'user.instance.disk_limit_exceeded';

    public const string SUSPENDED_TYPE = 'user.instance.disk_limit_suspended';

    public const string CLEARED_TYPE = 'user.instance.disk_limit_cleared';

    /** The activity entry of the panel's suspension for the disk. */
    public const string SUSPENDED_ACTION = 'user.instance.disk_limit.suspend';

    /** The activity entry of lifting it once the project is under its limit. */
    public const string UNSUSPENDED_ACTION = 'user.instance.disk_limit.unsuspend';

    /** A failed check is logged once in this many seconds per project; the next run tries again. */
    public const int FAILURE_LOG_SECONDS = 3600;

    public const string FAILURE_LOG_KEY = 'disk-limit:check-failed:';

    public function __construct(
        private readonly DiskLimitSettings $settings,
        private readonly DiskLimitAdminAlerts $admins,
        private readonly ServiceStatusGate $services,
        private readonly AccessResolver $access,
        private readonly ApplicationNotifier $notifier,
    ) {}

    /**
     * @return array{exceeded: int, suspended: int, cleared: int, unsuspended: int}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());
        $counts = ['exceeded' => 0, 'suspended' => 0, 'cleared' => 0, 'unsuspended' => 0];

        Application::query()->whereNotNull('engine_payload')->orderBy('id')->each(function (Application $application) use ($now, &$counts): void {
            try {
                foreach ($this->check($application, $now) as $step) {
                    $counts[$step]++;
                }
            } catch (Throwable $e) {
                // Once an hour per project: a slow Engine fails the same suspend on every run until it answers.
                if (Cache::add(self::FAILURE_LOG_KEY.$application->id, true, self::FAILURE_LOG_SECONDS)) {
                    Log::warning("Disk limit: project #{$application->id} was not checked: ".$e->getMessage());
                }
            }
        });

        return $counts;
    }

    /**
     * The date the project is suspended on if still over, or null when the
     * admin chose to warn only or there is no episode.
     */
    public function suspendAt(Application $application): ?CarbonImmutable
    {
        $since = $application->disk_over_since;
        if ($since === null || ! $this->settings->autoSuspend()) {
            return null;
        }

        return CarbonImmutable::instance($since)->addDays($this->settings->graceDays());
    }

    /**
     * @return list<string> the steps taken
     */
    private function check(Application $application, CarbonImmutable $now): array
    {
        $use = DiskUse::of($application);
        if ($use === null) {
            return [];
        }

        if ($use->over()) {
            if ($application->disk_over_since === null) {
                $application->forceFill(['disk_over_since' => $now, 'disk_warned_at' => $now])->save();
                $suspendAt = $this->suspendAt($application);
                $this->tellUsers($application, self::EXCEEDED_TYPE, DiskLimitMail::EXCEEDED, $use, $suspendAt);
                $this->admins->exceeded($application, $use, $suspendAt);

                return ['exceeded'];
            }

            $suspendAt = $this->suspendAt($application);
            if ($suspendAt === null || $application->disk_suspended_at !== null || $now->lt($suspendAt)) {
                return [];
            }
            // Suspended already (by an admin, for billing, by hand): not the panel's to mark.
            if ($application->status === 'suspended') {
                return [];
            }
            self::onEngine(static fn () => (new ProjectsApi($application->engine()))->suspend($application->engineProject()));
            $application->forceFill(['disk_suspended_at' => $now, 'status' => 'suspended'])->save();
            $this->record($application, self::SUSPENDED_ACTION, $use);
            $this->tellUsers($application, self::SUSPENDED_TYPE, DiskLimitMail::SUSPENDED, $use, null);
            $this->admins->suspended($application, $use);

            return ['suspended'];
        }

        if ($application->disk_over_since === null && $application->disk_suspended_at === null) {
            return [];
        }

        $unsuspended = false;
        if ($application->disk_suspended_at !== null
            && $application->status === 'suspended'
            && $this->services->projectRefusal($application) === null
        ) {
            self::onEngine(static fn () => (new ProjectsApi($application->engine()))->unsuspend($application->engineProject()));
            $application->forceFill(['status' => 'active']);
            $unsuspended = true;
        }
        $application->forceFill(['disk_over_since' => null, 'disk_warned_at' => null, 'disk_suspended_at' => null])->save();
        if ($unsuspended) {
            $this->record($application, self::UNSUSPENDED_ACTION, $use);
        }
        $this->tellUsers($application, self::CLEARED_TYPE, DiskLimitMail::CLEARED, $use, null, $unsuspended);
        $this->admins->cleared($application, $unsuspended);

        return $unsuspended ? ['cleared', 'unsuspended'] : ['cleared'];
    }

    /**
     * A suspend or unsuspend on the Engine. A failure (a slow or unreachable
     * Engine) is this enforcer's to handle – logged by {@see run()} and tried
     * again on the next run, the users and admins told once it succeeds – so
     * it raises no "Hosting Account Connection Error" of its own (as
     * `ServiceEngine::each()` in the paid edition).
     */
    private static function onEngine(callable $call): void
    {
        QuietEngineFailures::run($call);
    }

    /**
     * An activity entry of the project's owner, as the activity lists show a
     * project's events; the panel did it, so no request, address or admin.
     */
    private function record(Application $application, string $action, DiskUse $use): void
    {
        try {
            ActivityLog::query()->create([
                'action' => $action,
                'user_id' => $this->access->usersFor($application)->first()?->getAuthIdentifier(),
                'application_id' => $application->id,
                'payload' => [
                    'App\\Models\\Application:'.$application->id => [
                        'id' => $application->id,
                        'name' => $application->name,
                        'url' => $application->url(),
                        'domain' => $application->presentedDomain(),
                    ],
                    'reason' => self::REASON,
                    'usage_bytes' => $use->usageBytes,
                    'limit_bytes' => $use->limitBytes,
                ],
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function tellUsers(Application $application, string $type, string $step, DiskUse $use, ?CarbonInterface $suspendAt, bool $unsuspended = false): void
    {
        $this->notifier->send($application, $type, [
            'disk' => ['usage_bytes' => $use->usageBytes, 'limit_bytes' => $use->limitBytes, 'suspend_at' => $suspendAt?->toIso8601ZuluString()],
        ], $type !== self::CLEARED_TYPE);

        $mail = new DiskLimitMail($application, $step, $use->usageBytes, $use->limitBytes, $suspendAt, $unsuspended);
        foreach ($this->access->usersFor($application) as $user) {
            $user->notify($mail);
        }
    }
}
