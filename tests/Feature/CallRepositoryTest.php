<?php

use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\Plugin;
use markhuot\craftpest\factories\User;

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function callRow(array $overrides = []): array
{
    return [
        'requestUid' => StringHelper::UUID(),
        'userId' => null,
        'userLabel' => 'editor@example.com',
        'oauthClientId' => 'client-1',
        'clientLabel' => 'Claude',
        'clientInfoName' => 'claude-ai',
        'clientInfoVersion' => '1.0',
        'sessionId' => 'session-1',
        'method' => 'tools/call',
        'capability' => 'entries.save',
        'outcome' => 'success',
        'errorMessage' => null,
        'arguments' => ['entryId' => 12, 'title' => ['length' => 5]],
        'argumentsHash' => str_repeat('a', 64),
        'elements' => [['id' => 12, 'type' => 'craft\\elements\\Entry']],
        'durationMs' => 42,
        ...$overrides,
    ];
}

function daysAgo(int $days): string
{
    return Db::prepareDateForDb(new DateTime("-{$days} days"));
}

it('saves a call and reads it back', function() {
    $repository = new CallRepository();
    $row = callRow();

    $repository->save($row);

    $stored = $repository->query()->where(['requestUid' => $row['requestUid']])->one();
    // MySQL's JSON type reorders object keys; MariaDB keeps them.
    $arguments = Json::decode($stored['arguments']);
    ksort($arguments);
    $expectedArguments = $row['arguments'];
    ksort($expectedArguments);
    expect($stored)->not->toBeNull()
        ->and($stored['method'])->toBe('tools/call')
        ->and($stored['capability'])->toBe('entries.save')
        ->and($stored['outcome'])->toBe('success')
        ->and((int)$stored['durationMs'])->toBe(42)
        ->and($arguments)->toBe($expectedArguments)
        ->and(Json::decode($stored['elements']))->toBe($row['elements'])
        ->and($stored['dateCreated'])->not->toBeNull();
});

it('keeps the row with the label when the user is deleted', function() {
    $user = User::factory()->create();
    $repository = new CallRepository();
    $repository->save(callRow(['userId' => $user->id, 'requestUid' => $uid = StringHelper::UUID()]));

    Craft::$app->getElements()->deleteElement($user, true);

    $row = $repository->query()->where(['requestUid' => $uid])->one();
    expect($row)->not->toBeNull()
        ->and($row['userId'])->toBeNull()
        ->and($row['userLabel'])->toBe('editor@example.com');
});

it('prunes rows older than the retention period', function() {
    $repository = new CallRepository();
    $repository->save(callRow(['capability' => 'old', 'dateCreated' => daysAgo(91)]));
    $repository->save(callRow(['capability' => 'recent', 'dateCreated' => daysAgo(89)]));

    expect($repository->prune(90))->toBe(1)
        ->and($repository->query()->select('capability')->column())->toBe(['recent']);
});

it('keeps every row when retention is zero', function() {
    $repository = new CallRepository();
    $repository->save(callRow(['dateCreated' => daysAgo(4000)]));

    expect($repository->prune(0))->toBe(0)
        ->and((int)$repository->query()->count())->toBe(1);
});

it('prunes during garbage collection using retentionDays', function() {
    Plugin::getInstance()->setSettings(['retentionDays' => 30]);
    $repository = new CallRepository();
    $repository->save(callRow(['capability' => 'old', 'dateCreated' => daysAgo(31)]));
    $repository->save(callRow(['capability' => 'recent', 'dateCreated' => daysAgo(29)]));

    Craft::$app->getGc()->run(true);

    expect($repository->query()->select('capability')->column())->toBe(['recent']);
});

it('keeps garbage collection running when pruning fails', function() {
    $repository = new class () extends CallRepository {
        public bool $pruned = false;

        public function prune(int $retentionDays): int
        {
            $this->pruned = true;
            throw new RuntimeException('Delete failed');
        }
    };
    Craft::$container->set(CallRepository::class, fn() => $repository);

    try {
        Craft::$app->getGc()->run(true);
    } finally {
        Craft::$container->clear(CallRepository::class);
    }

    expect($repository->pruned)->toBeTrue();
});
