<?php

declare(strict_types=1);

namespace Signalbox\Dashboard\Suite;

use Doctrine\DBAL\Connection;
use Signalbox\Log\ProblemTable;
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
            ->from(ProblemTable::NAME)
            ->orderBy('last_seen', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($problems as $problem) {
            $what = trim(\sprintf('%s · %s %s', self::s($problem['partner']), self::s($problem['status']), self::s($problem['error_code'])));
            $url = $this->urls->generate('signalbox_problem', ['id' => $problem['id']]);
            $entries[] = new ActivityEntry($this->time($problem['first_seen']), $this->translator->trans('activity.opened', ['%problem%' => $what], 'signalbox'), Tone::Bad, $url);
            if (\is_string($problem['resolved_at'])) {
                $entries[] = new ActivityEntry($this->time($problem['resolved_at']), $this->translator->trans('activity.resolved', ['%problem%' => $what], 'signalbox'), Tone::Ok, $url);
            }
        }

        usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => $b->at <=> $a->at);

        return \array_slice($entries, 0, $limit);
    }

    private function time(mixed $value): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', \is_string($value) ? $value : '', new \DateTimeZone('UTC')) ?: new \DateTimeImmutable('@0');
    }

    private static function s(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
