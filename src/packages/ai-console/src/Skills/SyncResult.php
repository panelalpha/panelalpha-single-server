<?php

namespace PanelAlpha\AiConsole\Skills;

/** How a skills sync ended, in words for the command and the Settings page. */
final readonly class SyncResult
{
    public const string UPDATED = 'updated';

    public const string UNCHANGED = 'unchanged';

    public const string FAILED = 'failed';

    public const string DISABLED = 'disabled';

    public const string BUSY = 'busy';

    public function __construct(
        public string $status,
        public string $message,
        public ?string $sha = null,
    ) {}

    public function failed(): bool
    {
        return $this->status === self::FAILED;
    }

    /**
     * @return array{status: string, message: string, commit: ?string}
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'message' => $this->message, 'commit' => $this->sha];
    }
}
