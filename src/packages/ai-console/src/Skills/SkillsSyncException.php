<?php

namespace PanelAlpha\AiConsole\Skills;

use RuntimeException;

/**
 * Why a skills sync changed nothing, in words for the Settings page. It may
 * carry the skills the archive held but the console refused.
 */
final class SkillsSyncException extends RuntimeException
{
    /**
     * @param  list<array{name: string, reason: string}>|null  $rejected  null: the archive was not read
     */
    public function __construct(string $message, public readonly ?array $rejected = null)
    {
        parent::__construct($message);
    }
}
