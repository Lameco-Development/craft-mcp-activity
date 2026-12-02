<?php

use craft\controllers\McpController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Json;
use craft\web\Response;
use lameco\mcpactivity\log\ActivityFilter;
use lameco\mcpactivity\log\ArgumentSummary;
use lameco\mcpactivity\log\CallRepository;
use lameco\mcpactivity\log\ClientResolver;
use lameco\mcpactivity\Plugin;
use lameco\mcpactivity\tests\Support\Mcp;
use markhuot\craftpest\factories\User as UserFactory;
use Psr\Http\Message\ServerRequestInterface;
use yii\base\Action;

beforeEach(function() {
    Mcp::generateKeys();
});

afterEach(function() {
    Craft::$container->clear(CallRepository::class);
    Craft::$container->clear(ClientResolver::class);
    Craft::$app->get('mcp')->tokenScopes = null;
    Craft::$app->getUser()->setIdentity(null);
    $request = Craft::$app->getRequest();
    $request->setRawBody('');
    $request->getHeaders()->remove('Authorization');
    $request->getHeaders()->remove('Mcp-Session-Id');
});

/**
 * Sets up Craft's request the way an MCP client sends it.
 *
 * @param array<string, string> $headers
 */
function mcpRequest(mixed $body, array $headers = []): void
{
    $request = Craft::$app->getRequest();
    $request->setRawBody(is_string($body) ? $body : Json::encode($body));
    foreach (['Authorization', 'Mcp-Session-Id'] as $name) {
        $request->getHeaders()->remove($name);
    }
    foreach ($headers as $name => $value) {
        $request->getHeaders()->set($name, $value);
    }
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
    Craft::$app->getUser()->setIdentity($user);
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
    Craft::$app->getUser()->setIdentity(Mcp::admin());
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
    Craft::$app->getUser()->setIdentity(Mcp::admin());
    $exchange = function(array $request, array $response, string $sessionId, array $requestHeaders = []) {
        mcpRequest($request, $requestHeaders);
        $filter = new ActivityFilter();
        $filter->beforeAction(mcpAction());
        $filter->afterAction(mcpAction(), mcpResponse($response, ['Mcp-Session-Id' => $sessionId]));
    };

    $exchange(rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'claude-ai', 'version' => '1.2']]), rpcResult(1), 'session-a');
    $exchange(rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'cursor', 'version' => '0.9']]), rpcResult(1), 'session-b');
    $exchange(rpcRequest(2, 'tools/call', ['name' => 'drafts_create']), rpcResult(2), 'session-a', ['Mcp-Session-Id' => 'session-a']);
    $exchange(rpcRequest(3, 'tools/call', ['name' => 'drafts_create']), rpcResult(3), 'session-c', ['Mcp-Session-Id' => 'session-c']);

    $rows = loggedRows();
    expect(array_map(fn(array $row) => [$row['method'], $row['sessionId'], $row['clientInfoName'], $row['clientInfoVersion']], $rows))->toBe([
        ['initialize', 'session-a', 'claude-ai', '1.2'],
        ['initialize', 'session-b', 'cursor', '0.9'],
        ['tools/call', 'session-a', 'claude-ai', '1.2'],
        ['tools/call', 'session-c', null, null],
    ]);
});

it('never takes the client name from another user\'s initialize in the same session', function() {
    Craft::$app->getUser()->setIdentity(Mcp::admin());
    mcpRequest(rpcRequest(1, 'initialize', ['clientInfo' => ['name' => 'claude-ai', 'version' => '1.2']]));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1), ['Mcp-Session-Id' => 'session-a']));

    Craft::$app->getUser()->setIdentity(Mcp::admin());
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
    Craft::$app->getUser()->setIdentity(Mcp::admin());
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
    Craft::$container->set(CallRepository::class, fn() => new class() extends CallRepository {
        public function save(array $row): void
        {
            throw new RuntimeException('The database is gone.');
        }
    });
    Craft::$app->getUser()->setIdentity(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']));
    $filter = new ActivityFilter();
    $filter->beforeAction(mcpAction());
    $response = mcpResponse(rpcResult(1));

    expect($filter->afterAction(mcpAction(), $response))->toBe($response);
});

it('logs the call without an app when the app cannot be resolved', function() {
    Craft::$container->set(ClientResolver::class, fn() => new class() extends ClientResolver {
        public function resolve(ServerRequestInterface $request): ?array
        {
            throw new RuntimeException('No OAuth keys.');
        }
    });
    Craft::$app->getUser()->setIdentity(Mcp::admin());
    mcpRequest(rpcRequest(1, 'tools/call', ['name' => 'drafts_create']), ['Authorization' => 'Bearer abc']);
    $filter = new ActivityFilter();

    expect($filter->beforeAction(mcpAction()))->toBeTrue();
    $filter->afterAction(mcpAction(), mcpResponse(rpcResult(1)));

    expect(loggedRows())->toHaveCount(1)
        ->and(loggedRows()[0])->toMatchArray(['oauthClientId' => null, 'clientLabel' => null, 'capability' => 'drafts_create']);
});
