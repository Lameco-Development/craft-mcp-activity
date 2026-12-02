<?php

use craft\helpers\App;
use craft\log\MessageProcessor;
use craft\log\MonologTarget;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;

// Retain test diagnostics without daily rotation: a long suite can cross midnight,
// when the rotating handler probes the next day's file before it exists.
return [
    // Craft's MySQL advisory locks are server-wide: isolate disposable databases on one server.
    // Subprocesses using the same database must still share the same native lock namespace.
    'id' => 'craft-mcp-activity-tests-' . App::env('CRAFT_DB_DATABASE'),
    'components' => [
        'log' => [
            'monologTargetConfig' => [
                'logger' => static fn(MonologTarget $target): Logger => new Logger(
                    $target->getName(),
                    [new StreamHandler(App::parseEnv('@storage/logs/test-' . $target->getName() . '.log'))],
                    [new PsrLogMessageProcessor(), new MessageProcessor()],
                ),
            ],
        ],
    ],
];
