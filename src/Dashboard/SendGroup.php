<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

/**
 * One group of the grouped sends page, filled while its rows are read.
 *
 * @internal
 */
final class SendGroup
{
    public int $calls = 0;
    public int $held = 0;
    public int $failed = 0;
    /** @var array<string, int> sends per partner, the most first once finished */
    public array $partners = [];
    public ?\DateTimeImmutable $first = null;
    /** @var array<array-key, SendGroupItem> by request or by cause; a list in the order they started once finished */
    public array $items = [];
    /** @var list<int> */
    public array $durations = [];
    public ?int $p95 = null;

    public function __construct(
        public readonly string $key,
        public readonly \DateTimeImmutable $last,
        public readonly ?string $work = null,
        public readonly ?string $partner = null,
        public readonly ?string $method = null,
        public readonly ?string $endpoint = null,
    ) {
    }

    public function ok(): int
    {
        return $this->calls - $this->held - $this->failed;
    }

    public function count(SendGroupItem $item, int $sends, bool $held, bool $failed, \DateTimeImmutable $first): void
    {
        $this->calls += $sends;
        $this->held += $held ? $sends : 0;
        $this->failed += $failed ? $sends : 0;
        $this->partners[$item->partner] = ($this->partners[$item->partner] ?? 0) + $sends;
        $this->first = null === $this->first ? $first : min($this->first, $first);
    }

    public function finish(): void
    {
        arsort($this->partners);
        $items = array_values($this->items);
        // In the order they started: a run's steps, as they ran.
        usort($items, static fn (SendGroupItem $a, SendGroupItem $b): int => $a->first <=> $b->first);
        foreach ($items as $item) {
            $item->finish();
        }
        $this->items = $items;
        $this->p95 = SendGroupItem::p95($this->durations);
        $this->durations = [];
    }
}
