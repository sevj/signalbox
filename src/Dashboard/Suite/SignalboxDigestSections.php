<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Error\Category;
use Signalbox\Health\HealthCheck;
use Signalbox\Health\HealthChecks;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Correlation\SectionCard;
use Switchyard\Contracts\Correlation\SectionCell;
use Switchyard\Contracts\Correlation\SectionColumn;
use Switchyard\Contracts\Correlation\SectionFact;
use Switchyard\Contracts\Correlation\SectionRow;
use Switchyard\Contracts\Correlation\SectionTable;
use Switchyard\Contracts\Digest\DigestPeriod;
use Switchyard\Contracts\Digest\DigestSection;
use Switchyard\Contracts\Digest\DigestSectionProviderInterface;
use Switchyard\Contracts\Digest\DigestSectionType;
use Switchyard\Contracts\Reference\Tone;
use Switchyard\Ui\Twig\Format;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Signalbox's section of the suite's digests: the partners' calls over the period, the problems it opened and the
 * credentials to look after.
 */
final readonly class SignalboxDigestSections implements DigestSectionProviderInterface
{
    public const string PARTNERS = 'signalbox.partners';
    private const int ROWS = 10;
    private const int PROBLEMS = 5;

    public function __construct(
        private Connection $connection,
        private HealthChecks $health,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private Tables $tables = new Tables(),
    ) {
    }

    public function digestSectionTypes(): array
    {
        return [new DigestSectionType(self::PARTNERS, 'digest.partners', 'signalbox', 'digest.partners_description')];
    }

    public function digestSection(string $type, DigestPeriod $period, string $locale): ?DigestSection
    {
        if (self::PARTNERS !== $type) {
            return null;
        }

        $partners = $this->partners($period);
        $problems = $this->problemsOpened($period);
        $credentials = array_values(array_filter(
            $this->health->all(),
            static fn (HealthCheck $check): bool => null !== $check->partner && 'credentials' === $check->label && $check->severity() >= 2,
        ));
        if ([] === $partners && 0 === $problems['count'] && [] === $credentials) {
            return null;
        }

        $calls = array_sum(array_column($partners, 'calls'));
        $failed = array_sum(array_column($partners, 'failed'));
        $held = array_sum(array_column($partners, 'held'));
        $stillOpen = $this->int($this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->tables->problem.' WHERE open_key IS NOT NULL'));
        $t = fn (string $key, array $parameters = []): string => $this->translator->trans($key, $parameters, 'signalbox', $locale);

        $cards = [];
        foreach ($credentials as $check) {
            $cards[] = new SectionCard(
                $t('digest.credentials', ['%partner%' => $check->partner]),
                $t($check->detail, $check->parameters),
                tone: HealthCheck::CRITICAL === $check->status ? Tone::Bad : Tone::Warning,
            );
        }
        foreach ($problems['rows'] as $problem) {
            $cards[] = new SectionCard(
                $t('problem.heading.'.$problem['category'], ['%partner%' => $problem['partner']]),
                trim($problem['method'].' '.$problem['endpoint'].(null !== $problem['message'] ? ' · '.Format::truncate($problem['message'], 120) : '')),
                [new SectionFact($t('digest.times'), Format::number($problem['occurrences']))],
                tone: $problem['open'] ? Tone::Bad : Tone::Neutral,
            );
        }

        $rows = [];
        foreach (\array_slice($partners, 0, self::ROWS) as $name => $counted) {
            $tone = $counted['failed'] > 0 ? ($counted['failed'] / max(1, $counted['calls']) >= 0.05 ? Tone::Bad : Tone::Warning) : Tone::Neutral;
            $rows[] = new SectionRow([
                new SectionCell((string) $name, $this->url('signalbox_partner', ['name' => (string) $name])),
                new SectionCell(Format::number($counted['calls'])),
                new SectionCell(Format::number($counted['failed']), tone: $tone),
                new SectionCell($counted['calls'] > 0 ? Format::percent($counted['failed'] / $counted['calls'], 1) : '—'),
            ], $tone);
        }

        $facts = [
            new SectionFact($t('digest.calls'), Format::number($calls)),
            new SectionFact($t('digest.failed'), Format::number($failed), $failed > 0 ? Tone::Warning : Tone::Neutral),
        ];
        if ($held > 0) {
            $facts[] = new SectionFact($t('digest.held'), Format::number($held), Tone::Warning);
        }
        $facts[] = new SectionFact($t('digest.problems_opened'), (string) $problems['count'], $problems['count'] > 0 ? Tone::Warning : Tone::Neutral);
        $facts[] = new SectionFact($t('digest.problems_open'), (string) $stillOpen, $stillOpen > 0 ? Tone::Bad : Tone::Ok);

        $critical = [] !== array_filter($credentials, static fn (HealthCheck $check): bool => HealthCheck::CRITICAL === $check->status);
        $more = $problems['count'] - \count($problems['rows']);

        return new DigestSection(
            title: $t('digest.partners'),
            tone: match (true) {
                $critical || $stillOpen > 0 => Tone::Bad,
                [] !== $credentials || $failed > 0 || $problems['count'] > 0 => Tone::Warning,
                default => Tone::Ok,
            },
            count: \count($partners),
            facts: $facts,
            cards: $cards,
            table: [] === $rows ? null : new SectionTable([
                new SectionColumn($t('digest.col.partner')),
                new SectionColumn($t('digest.col.calls'), true),
                new SectionColumn($t('digest.col.failed'), true),
                new SectionColumn($t('digest.col.rate'), true),
            ], $rows),
            url: $problems['count'] > 0 ? $this->url('signalbox_problems', ['state' => 'open']) : $this->url('signalbox_partners'),
            urlLabel: $more > 0 ? $t('digest.more_problems', ['%count%' => $more]) : ($problems['count'] > 0 ? $t('digest.all_problems') : $t('digest.all_partners')),
        );
    }

    /**
     * The calls of each partner over the period, those that failed the most first. A call held back by the client's
     * own rate limit is counted apart: the partner did not fail it.
     *
     * @return array<string, array{calls: int, failed: int, held: int}>
     */
    private function partners(DigestPeriod $period): array
    {
        $partners = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT partner, COUNT(*) AS calls,'
            .' SUM(CASE WHEN category IS NOT NULL AND NOT (category = ? AND error_code = ?) THEN 1 ELSE 0 END) AS failed,'
            .' SUM(CASE WHEN category = ? AND error_code = ? THEN 1 ELSE 0 END) AS held'
            .' FROM '.$this->tables->send.' WHERE partner IS NOT NULL AND sent_at >= ? AND sent_at < ? GROUP BY partner',
            [Category::Quota->value, Send::HELD, Category::Quota->value, Send::HELD, Problems::time($period->from), Problems::time($period->to)],
        ) as $row) {
            if (\is_string($row['partner'])) {
                $partners[$row['partner']] = ['calls' => $this->int($row['calls']), 'failed' => $this->int($row['failed']), 'held' => $this->int($row['held'])];
            }
        }
        uksort($partners, static fn (string $a, string $b): int => [$partners[$b]['failed'], $partners[$b]['calls'], $a] <=> [$partners[$a]['failed'], $partners[$a]['calls'], $b]);

        return $partners;
    }

    /**
     * @return array{count: int, rows: list<array{partner: string, category: string, method: string, endpoint: string, message: ?string, occurrences: int, open: bool}>}
     */
    private function problemsOpened(DigestPeriod $period): array
    {
        $bounds = [Problems::time($period->from), Problems::time($period->to)];
        $count = $this->int($this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->tables->problem.' WHERE first_seen >= ? AND first_seen < ?', $bounds));
        if (0 === $count) {
            return ['count' => 0, 'rows' => []];
        }

        $rows = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT partner, category, method, endpoint, last_message, occurrences, open_key FROM '.$this->tables->problem
            .' WHERE first_seen >= ? AND first_seen < ? ORDER BY CASE WHEN open_key IS NULL THEN 1 ELSE 0 END, occurrences DESC, first_seen LIMIT '.self::PROBLEMS,
            $bounds,
        ) as $problem) {
            $rows[] = [
                'partner' => self::text($problem['partner']),
                'category' => self::text($problem['category']),
                'method' => self::text($problem['method']),
                'endpoint' => self::text($problem['endpoint']),
                'message' => \is_string($problem['last_message']) && '' !== $problem['last_message'] ? $problem['last_message'] : null,
                'occurrences' => $this->int($problem['occurrences']),
                'open' => null !== $problem['open_key'],
            ];
        }

        return ['count' => $count, 'rows' => $rows];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters = []): ?string
    {
        try {
            return $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return null;
        }
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
