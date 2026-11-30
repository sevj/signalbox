<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;
use Signalbox\Error\Category;

/**
 * The messages' side of the log: a message's details and its timeline, from queued to sent or failed;
 * later, delivered or bounced when the provider reports it.
 *
 * @internal
 */
final readonly class Messages
{
    public const string QUEUED = 'queued';
    public const string SENDING = 'sending';
    public const string SENT = 'sent';
    public const string FAILED = 'failed';
    public const string HELD = 'held';
    public const string DELIVERED = 'delivered';
    public const string BOUNCED = 'bounced';

    public function __construct(
        private Connection $connection,
        private Problems $problems,
        private ProblemOpened $opened = new ProblemOpened(),
        private readonly Tables $tables = new Tables(),
    ) {
    }

    /**
     * @param list<string>                              $recipients
     * @param list<array{name: string, size: int|null}> $attachments
     */
    public function open(string $sendId, array $recipients, ?string $subject, ?string $template, array $attachments, string $status, ?string $body, ?\DateTimeImmutable $bodyUntil, ?string $detail = null): void
    {
        $this->connection->insert($this->tables->message, [
            'send_id' => $sendId,
            'recipients' => self::json($recipients),
            'subject' => null !== $subject ? mb_substr($subject, 0, 2000) : null,
            'template' => null !== $template ? mb_substr($template, 0, 255) : null,
            'attachments' => [] !== $attachments ? self::json($attachments) : null,
            'status' => $status,
            'timeline' => self::json([self::step($status, $detail)]),
            'body' => $body,
            'body_until' => null !== $bodyUntil ? Problems::time($bodyUntil) : null,
        ]);
    }

    public function exists(string $sendId): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM '.$this->tables->message.' WHERE send_id = ?', [$sendId]);
    }

    public function progress(string $sendId, string $status, ?string $detail = null): void
    {
        $this->append($sendId, $status, $detail, []);
    }

    /**
     * A step reported later by the provider. A delivered or bounced message stays so when a late
     * progress arrives: the step goes on the timeline, the status does not move back.
     */
    public function outcome(string $sendId, string $status, ?string $detail, bool $final): void
    {
        $current = $this->connection->fetchOne('SELECT status FROM '.$this->tables->message.' WHERE send_id = ?', [$sendId]);
        if (!$final && \in_array($current, [self::DELIVERED, self::BOUNCED], true)) {
            $this->append($sendId, $current, $detail, [], $status);

            return;
        }

        $this->append($sendId, $status, $detail, []);
    }

    public function sent(string $sendId, ?string $providerId, ?int $size, int $durationMs): void
    {
        $this->append($sendId, self::SENT, $providerId, ['provider_id' => null !== $providerId ? mb_substr($providerId, 0, 255) : null, 'size' => $size]);
        $this->connection->update($this->tables->send, ['duration_ms' => $durationMs], ['id' => $sendId]);
    }

    /**
     * Records the failure on the message and on its send, and groups it into a problem.
     */
    public function failed(Send $send, int $durationMs): void
    {
        $this->append($send->id, self::FAILED, $send->errorMessage, []);
        // The partner, channel and endpoint the send was opened with (the failure event may not know them).
        $row = $this->connection->fetchAssociative('SELECT partner, channel, method, endpoint, url, sent_at FROM '.$this->tables->send.' WHERE id = ?', [$send->id]) ?: [];
        $text = static fn (string $column, string $default): string => \is_string($row[$column] ?? null) ? $row[$column] : $default;
        $failure = new Send(
            id: $send->id,
            partner: $text('partner', $send->partner),
            channel: $text('channel', $send->channel),
            method: $text('method', $send->method),
            url: $text('url', $send->url),
            endpoint: $text('endpoint', $send->endpoint),
            status: $send->status,
            category: $send->category,
            errorCode: $send->errorCode,
            errorMessage: $send->errorMessage,
            durationMs: $durationMs,
            attempts: 1,
            requestId: null,
            sentAt: $send->sentAt,
        );
        $problem = $this->problems->record($failure);
        $this->opened->tell($failure, $problem);
        $this->connection->update($this->tables->send, [
            'category' => $send->category?->value,
            'status' => $send->status,
            'error_code' => $send->errorCode,
            'error_message' => $send->errorMessage,
            'duration_ms' => $durationMs,
            'problem_id' => $problem,
        ], ['id' => $send->id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $sendId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.$this->tables->message.' WHERE send_id = ?', [$sendId]);
        if (false === $row) {
            return null;
        }

        foreach (['recipients', 'attachments', 'timeline'] as $column) {
            $decoded = \is_string($row[$column]) ? json_decode($row[$column], true) : null;
            $row[$column] = \is_array($decoded) ? $decoded : [];
        }

        return $row;
    }

    /**
     * When the message was first recorded, for the duration of a queued message.
     */
    public function startedAt(string $sendId): ?\DateTimeImmutable
    {
        $at = $this->connection->fetchOne('SELECT sent_at FROM '.$this->tables->send.' WHERE id = ?', [$sendId]);

        return Problems::parse($at);
    }

    /**
     * Forgets the bodies past their retention and the details of pruned sends.
     */
    public function prune(\DateTimeImmutable $now): int
    {
        $count = (int) $this->connection->executeStatement('UPDATE '.$this->tables->message.' SET body = NULL, body_until = NULL WHERE body_until IS NOT NULL AND body_until < ?', [Problems::time($now)]);

        return $count + (int) $this->connection->executeStatement('DELETE FROM '.$this->tables->message.' WHERE send_id NOT IN (SELECT id FROM '.$this->tables->send.')');
    }

    public static function category(\Throwable $error): Category
    {
        $status = self::status($error);

        return null !== $status ? (Category::fromStatus($status) ?? Category::UnexpectedResponse) : Category::Network;
    }

    public static function status(\Throwable $error): ?int
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if (method_exists($e, 'getResponse')) {
                try {
                    $response = $e->getResponse();
                    if (\is_object($response) && method_exists($response, 'getStatusCode')) {
                        $status = $response->getStatusCode();

                        return \is_int($status) ? $status : null;
                    }
                } catch (\Throwable) {
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function append(string $sendId, string $status, ?string $detail, array $columns, ?string $step = null): void
    {
        $timeline = $this->connection->fetchOne('SELECT timeline FROM '.$this->tables->message.' WHERE send_id = ?', [$sendId]);
        if (!\is_string($timeline)) {
            return;
        }

        $steps = json_decode($timeline, true);
        $steps = \is_array($steps) ? $steps : [];
        $steps[] = self::step($step ?? $status, $detail);

        $this->connection->update($this->tables->message, ['status' => $status, 'timeline' => self::json($steps)] + array_filter($columns, static fn (mixed $v): bool => null !== $v), ['send_id' => $sendId]);
    }

    /**
     * @return array{at: string, status: string, detail: string|null}
     */
    private static function step(string $status, ?string $detail): array
    {
        return ['at' => Problems::time(new \DateTimeImmutable()), 'status' => $status, 'detail' => null !== $detail ? mb_substr($detail, 0, 500) : null];
    }

    /**
     * @param array<mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }
}
