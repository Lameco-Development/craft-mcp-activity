<?php

namespace lameco\mcpactivity;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\services\Gc;
use craft\web\UrlManager;
use lameco\mcpactivity\log\ActivityFilter;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\models\Settings;
use lameco\mcpactivity\web\EntrySidebar;
use yii\base\Event;

/**
 * Logs the calls made on Craft's native authenticated MCP server.
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    // Craft's own "Access MCP Activity" permission, which exists only for plugins with a CP section,
    // is the single gate for every MCP activity screen.
    public const PERMISSION_ACCESS = 'accessPlugin-mcp-activity';

    public bool $hasCpSection = true;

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
                Craft::error('Pruning MCP activity failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            }
        });

        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['mcp-activity'] = 'mcp-activity/activity/index';
            $event->rules['mcp-activity/<id:\\d+>'] = 'mcp-activity/activity/view';
        });

        $this->registerEntrySidebar();
    }

    /**
     * Adds the MCP activity panel to the entry edit sidebar, below the blocks of other plugins.
     */
    private function registerEntrySidebar(): void
    {
        // Handlers run in the order they were added, and plugins add theirs during init or, like SEOmatic,
        // in a Plugins::EVENT_AFTER_LOAD_PLUGINS listener. Craft's init event fires after both.
        Craft::$app->onInit(function() {
            Event::on(Entry::class, Element::EVENT_DEFINE_SIDEBAR_HTML, function(DefineHtmlEvent $event) {
                /** @var Entry $entry */
                $entry = $event->sender;

                // The panel is extra information; failing to render it must not break editing the entry.
                try {
                    if ($entry->id !== null && self::isMcpEnabled() && Craft::$app->getUser()->checkPermission(self::PERMISSION_ACCESS)) {
                        $event->html .= Craft::$container->get(EntrySidebar::class)->html($entry);
                    }
                } catch (\Throwable $e) {
                    Craft::error('Rendering the MCP activity sidebar failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
                }
            });
        });
    }

    /**
     * Whether Craft's authenticated MCP server is on. The plugin's screens follow it (R35): while it is off,
     * nothing new is logged, so the stored calls stay out of sight until it is switched back on.
     */
    public static function isMcpEnabled(): bool
    {
        return Craft::$app->get('mcp')->getSettings()->enabled;
    }

    public function getCpNavItem(): ?array
    {
        if (!self::isMcpEnabled()) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('mcp-activity', 'MCP activity');
        // A name from Craft's own icon set, which the CP nav renders itself.
        $item['icon'] = 'clock-rotate-left';

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
