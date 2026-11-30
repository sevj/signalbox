<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Home;

/**
 * What Signalbox's home page says, in one sentence: something fails with a partner, all goes out, or no partner
 * is declared. A failure wins over the calm.
 *
 * @internal
 */
final readonly class HomeStatusView
{
    public const string FAILING = 'failing';
    public const string CALM = 'calm';
    public const string EMPTY = 'empty';

    /**
     * @param list<HomeProblemView>                                           $problems
     * @param array{id: string, partner: string, at: \DateTimeImmutable}|null $last
     */
    private function __construct(
        private string $state,
        private array $problems,
        private ?array $last,
    ) {
    }

    /**
     * @param list<HomeProblemView>                                           $problems in any order: they are sorted here, oldest first
     * @param array{id: string, partner: string, at: \DateTimeImmutable}|null $last     the last send that went through
     * @param bool                                                            $partners whether any partner is declared
     */
    public static function of(array $problems, ?array $last, bool $partners): self
    {
        usort($problems, static fn (HomeProblemView $a, HomeProblemView $b): int => $a->at() <=> $b->at());

        $state = match (true) {
            [] !== $problems => self::FAILING,
            !$partners => self::EMPTY,
            default => self::CALM,
        };

        return new self($state, $problems, $last);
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

    /** When the first problem began. */
    public function failingSince(): ?\DateTimeImmutable
    {
        return ($this->problems[0] ?? null)?->at();
    }

    /** The screen the one button leads to: the one that lists the oldest problem. */
    public function screen(): ?string
    {
        return ($this->problems[0] ?? null)?->screen();
    }

    /**
     * The last send that went through, for the calm sentence.
     *
     * @return array{id: string, partner: string, at: \DateTimeImmutable}|null
     */
    public function last(): ?array
    {
        return $this->last;
    }
}
