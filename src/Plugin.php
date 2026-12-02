<?php

namespace lameco\mcpactivity;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Gc;
use craft\services\UserPermissions;
use craft\web\UrlManager;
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
    public const PERMISSION_VIEW = 'mcp-activity:view';

    // Craft requires its own "Access MCP Activity" permission for every CP URL under the plugin's handle,
    // and grants that permission only to plugins with a CP section.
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
                Craft::error('Pruning MCP activity failed: ' . $e->getMessage(), 'mcp-activity');
            }
        });

        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('mcp-activity', 'MCP Activity'),
                'permissions' => [
                    self::PERMISSION_VIEW => ['label' => Craft::t('mcp-activity', 'View MCP activity')],
                ],
            ];
        });

        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['mcp-activity'] = 'mcp-activity/activity/index';
            $event->rules['mcp-activity/<id:\\d+>'] = 'mcp-activity/activity/view';
        });
    }

    public function getCpNavItem(): ?array
    {
        if (!Craft::$app->getUser()->checkPermission(self::PERMISSION_VIEW)) {
            return null;
        }

        return [
            'label' => Craft::t('mcp-activity', 'MCP activity'),
            'url' => 'mcp-activity',
        ];
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
