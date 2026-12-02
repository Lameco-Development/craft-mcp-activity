<?php

namespace lameco\mcpactivity;

use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\services\Gc;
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

        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            (new CallRepository())->prune($this->getSettings()->retentionDays);
        });
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }
}
