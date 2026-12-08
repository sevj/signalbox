<?php

declare(strict_types=1);

namespace Signalbox\Dashboard;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Signalbox\Error\Category;
use Signalbox\Http\PartnerRegistry;
use Signalbox\Log\Files;
use Signalbox\Log\LastSends;
use Signalbox\Log\Messages;
use Signalbox\Log\Outcomes;
use Signalbox\Log\Problems;
use Signalbox\Log\Send;
use Signalbox\Log\Tables;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the screens show, read from the send log and the problems.
 *
 * @internal
 */
final readonly class Board implements ResetInterface
{
    /**
     * The open problems, counted once per request: the menu's badge and the page both show them.
     *
     * @var \ArrayObject<string, int>
     */
    private \ArrayObject $counted;

    private const int PAGE = 100;

    public function __construct(
        private Connection $connection,
        private PartnerRegistry $partners,
        private int $resolveAfter = 1800,
        private ?Messages $messages = null,
        private ?Files $files = null,
        private ?Outcomes $outcomes = null,
        private ?ApiNames $apis = null,
        private readonly Tables $tables = new Tables(),
    ) {
        /** @var \ArrayObject<string, int> $counted */
        $counted = new \ArrayObject();
        $this->counted = $counted;
    }

    public function reset(): void
    {
        $this->counted->exchangeArray([]);
    }

    public function openProblemCount(): int
    {
        $open = $this->counted['open'] ?? null;
        if (null === $open) {
            $open = $this->int($this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->tables->problem.' WHERE open_key IS NOT NULL'));
            $this->counted['open'] = $open;
        }

        return $open;
    }

    /**
     * One row per configured partner, the worst first.
     *
     * @return list<array<string, mixed>>
     */
    public function partners(\DateTimeImmutable $now): array
    {
        $rows = array_values($this->rows($this->partners->names(), $now));
        usort($rows, static fn (array $a, array $b): int => [$b['rank'], $b['failures'], $a['name']] <=> [$a['rank'], $a['failures'], $b['name']]);

        return $rows;
    }

    /**
     * The rows of the partners list for these clients, in a few queries whatever their number: calls, failures and
     * sparkline over the last hour, credentials state, open problems.
     *
     * @param list<string> $names
     *
     * @return array<string, array<string, mixed>> by client name
     */
    public function rows(array $names, \DateTimeImmutable $now): array
    {
        if ([] === $names) {
            return [];
        }

        $hour = $this->hour($names, $now);
        $last = new LastSends($this->connection, $this->tables);
        $failures = $last->failures($names);
        $successes = $last->successes($names);
        $problems = $this->openCounts($names);

        $rows = [];
        foreach ($names as $name) {
            $rows[$name] = $this->partnerRow($name, $hour[$name] ?? ['calls' => 0, 'failures' => 0, 'sparkline' => array_fill(0, 12, 0), 'p95' => null], $failures[$name] ?? null, $successes[$name] ?? null, $problems[$name] ?? 0, $now);
        }

        return $rows;
    }

    /**
     * File partners over the last 24 hours: operations, failures, the last successful drop.
     *
     * @param list<string> $names
     *
     * @return array<string, array{operations: int, failures: int, last: \DateTimeImmutable|null}> by file partner name
     */
    public function files(array $names, \DateTimeImmutable $now): array
    {
        if ([] === $names) {
            return [];
        }

        $counts = $this->connection->fetchAllAssociativeIndexed(
            'SELECT partner, COUNT(*) AS n, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failed FROM '.$this->tables->send." WHERE partner IN (?) AND channel = 'file' AND sent_at >= ? GROUP BY partner",
            [$names, Problems::time($now->modify('-24 hours'))],
            [ArrayParameterType::STRING, ParameterType::STRING],
        );
        $drops = (new LastSends($this->connection, $this->tables))->drops($names);

        $files = [];
        foreach ($names as $name) {
            $files[$name] = [
                'operations' => $this->int($counts[$name]['n'] ?? 0),
                'failures' => $this->int($counts[$name]['failed'] ?? 0),
                'last' => isset($drops[$name]) ? $this->time($drops[$name]) : null,
            ];
        }

        return $files;
    }

    /**
     * The open problems of several partners, the last seen first, without the causes the problems' screen counts.
     *
     * @param list<string> $names
     *
     * @return array<string, list<array<string, mixed>>> by partner name
     */
    public function openProblems(array $names): array
    {
        if ([] === $names) {
            return [];
        }

        $problems = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT * FROM (SELECT id, partner, category, method, endpoint, last_message, occurrences, first_seen, last_seen, ROW_NUMBER() OVER (PARTITION BY partner ORDER BY last_seen DESC, id) AS position FROM '.$this->tables->problem.' WHERE partner IN (?) AND open_key IS NOT NULL) ranked WHERE position <= '.self::PAGE.' ORDER BY partner, position',
            [$names],
            [ArrayParameterType::STRING],
        ) as $problem) {
            $problems[\is_string($problem['partner']) ? $problem['partner'] : ''][] = [
                'id' => $problem['id'],
                'partner' => $problem['partner'],
                'category' => $problem['category'],
                'method' => $problem['method'],
                'endpoint' => $problem['endpoint'],
                'message' => $problem['last_message'],
                'occurrences' => $this->int($problem['occurrences']),
                'first_seen' => $this->time($problem['first_seen']),
            ];
        }

        return $problems;
    }

    /**
     * @param list<array<string, mixed>> $partners
     *
     * @return array{calls: int, failures: int, rate: float|null, problems: int, renewals: int, renewal_failures: int}
     */
    public function figures(array $partners, \DateTimeImmutable $now): array
    {
        $calls = array_sum(array_column($partners, 'calls'));
        $failures = array_sum(array_column($partners, 'failures'));
        $renewals = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS n, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failed FROM '.$this->tables->send." WHERE cause LIKE 'signalbox:token:%' AND sent_at >= ?",
            [Problems::time($now->modify('-24 hours'))],
        ) ?: [];

        return [
            'calls' => (int) $calls,
            'failures' => (int) $failures,
            'rate' => $calls > 0 ? $failures / $calls : null,
            'problems' => $this->openProblemCount(),
            'renewals' => $this->int($renewals['n'] ?? 0),
            'renewal_failures' => $this->int($renewals['failed'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function partner(string $name, \DateTimeImmutable $now): array
    {
        $row = $this->rows([$name], $now)[$name];
        $since = $now->modify('-60 minutes');

        // Counted by the database, by category: each column counts the sends from the start of a minute on.
        $columns = '';
        $bounds = [];
        for ($minute = 1; $minute < 60; ++$minute) {
            $columns .= \sprintf(', SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) AS from_%d', $minute);
            $bounds[] = Problems::time($since->modify('+'.(60 * $minute).' seconds'));
        }
        $minutes = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT category, COUNT(*) AS n'.$columns.' FROM '.$this->tables->send.' WHERE partner = ? AND sent_at >= ? GROUP BY category',
            [...$bounds, $name, Problems::time($since)],
        ) as $counted) {
            $key = \is_string($counted['category']) ? $counted['category'] : 'ok';
            $from = [$this->int($counted['n'])];
            for ($minute = 1; $minute < 60; ++$minute) {
                $from[] = $this->int($counted['from_'.$minute]);
            }
            $from[] = 0;
            for ($minute = 0; $minute < 60; ++$minute) {
                if ($from[$minute] > $from[$minute + 1]) {
                    $minutes[$minute][$key] = $from[$minute] - $from[$minute + 1];
                }
            }
        }
        ksort($minutes);

        $row['minutes'] = $minutes;
        $row['settings'] = $this->partners->settings($name);
        $row['problems_open'] = $this->problems(['partner' => $name, 'state' => 'open'], $now);
        $row['recent'] = $this->sends(['partner' => $name], 8);

        return $row;
    }

    /**
     * @param array{partner?: string|null, category?: string|null, state?: string|null} $filters
     *
     * @return list<array<string, mixed>>
     */
    public function problems(array $filters, \DateTimeImmutable $now): array
    {
        $query = $this->connection->createQueryBuilder()->select('*')->from($this->tables->problem);
        if (null !== ($filters['partner'] ?? null)) {
            $query->andWhere('partner = :partner')->setParameter('partner', $filters['partner']);
        }
        if (null !== ($filters['category'] ?? null)) {
            $query->andWhere('category = :category')->setParameter('category', $filters['category']);
        }
        match ($filters['state'] ?? null) {
            'open' => $query->andWhere('open_key IS NOT NULL'),
            'resolved' => $query->andWhere('open_key IS NULL'),
            default => $query->andWhere('open_key IS NOT NULL OR last_seen >= :day')->setParameter('day', Problems::time($now->modify('-24 hours'))),
        };
        $query->addOrderBy('CASE WHEN open_key IS NULL THEN 1 ELSE 0 END')->addOrderBy('last_seen', 'DESC')->setMaxResults(self::PAGE);

        return $this->problemRows($query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function problem(string $id, \DateTimeImmutable $now): ?array
    {
        $problem = $this->connection->fetchAssociative('SELECT * FROM '.$this->tables->problem.' WHERE id = ?', [$id]);
        if (false === $problem) {
            return null;
        }

        $row = $this->problemRows([$problem])[0];
        $since = $now->modify('-3 hours');
        $buckets = array_fill(0, 12, 0);
        foreach ($this->connection->fetchFirstColumn('SELECT sent_at FROM '.$this->tables->send.' WHERE problem_id = ? AND sent_at >= ?', [$id, Problems::time($since)]) as $at) {
            $bucket = (int) floor(($this->time($at)->getTimestamp() - $since->getTimestamp()) / 900);
            ++$buckets[max(0, min(11, $bucket))];
        }

        $row['buckets'] = $buckets;
        $row['recent'] = $this->sends(['problem' => $id], 10);
        $row['causes'] = array_map(fn (array $cause): array => ['cause' => $cause['cause'], 'count' => $this->int($cause['n']), 'last' => $this->time($cause['last'])], $this->connection->fetchAllAssociative(
            'SELECT cause, COUNT(*) AS n, MAX(sent_at) AS last FROM '.$this->tables->send.' WHERE problem_id = ? AND cause IS NOT NULL GROUP BY cause ORDER BY MAX(sent_at) DESC',
            [$id],
        ));
        $row['resolves_at'] = null === $row['resolved_at'] ? $this->time($problem['last_seen'])->modify('+'.$this->resolveAfter.' seconds') : null;

        return $row;
    }

    /**
     * @param array<string, string|null> $filters
     *
     * @return list<array<string, mixed>>
     */
    public function sends(array $filters, int $limit = self::PAGE, int $offset = 0): array
    {
        $query = $this->filteredSends($filters)
            ->select('s.*', 'm.recipients AS message_recipients', 'm.subject AS message_subject', 'm.status AS message_status');
        $query->orderBy('s.sent_at', 'DESC')->addOrderBy('s.id', 'DESC')->setMaxResults($limit)->setFirstResult(max(0, $offset));

        return array_map(fn (array $send): array => $this->sendRow($send), $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * The sends matching the filters, aliased "s" with their message "m", for a query to select from.
     *
     * @param array<string, string|null> $filters
     */
    public function filteredSends(array $filters): QueryBuilder
    {
        $query = $this->connection->createQueryBuilder()
            ->from($this->tables->send, 's')
            ->leftJoin('s', $this->tables->message, 'm', 'm.send_id = s.id');
        $this->filterSends($query, $filters);

        return $query;
    }

    /**
     * The sends since then grouped by hour in UTC (keys "Y-m-d H"), counted by the database in one query: how many
     * went out, how many failed (a send held back is a result of its own, as on the sends screen), and how many still
     * wait for the partner's answer.
     *
     * @return array{hours: array<string, array{0: int, 1: int}>, awaiting: int}
     */
    public function day(\DateTimeImmutable $since): array
    {
        $hours = [];
        $awaiting = 0;
        foreach ($this->connection->fetchAllAssociative(
            'SELECT '.Tables::hour($this->connection->getDatabasePlatform(), 'sent_at').' AS bucket, COUNT(*) AS sends,'
            .' SUM(CASE WHEN category IS NOT NULL AND (error_code IS NULL OR error_code <> ?) THEN 1 ELSE 0 END) AS failed,'
            .' SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS awaiting'
            .' FROM '.$this->tables->send.' WHERE sent_at >= ? GROUP BY bucket',
            [Send::HELD, OutcomeStatus::Progress->value, Problems::time($since)],
        ) as $row) {
            $hours[\is_string($row['bucket']) ? $row['bucket'] : ''] = [$this->int($row['sends']), $this->int($row['failed'])];
            $awaiting += $this->int($row['awaiting']);
        }

        return ['hours' => $hours, 'awaiting' => $awaiting];
    }

    /**
     * The sends of the day that still wait for the partner's answer, the latest first, then the latest sends: what
     * the home page shows under "Right now", in two queries on the index by time.
     *
     * @return list<array<string, mixed>>
     */
    public function goingOn(\DateTimeImmutable $since, int $limit): array
    {
        $awaiting = $this->connection->createQueryBuilder()
            ->select('s.*')->from($this->tables->send, 's')
            ->where('s.sent_at >= :since AND s.outcome = :progress')
            ->setParameter('since', Problems::time($since))->setParameter('progress', OutcomeStatus::Progress->value)
            ->orderBy('s.sent_at', 'DESC')->addOrderBy('s.id', 'DESC')->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();
        $latest = $this->connection->createQueryBuilder()
            ->select('s.*')->from($this->tables->send, 's')
            ->orderBy('s.sent_at', 'DESC')->addOrderBy('s.id', 'DESC')->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();

        $rows = [];
        foreach ([...$awaiting, ...$latest] as $send) {
            $rows[\is_string($send['id']) ? $send['id'] : ''] ??= $this->sendRow($send);
        }

        return \array_slice(array_values($rows), 0, $limit);
    }

    /**
     * How many sends to this client Signalbox held for its quota since then.
     */
    public function heldSince(string $client, \DateTimeImmutable $since): int
    {
        return $this->int($this->connection->fetchOne('SELECT COUNT(*) FROM '.$this->tables->send.' WHERE partner = ? AND error_code = ? AND sent_at >= ?', [$client, Send::HELD, Problems::time($since)]));
    }

    /**
     * The channels and the partners that sent something over the last 7 days, for the sends' filters: no
     * "sms" choice that can only answer nothing.
     *
     * @return array{channels: list<string>, partners: list<string>}
     */
    public function sendChoices(): array
    {
        $since = Problems::time(new \DateTimeImmutable('-7 days'));
        $column = fn (string $name): array => array_values(array_filter(
            array_map(static fn (mixed $value): string => \is_string($value) ? $value : '', $this->connection->fetchFirstColumn('SELECT DISTINCT '.$name.' FROM '.$this->tables->send.' WHERE sent_at >= ? ORDER BY '.$name, [$since])),
            static fn (string $value): bool => '' !== $value,
        ));

        return ['channels' => $column('channel'), 'partners' => $column('partner')];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function send(string $id): ?array
    {
        $send = $this->connection->fetchAssociative('SELECT * FROM '.$this->tables->send.' WHERE id = ?', [$id]);
        if (false === $send) {
            return null;
        }

        $row = $this->sendRow($send);
        $row['renewal'] = null;
        if ($this->int($send['attempts']) > 1) {
            // The token request the replay waited for: the same partner's, during this call.
            $sentAt = $this->time($send['sent_at']);
            $renewal = $this->connection->fetchAssociative(
                'SELECT * FROM '.$this->tables->send." WHERE partner = ? AND cause LIKE 'signalbox:token:%' AND sent_at <= ? AND sent_at >= ? ORDER BY sent_at DESC, id DESC",
                [$send['partner'], Problems::time($sentAt), Problems::time($sentAt->modify('-'.max(1, (int) ceil($this->int($send['duration_ms']) / 1000)).' seconds'))],
            );
            $row['renewal'] = false !== $renewal ? $this->sendRow($renewal) : null;
        }
        $row['envelope'] = \in_array($row['channel'], ['mail', 'sms', 'chat'], true) ? $this->messages?->find($id) : null;
        $row['file'] = 'file' === $row['channel'] ? $this->files?->find($id) : null;
        $row['outcomes'] = array_map(fn (array $outcome): array => [
            'status' => $outcome['status'],
            'permanent' => (bool) $outcome['permanent'],
            'item' => $outcome['item'],
            'recipient' => $outcome['recipient'],
            'reason' => $outcome['reason'],
            'code' => $outcome['code'],
            'evidence' => $outcome['evidence'],
            'occurred_at' => $this->time($outcome['occurred_at']),
        ], $this->outcomes?->of($id) ?? []);
        $row['problem'] = null !== $row['problem_id'] ? $this->connection->fetchAssociative('SELECT id, category, status, error_code, endpoint, occurrences, open_key FROM '.$this->tables->problem.' WHERE id = ?', [$row['problem_id']]) ?: null : null;

        return $row;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, int> open problems per partner
     */
    private function openCounts(array $names): array
    {
        $counts = [];
        foreach ($this->connection->fetchAllKeyValue(
            'SELECT partner, COUNT(*) FROM '.$this->tables->problem.' WHERE partner IN (?) AND open_key IS NOT NULL GROUP BY partner',
            [$names],
            [ArrayParameterType::STRING],
        ) as $partner => $count) {
            $counts[(string) $partner] = $this->int($count);
        }

        return $counts;
    }

    /**
     * @param array{calls: int, failures: int, sparkline: list<int>, p95: ?int}                $hour the last hour, counted
     * @param array{sent_at: string, category: ?string, status: mixed, error_code: mixed}|null $last the last failure
     *
     * @return array<string, mixed>
     */
    private function partnerRow(string $name, array $hour, ?array $last, ?string $lastSuccess, int $problems, \DateTimeImmutable $now): array
    {
        $settings = $this->partners->settings($name);

        $auth = $this->authState($name, $settings, $last, $lastSuccess, $now);
        ['calls' => $calls, 'failures' => $failures] = $hour;
        $rate = $calls > 0 ? $failures / $calls : null;

        return [
            'name' => $name,
            'api' => $this->apis?->of($name) ?? ['title' => $name, 'kind' => 'partner', 'partner' => $name, 'product' => null],
            'host' => parse_url($settings['base_uri'], \PHP_URL_HOST) ?: $settings['base_uri'],
            'auth_type' => $settings['auth_type'],
            'auth' => $auth,
            'calls' => $calls,
            'failures' => $failures,
            'rate' => $rate,
            'p95' => $hour['p95'],
            'sparkline' => $hour['sparkline'],
            'problems' => $problems,
            'last_failure' => null !== $last ? ['at' => $this->time($last['sent_at']), 'category' => $last['category'], 'status' => $last['status'], 'code' => $last['error_code']] : null,
            'rank' => match ($auth['tone']) {
                'bad' => 3,
                'warning' => 2,
                default => 0,
            } + (null !== $rate && $rate >= 0.05 ? 2 : 0),
        ];
    }

    /**
     * @param array<string, mixed>      $settings
     * @param array<string, mixed>|null $lastFailure
     *
     * @return array{state: string, tone: string, token: array{obtained: ?\DateTimeImmutable, expires: ?\DateTimeImmutable}|null, error: ?string, error_at: ?\DateTimeImmutable, expires_at: ?\DateTimeImmutable}
     */
    private function authState(string $name, array $settings, ?array $lastFailure, ?string $lastSuccess, \DateTimeImmutable $now): array
    {
        $state = ['state' => 'ok', 'tone' => 'ok', 'token' => null, 'error' => null, 'error_at' => null, 'expires_at' => null];

        $refused = null !== $lastFailure && Category::Auth->value === $lastFailure['category'] && (null === $lastSuccess || $lastSuccess < $lastFailure['sent_at']);

        $tokens = \in_array($settings['auth_type'], ['client_credentials', 'provider'], true) ? $this->partners->tokens($name) : null;
        if (null !== $tokens) {
            $token = $tokens->peek();
            $renewal = $tokens->state();
            $state['token'] = ['obtained' => null !== $renewal && $renewal['ok'] ? new \DateTimeImmutable($renewal['at']) : null, 'expires' => $token?->expiresAt];
            if (null !== $renewal && !$renewal['ok']) {
                $state['error'] = $renewal['error'];
                $state['error_at'] = new \DateTimeImmutable($renewal['at']);
                $usable = null !== $token && (null === $token->expiresAt || $token->expiresAt > $now);

                return ['state' => $usable ? 'renewal_failed' : 'refused', 'tone' => $usable ? 'warning' : 'bad'] + $state;
            }
        }

        if ($refused) {
            return ['state' => 'refused', 'tone' => 'bad'] + $state;
        }

        if (\is_string($settings['expires_at'] ?? null)) {
            $expires = new \DateTimeImmutable($settings['expires_at']);
            $state['expires_at'] = $expires;
            if ($expires <= $now) {
                return ['state' => 'expired', 'tone' => 'bad'] + $state;
            }
            if ($expires <= $now->modify('+30 days')) {
                return ['state' => 'expiring', 'tone' => 'warning'] + $state;
            }
        }

        if (null === $lastSuccess && null === $lastFailure) {
            return ['state' => 'unknown', 'tone' => 'neutral'] + $state;
        }

        return $state;
    }

    /**
     * @param list<array<string, mixed>> $problems
     *
     * @return list<array<string, mixed>>
     */
    private function problemRows(array $problems): array
    {
        if ([] === $problems) {
            return [];
        }

        $ids = array_column($problems, 'id');
        $causes = $this->connection->fetchAllKeyValue(
            'SELECT problem_id, COUNT(DISTINCT cause) FROM '.$this->tables->send.' WHERE problem_id IN (?) GROUP BY problem_id',
            [$ids],
            [ArrayParameterType::STRING],
        );
        // The most frequent cause of each: ranked by the database, a problem may have one cause per run.
        $top = $this->connection->fetchAllKeyValue(
            'SELECT problem_id, cause FROM (SELECT problem_id, cause, ROW_NUMBER() OVER (PARTITION BY problem_id ORDER BY COUNT(*) DESC, cause) AS position FROM '.$this->tables->send.' WHERE problem_id IN (?) AND cause IS NOT NULL GROUP BY problem_id, cause) ranked WHERE position = 1',
            [$ids],
            [ArrayParameterType::STRING],
        );

        $rows = [];
        foreach ($problems as $problem) {
            $id = \is_scalar($problem['id']) ? (string) $problem['id'] : '';
            $rows[] = $this->problemRow($problem, $this->int($causes[$id] ?? 0), $top[$id] ?? null);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $problem
     *
     * @return array<string, mixed>
     */
    private function problemRow(array $problem, int $causes, mixed $topCause): array
    {
        return [
            'id' => $problem['id'],
            'partner' => $problem['partner'],
            'channel' => $problem['channel'],
            'category' => $problem['category'],
            'method' => $problem['method'],
            'endpoint' => $problem['endpoint'],
            'status' => null !== $problem['status'] ? $this->int($problem['status']) : null,
            'code' => $problem['error_code'],
            'message' => $problem['last_message'],
            'occurrences' => $this->int($problem['occurrences']),
            'first_seen' => $this->time($problem['first_seen']),
            'last_seen' => $this->time($problem['last_seen']),
            'resolved_at' => \is_string($problem['resolved_at']) ? $this->time($problem['resolved_at']) : null,
            'open' => null !== $problem['open_key'],
            'causes' => $causes,
            'top_cause' => $topCause ?: null,
        ];
    }

    /**
     * @param array<string, mixed> $send
     *
     * @return array<string, mixed>
     */
    private function sendRow(array $send): array
    {
        $tags = \is_string($send['tags']) ? json_decode($send['tags'], true) : null;

        return [
            'id' => $send['id'],
            'partner' => $send['partner'],
            'channel' => $send['channel'],
            'method' => $send['method'],
            'url' => $send['url'],
            'path' => parse_url(\is_string($send['url']) ? $send['url'] : '', \PHP_URL_PATH) ?: '/',
            'endpoint' => $send['endpoint'],
            'outcome' => $send['outcome'] ?? null,
            'status' => null !== $send['status'] ? $this->int($send['status']) : null,
            'category' => $send['category'],
            'code' => $send['error_code'],
            'message' => $send['error_message'],
            'duration_ms' => $this->int($send['duration_ms']),
            'attempts' => $this->int($send['attempts']),
            'request_id' => $send['request_id'],
            'cause' => $send['cause'],
            'work' => $send['work'] ?? null,
            'tags' => \is_array($tags) ? $tags : [],
            'body' => $send['body_excerpt'],
            'sent_at' => $this->time($send['sent_at']),
            'problem_id' => $send['problem_id'],
            'recipients' => self::list($send['message_recipients'] ?? null),
            'subject' => \is_string($send['message_subject'] ?? null) ? $send['message_subject'] : null,
            'message_status' => \is_string($send['message_status'] ?? null) ? $send['message_status'] : null,
        ];
    }

    /**
     * @param array<string, string|null> $filters
     */
    private function filterSends(QueryBuilder $query, array $filters): void
    {
        foreach (['partner' => 's.partner', 'category' => 's.category', 'problem' => 's.problem_id', 'channel' => 's.channel', 'endpoint' => 's.endpoint', 'method' => 's.method'] as $filter => $column) {
            if (null !== ($filters[$filter] ?? null) && '' !== $filters[$filter]) {
                $query->andWhere($column.' = :'.$filter)->setParameter($filter, $filters[$filter]);
            }
        }

        match ($filters['result'] ?? null) {
            // A send held for the partner's quota never left: not a failure, a result of its own.
            'failed' => $query->andWhere('s.category IS NOT NULL')->andWhere('(s.error_code IS NULL OR s.error_code <> :held)')->setParameter('held', Send::HELD),
            'held' => $query->andWhere('s.error_code = :held')->setParameter('held', Send::HELD),
            'succeeded' => $query->andWhere('s.category IS NULL'),
            'replayed' => $query->andWhere('s.attempts > 1'),
            default => null,
        };

        if (null !== ($filters['cause'] ?? null) && '' !== $filters['cause']) {
            if ('none' === $filters['cause']) {
                $query->andWhere('s.cause IS NULL');
            } else {
                $query->andWhere('s.cause LIKE :cause')->setParameter('cause', str_replace(['%', '_'], ['\%', '\_'], $filters['cause']).(str_contains($filters['cause'], ':') ? '' : ':').'%');
            }
        }

        // A send recorded before its unit of work was stored is grouped, and found, by its cause.
        if (null !== ($filters['work'] ?? null) && '' !== $filters['work']) {
            if ('none' === $filters['work']) {
                $query->andWhere('s.work IS NULL AND s.cause IS NULL');
            } else {
                $query->andWhere('(s.work = :work OR (s.work IS NULL AND s.cause = :work))')->setParameter('work', $filters['work']);
            }
        }

        if (null !== ($filters['tag'] ?? null) && '' !== $filters['tag']) {
            $platform = $this->connection->getDatabasePlatform();
            $query->andWhere('('.Tables::text($platform, 's.tags').' LIKE :tag OR '.Tables::text($platform, 'm.recipients').' LIKE :tag)')->setParameter('tag', '%'.str_replace(['%', '_'], ['\%', '\_'], $filters['tag']).'%');
        }

        $period = ['1h' => '-1 hour', '24h' => '-24 hours', '7d' => '-7 days'][$filters['period'] ?? ''] ?? null;
        if (null !== $period) {
            $query->andWhere('s.sent_at >= :since')->setParameter('since', Problems::time(new \DateTimeImmutable($period)));
        }

        // A window of its own, as written by Problems::time(): the agents' tools ask for any span, not the screen's three.
        if (null !== ($filters['from'] ?? null)) {
            $query->andWhere('s.sent_at >= :from')->setParameter('from', $filters['from']);
        }
        if (null !== ($filters['to'] ?? null)) {
            $query->andWhere('s.sent_at <= :to')->setParameter('to', $filters['to']);
        }
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $json): array
    {
        $decoded = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    /**
     * The last hour of each client, counted by the database rather than read send by send: calls, failures, a
     * sparkline of twelve five-minute slots (each column counts the sends from the start of a slot on), and the 95th
     * percentile of the durations, one ordered read per client.
     *
     * @param list<string> $names
     *
     * @return array<string, array{calls: int, failures: int, sparkline: list<int>, p95: ?int}>
     */
    private function hour(array $names, \DateTimeImmutable $now): array
    {
        $since = $now->modify('-60 minutes');
        $columns = '';
        $bounds = [];
        for ($slot = 1; $slot < 12; ++$slot) {
            $columns .= \sprintf(', SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) AS from_%d', $slot);
            $bounds[] = Problems::time($since->modify('+'.(300 * $slot).' seconds'));
        }
        $hour = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT partner, COUNT(*) AS calls, SUM(CASE WHEN category IS NULL THEN 0 ELSE 1 END) AS failures'.$columns.' FROM '.$this->tables->send.' WHERE partner IN (?) AND sent_at >= ? GROUP BY partner',
            [...$bounds, $names, Problems::time($since)],
            [...array_fill(0, \count($bounds), ParameterType::STRING), ArrayParameterType::STRING, ParameterType::STRING],
        ) as $row) {
            $from = [$this->int($row['calls'])];
            for ($slot = 1; $slot < 12; ++$slot) {
                $from[] = $this->int($row['from_'.$slot]);
            }
            $from[] = 0;
            $sparkline = [];
            for ($slot = 0; $slot < 12; ++$slot) {
                $sparkline[] = $from[$slot] - $from[$slot + 1];
            }
            $hour[\is_string($row['partner']) ? $row['partner'] : ''] = ['calls' => $from[0], 'failures' => $this->int($row['failures']), 'sparkline' => $sparkline, 'p95' => null];
        }

        $members = [];
        $parameters = [];
        foreach ($hour as $name => $counted) {
            $members[] = \sprintf('SELECT * FROM (SELECT partner, duration_ms FROM %s WHERE partner = ? AND sent_at >= ? ORDER BY duration_ms LIMIT 1 OFFSET %d) p95_%d', $this->tables->send, (int) min($counted['calls'] - 1, ceil($counted['calls'] * 0.95) - 1), \count($members));
            array_push($parameters, $name, Problems::time($since));
        }
        foreach (array_chunk($members, 100) as $i => $chunk) {
            foreach ($this->connection->fetchAllAssociative(implode(' UNION ALL ', $chunk), \array_slice($parameters, $i * 200, \count($chunk) * 2)) as $row) {
                if (\is_string($row['partner']) && isset($hour[$row['partner']])) {
                    $hour[$row['partner']]['p95'] = $this->int($row['duration_ms']);
                }
            }
        }

        return $hour;
    }

    private function time(mixed $value): \DateTimeImmutable
    {
        return Problems::parse($value) ?? new \DateTimeImmutable('@0');
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
