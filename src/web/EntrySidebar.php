<?php

namespace lameco\mcpactivity\web;

use Craft;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use craft\web\View;
use lameco\mcpactivity\log\CallRepository;

/**
 * The MCP activity panel in an entry's edit sidebar: its latest events, grouped by day.
 */
class EntrySidebar
{
    public const LIMIT = 5;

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
        $count = 0;

        foreach ($this->repository->forElement($canonicalId, self::LIMIT) as $call) {
            $date = DateTimeHelper::toDateTime($call['dateCreated']);
            if ($date === false) {
                continue;
            }
            $day = $date->format('Y-m-d');
            $days[$day]['label'] ??= $formatter->asDate($date, 'long');

            foreach ($call['elements'] as $item) {
                // A call can name the entry in more than one item, so the limit holds for events, not calls.
                if ($count++ >= self::LIMIT) {
                    break 2;
                }
                $days[$day]['events'][] = [
                    'time' => $formatter->asTime($date, 'short'),
                    'userHtml' => $this->formatter->userHtml($call),
                    'action' => $this->action($item),
                    'icon' => $this->icon($item),
                    'linkHtml' => $this->linkHtml($item),
                    'app' => (string)$this->formatter->appName($call),
                ];
            }
        }

        $days = array_filter($days, fn(array $day) => !empty($day['events']));
        if ($days === []) {
            return '';
        }

        return Craft::$app->getView()->renderTemplate('mcp-activity/_sidebar', [
            'days' => array_values($days),
            'listUrl' => UrlHelper::cpUrl('mcp-activity', ['elementId' => $canonicalId]),
        ], View::TEMPLATE_MODE_CP);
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
     * The name of the icon in Craft's own set for the event's action.
     *
     * @param array<string, mixed> $item
     */
    private function icon(array $item): ?string
    {
        return match ($item['action'] ?? '') {
            'saved' => 'pencil',
            'deleted' => 'trash',
            'restored' => 'arrow-rotate-left',
            default => null,
        };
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
