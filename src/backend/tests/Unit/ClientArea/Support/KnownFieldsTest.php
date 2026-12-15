<?php

namespace Tests\Unit\ClientArea\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Http\Requests\KnownFields;
use Tests\TestCase;

/**
 * {@see KnownFields}: a field no rule names is refused, at the top and inside
 * the objects and list items whose fields the rules name; an object the rules
 * take as a whole keeps what it holds.
 */
final class KnownFieldsTest extends TestCase
{
    private const array RULES = [
        'name' => ['required', 'string'],
        'permissions' => ['nullable', 'array'],
        'permissions.*' => ['string'],
        'users' => ['array'],
        'users.*.email' => ['required', 'email'],
        'users.*.role' => ['required', 'string'],
        'config' => ['sometimes', 'array'],
    ];

    public function test_the_fields_the_rules_name_pass_as_before(): void
    {
        $body = [
            'name' => 'CI',
            'permissions' => ['GET /labels'],
            'users' => [['email' => 'a@example.com', 'role' => 'admin']],
            'config' => ['anything' => ['goes' => true]],
            '_method' => 'PUT',
        ];

        $validated = KnownFields::validate(Request::create('/x', 'POST', $body), self::RULES);
        ksort($validated);

        $this->assertSame(
            ['config' => ['anything' => ['goes' => true]], 'name' => 'CI', 'permissions' => ['GET /labels'], 'users' => [['email' => 'a@example.com', 'role' => 'admin']]],
            $validated,
        );
    }

    public function test_every_unknown_field_is_named_with_the_others_failing_rules(): void
    {
        $body = [
            'commands' => ['project_list'],
            'users' => [['email' => 'a@example.com', 'role' => 'admin', 'privileges' => ['x']]],
        ];

        try {
            KnownFields::validate(Request::create('/x', 'POST', $body), self::RULES);
            $this->fail('An unknown field was taken.');
        } catch (ValidationException $e) {
            $this->assertSame([
                'name' => ['The name field is required.'],
                'commands' => ['`commands` is not a field of this request; it takes: name, permissions, users, config.'],
                'users.0.privileges' => ['`users.0.privileges` is not a field of this request; it takes: email, role.'],
            ], $e->errors());
        }
    }

    /**
     * Over its `max:`, a list is one refusal and no item rule runs: the `.*`
     * rules (and `distinct`) on a huge list would hold a PHP worker for long.
     */
    public function test_a_list_over_its_max_is_refused_before_any_item_is_checked(): void
    {
        $checked = 0;
        $rules = [
            'name' => ['required', 'string'],
            'permissions' => ['nullable', 'array', 'max:3'],
            'permissions.*' => ['string', 'distinct', static function () use (&$checked): void {
                $checked++;
            }],
        ];

        try {
            KnownFields::validate(Request::create('/x', 'POST', ['name' => 'CI', 'permissions' => ['a', 'a', 'a', 'a']]), $rules);
            $this->fail('An oversized list was taken.');
        } catch (ValidationException $e) {
            $this->assertSame(['permissions' => ['The permissions field must not have more than 3 items.']], $e->errors());
        }
        $this->assertSame(0, $checked);

        // At its max the list is checked item by item.
        $this->assertSame(['a', 'b', 'c'], KnownFields::validate(Request::create('/x', 'POST', ['name' => 'CI', 'permissions' => ['a', 'b', 'c']]), $rules)['permissions']);
        $this->assertSame(3, $checked);
    }

    public function test_a_query_field_counts_as_the_body_does(): void
    {
        $this->expectException(ValidationException::class);

        KnownFields::validate(Request::create('/x?permision=GET', 'POST', ['name' => 'CI']), self::RULES);
    }
}
