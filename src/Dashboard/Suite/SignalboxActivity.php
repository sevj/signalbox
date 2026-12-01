<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Signalbox\Log\Problems;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Activity\ActivityEntry;
use Switchyard\Kit\Activity\ActivityProviderInterface;
use Switchyard\Kit\Navigation\Tone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The suite's activity feed: problems opening and resolving.
 *
 * @internal
 */
final readonly class SignalboxActivity implements ActivityProviderInterface
{
    public function __construct(
        private Connection $connection,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private readonly Tables $tables = new Tables(),
    ) {
    }

    public function product(): string
    {
        return 'signalbox';
    }

    public function recent(int $limit): iterable
    {
        $entries = [];
        $problems = $this->connection->createQueryBuilder()
            ->select('id', 'partner', 'status', 'error_code', 'first_seen', 'resolved_at')
            ->from($this->tables->problem)
            ->orderBy('last_seen', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
        $causes = $this->causes(array_map(static fn (array $problem): string => \is_scalar($problem['id']) ? (string) $problem['id'] : '', $problems));
        foreach ($problems as $problem) {
            $what = trim(\sprintf('%s · %s %s', self::s($problem['partner']), self::s($problem['status']), self::s($problem['error_code'])));
            $url = $this->urls->generate('signalbox_problem', ['id' => $problem['id']]);
            $id = \is_scalar($problem['id']) ? (string) $problem['id'] : '';
            $subject = new ObjectReference(SignalboxLinks::PRODUCT, 'problem', '' !== $id ? $id : '-');
            // The run (or call, or job) whose sends opened the problem: the activity page folds the line into it.
            $causedBy = $causes[$id] ?? null;
            $entries[] = new ActivityEntry($this->time($problem['first_seen']), $this->translator->trans('activity.opened', ['%problem%' => $what], 'signalbox'), Tone::Bad, $url, null, $subject, $causedBy);
            if (\is_string($problem['resolved_at'])) {
                $entries[] = new ActivityEntry($this->time($problem['resolved_at']), $this->translator->trans('activity.resolved', ['%problem%' => $what], 'signalbox'), Tone::Ok, $url, null, $subject, $causedBy);
            }
        }

        usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => $b->at <=> $a->at);

        return \array_slice($entries, 0, $limit);
    }

    private function time(mixed $value): \DateTimeImmutable
    {
        return Problems::parse($value) ?? new \DateTimeImmutable('@0');
    }

    private static function s(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * The unit of work of each problem's first send, by problem: what the problem belongs to on the activity page.
     *
     * @param list<string> $problems
     *
     * @return array<string, ObjectReference>
     */
    private function causes(array $problems): array
    {
        $problems = array_values(array_filter($problems));
        if ([] === $problems) {
            return [];
        }
        $causes = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT problem_id, work, cause FROM '.$this->tables->send.' WHERE problem_id IN (?) ORDER BY sent_at, id',
            [$problems],
            [ArrayParameterType::STRING],
        ) as $send) {
            $problem = \is_scalar($send['problem_id']) ? (string) $send['problem_id'] : '';
            $work = \is_string($send['work']) && '' !== $send['work'] ? $send['work'] : $send['cause'];
            if (isset($causes[$problem]) || !\is_string($work) || '' === $work) {
                continue;
            }
            try {
                $causes[$problem] = ObjectReference::fromString($work);
            } catch (\InvalidArgumentException) {
            }
        }

        return $causes;
    }
}
