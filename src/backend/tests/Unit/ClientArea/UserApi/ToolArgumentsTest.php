<?php

namespace Tests\Unit\ClientArea\UserApi;

use PanelAlpha\ClientArea\UserApi\Tools\ToolArguments;
use PanelAlpha\ClientArea\UserApi\UserApiRefusal;
use PHPUnit\Framework\TestCase;

/**
 * {@see ToolArguments}: a tool's arguments held to its input schema, each
 * read as its type, every misfit named in one 422.
 */
final class ToolArgumentsTest extends TestCase
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'id' => ['type' => 'integer', 'minimum' => 1],
            'ratio' => ['type' => 'number', 'maximum' => 1],
            'force' => ['type' => 'boolean'],
            'mode' => ['type' => 'string', 'enum' => ['fast', 'safe']],
            'label' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 5],
            'limit' => ['type' => ['integer', 'null']],
            'args' => ['type' => 'array', 'items' => ['type' => 'string']],
            'env' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'options' => ['type' => 'object', 'properties' => ['depth' => ['type' => 'integer']], 'required' => ['depth'], 'additionalProperties' => false],
        ],
        'required' => ['name', 'id'],
    ];

    public function test_arguments_that_fit_come_back_as_their_types(): void
    {
        $this->assertSame(
            ['name' => 'alice', 'id' => 7, 'ratio' => 0.5, 'force' => true, 'mode' => 'safe', 'label' => 'abc', 'limit' => null, 'args' => ['plugin', 'list'], 'env' => ['A' => 'b'], 'options' => ['depth' => 2], 'not_declared' => 'kept'],
            ToolArguments::checked(self::SCHEMA, ['name' => 'alice', 'id' => 7, 'ratio' => 0.5, 'force' => true, 'mode' => 'safe', 'label' => 'abc', 'limit' => null, 'args' => ['plugin', 'list'], 'env' => ['A' => 'b'], 'options' => ['depth' => 2], 'not_declared' => 'kept'], 'demo'),
        );
    }

    public function test_a_change_names_every_argument_its_schema_does_not_declare(): void
    {
        try {
            ToolArguments::refuseUndeclared(self::SCHEMA, ['name' => 'alice', 'id' => 7, 'permision' => ['x'], 'projet' => 'a'], 'demo');
            $this->fail('An undeclared argument was taken.');
        } catch (UserApiRefusal $refusal) {
            $this->assertSame(422, $refusal->status);
            $this->assertSame('`permision`, `projet` are not arguments of demo; it takes: name, id, ratio, force, mode, label, limit, args, env, options.', $refusal->getMessage());
        }

        // Declared arguments only, or a schema that takes any other: nothing to refuse.
        ToolArguments::refuseUndeclared(self::SCHEMA, ['name' => 'alice', 'id' => 7], 'demo');
        ToolArguments::refuseUndeclared(['type' => 'object', 'properties' => [], 'additionalProperties' => true], ['anything' => 1], 'demo');
        ToolArguments::refuseUndeclared(['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['A' => 'b'], 'demo');
        $this->addToAssertionCount(3);
    }

    public function test_what_a_rest_request_cannot_type_is_read_as_the_schema_asks(): void
    {
        $this->assertSame(
            ['name' => '42', 'id' => 7, 'ratio' => 0.25, 'force' => false, 'options' => ['depth' => 3]],
            ToolArguments::checked(self::SCHEMA, ['name' => 42, 'id' => '7', 'ratio' => '0.25', 'force' => '0', 'options' => ['depth' => '3']], 'demo'),
        );
    }

    public function test_an_optional_null_the_schema_takes_no_null_for_is_left_out(): void
    {
        $this->assertSame(['name' => 'alice', 'id' => 1], ToolArguments::checked(self::SCHEMA, ['name' => 'alice', 'id' => 1, 'mode' => null, 'args' => null], 'demo'));
    }

    public function test_a_required_argument_whose_schema_takes_null_may_be_null(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['domain' => ['type' => ['string', 'null']], 'label' => ['type' => 'string']],
            'required' => ['domain', 'label'],
        ];

        $this->assertSame(['domain' => null, 'label' => 'a'], ToolArguments::checked($schema, ['domain' => null, 'label' => 'a'], 'demo'));

        // Left out, or null where the schema takes none, it is still missing.
        try {
            ToolArguments::checked($schema, ['label' => null], 'demo');
            $this->fail('A missing argument was taken.');
        } catch (UserApiRefusal $refusal) {
            $this->assertSame('Pass `domain` to call demo. Pass `label` to call demo.', $refusal->getMessage());
        }
    }

    public function test_every_misfit_is_named_in_one_refusal(): void
    {
        try {
            ToolArguments::checked(self::SCHEMA, [
                'id' => '0',
                'ratio' => 2,
                'force' => 'yes',
                'mode' => 'reckless',
                'label' => 'abcdef',
                'args' => ['plugin', ['list']],
                'env' => ['A' => ['b']],
                'options' => ['deep' => 1],
            ], 'demo');
            $this->fail('The arguments were taken.');
        } catch (UserApiRefusal $refusal) {
            $this->assertSame(422, $refusal->status);
            $this->assertSame(implode(' ', [
                "Pass the project's username as `name` to call demo.",
                '`id` must be at least 1.',
                '`ratio` must be at most 1.',
                '`force` must be true or false.',
                '`mode` must be one of: fast, safe.',
                '`label` must be at most 5 characters.',
                '`args[1]` must be a string.',
                '`env.A` must be a string.',
                'Pass `options.depth` to call demo.',
                '`options.deep` is not an argument here.',
            ]), $refusal->getMessage());
        }
    }

    public function test_a_value_of_the_wrong_kind_is_never_cast_into_shape(): void
    {
        foreach ([['id' => '7.5'], ['id' => 'seven'], ['id' => true], ['args' => 'plugin list'], ['args' => ['a' => 'b']], ['env' => 'A=b'], ['name' => ['alice']], ['name' => true]] as $wrong) {
            try {
                ToolArguments::checked(self::SCHEMA, ['name' => 'alice', 'id' => 1, ...$wrong], 'demo');
                $this->fail('Taken: '.json_encode($wrong));
            } catch (UserApiRefusal $refusal) {
                $this->assertSame(422, $refusal->status, (string) json_encode($wrong));
            }
        }
    }

    /**
     * A number for a string argument: an integer reads as its digits; a
     * fractional or out-of-range number is refused, never stored as PHP's text
     * of the float (`1.2345678901235E+19`).
     */
    public function test_a_fractional_or_huge_number_is_not_read_as_a_string(): void
    {
        $this->assertSame('42', ToolArguments::checked(self::SCHEMA, ['name' => 42, 'id' => 1], 'demo')['name']);

        foreach ([1.5, 1.2345678901234567E+19, -0.0] as $number) {
            try {
                ToolArguments::checked(self::SCHEMA, ['name' => $number, 'id' => 1], 'demo');
                $this->fail('Taken: '.var_export($number, true));
            } catch (UserApiRefusal $refusal) {
                $this->assertSame(422, $refusal->status);
                $this->assertSame('`name` must be a string.', $refusal->getMessage());
            }
        }
    }
}
