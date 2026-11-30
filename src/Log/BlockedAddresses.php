<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Connection;

/**
 * Addresses nothing is sent to any more: after a hard bounce or a spam complaint, or blocked by an
 * operator. A message to them is held before it reaches the provider, so its reputation is not burnt.
 *
 * @internal
 */
final readonly class BlockedAddresses
{
    public const string HARD_BOUNCE = 'hard_bounce';
    public const string COMPLAINT = 'complaint';
    public const string OPERATOR = 'operator';

    public function __construct(private Connection $connection, private readonly Tables $tables = new Tables())
    {
    }

    /**
     * @param list<string> $addresses
     *
     * @return list<string> those of $addresses that are blocked, as given
     */
    public function blocked(array $addresses): array
    {
        if ([] === $addresses) {
            return [];
        }

        $normalized = array_map(self::normalize(...), $addresses);
        $found = $this->connection->fetchFirstColumn(
            'SELECT address FROM '.$this->tables->blocked.' WHERE address IN ('.implode(', ', array_fill(0, \count($normalized), '?')).')',
            $normalized,
        );

        return array_values(array_filter($addresses, static fn (string $address): bool => \in_array(self::normalize($address), $found, true)));
    }

    public function block(string $address, string $channel, string $reason, ?string $detail = null, ?string $by = null, ?string $sendId = null): void
    {
        $address = self::normalize($address);
        if (false !== $this->connection->fetchOne('SELECT 1 FROM '.$this->tables->blocked.' WHERE address = ?', [$address])) {
            return;
        }

        $this->connection->insert($this->tables->blocked, [
            'address' => $address,
            'channel' => $channel,
            'reason' => $reason,
            'detail' => $detail,
            'blocked_at' => Problems::time(new \DateTimeImmutable()),
            'blocked_by' => $by,
            'held' => 0,
            'last_send_id' => $sendId,
        ]);
    }

    public function unblock(string $address): bool
    {
        return (int) $this->connection->delete($this->tables->blocked, ['address' => self::normalize($address)]) > 0;
    }

    /**
     * @param list<string> $addresses
     */
    public function held(array $addresses, string $sendId): void
    {
        foreach ($addresses as $address) {
            $this->connection->executeStatement('UPDATE '.$this->tables->blocked.' SET held = held + 1, last_send_id = ? WHERE address = ?', [$sendId, self::normalize($address)]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM '.$this->tables->blocked.' ORDER BY blocked_at DESC');
    }

    public static function normalize(string $address): string
    {
        return mb_strtolower(trim($address));
    }
}
