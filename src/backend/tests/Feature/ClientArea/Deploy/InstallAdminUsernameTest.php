<?php

namespace Tests\Feature\ClientArea\Deploy;

use Illuminate\Support\Facades\Validator;
use PanelAlpha\ClientArea\Http\Requests\Project\InstallWordPressRequest;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The WordPress administrator's login on `POST /projects/install` (and the AI
 * console's create). WordPress strips every character outside letters, digits,
 * spaces and `_ . @ -` from a login (`sanitize_user()` strict), trims and joins its
 * spaces, and creates no user whose login leaves an empty nicename, so such a
 * login is refused before anything is queued.
 */
final class InstallAdminUsernameTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function body(string $username): array
    {
        return ['service_id' => 1, 'domain_id' => 2, 'install_method' => 'advanced', 'admin_username' => $username];
    }

    #[DataProvider('refusedLogins')]
    public function test_a_login_wordpress_would_change_is_refused(string $username): void
    {
        $validator = Validator::make(self::body($username), (new InstallWordPressRequest)->rules());

        $this->assertTrue($validator->fails());
        $this->assertSame([WordPressInstallService::TEMPLATE_ADMIN_USER_REFUSED], $validator->errors()->get('admin_username'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedLogins(): array
    {
        return [
            'a script tag (no login is left)' => ['<script>alert(2)</script>'],
            'SQL-looking' => ["' OR 1=1 --"],
            'an emoji' => ['huntadmin🔥'],
            'an accented letter' => ['józef'],
            'dots only (an empty nicename)' => ['...'],
            'punctuation only' => ['@.-'],
            'a run of spaces WordPress joins' => ['shop  owner'],
            'a space WordPress trims' => [' admin'],
        ];
    }

    #[DataProvider('keptLogins')]
    public function test_a_login_wordpress_keeps_as_typed_is_accepted(string $username): void
    {
        $validator = Validator::make(self::body($username), (new InstallWordPressRequest)->rules());

        $this->assertSame([], $validator->errors()->get('admin_username'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keptLogins(): array
    {
        return [
            'plain' => ['admin'],
            'one character' => ['a'],
            'a space' => ['hunt admin'],
            'every allowed sign' => ['shop owner.1@x-y_z'],
            'an underscore is a nicename' => ['_'],
        ];
    }
}
