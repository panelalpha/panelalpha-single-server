<?php

namespace Tests\Unit\ClientArea\Models;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The type the panel shows a project as (`Application::presentedType()`), the
 * rule the Client Area and the Admin Area lists share.
 */
final class ApplicationPresentedTypeTest extends TestCase
{
    /**
     * @return array<string, array{string|null, string|null, array<string, mixed>|null, string}>
     */
    public static function projects(): array
    {
        return [
            'a detected WordPress' => [Application::TYPE_WORDPRESS, null, null, Application::TYPE_WORDPRESS],
            'a detected other type' => ['joomla', null, null, 'joomla'],
            'a custom project' => [Application::TYPE_CUSTOM, null, null, Application::TYPE_CUSTOM],
            'a project not checked yet' => [null, null, null, Application::TYPE_CUSTOM],
            'a custom project the panel installs WordPress on' => [Application::TYPE_CUSTOM, WordPressInstall::IN_PROGRESS, null, Application::TYPE_WORDPRESS],
            'a custom project whose WordPress install failed' => [Application::TYPE_CUSTOM, WordPressInstall::FAILED, null, Application::TYPE_WORDPRESS],
            'a project not checked yet whose install failed' => [null, WordPressInstall::FAILED, null, Application::TYPE_WORDPRESS],
            'a project not checked yet whose Engine deploy is WordPress' => [null, null, ['app' => ['type' => 'wordpress']], Application::TYPE_WORDPRESS],
            'a custom project whose Engine deploy says WordPress' => [Application::TYPE_CUSTOM, null, ['app' => ['type' => 'wordpress']], Application::TYPE_CUSTOM],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    #[DataProvider('projects')]
    public function test_the_presented_type(?string $type, ?string $install, ?array $payload, string $expected): void
    {
        $application = new Application;
        $application->forceFill(['type' => $type, 'engine_payload' => $payload]);
        $application->setRelation('wordpressInstall', $install === null ? null : (new WordPressInstall)->forceFill(['status' => $install]));

        $this->assertSame($expected, $application->presentedType());
    }
}
