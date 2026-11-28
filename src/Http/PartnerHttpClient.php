<?php

declare(strict_types=1);

namespace Signalbox\Http;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The client a partner is called with: inject it as `HttpClientInterface $<partner>Client`, or pass it
 * to an SDK through `new Psr18Client($client)`.
 */
final class PartnerHttpClient implements HttpClientInterface, ResetInterface
{
    public function __construct(
        private HttpClientInterface $transport,
        private readonly string $partner,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return new PartnerResponse($this->transport->request($method, $url, $options), $this->partner, $method, $url);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return PartnerResponse::stream($this->transport, $responses instanceof ResponseInterface ? [$responses] : $responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->transport = $this->transport->withOptions($options);

        return $clone;
    }

    public function reset(): void
    {
        if ($this->transport instanceof ResetInterface) {
            $this->transport->reset();
        }
    }

    public function partner(): string
    {
        return $this->partner;
    }
}
