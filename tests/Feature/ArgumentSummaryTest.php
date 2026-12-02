<?php

use lameco\mcpactivity\log\ArgumentSummary;

it('keeps identifiers, numbers and booleans', function() {
    expect((new ArgumentSummary())->summarize([
        'id' => 12, 'uid' => '5f0c8a2e-3b1d-4c6a-9e7f-0a1b2c3d4e5f', 'sectionHandle' => 'news', 'type' => 'entry', 'siteId' => 1, 'enabled' => true,
    ]))->toBe(['id' => 12, 'uid' => '5f0c8a2e-3b1d-4c6a-9e7f-0a1b2c3d4e5f', 'sectionHandle' => 'news', 'type' => 'entry', 'siteId' => 1, 'enabled' => true]);
});

it('keeps every identifier kind and the items of an identifier list', function() {
    $arguments = [
        'entryId' => '42', 'relatedIds' => [1, '2'], 'ownerUid' => 'A1B2C3D4-E5F6-4789-8ABC-DEF012345678', 'handle' => 'blog',
        'fieldhandle' => 'body_text', 'elementType' => 'craft\elements\Entry',
        'operation' => 'update', 'mode' => 'draft', 'status' => 'live', 'ratio' => 1.5, 'parent' => null,
    ];
    expect((new ArgumentSummary())->summarize($arguments))->toBe($arguments);
});

it('summarizes a string under an identifier key unless it is a real identifier', function() {
    $text = 'Please rewrite the intro paragraph';

    expect((new ArgumentSummary())->summarize([
        'fields' => ['operation' => $text],
        'siteId' => '192.0.2.10',
        'entryId' => 'x',
        'uid' => 'a1b2',
        'sectionHandle' => 'news letter',
        'handle' => str_repeat('a', 65),
        'status' => 'live now!',
    ]))->toBe([
        'fields' => ['operation' => ['length' => mb_strlen($text)]],
        'siteId' => ['length' => 10],
        'entryId' => ['length' => 1],
        'uid' => ['length' => 4],
        'sectionHandle' => ['length' => 11],
        'handle' => ['length' => 65],
        'status' => ['length' => 9],
    ]);
});

it('summarizes dotted addresses and trailing newlines under identifier keys', function() {
    expect((new ArgumentSummary())->summarize([
        'operation' => '192.0.2.10',
        'status' => '10.0.0.1',
        'mode' => 'fe80::1',
        'type' => 'localhost:8080',
        'sectionHandle' => "news\n",
        'entryId' => "42\n",
    ]))->toBe([
        'operation' => ['length' => 10],
        'status' => ['length' => 8],
        'mode' => ['length' => 7],
        'type' => ['length' => 14],
        'sectionHandle' => ['length' => 5],
        'entryId' => ['length' => 3],
    ]);
});

it('replaces a key that is not a plain name by its position, and summarizes its value as usual', function() {
    expect((new ArgumentSummary())->summarize([
        'entryId' => 4,
        'apiKey-ABC123!' => 'SECRET',
        'note: call me on 0612345678' => ['entryId' => 5, 'text' => 'hello'],
        'list' => ['a b' => 1],
    ]))->toBe([
        'entryId' => 4,
        '#1' => '••••••••',
        '#2' => ['entryId' => 5, 'text' => ['length' => 5]],
        'list' => ['#0' => 1],
    ]);
});

it('keeps nothing verbatim as an identifier inside custom field values', function() {
    expect((new ArgumentSummary())->summarize([
        'fields' => [
            'operation' => 'Draft',
            'siteId' => 3,
            'twitterHandle' => 'johndoe',
            'matrix' => [['type' => 'text', 'entryIds' => ['7'], 'password' => 'x', 'ratio' => 1e400]],
        ],
        'entry' => ['fields' => ['relatedIds' => ['12']]],
    ]))->toBe([
        'fields' => [
            'operation' => ['length' => 5],
            'siteId' => 3,
            'twitterHandle' => ['length' => 7],
            'matrix' => [['type' => ['length' => 4], 'entryIds' => [['length' => 1]], 'password' => '••••••••', 'ratio' => ['nonFinite' => true]]],
        ],
        'entry' => ['fields' => ['relatedIds' => [['length' => 2]]]],
    ]);
});

it('passes identifier status only to the direct items of a scalar list', function() {
    expect((new ArgumentSummary())->summarize([
        'entryIds' => [1, '2'],
        'relatedIds' => [['text']],
        'elementIds' => ['7' => 'body text'],
        'ownerIds' => ['3', ['nested' => '4']],
    ]))->toBe([
        'entryIds' => [1, '2'],
        'relatedIds' => [[['length' => 4]]],
        'elementIds' => [7 => ['length' => 9]],
        'ownerIds' => [['length' => 1], ['nested' => ['length' => 1]]],
    ]);
});

it('marks non-finite numbers so the summary stays encodable', function() {
    $summary = (new ArgumentSummary())->summarize(json_decode('{"a":1e400,"b":-1e400,"n":2}', true));

    expect($summary)->toBe(['a' => ['nonFinite' => true], 'b' => ['nonFinite' => true], 'n' => 2])
        ->and(json_encode($summary, JSON_THROW_ON_ERROR))->toBeString();
});

it('reports arguments nested beyond what JSON can encode as unencodable', function() {
    $deep = 'leaf';
    for ($i = 0; $i < 600; $i++) {
        $deep = ['x' => $deep];
    }

    expect((new ArgumentSummary())->summarize(['a' => $deep]))->toBe(['unencodable' => true]);
});

it('replaces other strings with their length', function() {
    expect((new ArgumentSummary())->summarize(['fields' => ['body' => 'Hello world']]))
        ->toBe(['fields' => ['body' => ['length' => 11]]]);
});

it('measures length in characters, not bytes', function() {
    expect((new ArgumentSummary())->summarize(['title' => 'Café']))
        ->toBe(['title' => ['length' => 4]]);
});

it('redacts every value under a sensitive key with one fixed marker', function() {
    $marker = '••••••••';

    expect((new ArgumentSummary())->summarize([
        'password' => 'x',
        'tokenId' => 'a-much-longer-secret-value',
        'apiKey' => 12345,
        'pw' => true,
        'secret' => ['first', 'second'],
        'nested' => ['accessToken' => 'secret-value', 'enabled' => true],
    ]))->toBe([
        'password' => $marker,
        'tokenId' => $marker,
        'apiKey' => $marker,
        'pw' => $marker,
        'secret' => $marker,
        'nested' => ['accessToken' => $marker, 'enabled' => true],
    ]);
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
    expect($summary->summarize($manyKeys))->toBe(['truncated' => true]);
});

it('keeps a key that is not a plain name out of the size-capped summary', function() {
    expect((new ArgumentSummary())->summarize([
        'entryIds' => range(1, 3000),
        'note: call 0612345678' => range(1, 3000),
    ]))->toBe(['entryIds' => ['truncated' => true], '#1' => ['truncated' => true]]);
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

it('hashes non-finite numbers distinctly and never hashes an empty encoding', function() {
    $s = new ArgumentSummary();
    $empty = hash_hmac('sha256', '', Craft::$app->getConfig()->getGeneral()->securityKey);

    $inf = $s->hash(['a' => INF]);
    $negInf = $s->hash(['a' => -INF]);

    expect($inf)->toMatch('/^[0-9a-f]{64}$/')
        ->and($inf)->not->toBe($negInf)
        ->and($inf)->not->toBe($empty)
        ->and($negInf)->not->toBe($empty)
        ->and($inf)->not->toBe($s->hash(['a' => NAN]));
});

it('returns no hash for arguments that cannot be encoded', function() {
    $deep = 'leaf';
    for ($i = 0; $i < 600; $i++) {
        $deep = ['x' => $deep];
    }

    expect((new ArgumentSummary())->hash(['a' => $deep]))->toBeNull();
});
