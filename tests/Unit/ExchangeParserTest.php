<?php

use lameco\mcpactivity\log\ExchangeParser;

it('logs a successful tool call', function() {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"entries_list","arguments":{"section":"news"}}}',
        '{"jsonrpc":"2.0","id":1,"result":{"content":[]}}',
        'application/json',
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->id)->toBe(1)
        ->and($calls[0]->method)->toBe('tools/call')
        ->and($calls[0]->capability)->toBe('entries_list')
        ->and($calls[0]->arguments)->toBe(['section' => 'news'])
        ->and($calls[0]->outcome)->toBe('success')
        ->and($calls[0]->errorMessage)->toBeNull()
        ->and($calls[0]->isReadOnly)->toBeFalse();
});

it('marks result.isError as toolError with its text', function() {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":"a","method":"tools/call","params":{"name":"entries_save","arguments":{}}}',
        '{"jsonrpc":"2.0","id":"a","result":{"isError":true,"content":[{"type":"image","data":"x"},{"type":"text","text":"Entry not found"},{"type":"text","text":"second"}]}}',
        'application/json',
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->outcome)->toBe('toolError')
        ->and($calls[0]->errorMessage)->toBe('Entry not found');
});

it('marks a JSON-RPC error as protocolError with its message', function() {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"nope"}}',
        '{"jsonrpc":"2.0","id":7,"error":{"code":-32602,"message":"Unknown tool: nope"}}',
        'application/json',
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->outcome)->toBe('protocolError')
        ->and($calls[0]->errorMessage)->toBe('Unknown tool: nope')
        ->and($calls[0]->arguments)->toBe([]);
});

it('truncates a long error message to 500 characters', function() {
    $message = str_repeat('é', 600);
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}',
        json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32000, 'message' => $message]]),
        'application/json',
    );
    expect(mb_strlen($calls[0]->errorMessage))->toBe(500);
});

it('marks a request without a matching response as protocolError', function() {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}',
        '{"jsonrpc":"2.0","id":2,"result":{}}',
        'application/json',
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->outcome)->toBe('protocolError')
        ->and($calls[0]->errorMessage)->toBe('No response');
});

it('matches a batch by id and returns one call per logged request', function() {
    $calls = (new ExchangeParser())->parse(
        '[{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"first"}},'
        . '{"jsonrpc":"2.0","id":2,"method":"ping"},'
        . '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"third"}}]',
        '[{"jsonrpc":"2.0","id":3,"error":{"code":-32603,"message":"Broken"}},'
        . '{"jsonrpc":"2.0","id":2,"result":{}},'
        . '{"jsonrpc":"2.0","id":1,"result":{"content":[]}}]',
        'application/json',
    );
    expect($calls)->toHaveCount(2)
        ->and($calls[0]->capability)->toBe('first')
        ->and($calls[0]->outcome)->toBe('success')
        ->and($calls[1]->capability)->toBe('third')
        ->and($calls[1]->outcome)->toBe('protocolError')
        ->and($calls[1]->errorMessage)->toBe('Broken');
});

it('reads responses from an SSE body', function() {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"entries_list"}}',
        ": keep-alive\n\nevent: message\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/progress\",\"params\":{}}\n\n"
        . "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"isError\":true,\"content\":[{\"type\":\"text\",\"text\":\"Denied\"}]}}\n\n",
        'text/event-stream',
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->outcome)->toBe('toolError')
        ->and($calls[0]->errorMessage)->toBe('Denied');
});

it('skips ping, notifications and list methods', function() {
    $calls = (new ExchangeParser())->parse(
        '[{"jsonrpc":"2.0","id":1,"method":"ping"},'
        . '{"jsonrpc":"2.0","method":"notifications/initialized"},'
        . '{"jsonrpc":"2.0","id":2,"method":"tools/list"},'
        . '{"jsonrpc":"2.0","id":3,"method":"resources/list"},'
        . '{"jsonrpc":"2.0","id":4,"method":"resources/templates/list"},'
        . '{"jsonrpc":"2.0","id":5,"method":"prompts/list"}]',
        '[{"jsonrpc":"2.0","id":1,"result":{}},{"jsonrpc":"2.0","id":2,"result":{}},'
        . '{"jsonrpc":"2.0","id":3,"result":{}},{"jsonrpc":"2.0","id":4,"result":{}},{"jsonrpc":"2.0","id":5,"result":{}}]',
        'application/json',
    );
    expect($calls)->toBe([]);
});

it('takes clientInfo from initialize and from params._meta', function() {
    $parser = new ExchangeParser();
    $initialize = $parser->parse(
        '{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"claude-code","version":"2.1.0"}}}',
        '{"jsonrpc":"2.0","id":0,"result":{"protocolVersion":"2025-06-18"}}',
        'application/json',
    );
    $call = $parser->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x","arguments":{},"_meta":{"io.modelcontextprotocol/clientInfo":{"name":"cursor","version":"1.0"}}}}',
        '{"jsonrpc":"2.0","id":1,"result":{"content":[]}}',
        'application/json',
    );
    $withoutMeta = $parser->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}',
        '{"jsonrpc":"2.0","id":1,"result":{"content":[]}}',
        'application/json',
    );
    expect($initialize[0]->method)->toBe('initialize')
        ->and($initialize[0]->capability)->toBeNull()
        ->and($initialize[0]->clientInfo)->toBe(['name' => 'claude-code', 'version' => '2.1.0'])
        ->and($call[0]->clientInfo)->toBe(['name' => 'cursor', 'version' => '1.0'])
        ->and($withoutMeta[0]->clientInfo)->toBeNull();
});

it('marks a request whose response body is unreadable as protocolError', function(string $body, ?string $contentType) {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}',
        $body,
        $contentType,
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->outcome)->toBe('protocolError')
        ->and($calls[0]->errorMessage)->toBe('No readable response');
})->with([
    'empty 202' => ['', null],
    'HTML error page' => ['<html><body>Error</body></html>', 'text/html'],
    'SSE without JSON' => ["data: not-json\n\n", 'text/event-stream'],
]);

it('marks a request answered by an empty JSON body as protocolError', function(string $body) {
    $calls = (new ExchangeParser())->parse(
        '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"x"}}',
        $body,
        'application/json',
    );
    expect($calls)->toHaveCount(1)
        ->and($calls[0]->outcome)->toBe('protocolError')
        ->and($calls[0]->errorMessage)->toBe('No response');
})->with([
    'empty batch' => ['[]'],
    'empty object' => ['{}'],
]);

it('returns an empty list for a request body that is not JSON-RPC', function() {
    expect((new ExchangeParser())->parse('not json', '{"jsonrpc":"2.0","id":1,"result":{}}', 'application/json'))->toBe([])
        ->and((new ExchangeParser())->parse('"a string"', '{"jsonrpc":"2.0","id":1,"result":{}}', 'application/json'))->toBe([]);
});

it('uses resource uri and prompt name as capability', function() {
    $calls = (new ExchangeParser())->parse(
        '[{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{"uri":"craft://entries/12"}},'
        . '{"jsonrpc":"2.0","id":2,"method":"prompts/get","params":{"name":"summarize","arguments":{"style":"short"}}}]',
        '[{"jsonrpc":"2.0","id":1,"result":{"contents":[]}},{"jsonrpc":"2.0","id":2,"result":{"messages":[]}}]',
        'application/json',
    );
    expect($calls)->toHaveCount(2)
        ->and($calls[0]->capability)->toBe('craft://entries/12')
        ->and($calls[0]->isReadOnly)->toBeTrue()
        ->and($calls[1]->capability)->toBe('summarize')
        ->and($calls[1]->arguments)->toBe(['style' => 'short'])
        ->and($calls[1]->isReadOnly)->toBeTrue();
});
