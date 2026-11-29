<?php

declare(strict_types=1);

namespace Signalbox\Http;

use Psr\Container\ContainerInterface;
use Signalbox\Auth\TokenManager;

/**
 * The configured partners, for the screens and health checks: their settings without the secrets,
 * their client and their token manager.
 *
 * @internal
 */
final readonly class PartnerRegistry
{
    /**
     * @param array<string, array{base_uri: string, timeout: float|null, auth_type: string, expires_at: string|null, bodies: string, request_id_header: string|null, health_path: string|null, message_paths: list<string>, code_paths: list<string>, renew_before: int}> $partners
     */
    public function __construct(
        private array $partners,
        private ContainerInterface $clients,
        private PartnerClientFactory $factory,
    ) {
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->partners);
    }

    public function has(string $name): bool
    {
        return isset($this->partners[$name]);
    }

    /**
     * @return array{base_uri: string, timeout: float|null, auth_type: string, expires_at: string|null, bodies: string, request_id_header: string|null, health_path: string|null, message_paths: list<string>, code_paths: list<string>, renew_before: int}
     */
    public function settings(string $name): array
    {
        return $this->partners[$name] ?? throw new \OutOfBoundsException(\sprintf('No partner "%s".', $name));
    }

    public function client(string $name): PartnerHttpClient
    {
        $client = $this->clients->get($name);

        return $client instanceof PartnerHttpClient ? $client : throw new \OutOfBoundsException(\sprintf('No partner "%s".', $name));
    }

    /**
     * The partner's token manager, when it uses tokens.
     */
    public function tokens(string $name): ?TokenManager
    {
        $this->client($name);

        return $this->factory->tokens($name);
    }
}
