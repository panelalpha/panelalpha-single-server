<?php

namespace PanelAlpha\EngineClient\Api;

use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * The Engine host firewall (ufw through the Engine's FIREWALL_PROVIDER).
 * A rule is `{id, scope, action, direction, protocol, port, source,
 * destination, comment, managed, editable, raw}` and its `id` changes when what
 * it matches changes.
 */
final class FirewallApi
{
    public function __construct(readonly EngineClient $engine) {}

    /**
     * Engine: FirewallController::status → `{data:{provider, enabled, version,
     * default_incoming, default_outgoing, error, refused_rules[]}}`.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return Payload::object($this->engine->get('firewall/status')->json('data'));
    }

    public function enable(): void
    {
        $this->engine->put('firewall/enable');
    }

    public function disable(): void
    {
        $this->engine->put('firewall/disable');
    }

    public function reload(): void
    {
        $this->engine->put('firewall/reload');
    }

    /**
     * The rules of one scope, in the order the firewall evaluates them: `host`
     * (the host's own ports, and the denies that also cover published ports)
     * or `published` (the ports Docker publishes).
     *
     * @return list<array<string, mixed>>
     */
    public function rules(string $scope = 'host'): array
    {
        $query = $scope === 'host' ? [] : ['scope' => $scope];

        return Payload::objects($this->engine->get('firewall/rules', $query)->json('data'));
    }

    /**
     * Add a rule (`$ruleId` null) or replace one, with the Engine's warnings:
     * a deny that also covers ports the Engine opened for itself.
     *
     * @param  array<string, mixed>  $rule  action, scope, direction, protocol, port, source, destination, comment, confirm
     * @return array{rule: array<string, mixed>, warnings: list<string>}
     */
    public function saveRule(?string $ruleId, array $rule): array
    {
        $response = $ruleId === null
            ? $this->engine->post('firewall/rules', $rule)
            : $this->engine->put('firewall/rules/'.rawurlencode($ruleId), $rule);

        return ['rule' => Payload::object($response->json('data')), 'warnings' => Payload::strings($response->json('warnings'))];
    }

    /**
     * Engine: FirewallController::trusted → the addresses every rule lets
     * through and fail2ban never bans: `[{id, address, comment}]`.
     *
     * @return list<array<string, mixed>>
     */
    public function trusted(): array
    {
        return Payload::objects($this->engine->get('firewall/trusted')->json('data'));
    }

    /**
     * @return array<string, mixed> the trusted address
     */
    public function trust(string $address, ?string $comment): array
    {
        $body = ['address' => $address];
        if ($comment !== null && $comment !== '') {
            $body['comment'] = $comment;
        }

        return Payload::object($this->engine->post('firewall/trusted', $body)->json('data'));
    }

    /**
     * @return array<string, mixed> the address no longer trusted
     */
    public function untrust(string $trustedId): array
    {
        return Payload::object($this->engine->delete('firewall/trusted/'.rawurlencode($trustedId))->json('data'));
    }

    /**
     * Engine: FirewallController::logs → what the firewall blocked and fail2ban
     * banned, newest first: `[{time, type, address, direction, protocol, port, jail}]`.
     *
     * @param  array{type?: string, address?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     */
    public function logs(array $filters = []): array
    {
        return Payload::objects($this->engine->get('firewall/logs', $filters)->json('data'));
    }

    /**
     * @param  array<string, mixed>  $rule  action, direction, protocol, port, source, destination, comment
     * @return array<string, mixed> the stored rule
     */
    public function addRule(array $rule): array
    {
        return Payload::object($this->engine->post('firewall/rules', $rule)->json('data'));
    }

    /**
     * A field sent as null is cleared; a field not sent keeps its value.
     *
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed> the rule with its (possibly new) id
     */
    public function updateRule(string $ruleId, array $rule): array
    {
        $ruleId = rawurlencode($ruleId);

        return Payload::object($this->engine->put("firewall/rules/{$ruleId}", $rule)->json('data'));
    }

    /**
     * @return array<string, mixed> the deleted rule
     */
    public function deleteRule(string $ruleId): array
    {
        $ruleId = rawurlencode($ruleId);

        return Payload::object($this->engine->delete("firewall/rules/{$ruleId}")->json('data'));
    }
}
