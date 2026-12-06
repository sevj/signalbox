<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;

/**
 * The send log in the database. Sends are buffered and written at the end of the request, command or
 * message (and every 50 sends), never inside the caller's transaction.
 *
 * @internal
 */
final class DbalSendLog implements SendLogInterface
{
    public const string PROBLEM_OPENED = ProblemOpened::TYPE;
    private const int BATCH = 50;

    /** @var list<Send> */
    private array $pending = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Problems $problems,
        private readonly ProblemOpened $opened = new ProblemOpened(),
        private readonly Tables $tables = new Tables(),
    ) {
    }

    public function record(Send $send): void
    {
        $this->pending[] = $send;
        if (\count($this->pending) >= self::BATCH) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $send) {
            $problem = $this->problems->record($send);
            $this->connection->insert($this->tables->send, [
                'id' => $send->id,
                'problem_id' => $problem,
                'channel' => $send->channel,
                'partner' => $send->partner,
                'method' => $send->method,
                'url' => $send->url,
                'endpoint' => mb_substr($send->endpoint, 0, 255),
                'status' => $send->status,
                'category' => $send->category?->value,
                'error_code' => null !== $send->errorCode ? mb_substr($send->errorCode, 0, 255) : null,
                'error_message' => $send->errorMessage,
                'duration_ms' => $send->durationMs,
                'attempts' => $send->attempts,
                'request_id' => $send->requestId,
                'cause' => $send->cause,
                'work' => $send->work,
                'origin' => $send->origin,
                'tags' => [] !== $send->tags ? json_encode($send->tags, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) : null,
                'body_excerpt' => $send->bodyExcerpt,
                'sent_at' => Problems::time($send->sentAt),
            ]);

            $this->opened->tell($send, $problem);
        }
    }

    public function __destruct()
    {
        try {
            $this->flush();
        } catch (\Throwable) {
            // The connection may already be closed at shutdown: losing log lines must not break the app.
        }
    }
}
