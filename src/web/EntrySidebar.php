<?php

namespace lameco\mcpactivity\web;

use Craft;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\web\View;
use DateTime;
use lameco\mcpactivity\log\CallRepository;

/**
 * The MCP activity panel in an entry's edit sidebar: its latest events, grouped by day.
 */
class EntrySidebar
{
    public const LIMIT = 5;

    /**
     * The app's name is self-reported and can be any length; the sidebar shows this much of it.
     */
    private const APP_NAME_LENGTH = 30;

    /**
     * How many calls one read takes: a run of identical events can span many calls.
     */
    private const PAGE_SIZE = 25;

    /**
     * How many calls the panel counts at most (R43): each read scans the log's JSON, which no index serves, so a
     * longer run shows its count as at least this many.
     */
    private const MAX_CALLS = 100;

    /**
     * How many calls past MAX_CALLS the panel reads, in one read, for one that tells whether the last row's run
     * goes on: calls without a valid date or an item about the entry tell nothing, and reading on past them
     * would scan the log again for each.
     */
    private const LOOKAHEAD = 5;

    public function __construct(
        private readonly CallRepository $repository,
        private readonly CallFormatter $formatter,
    ) {
    }

    /**
     * The panel's HTML, or an empty string when no MCP call touched the entry.
     */
    public function html(Entry $entry): string
    {
        $canonicalId = (int)$entry->getCanonicalId();
        $formatter = Craft::$app->getFormatter();
        $days = [];

        foreach ($this->rows($canonicalId) as $row) {
            ['call' => $call, 'item' => $item, 'date' => $date] = $row;
            $day = $date->format('Y-m-d');
            $days[$day]['label'] ??= $formatter->asDate($date, 'long');
            // One translatable sentence, so a language can put the user and the action in its own order.
            $sentence = Craft::t('mcp-activity', '{user} {action}', [
                'user' => $this->formatter->userLinkHtml($call),
                'action' => Html::encode($this->action($item)),
            ]);
            if ($row['count'] > 1 || $row['isCapped']) {
                $count = $row['isCapped']
                    ? Craft::t('mcp-activity', '({count}+×)', ['count' => $row['count']])
                    : Craft::t('mcp-activity', '({count}×)', ['count' => $row['count']]);
                // A non-breaking space, so the count never wraps onto a line of its own.
                $sentence .= "\u{00A0}" . Html::encode($count);
            }
            $days[$day]['events'][] = [
                'time' => $formatter->asTime($date, 'short'),
                'datetime' => $date->format(DATE_ATOM),
                'sentenceHtml' => $sentence,
                'linkHtml' => $this->linkHtml($item),
                'viaHtml' => $this->viaHtml($call),
            ];
        }

        if ($days === []) {
            return '';
        }

        return Craft::$app->getView()->renderTemplate('mcp-activity/_sidebar', [
            'days' => array_values($days),
            'listUrl' => UrlHelper::cpUrl('mcp-activity', ['elementId' => $canonicalId]),
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * The latest events, newest first, with consecutive identical events merged into one row: at most LIMIT rows,
     * each shown with the time of its latest event. Past MAX_CALLS calls, the first usable call of the next
     * LOOKAHEAD tells whether the last row's run goes on.
     *
     * @return list<array{key: list<mixed>, call: array<string, mixed>, item: array<string, mixed>, date: DateTime, count: int, isCapped: bool}>
     */
    private function rows(int $canonicalId): array
    {
        $rows = [];
        $beforeId = null;
        $read = 0;
        while ($read < self::MAX_CALLS) {
            $limit = min(self::PAGE_SIZE, self::MAX_CALLS - $read);
            $calls = $this->repository->forElement($canonicalId, $limit, $beforeId);
            foreach ($calls as $call) {
                $beforeId = (int)$call['id'];
                $read++;
                $date = DateTimeHelper::toDateTime($call['dateCreated']);
                if ($date === false) {
                    continue;
                }
                // A call can name the entry in more than one item, so the limit holds for events, not calls.
                foreach ($call['elements'] as $item) {
                    $key = $this->mergeKey($date, $call, $item);
                    $last = array_key_last($rows);
                    if ($last !== null && $rows[$last]['key'] === $key) {
                        $rows[$last]['count']++;
                        continue;
                    }
                    // The last row's count is complete once a different event follows it.
                    if (count($rows) === self::LIMIT) {
                        return $rows;
                    }
                    $rows[] = ['key' => $key, 'call' => $call, 'item' => $item, 'date' => $date, 'count' => 1, 'isCapped' => false];
                }
            }
            if (count($calls) < $limit) {
                return $rows;
            }
        }

        // Without a usable call among them, the last row's count is taken as complete.
        foreach ($this->repository->forElement($canonicalId, self::LOOKAHEAD, $beforeId) as $call) {
            $date = DateTimeHelper::toDateTime($call['dateCreated']);
            $item = $call['elements'][0] ?? null;
            if ($date !== false && $item !== null) {
                return $this->withoutCutOffRun($rows, $this->mergeKey($date, $call, $item));
            }
        }

        return $rows;
    }

    /**
     * The rows once the first call past MAX_CALLS is known: when it continues the last row, that row's count is
     * unknown, so it is left out when rows above it are complete and marked as capped when it is the only row.
     *
     * @param list<array{key: list<mixed>, call: array<string, mixed>, item: array<string, mixed>, date: DateTime, count: int, isCapped: bool}> $rows
     * @param list<mixed> $nextKey
     * @return list<array{key: list<mixed>, call: array<string, mixed>, item: array<string, mixed>, date: DateTime, count: int, isCapped: bool}>
     */
    private function withoutCutOffRun(array $rows, array $nextKey): array
    {
        $last = array_key_last($rows);
        if ($last === null || $rows[$last]['key'] !== $nextKey) {
            return $rows;
        }
        if ($last > 0) {
            array_pop($rows);
        } else {
            $rows[0]['isCapped'] = true;
        }

        return $rows;
    }

    /**
     * What makes two events the same row: the day, the user, the action, the app and the draft or revision, with
     * its site: the draft's or revision's link opens it on that site.
     *
     * @param array<string, mixed> $call
     * @param array<string, mixed> $item
     * @return list<mixed>
     */
    private function mergeKey(DateTime $date, array $call, array $item): array
    {
        return [
            $date->format('Y-m-d'),
            $call['userId'] !== null ? (int)$call['userId'] : 'label:' . $call['userLabel'],
            (string)($item['action'] ?? ''),
            ($item['draftId'] ?? null) !== null ? (int)$item['elementId'] : null,
            ($item['revisionId'] ?? null) !== null ? (int)$item['revisionId'] : null,
            ($item['draftId'] ?? null) !== null || ($item['revisionId'] ?? null) !== null ? (int)($item['siteId'] ?? 0) : null,
            $this->formatter->appName($call),
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function action(array $item): string
    {
        $isDraft = ($item['draftId'] ?? null) !== null;

        return match ([$item['action'] ?? '', $isDraft]) {
            ['saved', true] => Craft::t('mcp-activity', 'edited a draft'),
            ['deleted', true] => Craft::t('mcp-activity', 'deleted a draft'),
            ['saved', false] => Craft::t('mcp-activity', 'saved'),
            ['restored', true] => Craft::t('mcp-activity', 'restored a draft'),
            ['deleted', false] => Craft::t('mcp-activity', 'deleted'),
            ['restored', false] => Craft::t('mcp-activity', 'restored'),
            default => (string)($item['action'] ?? ''),
        };
    }

    /**
     * "via" and the app's name, cut short with its full name in the title, or null when the call names no app.
     *
     * @param array<string, mixed> $call
     */
    private function viaHtml(array $call): ?string
    {
        $name = $this->formatter->appName($call);
        // The name can be "0", which PHP treats as empty.
        if ($name === null || $name === '') {
            return null;
        }
        $isCut = mb_strlen($name) > self::APP_NAME_LENGTH;
        $app = Html::tag('span', $this->formatter->breakableHtml($isCut ? mb_substr($name, 0, self::APP_NAME_LENGTH) . '…' : $name), [
            'title' => $isCut ? $name : null,
        ]);

        return Craft::t('mcp-activity', 'via {app}', ['app' => $app]);
    }

    /**
     * A small link to the draft or revision the event produced, or null when it cannot be linked; an event
     * on the entry itself needs none.
     * Drafts are resolved by their own element ID (R28).
     *
     * @param array<string, mixed> $item
     */
    private function linkHtml(array $item): ?string
    {
        $type = (string)($item['type'] ?? '');
        $siteId = isset($item['siteId']) ? (int)$item['siteId'] : null;

        if (($item['draftId'] ?? null) !== null) {
            return $this->formatter->linkHtml($type, (int)$item['elementId'], $siteId, Craft::t('mcp-activity', 'draft'));
        }
        if (($item['revisionId'] ?? null) !== null) {
            return $this->formatter->linkHtml($type, (int)$item['revisionId'], $siteId, Craft::t('mcp-activity', 'revision'));
        }

        return null;
    }
}
