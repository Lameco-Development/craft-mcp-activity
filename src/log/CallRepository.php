<?php

namespace lameco\mcpactivity\log;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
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
     * The condition for calls that touched an element itself, as the element or as a draft or revision of it.
     * An item that only names the element as its owner, such as a nested entry, does not count.
     *
     * @return array<int|string, mixed>
     */
    public function elementCondition(int $elementId): array
    {
        $queryBuilder = Craft::$app->getDb()->getQueryBuilder();

        return ['or',
            $queryBuilder->jsonContains('[[elements]]', [['elementId' => $elementId]]),
            $queryBuilder->jsonContains('[[elements]]', [['canonicalId' => $elementId]]),
        ];
    }

    /**
     * The latest calls that touched an element, newest first, each with only the `elements` items about that element.
     *
     * @return list<array<string, mixed>>
     */
    public function forElement(int $canonicalId, int $limit = 25): array
    {
        $rows = $this->query()
            ->where($this->elementCondition($canonicalId))
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map(function(array $row) use ($canonicalId) {
            $elements = $row['elements'] !== null ? Json::decode($row['elements']) : [];
            $row['elements'] = array_values(array_filter(
                is_array($elements) ? $elements : [],
                fn($item) => is_array($item) && (
                    (int)($item['elementId'] ?? 0) === $canonicalId || (int)($item['canonicalId'] ?? 0) === $canonicalId
                ),
            ));

            return $row;
        }, $rows);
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
