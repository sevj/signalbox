<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Signalbox\Dashboard\Access;
use Signalbox\Dashboard\CauseExtension;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Correlation\CausedFact;
use Switchyard\Contracts\Correlation\CausedFactsProviderInterface;
use Switchyard\Contracts\Correlation\ObjectSection;
use Switchyard\Contracts\Correlation\ObjectSectionProviderInterface;
use Switchyard\Contracts\Correlation\SectionCard;
use Switchyard\Contracts\Correlation\SectionCell;
use Switchyard\Contracts\Correlation\SectionColumn;
use Switchyard\Contracts\Correlation\SectionFact;
use Switchyard\Contracts\Correlation\SectionRow;
use Switchyard\Contracts\Correlation\SectionSeries;
use Switchyard\Contracts\Correlation\SectionTable;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\Tone;
use Switchyard\Kit\Correlation\CausedFactsBatchInterface;
use Switchyard\Ui\Twig\Format;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a unit of work of another product (a Fluxx run, a Tollbooth call, a Headway execution) caused in
 * Signalbox: a few facts for the suite's activity page, and the "Partner calls" section of its page. Read from
 * the unit of work recorded with each send, or its cause for the sends recorded before it was.
 *
 * @internal
 */
final readonly class SignalboxCausedWork implements CausedFactsProviderInterface, CausedFactsBatchInterface, ObjectSectionProviderInterface
{
    /** The sends read at most for the p95s and the series: the newest of a very long run. */
    private const int DETAILS = 20000;

    /** The widths of a series' points, in seconds, the narrowest that keeps a run under POINTS points. */
    private const array STEPS = [30, 60, 120, 300, 600, 1800, 3600, 7200, 21600, 86400];
    private const int POINTS = 48;

    public function __construct(
        private Connection $connection,
        private Access $access,
        private CauseExtension $causes,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Tables $tables = new Tables(),
    ) {
    }

    public function product(): string
    {
        return SignalboxLinks::PRODUCT;
    }

    public function factsFor(ObjectReference $work): array
    {
        return $this->factsForEach([$work])[(string) $work] ?? [];
    }

    public function factsForEach(array $works): array
    {
        $byReference = [];
        foreach ($works as $work) {
            $byReference[(string) $work] = $work;
        }
        $counts = $this->countsOfEach(array_keys($byReference));
        if ([] === $counts) {
            return [];
        }
        $failing = array_map(strval(...), array_keys(array_filter($counts, static fn (array $partners): bool => array_sum(array_column($partners, 'failed')) > 0)));
        $topFailures = $this->topFailures($failing);
        $openProblems = $this->openProblems(array_map(strval(...), array_keys($counts)));

        $facts = [];
        foreach ($counts as $reference => $partners) {
            $facts[$reference] = $this->facts($byReference[$reference], $partners, $topFailures[$reference] ?? null, $openProblems[$reference] ?? 0);
        }

        return $facts;
    }

    /**
     * @param array<string, array{sends: int, held: int, failed: int, first: \DateTimeImmutable, last: \DateTimeImmutable}> $counts
     *
     * @return list<CausedFact>
     */
    private function facts(ObjectReference $work, array $counts, ?string $topFailure, int $problems): array
    {
        $facts = [];
        $failed = array_sum(array_column($counts, 'failed'));
        if ($failed > 0) {
            $facts[] = new CausedFact($this->trans('caused.failures', ['%count%' => $failed]).(null !== $topFailure ? ' · '.$topFailure : ''), Tone::Bad, $this->sends($work, ['result' => 'failed']));
        }
        if ($problems > 0) {
            $facts[] = new CausedFact($this->trans('caused.problems', ['%count%' => $problems]), Tone::Bad, $this->urls->generate('signalbox_problems', ['state' => 'open']));
        }
        $held = array_sum(array_column($counts, 'held'));
        if ($held > 0) {
            $facts[] = new CausedFact($this->trans('caused.held', ['%count%' => $held]), Tone::Warning, $this->sends($work, ['result' => 'held']));
        }
        foreach ($counts as $partner => $count) {
            $facts[] = new CausedFact($this->trans('caused.sends', ['%count%' => $count['sends'], '%partner%' => $partner]), Tone::Neutral, $this->sends($work, ['partner' => $partner]));
        }

        return \array_slice($facts, 0, 4);
    }

    public function section(ObjectReference $object): ?ObjectSection
    {
        $counts = $this->counts($object);
        if (null === $counts) {
            return null;
        }

        $details = $this->details($object);
        $first = $last = $counts[array_key_first($counts)]['first'];
        foreach ($counts as $count) {
            $first = min($first, $count['first']);
            $last = max($last, $count['last']);
        }
        $span = max(0, $last->getTimestamp() - $first->getTimestamp());
        $step = self::STEPS[\count(self::STEPS) - 1];
        foreach (self::STEPS as $candidate) {
            if ($span / $candidate < self::POINTS) {
                $step = $candidate;
                break;
            }
        }
        $points = intdiv($span, $step) + 1;

        $cards = [];
        foreach ($counts as $partner => $count) {
            $values = array_fill(0, $points, 0);
            $held = array_fill(0, $points, 0);
            $durations = [];
            foreach ($details as $send) {
                if ($send['partner'] !== $partner) {
                    continue;
                }
                $point = min($points - 1, max(0, intdiv($send['at']->getTimestamp() - $first->getTimestamp(), $step)));
                ++$values[$point];
                if ($send['held']) {
                    ++$held[$point];
                } else {
                    $durations[] = $send['duration'];
                }
            }
            $tone = $count['failed'] > 0 ? Tone::Bad : ($count['held'] > 0 ? Tone::Warning : Tone::Neutral);
            $cards[] = new SectionCard(
                $partner,
                null,
                [
                    new SectionFact($this->trans('caused.col.sends'), Format::number($count['sends'])),
                    new SectionFact($this->trans('caused.col.failures'), Format::number($count['failed']), $count['failed'] > 0 ? Tone::Bad : Tone::Neutral),
                    new SectionFact($this->trans('caused.col.held'), Format::number($count['held']), $count['held'] > 0 ? Tone::Warning : Tone::Neutral),
                    new SectionFact('p95', self::duration(self::p95($durations))),
                ],
                new SectionSeries(array_values($values), array_sum($held) > 0 ? array_values($held) : [], $first->format('H:i'), $last->format('H:i'), $this->trans('caused.series', ['%step%' => self::step($step)])),
                $tone,
            );
        }

        $rows = [];
        foreach ($this->byCause($object) as $row) {
            $durations = array_column(array_filter($details, static fn (array $send): bool => $send['cause'] === $row['cause'] && $send['partner'] === $row['partner'] && !$send['held']), 'duration');
            $cause = null !== $row['cause'] ? $this->causes->cause($row['cause']) : null;
            $rows[] = new SectionRow([
                new SectionCell(null !== $cause ? $cause['label'] : $this->trans('cause.none')),
                new SectionCell($row['partner']),
                new SectionCell(Format::number($row['sends']), $this->sends($object, ['partner' => $row['partner']] + (null !== $row['cause'] ? ['cause' => $row['cause']] : []), 'none')),
                new SectionCell($row['failed'] > 0 ? Format::number($row['failed']) : '—', null, $row['failed'] > 0 ? Tone::Bad : Tone::Neutral),
                new SectionCell($row['held'] > 0 ? Format::number($row['held']) : '—', null, $row['held'] > 0 ? Tone::Warning : Tone::Neutral),
                new SectionCell(self::duration(self::p95($durations))),
            ], $row['failed'] > 0 ? Tone::Bad : Tone::Neutral);
        }

        $total = array_sum(array_column($counts, 'sends'));

        return new ObjectSection(
            $this->trans('caused.title'),
            Tone::worst(array_map(static fn (SectionCard $card): Tone => $card->tone, $cards)),
            $total,
            $cards,
            new SectionTable([
                new SectionColumn($this->trans('caused.col.cause')),
                new SectionColumn($this->trans('caused.col.partner')),
                new SectionColumn($this->trans('caused.col.sends'), true),
                new SectionColumn($this->trans('caused.col.failures'), true),
                new SectionColumn($this->trans('caused.col.held'), true),
                new SectionColumn('p95', true),
            ], $rows),
            $this->sends($object),
            $this->trans('caused.all', ['%count%' => $total]),
        );
    }

    /**
     * @return array<string, array{sends: int, held: int, failed: int, first: \DateTimeImmutable, last: \DateTimeImmutable}>|null per partner, the most first; null when nothing was sent or the viewer may not see Signalbox
     */
    private function counts(ObjectReference $work): ?array
    {
        return $this->countsOfEach([(string) $work])[(string) $work] ?? null;
    }

    /**
     * @param list<string> $works
     *
     * @return array<string, non-empty-array<string, array{sends: int, held: int, failed: int, first: \DateTimeImmutable, last: \DateTimeImmutable}>> by unit of work, then per partner, the most first; those that sent nothing left out
     */
    private function countsOfEach(array $works): array
    {
        $works = array_values(array_filter($works, static fn (string $work): bool => mb_strlen($work) <= 255));
        if ([] === $works || !$this->access->can(Access::VIEW)) {
            return [];
        }

        $counts = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT COALESCE(work, cause) AS unit, partner, COUNT(*) AS n, '.self::HELD.' AS held, '.self::FAILED.' AS failed, MIN(sent_at) AS first, MAX(sent_at) AS last FROM '.$this->tables->send.' WHERE '.self::WORKS.' GROUP BY COALESCE(work, cause), partner ORDER BY COUNT(*) DESC',
            ['held' => Send::HELD, 'works' => $works],
            ['works' => ArrayParameterType::STRING],
        ) as $row) {
            $counts[self::text($row['unit'])][self::text($row['partner'])] = ['sends' => self::int($row['n']), 'held' => self::int($row['held']), 'failed' => self::int($row['failed']), 'first' => self::time($row['first']), 'last' => self::time($row['last'])];
        }

        return $counts;
    }

    /**
     * @return list<array{cause: ?string, partner: string, sends: int, held: int, failed: int}> in the order they started
     */
    private function byCause(ObjectReference $work): array
    {
        return array_map(static fn (array $row): array => [
            'cause' => \is_string($row['cause']) && '' !== $row['cause'] ? $row['cause'] : null,
            'partner' => self::text($row['partner']),
            'sends' => self::int($row['n']),
            'held' => self::int($row['held']),
            'failed' => self::int($row['failed']),
        ], $this->connection->fetchAllAssociative(
            'SELECT cause, partner, COUNT(*) AS n, '.self::HELD.' AS held, '.self::FAILED.' AS failed FROM '.$this->tables->send.' WHERE '.self::WORK.' GROUP BY cause, partner ORDER BY MIN(sent_at)',
            ['held' => Send::HELD, 'work' => (string) $work],
        ));
    }

    /**
     * @return list<array{cause: ?string, partner: string, at: \DateTimeImmutable, duration: int, held: bool}>
     */
    private function details(ObjectReference $work): array
    {
        return array_map(static fn (array $row): array => [
            'cause' => \is_string($row['cause']) && '' !== $row['cause'] ? $row['cause'] : null,
            'partner' => self::text($row['partner']),
            'at' => self::time($row['sent_at']),
            'duration' => self::int($row['duration_ms']),
            'held' => Send::HELD === $row['error_code'],
        ], $this->connection->fetchAllAssociative(
            'SELECT cause, partner, sent_at, duration_ms, error_code FROM '.$this->tables->send.' WHERE '.self::WORK.' ORDER BY sent_at DESC LIMIT :limit',
            ['work' => (string) $work, 'limit' => self::DETAILS],
            ['limit' => ParameterType::INTEGER],
        ));
    }

    /**
     * The most frequent failure of each unit of work, as the partner answered it: "429", or its category.
     *
     * @param list<string> $works
     *
     * @return array<string, string>
     */
    private function topFailures(array $works): array
    {
        if ([] === $works) {
            return [];
        }
        $top = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT COALESCE(work, cause) AS unit, status, category, COUNT(*) AS n FROM '.$this->tables->send.' WHERE '.self::WORKS.' AND category IS NOT NULL AND (error_code IS NULL OR error_code <> :held) GROUP BY COALESCE(work, cause), status, category ORDER BY COUNT(*) DESC',
            ['held' => Send::HELD, 'works' => $works],
            ['works' => ArrayParameterType::STRING],
        ) as $row) {
            $top[self::text($row['unit'])] ??= null !== $row['status'] ? (string) self::int($row['status']) : $this->trans('category.'.self::text($row['category']));
        }

        return $top;
    }

    /**
     * @param list<string> $works
     *
     * @return array<string, int> the open problems each unit of work ran into
     */
    private function openProblems(array $works): array
    {
        $open = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT COALESCE(s.work, s.cause) AS unit, COUNT(DISTINCT s.problem_id) AS n FROM '.$this->tables->send.' s JOIN '.$this->tables->problem.' p ON p.id = s.problem_id WHERE p.open_key IS NOT NULL AND (s.work IN (:works) OR (s.work IS NULL AND s.cause IN (:works))) GROUP BY COALESCE(s.work, s.cause)',
            ['works' => $works],
            ['works' => ArrayParameterType::STRING],
        ) as $row) {
            $open[self::text($row['unit'])] = self::int($row['n']);
        }

        return $open;
    }

    /**
     * @param array<string, string> $filters
     */
    private function sends(ObjectReference $work, array $filters = [], string $group = 'cause'): string
    {
        return $this->urls->generate('signalbox_sends', ['work' => (string) $work, 'group' => $group] + $filters);
    }

    /**
     * @param list<int> $durations
     */
    private static function p95(array $durations): ?int
    {
        if ([] === $durations) {
            return null;
        }
        sort($durations);

        return $durations[(int) min(\count($durations) - 1, ceil(\count($durations) * 0.95) - 1)];
    }

    private static function duration(?int $milliseconds): string
    {
        if (null === $milliseconds) {
            return '—';
        }

        return $milliseconds < 1000 ? $milliseconds.' ms' : number_format($milliseconds / 1000, 1, ',', ' ').' s';
    }

    private static function step(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => $seconds.' s',
            $seconds < 3600 => intdiv($seconds, 60).' min',
            $seconds < 86400 => intdiv($seconds, 3600).' h',
            default => intdiv($seconds, 86400).' d',
        };
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'signalbox');
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function time(mixed $value): \DateTimeImmutable
    {
        return Problems::parse($value) ?? new \DateTimeImmutable('@0');
    }

    // A send recorded before its unit of work was stored is found by its cause; each branch uses its own index.
    private const string WORK = '(work = :work OR (work IS NULL AND cause = :work))';
    private const string WORKS = '(work IN (:works) OR (work IS NULL AND cause IN (:works)))';
    private const string HELD = 'SUM(CASE WHEN error_code = :held THEN 1 ELSE 0 END)';
    private const string FAILED = 'SUM(CASE WHEN category IS NOT NULL AND (error_code IS NULL OR error_code <> :held) THEN 1 ELSE 0 END)';
}
