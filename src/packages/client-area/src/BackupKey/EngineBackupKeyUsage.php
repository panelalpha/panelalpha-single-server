<?php

namespace PanelAlpha\ClientArea\BackupKey;

use PanelAlpha\EngineClient\Api\BackupKeyApi;
use PanelAlpha\EngineClient\Api\BackupsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineHealth;
use PanelAlpha\EngineClient\EngineProject;
use PanelAlpha\EngineClient\Support\BackupEncryption;
use PanelAlpha\EngineClient\Support\Payload;
use Throwable;

/**
 * Which of the Engines' own backups still need a backup key, in every
 * edition: every project's backups and the kept ones, by the `encryption`
 * each Engine records on a backup's row ({@see BackupEncryption}), so backups
 * on a server's own disk count too. Asked only when an earlier key is about
 * to be removed, as it costs calls to every Engine.
 *
 * What it cannot say is never counted as "none": a manifest written before
 * the Engine recorded it is `unknown`, an Engine that sends no `encryption`
 * is `engines_not_counted`, and one that did not answer is `engines_unread`.
 * An Engine that cannot take a backup key sealed nothing and is not asked.
 */
final class EngineBackupKeyUsage
{
    public function __construct(
        private readonly EngineResolver $engines,
        private readonly EngineHealth $health,
    ) {}

    /**
     * The answer of a panel with no backup stores of its own: the Engines'
     * own backups alone, in the shape every edition's removal dialog reads.
     *
     * @return array{fingerprint: string, backups: int, backups_unknown: int, templates: int, stores: int, stores_unread: int, engines: int, engines_not_counted: list<int>, engines_unread: list<int>}
     */
    public function of(string $fingerprint): array
    {
        $found = $this->rows($fingerprint);

        return [
            'fingerprint' => $fingerprint,
            'backups' => count($found['sealed']),
            'backups_unknown' => count($found['unknown']),
            'templates' => 0,
            'stores' => 0,
            'stores_unread' => 0,
            'engines' => $found['engines'],
            'engines_not_counted' => $found['engines_not_counted'],
            'engines_unread' => $found['engines_unread'],
        ];
    }

    /**
     * Every backup sealed with the key and every backup of unknown sealing,
     * each named so a caller that also reads the stores counts it once.
     *
     * @return array{sealed: list<array{engine_id: int, project: string, backup: int, container_id: int|null, kept: bool}>, unknown: list<array{engine_id: int, project: string, backup: int, container_id: int|null, kept: bool}>, engines: int, engines_not_counted: list<int>, engines_unread: list<int>}
     */
    public function rows(string $fingerprint): array
    {
        $sealed = [];
        $unknown = [];
        $notCounted = [];
        $unread = [];
        $engineIds = $this->engines->engineIds();
        sort($engineIds);

        foreach ($engineIds as $engineId) {
            if ($this->health->isDown($engineId)) {
                $unread[] = $engineId;

                continue;
            }
            try {
                $engine = $this->engines->forEngine($engineId);
                if (! (new BackupKeyApi($engine))->available()) {
                    continue;
                }
                $api = new BackupsApi($engine);
                $projects = $engine->listProjects();
            } catch (Throwable) {
                $unread[] = $engineId;

                continue;
            }

            $says = true;
            $failed = false;
            $lists = [];
            foreach ($projects as $project) {
                $username = Payload::string($project['username'] ?? '');
                if ($username !== '') {
                    $lists[] = [false, static fn (): array => $api->list(new EngineProject($engineId, $username))];
                }
            }
            if ($api->keepsBackupsOnDelete()) {
                $lists[] = [true, static fn (): array => $api->kept()];
            }
            foreach ($lists as [$kept, $list]) {
                try {
                    $rows = $list();
                } catch (Throwable) {
                    // That project's backups (or the kept ones) are not counted: the Engine is named.
                    $failed = true;

                    continue;
                }
                foreach ($rows as $row) {
                    $encryption = BackupEncryption::ofRow($row);
                    if ($encryption === null) {
                        // An Engine sends the field on every row or on none: nothing more to learn from it.
                        $says = false;

                        break 2;
                    }
                    $named = [
                        'engine_id' => $engineId,
                        'project' => Payload::string($row['username'] ?? ''),
                        'backup' => Payload::int($row['id'] ?? null) ?? 0,
                        'container_id' => Payload::int($row['container_id'] ?? null),
                        'kept' => $kept,
                    ];
                    if ($encryption->sealedWith($fingerprint)) {
                        $sealed[] = $named;
                    } elseif ($encryption->isUnknown()) {
                        $unknown[] = $named;
                    }
                }
            }
            if (! $says) {
                $notCounted[] = $engineId;
                $sealed = array_values(array_filter($sealed, static fn (array $row): bool => $row['engine_id'] !== $engineId));
                $unknown = array_values(array_filter($unknown, static fn (array $row): bool => $row['engine_id'] !== $engineId));
            } elseif ($failed) {
                $unread[] = $engineId;
            }
        }

        return ['sealed' => $sealed, 'unknown' => $unknown, 'engines' => count($engineIds), 'engines_not_counted' => $notCounted, 'engines_unread' => $unread];
    }
}
