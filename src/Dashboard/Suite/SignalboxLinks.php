<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Signalbox\Log\Problems;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Link\LinkActivity;
use Switchyard\Contracts\Link\LinkActivityProviderInterface;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;
use Switchyard\Contracts\Link\LinkProviderInterface;

/**
 * Signalbox's links (links.md, section 3): each client sends to its partner (or to the end its "target" names,
 * such as another product's API), each file channel to its partner. What it saw: every send of the last
 * window, and, from the cause recorded with each one, what called the client or the channel (the switchyard
 * kit counts a run on its workflow or job).
 *
 * @internal
 */
final readonly class SignalboxLinks implements LinkProviderInterface, LinkActivityProviderInterface
{
    public const string PRODUCT = 'signalbox';

    /**
     * @param array<string, array{partner: string, target: ?string}> $clients by client name
     * @param array<string, string>                                  $files   partner key by file channel name
     */
    public function __construct(
        private array $clients,
        private array $files,
        private ?Connection $connection = null,
        private ?LoggerInterface $logger = null,
        private readonly Tables $tables = new Tables(),
    ) {
    }

    public function links(): iterable
    {
        foreach ($this->clients as $name => $client) {
            yield new Link(self::client($name), $this->target($client), LinkKind::Sends, self::PRODUCT);
        }
        foreach ($this->files as $name => $partner) {
            yield new Link(self::channel($name), LinkEnd::partner($partner), LinkKind::Sends, self::PRODUCT);
        }
    }

    public function activity(\DateTimeImmutable $since): iterable
    {
        if (null === $this->connection) {
            return;
        }

        try {
            $rows = $this->connection->fetchAllAssociative(
                // By the declared end a send's cause belongs to when its product named one (a workflow, not each of its
                // runs), by the cause itself otherwise.
                'SELECT channel, partner, COALESCE(origin, cause) AS cause, COUNT(*) AS n, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failed, MAX(sent_at) AS last_at, MAX(CASE WHEN category IS NULL THEN NULL ELSE sent_at END) AS last_failed_at FROM '.$this->tables->send." WHERE sent_at >= ? AND channel IN ('http', 'file') GROUP BY channel, partner, COALESCE(origin, cause)",
                [Problems::time($since)],
            );
        } catch (\Throwable $exception) {
            $this->logger?->warning('Signalbox could not read its sends for the suite\'s links: {message}', ['message' => $exception->getMessage()]);

            return;
        }

        $sends = [];
        foreach ($rows as $row) {
            $name = \is_string($row['partner']) ? $row['partner'] : '';
            $from = match (true) {
                'http' === $row['channel'] && isset($this->clients[$name]) => self::client($name),
                'file' === $row['channel'] && isset($this->files[$name]) => self::channel($name),
                default => null,
            };
            if (null === $from) {
                continue;
            }
            $count = is_numeric($row['n']) ? (int) $row['n'] : 0;
            $failed = is_numeric($row['failed']) ? (int) $row['failed'] : 0;
            $lastAt = self::time($row['last_at']);
            $lastFailedAt = self::time($row['last_failed_at']);

            $to = 'http' === $row['channel'] ? $this->target($this->clients[$name]) : LinkEnd::partner($this->files[$name]);
            $key = $from.'|'.$to;
            $sends[$key] = isset($sends[$key])
                ? [$from, $to, $sends[$key][2] + $count, $sends[$key][3] + $failed, max($sends[$key][4], $lastAt), max($sends[$key][5], $lastFailedAt)]
                : [$from, $to, $count, $failed, $lastAt, $lastFailedAt];

            $cause = self::cause($row['cause']);
            if (null !== $cause) {
                yield new LinkActivity(new Link($cause, $from, LinkKind::Calls, self::PRODUCT), $count, $failed, $lastAt, $lastFailedAt);
            }
        }

        foreach ($sends as [$from, $to, $count, $failed, $lastAt, $lastFailedAt]) {
            yield new LinkActivity(new Link($from, $to, LinkKind::Sends, self::PRODUCT), $count, $failed, $lastAt, $lastFailedAt);
        }
    }

    public static function client(string $name): LinkEnd
    {
        return LinkEnd::fromString('signalbox:client:'.$name);
    }

    public static function channel(string $name): LinkEnd
    {
        return LinkEnd::fromString('signalbox:channel:'.$name);
    }

    /**
     * @param array{partner: string, target: ?string} $client
     */
    private function target(array $client): LinkEnd
    {
        return null === $client['target'] ? LinkEnd::partner($client['partner']) : LinkEnd::fromString($client['target']);
    }

    /**
     * What made a send, as an end: an object of another product ("fluxx:step:…"), not one of Signalbox's own
     * (its token renewals).
     */
    private static function cause(mixed $cause): ?LinkEnd
    {
        if (!\is_string($cause) || str_starts_with($cause, self::PRODUCT.':') || 3 !== \count(explode(':', $cause, 3))) {
            return null;
        }

        try {
            return LinkEnd::fromString($cause);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function time(mixed $time): ?\DateTimeImmutable
    {
        return Problems::parse($time);
    }
}
