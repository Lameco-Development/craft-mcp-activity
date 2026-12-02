<?php

namespace lameco\mcpactivity;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\services\Gc;
use lameco\mcpactivity\log\ActivityFilter;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\models\Settings;
use yii\base\Event;

/**
 * Logs the calls made on Craft's native authenticated MCP server.
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public function init(): void
    {
        parent::init();

        // Craft applies MCP filters to its authenticated action only.
        Craft::$app->getConfig()->getMcp()->filters['mcp-activity'] = ActivityFilter::class;

        // GC can run during application startup and before Craft's own cleanup,
        // so a failed prune must not abort the request or the rest of GC.
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            try {
                Craft::$container->get(CallRepository::class)->prune($this->getSettings()->retentionDays);
            } catch (\Throwable $e) {
                Craft::error('Pruning MCP activity failed: ' . $e->getMessage(), 'mcp-activity');
            }
        });
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
