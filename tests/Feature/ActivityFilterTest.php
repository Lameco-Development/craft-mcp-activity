<?php

use craft\controllers\McpController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\helpers\Json;
use craft\web\ErrorHandler;
use craft\web\Response;
use lameco\mcpactivity\log\ActivityFilter;
use lameco\mcpactivity\log\ArgumentSummary;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\log\ClientResolver;
use lameco\mcpactivity\log\ElementCollector;
use lameco\mcpactivity\log\RequestBody;
use lameco\mcpactivity\Plugin;
use lameco\mcpactivity\tests\Support\Mcp;
use markhuot\craftpest\factories\User as UserFactory;
use Psr\Http\Message\ServerRequestInterface;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\UnauthorizedHttpException;

$originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
$originalContentLength = $_SERVER['CONTENT_LENGTH'] ?? null;

beforeEach(function() {
    Mcp::generateKeys();
});

afterEach(function() use ($originalRequestMethod, $originalContentLength) {
    if ($originalRequestMethod === null) {
        unset($_SERVER['REQUEST_METHOD']);
    } else {
        $_SERVER['REQUEST_METHOD'] = $originalRequestMethod;
    }
    if ($originalContentLength === null) {
        unset($_SERVER['CONTENT_LENGTH']);
    } else {
        $_SERVER['CONTENT_LENGTH'] = $originalContentLength;
    }
    if (($file = mcpBodyFile()) !== null) {
        @unlink($file);
        mcpBodyFile(false);
    }
    Craft::$container->clear(RequestBody::class);
    Craft::$container->clear(CallRepository::class);
    Craft::$container->clear(ClientResolver::class);
    Craft::$container->clear(ElementCollector::class);
    Craft::$app->get('mcp')->tokenScopes = null;
    Craft::$app->getUser()->setIdentity(null);
    $request = Craft::$app->getRequest();
    $request->getHeaders()->remove('Authorization');
    $request->getHeaders()->remove('Mcp-Session-Id');
    $request->getHeaders()->remove('X-Http-Method-Override');
});

/**
 * Sets up Craft's request the way an MCP client sends it.
 *
 * @param array<string, string> $headers
 */
function mcpRequest(mixed $body, array $headers = [], string $method = 'POST'): void
{
    $_SERVER['REQUEST_METHOD'] = $method;
    // The CLI has no php://input, so the body comes from a file, read the same way.
    $file = mcpBodyFile() ?? (string)tempnam(sys_get_temp_dir(), 'mcp-body');
    mcpBodyFile($file);
    file_put_contents($file, is_string($body) ? $body : Json::encode($body));
    Craft::$container->set(RequestBody::class, fn() => new RequestBody($file));
    $request = Craft::$app->getRequest();
    foreach (['Authorization', 'Mcp-Session-Id', 'X-Http-Method-Override'] as $name) {
        $request->getHeaders()->remove($name);
    }
    foreach ($headers as $name => $value) {
        $request->getHeaders()->set($name, $value);
    }
}

/**
 * The temporary file holding the current test's request body; pass a path to set it, false to forget it.
 */
function mcpBodyFile(string|false|null $set = null): ?string
{
    static $file = null;
    if ($set !== null) {
        $file = $set === false ? null : $set;
    }

    return $file;
}

/**
 * Builds the response McpController::handle() leaves behind: the server's buffered body as raw data.
 *
 * @param array<string, string> $headers
 */
function mcpResponse(mixed $body, array $headers = []): Response
{
    $response = new Response();
    $response->format = Response::FORMAT_RAW;
    $response->data = is_string($body) ? $body : Json::encode($body);
    $response->getHeaders()->set('Content-Type', 'application/json');
    foreach ($headers as $name => $value) {
        $response->getHeaders()->set($name, $value);
    }

    return $response;
}

function mcpAction(): Action
{
    return new Action('authenticated', new McpController('mcp', Craft::$app));
}

/**
 * Hands an exception that escaped the request to Craft's error handler, as Yii does for an uncaught one.
 */
function failRequest(Throwable $exception): void
{
    Craft::$app->getErrorHandler()->trigger(ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, new ExceptionEvent(['exception' => $exception]));
}

/**
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function rpcResult(int|string $id, array $result = []): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

/**
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function rpcRequest(int|string $id, string $method, array $params = []): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
}

/**
 * Signs the user in the way McpController::beforeAction() does once the OAuth token checked out.
 */
function mcpSignIn(User $user): User
{
    Craft::$app->getUser()->setIdentity($user);
    Craft::$app->get('mcp')->tokenScopes = ['mcp:read', 'mcp:write'];

    return $user;
}

/**
 * @return list<array<string, mixed>>
 */
function loggedRows(): array
{
    return array_map(function(array $row) {
        $row['arguments'] = Json::decodeIfJson($row['arguments'] ?? 'null');
        $row['elements'] = Json::decodeIfJson($row['elements'] ?? 'null');
        return $row;
    }, (new Query())->from(CallRepository::TABLE)->orderBy(['id' => SORT_ASC])->all());
}

it('writes a row with user, app, tool, outcome, summary, hash and duration', function() {
    $user = Mcp::admin();
    $token = Craft::$app->getOAuth()->createPersonalAccessToken($user, 'Reporting script', ['mcp:write'], new DateInterval('PT1H'));
    $clientId = (new Query())->select(['client_id'])->from(Table::OAUTH_ACCESS_TOKENS)->where(['name' => 'Reporting script'])->scalar();
    mcpSignIn($user);
    $arguments = ['type' => 'craft\\elements\\Entry', 'id' => 12, 'title' => 'Hello'];
    mcpRequest(rpcRequest(7, 'tools/call', ['name' => 'drafts_create', 'arguments' => $arguments]), [
        'Authorization' => "Bearer $token",
    ]);
    $filter = new ActivityFilter();

    expect($filter->beforeAction(mcpAction()))->toBeTrue();
    usleep(5000);
    $filter->afterAction(mcpAction(), mcpResponse(
        rpcResult(7, ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Entry 12 not found.']]]),
        ['Mcp-Session-Id' => 'session-a'],
    ));

    $rows = loggedRows();
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'userId' => $user->id,
            'userLabel' => $user->username,
            'oauthClientId' => $clientId,
            'clientLabel' => 'Reporting script',
            'sessionId' => 'session-a',
            'method' => 'tools/call',
            'capability' => 'drafts_create',
            'outcome' => 'toolError',
            'errorMessage' => 'Entry 12 not found.',
            'arguments' => ['type' => 'craft\\elements\\Entry', 'id' => 12, 'title' => ['length' => 5]],
            'argumentsHash' => (new ArgumentSummary())->hash($arguments),
        ])
        ->and((int)$rows[0]['durationMs'])->toBeGreaterThanOrEqual(5);
});

it('gives all rows of one request the same requestUid and shares elements in a batch', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest([
        rpcRequest(1, 'tools/call', ['name' => 'drafts_create', 'arguments' => []]),
        rpcRequest(2, 'tools/call', ['name' => 'drafts_apply', 'arguments' => []]),
    ]);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $saved = UserFactory::factory()->create();
    $filter->afterAction(mcpAction(), mcpResponse([rpcResult(1), rpcResult(2)]));

    mcpRequest(rpcRequest(3, 'tools/call', ['name' => 'drafts_delete', 'arguments' => []]));
    $next = new ActivityFilter();
    $next->beforeAction(mcpAction());
    $next->afterAction(mcpAction(), mcpResponse(rpcResult(3)));

    [$first, $second, $third] = loggedRows();
    expect($first['requestUid'])->toBe($second['requestUid'])
        ->and($third['requestUid'])->not->toBe($first['requestUid'])
        ->and($first['elements'])->toBe($second['elements'])
        ->and(array_column($first['elements'], 'elementId'))->toBe([$saved->id])
        ->and($first['elements'][0]['type'])->toBe(User::class)
        ->and($third['elements'])->toBe([]);
});

it('fills clientInfo from the session initialize row', function() {
    mcpSignIn(Mcp::admin());
    // Only initialize gets the session ID in its response; later calls carry it in their request.
    $exchange = function(array $request, array $response, array $requestHeaders = [], array $responseHeaders = []) {
        mcpRequest($request, $requestHeaders);
        $filter = new ActivityFilter();
        $filter->beforeAction(mcpAction());
        $filter->afterAction(mcpAction(), mcpResponse($response, $responseHeaders));
    };

    $exchange(rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'claude-ai', 'version' => '1.2']]), rpcResult(1), responseHeaders: ['Mcp-Session-Id' => 'session-a']);
    $exchange(rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'cursor', 'version' => '0.9']]), rpcResult(1), responseHeaders: ['Mcp-Session-Id' => 'session-b']);
    $exchange(rpcRequest(2, 'tools/call', ['name' => 'drafts_create']), rpcResult(2), ['Mcp-Session-Id' => 'session-a']);
    $exchange(rpcRequest(3, 'tools/call', ['name' => 'drafts_create']), rpcResult(3), ['Mcp-Session-Id' => 'session-c']);

    $rows = loggedRows();
    expect(array_map(fn(array $row) => [$row['method'], $row['sessionId'], $row['clientInfoName'], $row['clientInfoVersion']], $rows))->toBe([
        ['initialize', 'session-a', 'claude-ai', '1.2'],
        ['initialize', 'session-b', 'cursor', '0.9'],
        ['tools/call', 'session-a', 'claude-ai', '1.2'],
        ['tools/call', 'session-c', null, null],
    ]);
});

it('never takes the client name from another user\'s initialize in the same session', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'claude-ai', 'version' => '1.2']]));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1), ['Mcp-Session-Id' => 'session-a']));

    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(2, 'tools/call', ['name' => 'drafts_create']), ['Mcp-Session-Id' => 'session-a']);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(2), ['Mcp-Session-Id' => 'session-a']));

    $call = loggedRows()[1];
    expect([$call['method'], $call['sessionId'], $call['clientInfoName'], $call['clientInfoVersion']])
        ->toBe(['tools/call', 'session-a', null, null]);
});

it('skips read-only tools when logReads is off but keeps writes, errors and initialize', function() {
    Plugin::getInstance()->setSettings(['logReads' => false]);
    mcpSignIn(Mcp::admin());
    Craft::$app->get('mcp')->tokenScopes = ['mcp:read', 'mcp:write', 'mcp:admin'];
    mcpRequest([
        rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'claude-ai']]),
        rpcRequest(2, 'tools/call', ['name' => 'info_get']),
        rpcRequest(3, 'tools/call', ['name' => 'drafts_create']),
        rpcRequest(4, 'tools/call', ['name' => 'some_plugin_tool']),
        rpcRequest(5, 'resources/read', ['uri' => 'craft://element-types']),
        rpcRequest(6, 'prompts/get', ['name' => 'audit']),
        rpcRequest(7, 'tools/call', ['name' => 'info_get']),
    ]);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse([
        rpcResult(1),
        rpcResult(2),
        rpcResult(3),
        rpcResult(4),
        rpcResult(5),
        ['jsonrpc' => '2.0', 'id' => 6, 'error' => ['code' => -32602, 'message' => 'Unknown prompt']],
        rpcResult(7, ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Failed']]]),
    ]));

    expect(array_map(fn(array $row) => [$row['method'], $row['capability'], $row['outcome']], loggedRows()))->toBe([
        ['initialize', null, 'success'],
        ['tools/call', 'drafts_create', 'success'],
        ['tools/call', 'some_plugin_tool', 'success'],
        ['prompts/get', 'audit', 'protocolError'],
        ['tools/call', 'info_get', 'toolError'],
    ]);
});

it('returns the response unchanged when writing the row fails', function() {
    $repository = new class () extends CallRepository {
        public bool $saveCalled = false;

        public function save(array $row): void
        {
            $this->saveCalled = true;
            throw new RuntimeException('The database is gone.');
        }
    };
    Craft::$container->set(CallRepository::class, fn() => $repository);
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $response = mcpResponse(rpcResult(1));

    expect($filter->afterAction(mcpAction(), $response))->toBe($response)
        ->and($repository->saveCalled)->toBeTrue();
});

it('logs the call without an app when the app cannot be resolved', function() {
    Craft::$container->set(ClientResolver::class, fn() => new class () extends ClientResolver {
        public function resolve(ServerRequestInterface $request): ?array
        {
            throw new RuntimeException('No OAuth keys.');
        }
    });
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']), ['Authorization' => 'Bearer abc']);
    $filter = new ActivityFilter();

    expect($filter->beforeAction(mcpAction()))->toBeTrue();
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows())->toHaveCount(1)
        ->and(loggedRows()[0])->toMatchArray(['oauthClientId' => null, 'clientLabel' => null, 'capability' => 'drafts_create']);
});

it('logs nothing for a request other than a POST', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']), method: 'OPTIONS');
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(''));

    expect(loggedRows())->toBe([]);
});

it('writes a protocolError row for each logged call once when the action throws', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest([
        rpcRequest(1, 'tools/call', ['name' => 'drafts_create']),
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'],
        rpcRequest(3, 'prompts/get', ['name' => 'audit']),
    ], ['Mcp-Session-Id' => 'session-a']);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $saved = UserFactory::factory()->create();

    failRequest(new RuntimeException('The server broke.'));
    failRequest(new RuntimeException('Rendering the error broke too.'));

    $rows = loggedRows();
    expect(array_map(fn(array $row) => [$row['method'], $row['capability'], $row['outcome'], $row['errorMessage'], $row['sessionId']], $rows))->toBe([
        ['tools/call', 'drafts_create', 'protocolError', 'No readable response', 'session-a'],
        ['prompts/get', 'audit', 'protocolError', 'No readable response', 'session-a'],
    ])
        ->and(array_column($rows[0]['elements'], 'elementId'))->toBe([$saved->id])
        ->and($rows[0]['durationMs'])->not->toBeNull();
});

it('logs nothing when Craft refuses the request', function(Throwable $refusal) {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());

    failRequest($refusal);

    expect(loggedRows())->toBe([]);
})->with([
    'forbidden' => fn() => new ForbiddenHttpException(),
    'unauthorized' => fn() => new UnauthorizedHttpException(),
]);

it('stores a resource URI and URIs in its error without credentials, query or fragment', function() {
    mcpSignIn(Mcp::admin());
    $uri = 'https://user:pw@example.test:8443/a?token=x#f';
    mcpRequest(rpcRequest(1, 'resources/read', ['uri' => $uri]));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse([
        'jsonrpc' => '2.0',
        'id' => 1,
        'error' => ['code' => -32602, 'message' => "Resource \"$uri\" not found; see craft://help?key=secret."],
    ]));

    expect(loggedRows()[0])->toMatchArray([
        'capability' => 'https://example.test:8443/a',
        'errorMessage' => 'Resource [url] not found; see [url]',
    ]);
});

it('keeps the response and logs nothing when the element collector cannot start', function() {
    $collector = new ElementCollector();
    Craft::$container->set(ElementCollector::class, fn() => $collector);
    $revisions = Craft::$app->getRevisions();
    Craft::$app->set('revisions', fn() => throw new RuntimeException('No revisions service.'));

    try {
        mcpSignIn(Mcp::admin());
        mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
        $filter = new ActivityFilter();
        $response = mcpResponse(rpcResult(1));

        expect($filter->beforeAction(mcpAction()))->toBeTrue()
            ->and($filter->afterAction(mcpAction(), $response))->toBe($response)
            ->and(loggedRows())->toBe([]);
    } finally {
        Craft::$app->set('revisions', $revisions);
        $collector->stop();
    }
});

it('still logs a failed request when stopping the element collector fails', function() {
    $collector = new ElementCollector();
    Craft::$container->set(ElementCollector::class, fn() => $collector);
    $revisions = Craft::$app->getRevisions();
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    Craft::$app->set('revisions', fn() => throw new RuntimeException('No revisions service.'));

    try {
        failRequest(new RuntimeException('The server broke.'));
    } finally {
        Craft::$app->set('revisions', $revisions);
        $collector->stop();
    }

    expect(array_map(fn(array $row) => [$row['outcome'], $row['elements']], loggedRows()))->toBe([
        ['protocolError', []],
    ]);
});

it('decides on the raw HTTP method the MCP server dispatches on, not a method override', function(string $method, string $override, int $rows) {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']), ['X-Http-Method-Override' => $override], $method);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows())->toHaveCount($rows);
})->with([
    'POST overridden as DELETE runs as a POST' => ['POST', 'DELETE', 1],
    'OPTIONS overridden as POST never runs' => ['OPTIONS', 'POST', 0],
]);

it('sanitizes an error before cutting it to 500 characters', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'resources/read', ['uri' => 'craft://x']));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse([
        'jsonrpc' => '2.0',
        'id' => 1,
        'error' => ['code' => -32603, 'message' => str_repeat('é', 490) . ' https://user:secretpassword@example.test/a?token=secret more text'],
    ]));

    expect(loggedRows()[0]['errorMessage'])->toBe(str_repeat('é', 490) . ' [url] mor');
});

it('stops the element collector at shutdown when stopping it failed before', function() {
    $collector = new ElementCollector();
    Craft::$container->set(ElementCollector::class, fn() => $collector);
    $revisions = Craft::$app->getRevisions();
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    Craft::$app->set('revisions', fn() => throw new RuntimeException('No revisions service.'));
    try {
        failRequest(new RuntimeException('The server broke.'));
    } finally {
        Craft::$app->set('revisions', $revisions);
    }

    // What the filter's shutdown function runs.
    (fn() => $this->stopCollecting())->call($filter);
    UserFactory::factory()->create();

    expect($collector->stop())->toBe([]);
});

it('stores no secret, address or markup a client sends in names, keys, headers or errors', function() {
    mcpSignIn(Mcp::admin());
    $tool = 'evil token=SECRET1';
    mcpRequest([
        rpcRequest(1, 'tools/call', ['name' => $tool, 'arguments' => ['apiKey-ABC123!' => 'SECRET2', 'entryId' => 4]]),
        rpcRequest(2, 'resources/read', ['uri' => 'https://10.0.0.5/x']),
        rpcRequest(3, 'prompts/get', ['name' => 'audit']),
    ], ['Mcp-Session-Id' => 'x y<script>']);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse([
        ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => "Tool \"$tool\" not found (from 10.1.2.3 via fe80::abcd)"]],
        ['jsonrpc' => '2.0', 'id' => 2, 'error' => ['code' => -32002, 'message' => 'Resource not found']],
        rpcResult(3),
    ]));

    $rows = loggedRows();
    $stored = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expect($rows)->toHaveCount(3)
        ->and(array_column($rows, 'capability'))->toBe(['[invalid]', 'https://[ip]/x', 'audit'])
        ->and(array_column($rows, 'sessionId'))->toBe([null, null, null])
        ->and($rows[0]['errorMessage'])->toBe('Tool "[invalid]" not found (from [ip] via [ip])')
        ->and($rows[0]['arguments'])->toBe(['#0' => '••••••••', 'entryId' => 4]);
    foreach (['SECRET1', 'SECRET2', 'ABC123', 'x y', '<script>', '10.1.2.3', 'fe80::abcd', '10.0.0.5'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
});

it('stores no IP address sent as a tool name or session ID', function(string $name, string $sessionId) {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => $name]), ['Mcp-Session-Id' => $sessionId]);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows()[0])->toMatchArray(['capability' => '[invalid]', 'sessionId' => null]);
})->with([
    'IPv4' => ['10.0.0.1', '192.168.1.20'],
    'IPv6' => ['fe80::1', '2001:db8::2'],
    'IPv4 inside a name' => ['host/10.0.0.1', 'peer-192.168.1.20'],
]);

it('stores no key that is not a plain name when the arguments exceed the size cap', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create', 'arguments' => ['entryIds' => range(1, 3000), 'note: call 0612345678' => range(1, 3000)]]));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    $rows = loggedRows();
    // MySQL's JSON type reorders object keys; MariaDB keeps them.
    $arguments = $rows[0]['arguments'];
    ksort($arguments);
    expect($arguments)->toBe(['#1' => ['truncated' => true], 'entryIds' => ['truncated' => true]])
        ->and(json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->not->toContain('0612345678');
});

it('keeps a session ID and a capability that look like what servers and tools use', function() {
    mcpSignIn(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'plugin/entries.save-draft_2']), ['Mcp-Session-Id' => 'a1B2.c3:d4_e5-f6']);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows()[0])->toMatchArray(['capability' => 'plugin/entries.save-draft_2', 'sessionId' => 'a1B2.c3:d4_e5-f6']);
});

/**
 * A tools/call request of exactly $bytes bytes.
 */
function mcpBodyOfSize(int $bytes): string
{
    $empty = Json::encode(rpcRequest(1, 'tools/call', ['name' => 'drafts_create', 'arguments' => ['text' => '']]));

    return Json::encode(rpcRequest(1, 'tools/call', ['name' => 'drafts_create', 'arguments' => ['text' => str_repeat('a', $bytes - strlen($empty))]]));
}

it('logs nothing for a body larger than the MCP server reads', function(?int $contentLength, int $bytes, int $rows) {
    mcpSignIn(Mcp::admin());
    mcpRequest($bytes > 0 ? mcpBodyOfSize($bytes) : rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
    if ($contentLength !== null) {
        $_SERVER['CONTENT_LENGTH'] = (string)$contentLength;
    }
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows())->toHaveCount($rows);
})->with([
    'announced as larger' => [4 * 1024 * 1024 + 1, 0, 0],
    'larger without announcing it' => [null, 4 * 1024 * 1024 + 1, 0],
    'exactly the limit' => [null, 4 * 1024 * 1024, 1],
]);

it('logs nothing unless Craft authenticated the request with an MCP token', function(bool $identity, bool $scopes) {
    if ($identity) {
        Craft::$app->getUser()->setIdentity(Mcp::admin());
    }
    if ($scopes) {
        Craft::$app->get('mcp')->tokenScopes = ['mcp:read', 'mcp:write'];
    }
    // Yii follows the override and answers as for a GET, which needs no credentials; the raw method is still POST.
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']), ['X-Http-Method-Override' => 'GET']);
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows())->toBe([]);
})->with([
    'no user, no token' => [false, false],
    'a user without a token' => [true, false],
    'token scopes without a user' => [false, true],
]);
