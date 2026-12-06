<?php

declare(strict_types=1);

namespace Signalbox\Log;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * The names of Signalbox's tables, after the `table_prefix` option (`signalbox_` by default).
 *
 * @internal
 */
final readonly class Tables
{
    public string $send;
    public string $problem;
    public string $message;
    public string $blocked;
    public string $file;
    public string $outcome;

    public function __construct(public string $prefix = 'signalbox_')
    {
        $this->send = $prefix.'send';
        $this->problem = $prefix.'problem';
        $this->message = $prefix.'message';
        $this->blocked = $prefix.'blocked_address';
        $this->file = $prefix.'file';
        $this->outcome = $prefix.'outcome';
    }

    /**
     * A JSON column read as text, for LIKE: PostgreSQL has no LIKE on `json`, MySQL none on its JSON type.
     */
    public static function text(AbstractPlatform $platform, string $column): string
    {
        return match (true) {
            $platform instanceof PostgreSQLPlatform => $column.'::text',
            $platform instanceof AbstractMySQLPlatform => 'CAST('.$column.' AS CHAR)',
            default => $column,
        };
    }

    /**
     * A date column cut to its hour, "Y-m-d H" in UTC as it is stored, for the database to group by: SQLite keeps
     * the date as text, the others need it formatted.
     */
    public static function hour(AbstractPlatform $platform, string $column): string
    {
        return match (true) {
            $platform instanceof PostgreSQLPlatform => "TO_CHAR($column, 'YYYY-MM-DD HH24')",
            $platform instanceof AbstractMySQLPlatform => "DATE_FORMAT($column, '%Y-%m-%d %H')",
            default => "SUBSTR($column, 1, 13)",
        };
    }
}
