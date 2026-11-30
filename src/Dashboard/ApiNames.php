<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Switchyard\Kit\Partner\PartnerDirectory;

/**
 * What a client calls, named for people: the suite's partner ("Loopline CRM", with its page), another product's
 * API ("wholesale", Tollbooth's) or a host system, rather than the client's technical key.
 *
 * @internal
 *
 * @phpstan-type ApiName array{title: string, kind: 'partner'|'product'|'system', partner: string|null, product: string|null}
 */
final readonly class ApiNames
{
    /**
     * @param array<string, array{partner: string, target: string|null}> $clients by client name: its partner key and its target
     */
    public function __construct(
        private array $clients,
        private ?PartnerDirectory $partners = null,
    ) {
    }

    /**
     * @return ApiName
     */
    public function of(string $client): array
    {
        $target = $this->clients[$client]['target'] ?? null;
        if (null !== $target) {
            $parts = explode(':', $target, 3);
            if (3 === \count($parts)) {
                return ['title' => $parts[2], 'kind' => 'product', 'partner' => null, 'product' => $parts[0]];
            }

            return ['title' => $parts[1] ?? $target, 'kind' => 'system', 'partner' => null, 'product' => null];
        }

        $key = $this->clients[$client]['partner'] ?? $client;
        $title = $key;
        if (null !== $this->partners && $this->partners->has($key)) {
            $title = $this->partners->identity($key)->name;
        }

        return ['title' => $title, 'kind' => 'partner', 'partner' => $key, 'product' => null];
    }
}
