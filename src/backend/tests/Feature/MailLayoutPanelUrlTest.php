<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use PanelAlpha\ClientArea\DiskLimits\DiskLimitMail;
use PanelAlpha\ClientArea\Models\Application;
use Symfony\Component\Mime\Email;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Mails built on Laravel's mail layout (the Community reset mail, the disk-limit
 * mails) link their header to the panel's saved address, as every other link
 * in them does, not to APP_URL: that is the address the container started with
 * (the server IP after an install), and a queued mail has no request host.
 */
class MailLayoutPanelUrlTest extends TestCase
{
    use RefreshDatabase;

    private const string PANEL = 'https://panel.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://'.TestNetwork::public(7)]);
        Setting::set('userapp.url', self::PANEL);
    }

    public function test_a_queued_reset_mail_links_only_to_the_saved_panel_address(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'array']);
        User::factory()->create(['email' => 'user@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:276
        $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk();
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--tries' => 1])->assertSuccessful();

        $messages = app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages[0]->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        $this->assertLinksOnlyToThePanel((string) $email->getHtmlBody(), (string) $email->getTextBody());
    }

    public function test_the_disk_limit_mail_header_links_to_the_saved_panel_address(): void
    {
        $user = User::factory()->create();
        $project = (new Application)->forceFill(['name' => 'Shop', 'domain' => 'shop.example.com']);
        $mail = (new DiskLimitMail($project, DiskLimitMail::CLEARED))->toMail($user);

        $this->assertLinksOnlyToThePanel((string) $mail->render(), '');
    }

    private function assertLinksOnlyToThePanel(string $html, string $text): void
    {
        $this->assertSame(1, preg_match_all('~<a [^>]*href="'.preg_quote(self::PANEL, '~').'"~', $html), 'the header links to the panel');
        preg_match_all('~href="([^"]+)"~', $html, $links);
        foreach ($links[1] as $link) {
            $this->assertStringStartsWith(self::PANEL, html_entity_decode($link));
        }
        $this->assertStringNotContainsString(TestNetwork::public(7), $html);
        $this->assertStringNotContainsString(TestNetwork::public(7), $text);
        if ($text !== '') {
            $this->assertStringContainsString(self::PANEL, $text);
        }
    }
}
