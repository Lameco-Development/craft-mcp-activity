<?php

use lameco\mcpactivity\log\ArgumentSummary;

it('keeps identifiers, numbers and booleans', function() {
    expect((new ArgumentSummary())->summarize([
        'id' => 12, 'uid' => 'a1b2…', 'sectionHandle' => 'news', 'type' => 'entry', 'siteId' => 1, 'enabled' => true,
    ]))->toBe(['id' => 12, 'uid' => 'a1b2…', 'sectionHandle' => 'news', 'type' => 'entry', 'siteId' => 1, 'enabled' => true]);
});

it('keeps every identifier kind and the items of an identifier list', function() {
    $arguments = [
        'entryId' => 'x', 'relatedIds' => ['a', 'b'], 'ownerUid' => 'u', 'handle' => 'blog', 'elementType' => 'craft\elements\Entry',
        'operation' => 'update', 'mode' => 'draft', 'status' => 'live', 'ratio' => 1.5, 'parent' => null,
    ];
    expect((new ArgumentSummary())->summarize($arguments))->toBe($arguments);
});

it('replaces other strings with their length', function() {
    expect((new ArgumentSummary())->summarize(['fields' => ['body' => 'Hello world']]))
        ->toBe(['fields' => ['body' => ['length' => 11]]]);
});

it('measures length in characters, not bytes', function() {
    expect((new ArgumentSummary())->summarize(['title' => 'Café']))
        ->toBe(['title' => ['length' => 4]]);
});

it('redacts sensitive keys before anything else', function() {
    $marker = Craft::$app->getSecurity()->redactIfSensitive('password', 'x');

    expect((new ArgumentSummary())->summarize([
        'password' => 'x',
        'tokenId' => 'abc',
        'apiKey' => 12345,
        'secret' => ['first', 'second'],
        'nested' => ['accessToken' => 'secret-value', 'enabled' => true],
    ]))->toBe([
        'password' => $marker,
        'tokenId' => Craft::$app->getSecurity()->redactIfSensitive('token', 'abc'),
        'apiKey' => Craft::$app->getSecurity()->redactIfSensitive('key', '12345'),
        'secret' => [
            Craft::$app->getSecurity()->redactIfSensitive('secret', 'first'),
            Craft::$app->getSecurity()->redactIfSensitive('secret', 'second'),
        ],
        'nested' => [
            'accessToken' => Craft::$app->getSecurity()->redactIfSensitive('token', 'secret-value'),
            'enabled' => true,
        ],
    ])->and($marker)->not->toBe('x');
});

it('handles missing, list and deeply nested arguments within the size cap', function() {
    $summary = new ArgumentSummary();

    expect($summary->summarize([]))->toBe([])
        ->and($summary->summarize(['tags' => ['one', 'three']]))
        ->toBe(['tags' => [['length' => 3], ['length' => 5]]])
        ->and($summary->summarize(['a' => ['b' => ['c' => ['d' => ['e' => 'deep', 'n' => 3]]]]]))
        ->toBe(['a' => ['b' => ['c' => ['d' => ['e' => ['length' => 4], 'n' => 3]]]]]);

    $manyIds = ['entryIds' => range(1, 3000), 'sectionHandle' => 'news'];
    $truncated = $summary->summarize($manyIds);
    expect($truncated)->toBe(['entryIds' => ['truncated' => true], 'sectionHandle' => ['truncated' => true]])
        ->and(strlen(json_encode($truncated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->toBeLessThanOrEqual(8192);

    $manyKeys = [];
    for ($i = 0; $i < 2000; $i++) {
        $manyKeys["field$i"] = $i;
    }
    expect(strlen(json_encode($summary->summarize($manyKeys), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))->toBeLessThanOrEqual(8192);
});

it('hashes with the security key', function() {
    $s = new ArgumentSummary();
    expect($s->hash(['a' => 'b']))->toBe($s->hash(['a' => 'b']))
        ->toMatch('/^[0-9a-f]{64}$/')
        ->and($s->hash(['a' => 'b']))->not->toBe(hash('sha256', '{"a":"b"}'));

    $general = Craft::$app->getConfig()->getGeneral();
    $original = $general->securityKey;
    $first = $s->hash(['a' => 'b']);
    try {
        $general->securityKey = $original . '-other';
        expect($s->hash(['a' => 'b']))->not->toBe($first);
    } finally {
        $general->securityKey = $original;
    }
});

it('hashes the same arguments the same regardless of key order', function() {
    $s = new ArgumentSummary();
    expect($s->hash(['b' => 1, 'a' => ['y' => 2, 'x' => 3]]))->toBe($s->hash(['a' => ['x' => 3, 'y' => 2], 'b' => 1]))
        ->and($s->hash(['list' => [1, 2]]))->not->toBe($s->hash(['list' => [2, 1]]))
        ->and($s->hash(['a' => 'b']))->not->toBe($s->hash(['a' => 'c']));
});
