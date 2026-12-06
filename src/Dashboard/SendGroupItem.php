<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

/**
 * A request of a group, or a cause of a group by request: its sends and the answers they got.
 *
 * @internal
 */
final class SendGroupItem
{
    public int $calls = 0;
    public int $failed = 0;
    public int $held = 0;
    /** @var array<string, array{label: string, count: int, tone: string}> the most frequent first once finished */
    public array $answers = [];
    public ?string $error = null;
    /** The 95th percentile of the durations, picked by the database. */
    public ?int $p95 = null;

    public function __construct(
        public readonly ?string $work,
        public readonly ?string $cause,
        public readonly string $partner,
        public readonly string $method,
        public readonly string $endpoint,
        public \DateTimeImmutable $first,
    ) {
    }

    /**
     * @param string $answer the status, "held", or the category of a send that got no status
     */
    public function count(int $sends, string $answer, bool $held, bool $failed, \DateTimeImmutable $first): void
    {
        $this->calls += $sends;
        $this->held += $held ? $sends : 0;
        $this->failed += $failed ? $sends : 0;
        $this->first = min($this->first, $first);
        $this->answers[$answer] ??= ['label' => $answer, 'count' => 0, 'tone' => $held ? 'warning' : ($failed ? 'bad' : 'ok')];
        $this->answers[$answer]['count'] += $sends;
    }

    public function finish(): void
    {
        uasort($this->answers, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
    }
}
