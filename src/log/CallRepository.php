<?php

namespace lameco\mcpactivity\log;

use craft\db\Query;
use craft\helpers\Db;
use DateTime;

/**
 * Reads and writes logged MCP calls.
 */
class CallRepository
{
    public const TABLE = '{{%mcpactivity_calls}}';

    /**
     * @param array<string, mixed> $row Column values; `arguments` and `elements` as arrays, which the JSON columns encode.
     */
    public function save(array $row): void
    {
        Db::insert(self::TABLE, $row);
    }

    public function query(): Query
    {
        return (new Query())->from(self::TABLE);
    }

    /**
     * Deletes calls older than the retention period; `0` keeps every call.
     *
     * @return int The number of deleted calls.
     */
    public function prune(int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        $cutoff = Db::prepareDateForDb(new DateTime("-{$retentionDays} days"));

        return Db::delete(self::TABLE, ['<', 'dateCreated', $cutoff]);
    }
}
