<?php

declare(strict_types=1);

namespace Signalbox\Http;

use Signalbox\Error\Category;
use Signalbox\Error\PartnerAskedToWait;
use Signalbox\Error\PartnerBusy;
use Signalbox\Error\PartnerCallFailed;
use Signalbox\Error\PartnerClientFailed;
use Signalbox\Error\PartnerRedirectionFailed;
use Signalbox\Error\PartnerServerFailed;
use Signalbox\Error\PartnerTransportFailed;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A partner's response: the same as Symfony's, except that its failures are thrown as
 * PartnerCallFailed, with the partner's message.
 *
 * @internal
 */
final class PartnerResponse implements ResponseInterface
{
    public function __construct(
        private readonly ResponseInterface $response,
        private readonly string $partner,
        private readonly string $method,
        private readonly string $url,
    ) {
    }

    public function getStatusCode(): int
    {
        try {
            return $this->response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw $this->failure($e);
        }
    }

    public function getHeaders(bool $throw = true): array
    {
        try {
            return $this->response->getHeaders($throw);
        } catch (HttpExceptionInterface|TransportExceptionInterface $e) {
            throw $this->failure($e);
        }
    }

    public function getContent(bool $throw = true): string
    {
        try {
            return $this->response->getContent($throw);
        } catch (HttpExceptionInterface|TransportExceptionInterface $e) {
            throw $this->failure($e);
        }
    }

    /**
     * @return array<mixed>
     */
    public function toArray(bool $throw = true): array
    {
        try {
            return $this->response->toArray($throw);
        } catch (HttpExceptionInterface|TransportExceptionInterface $e) {
            throw $this->failure($e);
        }
    }

    public function cancel(): void
    {
        $this->response->cancel();
    }

    public function getInfo(?string $type = null): mixed
    {
        return $this->response->getInfo($type);
    }

    /**
     * Streams partner responses, yielding them as the wrappers the caller holds.
     *
     * @param iterable<ResponseInterface> $responses
     */
    public static function stream(HttpClientInterface $client, iterable $responses, ?float $timeout): ResponseStream
    {
        return new ResponseStream(self::generate($client, $responses, $timeout));
    }

    /**
     * @param iterable<ResponseInterface> $responses
     *
     * @return \Generator<ResponseInterface, ChunkInterface>
     */
    private static function generate(HttpClientInterface $client, iterable $responses, ?float $timeout): \Generator
    {
        /** @var \SplObjectStorage<ResponseInterface, self> $map */
        $map = new \SplObjectStorage();
        $inner = [];
        foreach ($responses as $response) {
            if (!$response instanceof self) {
                throw new \TypeError(\sprintf('A partner client can only stream its own responses, "%s" given.', get_debug_type($response)));
            }
            $map[$response->response] = $response;
            $inner[] = $response->response;
        }

        foreach ($client->stream($inner, $timeout) as $response => $chunk) {
            yield $map[$response] => $chunk;
        }
    }

    private function failure(\Throwable $e): PartnerCallFailed
    {
        if ($e instanceof PartnerCallFailed) {
            return $e;
        }

        $info = $this->response->getInfo('signalbox');
        if (!\is_array($info) && $e instanceof HttpExceptionInterface) {
            // getHeaders() threw before the body was read: read it, so the partner's message is known.
            try {
                $this->response->getContent(false);
            } catch (TransportExceptionInterface) {
            }
            $info = $this->response->getInfo('signalbox');
        }
        $info = \is_array($info) ? $info : [];

        $status = $this->response->getInfo('http_code');
        $status = \is_int($status) && $status > 0 ? $status : null;
        $category = \is_string($info['category'] ?? null) ? Category::tryFrom($info['category']) : null;
        $category ??= $e instanceof TransportExceptionInterface || null === $status ? Category::Network : (Category::fromStatus($status) ?? Category::UnexpectedResponse);
        $message = \is_string($info['message'] ?? null) ? $info['message'] : ($e instanceof TransportException ? $e->getMessage() : null);
        $code = \is_string($info['code'] ?? null) ? $info['code'] : null;
        $attempts = \is_int($info['attempts'] ?? null) ? $info['attempts'] : 1;
        $sendId = \is_string($info['send_id'] ?? null) ? $info['send_id'] : null;

        $url = $this->response->getInfo('url');
        $url = \is_string($url) && '' !== $url ? $url : $this->url;

        $args = [$this->partner, $category, $this->method, $url, $status, $message, $code, $attempts, $sendId, $e];

        // The partner said when to come back: the caller waits until then instead of retrying.
        $retryAt = \is_string($info['retry_at'] ?? null) ? new \DateTimeImmutable($info['retry_at']) : null;
        if (null !== $retryAt && $e instanceof HttpExceptionInterface && \in_array($status, [429, 503], true)) {
            $reason = \sprintf('%s asked to wait', $this->partner);

            return (429 === $status ? new PartnerAskedToWait(...$args) : new PartnerBusy(...$args))->withResponse($this)->waitUntil($retryAt, $reason);
        }

        return match (true) {
            !$e instanceof HttpExceptionInterface || null === $status => new PartnerTransportFailed(...$args),
            $status >= 500 => (new PartnerServerFailed(...$args))->withResponse($this),
            $status >= 400 => (new PartnerClientFailed(...$args))->withResponse($this),
            default => (new PartnerRedirectionFailed(...$args))->withResponse($this),
        };
    }
}
