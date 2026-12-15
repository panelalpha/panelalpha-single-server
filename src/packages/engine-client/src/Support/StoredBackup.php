<?php

namespace PanelAlpha\EngineClient\Support;

/**
 * A project's backup as an Engine read it from a backup store
 * (`StoredBackupsApi::inspect()`): what it is, whether a project can be made
 * from it, and what its manifest records of the project. The Engine never
 * answers the manifest's secret values (password hashes, environment values,
 * certificate files): each is `{"hidden": true}` in a plain manifest and
 * `{"encrypted": true}` in one sealed with a backup key, so nothing here reads
 * one; only the parts a caller acts on are exposed.
 *
 * Engine: core/app/Lib/Backup/ManifestKey/SecretFields.php:14-23 (the secret fields), :9 (HIDDEN),
 * core/app/Lib/Backup/ManifestKey/ManifestEncryption.php:20 (SHOWN).
 */
final readonly class StoredBackup
{
    /** What a restore from a store does not bring back, in the order a report lists it. */
    public const array NOT_RESTORED = ['extra_domains', 'certificates', 'cron_jobs', 'ftp_logins', 'php', 'site_password', 'access_rules'];

    /**
     * @param  string  $project  the name the project had on the Engine that wrote the backup
     * @param  int  $backup  the backup's id on that Engine
     * @param  string|null  $runtime  `container` or `php_hosting`
     * @param  array{files: bool, databases: bool}  $contents
     * @param  list<string>  $missing  the items the manifest lists that are not in the folder
     * @param  string|null  $refusalCode  why no project can be made from it; null when one can
     * @param  array<string, mixed>  $manifest  the manifest as the Engine shows it
     * @param  array{cipher: string|null, key_fingerprint: string, readable: bool}|null  $encryption  how the manifest's secret
     *                                                                                               values are sealed; null when they are plain
     */
    public function __construct(
        public string $project,
        public int $backup,
        public ?string $runtime,
        public ?string $kind,
        public ?string $createdAt,
        public int $sizeBytes,
        public array $contents,
        public array $missing,
        public bool $restorable,
        public ?string $refusalCode,
        public ?string $refusalMessage,
        private array $manifest,
        public ?array $encryption = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the `data` of the inspect answer
     */
    public static function fromEngine(array $data): self
    {
        $refusal = Payload::object($data['refusal'] ?? null);
        $contents = Payload::object($data['contents'] ?? null);
        $code = Payload::nullableString($refusal['code'] ?? null);
        // An answer without `restorable` is not a backup to restore from.
        $restorable = ($data['restorable'] ?? false) === true && ($code === null || $code === '');

        return new self(
            project: Payload::string($data['project'] ?? ''),
            backup: Payload::int($data['backup'] ?? null) ?? 0,
            runtime: Payload::nullableString($data['runtime'] ?? null),
            kind: Payload::nullableString($data['kind'] ?? null),
            createdAt: Payload::nullableString($data['created_at'] ?? null),
            sizeBytes: Payload::int($data['size_bytes'] ?? null) ?? 0,
            contents: ['files' => ($contents['files'] ?? false) === true, 'databases' => ($contents['databases'] ?? false) === true],
            missing: Payload::strings($data['missing'] ?? []),
            restorable: $restorable,
            refusalCode: $restorable ? null : ($code !== null && $code !== '' ? $code : StoredBackupRefusal::SOURCE_BACKUP_INVALID),
            refusalMessage: $restorable ? null : Payload::nullableString($refusal['message'] ?? null),
            manifest: Payload::object($data['manifest'] ?? null),
            encryption: self::encryptionOf($data),
        );
    }

    /**
     * How a manifest's secret values are sealed, from an inspect or a list
     * answer's `encryption`: null for a plain manifest, else the cipher, the
     * fingerprint of the backup key and whether the asked Engine holds that
     * key (`readable`). A template's inspect answers the same field.
     *
     * Engine: core/app/Lib/Backup/Stored/StoredManifest.php:121 (encryption),
     * core/app/Lib/Backup/ManifestKey/SealedManifest.php:38 (describe).
     *
     * @param  array<string, mixed>  $data  the `data` of the answer, or one row of a list
     * @return array{cipher: string|null, key_fingerprint: string, readable: bool}|null
     */
    public static function encryptionOf(array $data): ?array
    {
        $encryption = Payload::object($data['encryption'] ?? null);
        $fingerprint = Payload::string($encryption['key_fingerprint'] ?? '');
        if ($fingerprint === '') {
            return null;
        }

        return [
            'cipher' => Payload::nullableString($encryption['cipher'] ?? null),
            'key_fingerprint' => $fingerprint,
            'readable' => ($encryption['readable'] ?? false) === true,
        ];
    }

    /** Whether the manifest's secret values are sealed with a backup key. */
    public function isEncrypted(): bool
    {
        return $this->encryption !== null;
    }

    /** The fingerprint of the backup key the asked Engine lacks to restore it; null when it can read it. */
    public function missingKey(): ?string
    {
        return $this->encryption !== null && ! $this->encryption['readable'] ? $this->encryption['key_fingerprint'] : null;
    }

    public function isContainer(): bool
    {
        return $this->runtime === 'container';
    }

    /** Whether the manifest describes a WordPress site. */
    public function isWordPress(): bool
    {
        return Payload::object($this->manifest['wordpress'] ?? null) !== [];
    }

    /** The project's main domain when the backup was taken; null when the manifest names none. */
    public function mainDomain(): ?string
    {
        foreach ($this->domains() as $domain) {
            if (($domain['type'] ?? null) === 'main') {
                return Payload::nullableString($domain['domain'] ?? null);
            }
        }

        return Payload::nullableString($this->domains()[0]['domain'] ?? null);
    }

    /**
     * The PHP version the main domain ran (a PHP hosting project keeps one per
     * domain); null for a container project or when the manifest names none.
     */
    public function mainPhpVersion(): ?string
    {
        if ($this->isContainer()) {
            return null;
        }
        $main = $this->mainDomain();
        foreach ($this->domains() as $domain) {
            if (($domain['domain'] ?? null) === $main) {
                $version = Payload::nullableString(Payload::object($domain['details'] ?? null)['php_version'] ?? null);

                return $version === '' ? null : $version;
            }
        }

        return null;
    }

    /**
     * The cron jobs the project had, as the Engine's cron create takes them
     * (`command`, `service` for a job run in a container service, and the five
     * schedule fields). The manifest records them; a restore from the store
     * does not make them.
     *
     * Engine: core/app/System/Project/Backup/Manifest/CronSection.php:10-21 (`cron_jobs`), core/app/System/Project/Cron.php:395-403.
     *
     * @return list<array{command: string, service: string|null, minute: string, hour: string, day_of_month: string, month: string, day_of_week: string}>
     */
    public function cronJobs(): array
    {
        $jobs = [];
        foreach (Payload::objects($this->manifest['cron_jobs'] ?? null) as $job) {
            $command = Payload::string($job['command'] ?? '');
            if ($command === '') {
                continue;
            }
            $jobs[] = [
                'command' => $command,
                'service' => Payload::nullableString($job['service'] ?? null),
                'minute' => self::field($job['minute'] ?? null),
                'hour' => self::field($job['hour'] ?? null),
                'day_of_month' => self::field($job['day_of_month'] ?? null),
                'month' => self::field($job['month'] ?? null),
                'day_of_week' => self::field($job['day_of_week'] ?? null),
            ];
        }

        return $jobs;
    }

    /**
     * The domains the project had beside its main one, addon domains before
     * subdomains (a subdomain needs its parent): the name, its type, parent,
     * aliases and the PHP version it ran. The Engine's own example domains
     * are left out. The manifest records them; a restore from the store makes
     * the main domain only.
     *
     * Engine: core/app/System/Project/Backup/Manifest/DomainsSection.php:31-39, core/app/Models/Domain.php:14-26.
     *
     * @return list<array{domain: string, type: string, parent_domain: string|null, aliases: list<string>, php_version: string|null}>
     */
    public function extraDomains(): array
    {
        $extra = [];
        foreach ($this->domains() as $domain) {
            $name = Payload::string($domain['domain'] ?? '');
            $type = Payload::string($domain['type'] ?? '');
            $details = Payload::object($domain['details'] ?? null);
            if ($name === '' || ! in_array($type, ['addon', 'sub'], true) || ($details['is_example_domain'] ?? false) === true) {
                continue;
            }
            $version = Payload::nullableString($details['php_version'] ?? null);
            $extra[] = [
                'domain' => $name,
                'type' => $type,
                'parent_domain' => Payload::nullableString($details['parent_domain'] ?? null),
                'aliases' => Payload::strings($details['aliases'] ?? []),
                'php_version' => $version === '' ? null : $version,
            ];
        }
        usort($extra, static fn (array $a, array $b): int => [$a['type'] === 'sub', $a['domain']] <=> [$b['type'] === 'sub', $b['domain']]);

        return $extra;
    }

    /** Whether the manifest records php.ini directives of the account itself, which no project route sets. */
    public function hasAccountPhpDirectives(): bool
    {
        return ! $this->isContainer() && self::holds(Payload::object($this->manifest['php'] ?? null)['account_directives'] ?? null);
    }

    /**
     * What the project had that a restore from the store does not bring back,
     * as keys of {@see self::NOT_RESTORED}: only what this backup's project
     * really had, so a report names nothing that was never there.
     *
     * @return list<string>
     */
    public function notRestored(): array
    {
        $had = [];
        $domains = $this->domains();
        if ($this->extraDomains() !== []) {
            $had[] = 'extra_domains';
        }
        foreach ($domains as $domain) {
            if (in_array(Payload::object($domain['certificate'] ?? null)['kind'] ?? null, ['custom', 'issued'], true)) {
                $had[] = 'certificates';
                break;
            }
        }
        if ($this->cronJobs() !== []) {
            $had[] = 'cron_jobs';
        }
        // Engine: core/app/System/Project/Backup/Manifest/FtpSection.php:13, SftpSection.php:13 (the sections' names).
        if (self::holds($this->manifest['ftp_accounts'] ?? null) || self::holds($this->manifest['sftp_accounts'] ?? null)) {
            $had[] = 'ftp_logins';
        }
        $php = Payload::object($this->manifest['php'] ?? null);
        if (! $this->isContainer() && (self::holds($php['account_directives'] ?? null) || $this->mainPhpVersion() !== null)) {
            $had[] = 'php';
        }
        $access = Payload::object($this->manifest['access'] ?? null);
        if ((Payload::object($access['site_password'] ?? null)['enabled'] ?? false) === true) {
            $had[] = 'site_password';
        }
        if (self::holds($access['proxy_rules'] ?? null) || self::holds($access['public_routing'] ?? null)) {
            $had[] = 'access_rules';
        }

        return $had;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function domains(): array
    {
        return Payload::objects($this->manifest['domains'] ?? null);
    }

    private static function field(mixed $value): string
    {
        return is_int($value) ? (string) $value : (Payload::nullableString($value) ?? '*');
    }

    /** Whether a manifest section names anything: a non-empty list or object, at any depth. */
    private static function holds(mixed $section): bool
    {
        if (is_array($section)) {
            /** @var mixed $value */
            foreach ($section as $value) {
                if (self::holds($value)) {
                    return true;
                }
            }

            return false;
        }

        return $section !== null && $section !== '' && $section !== false;
    }
}
