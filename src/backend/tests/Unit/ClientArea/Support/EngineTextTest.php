<?php

namespace Tests\Unit\ClientArea\Support;

use PanelAlpha\ClientArea\Support\EngineText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see EngineText::friendly()} turns the known Engine and PHP refusal
 * texts into one plain sentence. A known code decides first; a message pattern
 * is the fallback. Ordinary texts stay untouched.
 */
class EngineTextTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function friendlyTexts(): array
    {
        return [
            'push while the staging copy is pending' => [
                "Project 'site1' is pending.", [], EngineText::STILL_PREPARING,
            ],
            'pending project code with an unrelated message' => [
                'Something else.', ['project_pending'], EngineText::STILL_PREPARING,
            ],
            'pending target code with an unrelated message' => [
                'Something else.', ['target_pending'], EngineText::STILL_PREPARING,
            ],
            'refused key code with a stderr the pattern does not know' => [
                'fatal: could not read from remote repository.', ['git_ssh_key_refused'], EngineText::SSH_KEY_REFUSED,
            ],
            'write into a suspended project' => [
                "Project 'site1' is suspended: its files, settings and git cannot be changed until it is unsuspended.", ['project_suspended'], EngineText::PROJECT_SUSPENDED,
            ],
            'name still being deleted' => [
                "Project 'site1' is being deleted. Wait for it to finish.", ['project_busy'], EngineText::SAFE_REFUSAL,
            ],
            'busy with a task' => [
                "Project 'site1' is running task 12. Wait for it to finish.", ['project_busy_task'], EngineText::SAFE_REFUSAL,
            ],
            'deploy key not created' => [
                'The engine could not create a deploy key: ssh-keygen failed on this server.', ['deploy_key_keygen_failed'], EngineText::DEPLOY_KEY_FAILED,
            ],
            'read-only backup store' => [
                "Backup container 'mirror-of-7' is read-only.", ['backup_container_read_only'], EngineText::READ_ONLY_STORE,
            ],
            'default backup store kept writable' => [
                'The default backup container cannot be read-only.', ['container_is_default'], EngineText::DEFAULT_STORE_STAYS_WRITABLE,
            ],
            'refused key, full Engine text' => [
                "git@github.com: Permission denied (publickey).\r\nfatal: Could not read from remote repository. The repository does not accept this project's deploy key: add its public half (POST /projects/site1/git/deploy-key).",
                [],
                EngineText::SSH_KEY_REFUSED,
            ],
            'refused key by stderr alone' => [
                'git@github.com: Permission denied (publickey).', [], EngineText::SSH_KEY_REFUSED,
            ],
            'shared zone certificate, full Engine text' => [
                'Could not obtain a certificate for shop.panelalpha.online: shop.panelalpha.online is under panelalpha.online, a zone every engine in the fleet issues under and shares one 50-certificate weekly limit on. Set shared_zone_issuance to obtain one anyway, or give the project a domain you own',
                [],
                EngineText::SHARED_ZONE_REFUSED,
            ],
            'shared zone setting named alone' => [
                'Set shared_zone_issuance to obtain one anyway.', [], EngineText::SHARED_ZONE_REFUSED,
            ],
            'PHP undefined method' => [
                'Call to undefined method WP_Migration::run()', [], EngineText::INTERNAL_ERROR_DETAIL,
            ],
            'PHP member function on null' => [
                'Call to a member function get() on null', [], EngineText::INTERNAL_ERROR_DETAIL,
            ],
            'PHP fatal error line' => [
                'PHP Fatal error:  Uncaught Error: boom', [], EngineText::INTERNAL_ERROR_DETAIL,
            ],
            'PHP fatal error in a plugin keeps its name' => [
                'PHP Fatal error:  Uncaught Error: boom in /var/www/html/wp-content/plugins/my-plugin/main.php:12',
                [],
                'The plugin "my-plugin" caused an error. Fix or remove it, then try again.',
            ],
            'PHP parse error in a theme keeps its name' => [
                'PHP Parse error:  syntax error in /var/www/html/wp-content/themes/my-theme/functions.php on line 3',
                [],
                'The theme "my-theme" caused an error. Fix or remove it, then try again.',
            ],
            'plugin only in the stack trace gives the generic text' => [
                "PHP Fatal error:  Uncaught Error: Call to a member function run() on null in /var/www/core/Runner.php:9\nStack trace:\n#0 /var/www/html/wp-content/plugins/other-plugin/hook.php(4): Runner->go()\n#1 {main}",
                [],
                EngineText::INTERNAL_ERROR_DETAIL,
            ],
            'plugin only in a stack frame of an install error' => [
                "Installation of shop failed: Call to undefined method Foo::bar()\n#0 /var/www/html/wp-content/plugins/shop/shop.php(3): x()",
                [],
                EngineText::INTERNAL_ERROR_DETAIL,
            ],
            'uncaught type error' => [
                'Uncaught TypeError: x', [], EngineText::INTERNAL_ERROR_DETAIL,
            ],
            'stack trace text' => [
                'Failed at step 3. Stack trace: #0 index.php', [], EngineText::INTERNAL_ERROR_DETAIL,
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function untouchedTexts(): array
    {
        return [
            'source plugin text' => ['The source plugin stopped answering.', []],
            'dirty checkout' => ['Checkout is dirty.', []],
            'pending text that is not anchored' => ["Project 'site1' is pending a review.", []],
            'file name without a line number' => ['Could not read wp-config.php: permission denied', []],
            'customer theme error with a file and line' => ['Fatal error in functions.php on line 12', []],
            'source file with a line number, no PHP marker' => ['Problem in /var/www/x.php:12', []],
            'unknown code and no pattern' => ['Something ordinary happened.', ['some_other_code']],
            'PHP warning beside the real cause' => ['Could not create directory. PHP Warning:  Undefined variable $x', []],
            'empty text' => ['', []],
        ];
    }

    #[DataProvider('friendlyTexts')]
    public function test_a_known_refusal_reads_one_friendly_sentence(string $message, array $codes, string $expected): void
    {
        $this->assertSame($expected, EngineText::friendly($message, $codes));
    }

    #[DataProvider('untouchedTexts')]
    public function test_an_ordinary_text_is_left_for_the_caller(string $message, array $codes): void
    {
        $this->assertNull(EngineText::friendly($message, $codes));
    }

    public function test_a_php_warning_does_not_replace_the_real_cause(): void
    {
        $text = 'Could not create directory "uploads". PHP Warning:  Undefined variable $x in wp-content/plugins/x/a.php';

        $this->assertNull(EngineText::friendly($text));
        $this->assertSame($text, EngineText::present($text));
    }

    public function test_a_known_code_decides_before_the_message(): void
    {
        $this->assertSame(
            EngineText::STILL_PREPARING,
            EngineText::friendly('Permission denied (publickey)', ['project_pending']),
        );
    }

    public function test_the_friendly_sentences_are_not_matched_again(): void
    {
        foreach ([
            EngineText::STILL_PREPARING,
            EngineText::SSH_KEY_REFUSED,
            EngineText::SHARED_ZONE_REFUSED,
            EngineText::INTERNAL_ERROR_DETAIL,
            'The plugin "my-plugin" caused an error. Fix or remove it, then try again.',
        ] as $sentence) {
            $this->assertNull(EngineText::friendly($sentence), $sentence);
        }
    }

    public function test_a_refused_web_server_configuration_keeps_nginx_line_without_its_paths(): void
    {
        $this->assertSame(
            EngineText::WEBSERVER_REJECTED.': unknown directive "proxy_passs" in [path]:12',
            EngineText::webserverRejected('The webserver refused the configuration this change renders (`nginx -t` failed), so it was not put in place. nginx said: unknown directive "proxy_passs" in /opt/panelalpha/shared-hosting/webserver-config/nginx-proxy/vhosts/shop.example.com.conf:12'),
        );
        $this->assertSame(
            EngineText::WEBSERVER_REJECTED.', so the change was not applied.',
            EngineText::webserverRejected('The webserver refused its new configuration (`nginx -t` failed), so it was not reloaded. What nginx said is in the engine log.'),
        );
    }

    /**
     * The disk guard's and the dump's sentences, as the Engine words them,
     * read with no placeholder (such as `[path]`) where the path was.
     *
     * @return array<string, array{string, string}>
     */
    public static function sentencesWithAPath(): array
    {
        return [
            // Engine: core/app/System/Project/Dind/HostDiskGuard.php:63-70
            'the deploy refused for the host disk' => [
                'Deploy refused before it started: the engine host has 348M free on /var/lib/docker, below the 3G a deploy needs (DEPLOY_HOST_MIN_FREE). Free disk on the host and deploy again; pruning the base images no project has used recently frees the most.',
                'Deploy refused before it started: the engine host has 348M free, below the 3G a deploy needs (DEPLOY_HOST_MIN_FREE). Free disk on the host and deploy again; pruning the base images no project has used recently frees the most.',
            ],
            // Engine: core/app/System/Project/Dind/StepDiskLimit.php:74
            'a build step short of host disk' => [
                'the engine host has less than 3G free on /var/lib/docker (DEPLOY_HOST_MIN_FREE)',
                'the engine host has less than 3G free (DEPLOY_HOST_MIN_FREE)',
            ],
            // Engine: core/app/System/Services/Mysql.php:78 (the dump's stderr after `mysqldump failed`)
            'a dump while the database service restarts' => [
                'mysqldump failed: mariadb-dump: Got error: 2002: "Can\'t connect to local server through socket \'/run/mysqld/mysqld.sock\' (2)" when trying to connect',
                'mysqldump failed: mariadb-dump: Got error: 2002: "Can\'t connect to local server (2)" when trying to connect',
            ],
        ];
    }

    #[DataProvider('sentencesWithAPath')]
    public function test_a_path_in_these_sentences_goes_with_its_words_not_into_a_placeholder(string $message, string $expected): void
    {
        $this->assertSame($expected, EngineText::redact($message));
        $this->assertStringNotContainsString(EngineText::REDACTED_PATH, EngineText::redact($message));
    }
}
