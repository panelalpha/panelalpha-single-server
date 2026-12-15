<?php

namespace Tests\Unit\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\DomainCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\FileMkdirTool;
use PanelAlpha\ClientArea\UserApi\Tools\MysqlDatabaseCreateTool;
use PanelAlpha\ClientArea\UserApi\Tools\MysqlUserCreateTool;
use PHPUnit\Framework\TestCase;

/**
 * A route tool's refusal names the argument the call sent, not the route's
 * field: `name` is the project in every tool, so `mysql_database_create
 * {"database": 123}` must not answer "The name field must be a string.".
 */
class RouteToolArgumentNamesTest extends TestCase
{
    /**
     * The 422 body of a Client Area route whose `name` field failed.
     *
     * @return array<string, mixed>
     */
    private static function nameRefused(): array
    {
        return [
            'message' => 'The name field must be a string. (and 1 more error)',
            'errors' => ['name' => ['The name field must be a string.', 'The name field format is invalid.']],
        ];
    }

    public function test_a_route_field_another_argument_fills_is_named_as_that_argument(): void
    {
        $data = self::nameRefused();

        $this->assertSame('The database field must be a string. (and 1 more error)', MysqlDatabaseCreateTool::inArgumentNames($data, $data['message']));
        $this->assertSame('The user field must be a string. (and 1 more error)', MysqlUserCreateTool::inArgumentNames($data, $data['message']));
        $this->assertSame('The directory field must be a string. (and 1 more error)', FileMkdirTool::inArgumentNames($data, $data['message']));
        $this->assertSame(
            'The selected database is invalid.',
            MysqlDatabaseCreateTool::inArgumentNames(['errors' => ['name' => ['The selected name is invalid.']]], 'The selected name is invalid.'),
        );
    }

    public function test_other_refusals_keep_their_words(): void
    {
        // An argument of the same name as the route field: nothing to rename.
        $domain = ['message' => 'The domain field must be a string.', 'errors' => ['domain' => ['The domain field must be a string.']]];
        $this->assertSame('The domain field must be a string.', DomainCreateTool::inArgumentNames($domain, $domain['message']));

        // A refusal that is no error of the renamed field.
        $this->assertSame(
            'Database name already exists.',
            MysqlDatabaseCreateTool::inArgumentNames(['message' => 'Database name already exists.'], 'Database name already exists.'),
        );
    }
}
