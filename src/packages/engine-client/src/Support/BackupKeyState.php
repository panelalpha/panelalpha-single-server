<?php

namespace PanelAlpha\EngineClient\Support;

/**
 * The backup keys one Engine holds, as it answers them (`GET`, `PUT
 * /system/backup-key`, `DELETE /system/backup-key/{fingerprint}`): named by
 * fingerprint, never a key. Facts only.
 *
 * Engine: core/app/Http/Resources/BackupKeyResource.php:18-25,
 * core/app/Lib/Backup/ManifestKey/ManifestKeyring.php:85 (describe).
 */
final readonly class BackupKeyState
{
    /**
     * @param  bool  $set  whether the Engine has a current key, so seals the manifests it writes
     * @param  string|null  $fingerprint  the current key's
     * @param  string|null  $setAt  when the current key was first set on the Engine
     * @param  list<array{fingerprint: string, set_at: string|null}>  $earlier  the keys kept for reading
     * @param  bool  $unreadable  the Engine stores keys it can no longer open (its APP_KEY changed): its
     *                            backups fail until the key is set again
     */
    public function __construct(
        public bool $set,
        public ?string $fingerprint,
        public ?string $setAt,
        public ?string $cipher,
        public array $earlier,
        public bool $unreadable,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the `data` of the answer
     */
    public static function fromEngine(array $data): self
    {
        $fingerprint = Payload::nullableString($data['fingerprint'] ?? null);
        $fingerprint = $fingerprint === '' ? null : $fingerprint;
        $earlier = [];
        foreach (Payload::objects($data['earlier'] ?? null) as $entry) {
            $held = Payload::string($entry['fingerprint'] ?? '');
            if ($held !== '') {
                $earlier[] = ['fingerprint' => $held, 'set_at' => Payload::nullableString($entry['set_at'] ?? null)];
            }
        }

        return new self(
            set: ($data['set'] ?? false) === true && $fingerprint !== null,
            fingerprint: $fingerprint,
            setAt: Payload::nullableString($data['set_at'] ?? null),
            cipher: Payload::nullableString($data['cipher'] ?? null),
            earlier: $earlier,
            unreadable: ($data['unreadable'] ?? false) === true,
        );
    }

    /**
     * The fingerprint of every key the Engine can read with, the current one first.
     *
     * @return list<string>
     */
    public function fingerprints(): array
    {
        $held = $this->fingerprint === null ? [] : [$this->fingerprint];
        foreach ($this->earlier as $entry) {
            $held[] = $entry['fingerprint'];
        }

        return array_values(array_unique($held));
    }

    /** Whether the Engine reads manifests sealed with that key. */
    public function holds(string $fingerprint): bool
    {
        return in_array($fingerprint, $this->fingerprints(), true);
    }
}
