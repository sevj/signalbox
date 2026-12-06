<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Home;

use Switchyard\Ui\Chart\DayPulse;

/**
 * Signalbox's day, as its home page tells it: a verdict (something fails with a partner, all goes out, or no partner
 * is declared), the sends of the day hour by hour, what needs someone and what goes on.
 *
 * @internal
 */
final readonly class HomeStatusView
{
    public const string FAILING = 'failing';
    public const string CALM = 'calm';
    public const string EMPTY = 'empty';

    /** The lines a list shows before its link to the full screen. */
    public const int LINES = 5;

    /**
     * @param list<HomeProblemView> $problems
     * @param list<HomeRowView>     $rows
     */
    private function __construct(
        private string $state,
        private array $problems,
        private DayPulse $pulse,
        private int $awaiting,
        private array $rows,
    ) {
    }

    /**
     * @param list<HomeProblemView> $problems in any order: they are sorted here, oldest first
     * @param int                   $awaiting the sends of the day whose partner's answer is still in progress
     * @param bool                  $partners whether any partner is declared
     * @param list<HomeRowView>     $rows     the sends waiting for an answer, then the latest
     */
    public static function of(array $problems, DayPulse $pulse, int $awaiting, bool $partners, array $rows): self
    {
        usort($problems, static fn (HomeProblemView $a, HomeProblemView $b): int => $a->at() <=> $b->at());

        $state = match (true) {
            [] !== $problems => self::FAILING,
            !$partners => self::EMPTY,
            default => self::CALM,
        };

        return new self($state, $problems, $pulse, $awaiting, \array_slice($rows, 0, self::LINES));
    }

    public function state(): string
    {
        return $this->state;
    }

    /**
     * @return list<HomeProblemView>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    /**
     * The problems the page lists, the oldest first.
     *
     * @return list<HomeProblemView>
     */
    public function shownProblems(): array
    {
        return \array_slice($this->problems, 0, self::LINES);
    }

    /** When the first problem began. */
    public function failingSince(): ?\DateTimeImmutable
    {
        return ($this->problems[0] ?? null)?->at();
    }

    /** The screen the list leads to: the one that lists the oldest problem. */
    public function screen(): ?string
    {
        return ($this->problems[0] ?? null)?->screen();
    }

    public function pulse(): DayPulse
    {
        return $this->pulse;
    }

    public function awaiting(): int
    {
        return $this->awaiting;
    }

    /**
     * Sends that failed today while no problem is open any more: the partner answered again since.
     */
    public function recoveredToday(): int
    {
        return [] === $this->problems ? $this->pulse->failures() : 0;
    }

    /**
     * @return list<HomeRowView>
     */
    public function rows(): array
    {
        return $this->rows;
    }
}
