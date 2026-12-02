<?php

use craft\enums\CmsEdition;
use markhuot\craftpest\test\RefreshesDatabase;
use markhuot\craftpest\test\TestCase;

pest()->extend(TestCase::class)->use(RefreshesDatabase::class)
    ->beforeAll(function() {
        // Use Craft's normal DI seam for the PHP 8.5-compatible test requests.
        Craft::$container->set(markhuot\craftpest\http\requests\GetRequest::class, lameco\mcpactivity\tests\Support\Requests\GetRequest::class);
        Craft::$container->set(markhuot\craftpest\http\requests\PostRequest::class, lameco\mcpactivity\tests\Support\Requests\PostRequest::class);

        // craft-pest installs Craft Solo and without this plugin. Both are fixed before any test
        // opens its rolled-back transaction, so they hold for the whole run.
        if (Craft::$app->edition !== CmsEdition::Pro) {
            Craft::$app->getProjectConfig()->set('system.edition', CmsEdition::Pro->handle());
            Craft::$app->setEdition(CmsEdition::Pro);
        }

        if (!Craft::$app->getPlugins()->isPluginInstalled('mcp-activity')) {
            Craft::$app->getPlugins()->installPlugin('mcp-activity');
        }

        // A test database that installed the plugin before its latest migrations gets them now.
        $plugin = Craft::$app->getPlugins()->getPlugin('mcp-activity');
        $plugin->getMigrator()->up();
        if (Craft::$app->getPlugins()->getStoredPluginInfo($plugin->id)['schemaVersion'] !== $plugin->schemaVersion) {
            Craft::$app->getPlugins()->updatePluginVersionInfo($plugin);
        }

        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    })
    ->beforeEach(function() {
        // Keep caches local to each test.
        Craft::$app->set('cache', new \yii\caching\ArrayCache());
        // New tests always begin with the shipped settings.
        $plugin = lameco\mcpactivity\Plugin::getInstance();
        if ($settings = $plugin->getSettings()) {
            $plugin->setSettings((new ($settings::class)())->getAttributes());
        }
    })
    ->afterEach(function() {
        // craft-pest saves the debug toolbar's data after every test, and its log keeps every
        // message since the run began; saving that over and over exhausts memory in a long run.
        if ($debug = craft\debug\Module::getInstance()) {
            $debug->logTarget->messages = [];
        }
    })
    ->in('Feature', 'Unit');
