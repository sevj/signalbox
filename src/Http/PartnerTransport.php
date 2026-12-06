<?php

declare(strict_types=1);

namespace Signalbox\Http;

use Signalbox\Auth\AuthenticatorInterface;
use Signalbox\Context\CurrentCause;
use Signalbox\Context\SendContext;
use Signalbox\Error\Category;
use Signalbox\Error\ErrorExtractor;
use Signalbox\Error\PartnerQuotaReached;
use Signalbox\Error\PartnerTransportFailed;
use Signalbox\Limit\ClientLimits;
use Signalbox\Log\Redactor;
use Signalbox\Log\Send;
use Signalbox\Log\SendLogInterface;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The work done on every call to a partner, as the response streams in: adds the credentials and a
 * request id, replays the request once with a new token on a 401, and when the response completes
 * (read by the caller or not) classifies it, extracts the partner's message and logs it.
 *
 * @internal
 */
final class PartnerTransport implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    /** Error bodies are read up to this size to find the partner's message. */
    private const int CAPTURE = 65536;
    private const int EXCERPT = 16384;
    /** The error code of a send held back before it was sent. */
    public const string HELD = Send::HELD;

    /**
     * @param list<int> $expected statuses that are an answer like another (404: nothing there), not a failure
     */
    public function __construct(
        HttpClientInterface $client,
        private readonly string $partner,
        private readonly SendLogInterface $log,
        private readonly ErrorExtractor $errors,
        private readonly Redactor $redactor,
        private readonly ?AuthenticatorInterface $auth = null,
        private readonly string $bodies = 'none',
        private readonly ?string $requestIdHeader = 'X-Request-Id',
        private readonly ?SendContext $context = null,
        private readonly ?CurrentCause $cause = null,
        private readonly ?string $fixedCause = null,
        private readonly ?string $baseUri = null,
        private readonly ?ClientLimits $limits = null,
        private readonly array $expected = [],
    ) {
        $this->client = $client;
    }

    /**
     * The URL a relative one would reach: what a call that never left (no credentials) is logged with,
     * so it groups with the calls that did.
     */
    private function absolute(string $url): string
    {
        if (null === $this->baseUri || 1 === preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            return $url;
        }

        $base = parse_url($this->baseUri);
        $origin = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '').(isset($base['port']) ? ':'.$base['port'] : '');
        if (str_starts_with($url, '/')) {
            return $origin.$url;
        }
        $path = $base['path'] ?? '/';

        return $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$url;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $call = new Call($method, $url, hrtime(true));
        [$call->cause, $call->work, $call->origin] = null !== $this->fixedCause ? [$this->fixedCause, $this->fixedCause, null] : ($this->cause?->now() ?? [null, null, null]);
        $call->tags = $this->context?->current() ?? [];
        if (\array_key_exists('signalbox_tags', $options)) {
            $call->tags = [...$call->tags, ...SendContext::normalize(\is_array($options['signalbox_tags']) ? $options['signalbox_tags'] : [])];
            unset($options['signalbox_tags']);
        }

        if (null !== $this->requestIdHeader) {
            $call->requestId = Uuid::v4()->toRfc4122();
            $headers = \is_array($options['headers'] ?? null) ? $options['headers'] : [];
            $headers[$this->requestIdHeader] = $call->requestId;
            $options['headers'] = $headers;
        }

        // A limit reached, or a partner that asked to wait: the call is held, the partner is not called. Token
        // requests have their own cause and are never held: the call they serve was counted.
        $hold = null === $this->fixedCause ? $this->limits?->acquire($this->partner) : null;
        if (null !== $hold) {
            $sendId = $this->record($call, $this->absolute($url), null, Category::Quota, $hold->reason, self::HELD, null);

            throw (new PartnerQuotaReached($this->partner, Category::Quota, $method, $this->absolute($url), null, $hold->reason, self::HELD, 0, $sendId))->waitUntil($hold->retryAt, $hold->reason);
        }

        $sent = $options;
        if (null !== $this->auth) {
            try {
                $sent = $this->auth->authenticate($options);
            } catch (\Throwable $e) {
                // No credentials, no call: logged as an authentication failure of this call.
                $message = 'Credentials could not be obtained: '.$e->getMessage();
                $sendId = $this->record($call, $this->absolute($url), null, Category::Auth, $message, null, null);

                throw new PartnerTransportFailed($this->partner, Category::Auth, $method, $this->absolute($url), null, $message, null, 1, $sendId, $e);
            }
        }

        $replayable = $this->replayable($options);

        $passthru = function (ChunkInterface $chunk, AsyncContext $context) use ($call, $method, $url, $options, &$sent, $replayable): \Generator {
            if ($call->done) {
                yield $chunk;

                return;
            }

            try {
                // An error chunk throws from any of its methods, isTimeout() included.
                if ($chunk->isTimeout()) {
                    yield $chunk;

                    return;
                }

                if ($chunk->isFirst()) {
                    $status = $context->getStatusCode();

                    // Unchanged options: the call carried its own credentials, a new token would not help it.
                    if (401 === $status && null !== $this->auth && $sent !== $options && 1 === $call->attempts && $replayable && $this->auth->invalidate($sent)) {
                        try {
                            $renewed = $this->auth->authenticate($options);
                        } catch (\Throwable $e) {
                            $renewed = null;
                            $call->renewError = $e->getMessage();
                        }

                        if (null !== $renewed) {
                            // The 401 is dropped: the caller only sees the replayed response.
                            $call->attempts = 2;
                            $sent = $renewed;
                            $context->getResponse()->cancel();
                            $context->replaceRequest($method, $url, $renewed);

                            return;
                        }
                    }

                    $call->capture = 'all' === $this->bodies || $status >= 400;
                } elseif ($call->capture && !$chunk->isLast() && \strlen($call->body) < self::CAPTURE) {
                    $call->body .= $chunk->getContent();
                }

                if ($chunk->isLast()) {
                    $this->finish($call, $context, null);
                }
            } catch (TransportExceptionInterface $e) {
                $this->finish($call, $context, $e);

                throw $e;
            }

            yield $chunk;
        };

        return new AsyncResponse($this->client, $method, $url, $sent, $passthru);
    }

    private function finish(Call $call, AsyncContext $context, ?TransportExceptionInterface $error): void
    {
        $call->done = true;
        $url = \is_string($context->getInfo('url')) && '' !== $context->getInfo('url') ? $context->getInfo('url') : $this->absolute($call->url);

        $status = null;
        $message = null;
        $code = null;
        $retryAt = null;

        if (null !== $error) {
            $category = Category::Network;
            $message = $error->getMessage();
        } else {
            $status = $context->getStatusCode();
            $category = Category::fromStatus($status);
            // What the partner says of its own limits: a 429 or 503 with a time, or no call left.
            if (null !== $this->limits && null === $this->fixedCause) {
                $retryAt = $this->limits->learn($this->partner, $status, $context->getHeaders());
            }
            if (null !== $category) {
                $types = $context->getHeaders()['content-type'] ?? null;
                $type = \is_array($types) && \is_string($types[0] ?? null) ? $types[0] : null;
                ['message' => $message, 'code' => $code] = $this->errors->extract($call->body, $type);
                if (null !== $call->renewError) {
                    $message = (null !== $message ? $message.'; ' : '').'the token could not be renewed: '.$call->renewError;
                }
            }
        }

        $failure = \in_array($status, $this->expected, true) ? null : $category;

        $excerpt = match (true) {
            'all' === $this->bodies, 'failures' === $this->bodies && null !== $failure => '' !== $call->body ? $this->excerpt($call->body) : null,
            default => null,
        };

        // Logged as answered; the exception of a caller that reads it keeps the category and the message.
        $sendId = $this->record($call, $url, $status, $failure, null !== $failure ? $message : null, null !== $failure ? $code : null, $excerpt);
        $context->setInfo('signalbox', [
            'send_id' => $sendId,
            'partner' => $this->partner,
            'category' => $category?->value,
            'message' => $message,
            'code' => $code,
            'attempts' => $call->attempts,
            'retry_at' => $retryAt?->format(\DATE_ATOM),
        ]);
    }

    private function record(Call $call, string $url, ?int $status, ?Category $category, ?string $message, ?string $code, ?string $excerpt): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->log->record(new Send(
            id: $id,
            partner: $this->partner,
            channel: 'http',
            method: $call->method,
            url: $this->redactor->url($url),
            endpoint: $this->redactor->endpoint($url),
            status: $status,
            category: $category,
            errorCode: $code,
            errorMessage: $message,
            durationMs: (int) round((hrtime(true) - $call->startedAt) / 1e6),
            attempts: $call->attempts,
            requestId: $call->requestId,
            sentAt: new \DateTimeImmutable(),
            cause: $call->cause,
            tags: $call->tags,
            bodyExcerpt: $excerpt,
            work: $call->work,
            origin: $call->origin,
        ));

        return $id;
    }

    private function excerpt(string $body): string
    {
        $body = $this->redactor->body($body);

        return \strlen($body) > self::EXCERPT ? mb_strcut($body, 0, self::EXCERPT).'…' : $body;
    }

    /**
     * Only a body that can be sent again is replayed after a 401.
     *
     * @param array<string, mixed> $options
     */
    private function replayable(array $options): bool
    {
        $body = $options['body'] ?? '';

        return \is_string($body) || \is_array($body);
    }
}
