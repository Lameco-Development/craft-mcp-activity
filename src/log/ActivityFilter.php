<?php

namespace lameco\mcpactivity\log;

use Craft;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\helpers\StringHelper;
use craft\mcp\CapabilityDiscovery;
use craft\mcp\ServerFactory;
use craft\web\ErrorHandler;
use GuzzleHttp\Psr7\ServerRequest;
use lameco\mcpactivity\Plugin;
use Mcp\Capability\Registry\ToolReference;
use yii\base\ActionFilter;
use yii\web\HttpException;
use yii\web\Response;

/**
 * Logs the calls of one request to Craft's authenticated MCP server.
 *
 * Craft runs this filter before its own access checks, so a refused request never reaches
 * afterAction() and writes no row. A request whose action throws is logged from Craft's error
 * handler instead. Logging never fails the MCP request: every failure is reported to Craft's log
 * and the response goes out unchanged.
 */
final class ActivityFilter extends ActionFilter
{
    private const MAX_STRING_LENGTH = 255;

    private const MAX_ERROR_LENGTH = 500;

    // Tool and prompt names and session IDs come from the client. Only what reads as a name or an
    // ID is stored, so a secret, an address or markup sent in their place never reaches a column.
    // The patterns admit dots and colons, so IP addresses are refused separately.
    private const CAPABILITY_PATTERN = '~^[A-Za-z0-9_.\-/]{1,128}\z~';
    private const SESSION_ID_PATTERN = '~^[A-Za-z0-9._:-]{1,128}\z~';
    private const INVALID = '[invalid]';

    private bool $logging = false;
    private ?\Closure $exceptionHandler = null;
    private float $startedAt = 0.0;
    private string $requestBody = '';
    private ?ElementCollector $collector = null;

    /**
     * @var array{clientId: string, label: string}|null
     */
    private ?array $client = null;

    /**
     * @var array<string, bool>|null whether each tool offered on this request is read-only, by name
     */
    private ?array $readOnlyTools = null;

    public function beforeAction($action): bool
    {
        try {
            $this->start();
        } catch (\Throwable $e) {
            $this->logging = false;
            Craft::error('Starting the MCP activity log failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            $this->stopCollecting();
        }

        return true;
    }

    public function afterAction($action, $result): mixed
    {
        if (!$this->logging) {
            return $result;
        }
        $this->logging = false;

        try {
            $this->log($result);
        } catch (\Throwable $e) {
            Craft::error('Logging an MCP request failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
        }
        $this->stopCollecting();

        return $result;
    }

    private function start(): void
    {
        $this->startedAt = microtime(true);
        $request = Craft::$app->getRequest();
        // Only a POST carries calls the server runs. Craft answers an OPTIONS preflight without
        // credentials (McpController::beforeAction()) and the SDK never reads its body. The SDK
        // dispatches on the raw method (ServerRequest::fromGlobals()), so Yii's getIsPost(), which
        // follows X-Http-Method-Override, could disagree with what actually ran.
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return;
        }
        // McpController::beforeAction() sets both only after the OAuth token checked out. A POST that
        // Yii treats as a GET or OPTIONS (X-Http-Method-Override) skips that check and has neither.
        if (Craft::$app->getUser()->getIdentity() === null || Craft::$app->get('mcp')->tokenScopes === null) {
            return;
        }
        $body = Craft::$container->get(RequestBody::class)->read();
        if ($body === null) {
            return;
        }
        $this->requestBody = $body;

        // Without a response every logged request still yields a call, so this tells whether the
        // request holds anything worth logging (and not only pings, lists or notifications).
        if (Craft::$container->get(ExchangeParser::class)->parse($this->requestBody, '', null) === []) {
            return;
        }

        $this->client = $this->resolveClient((string)$request->getHeaders()->get('Authorization', ''));
        $collector = Craft::$container->get(ElementCollector::class);
        $this->collector = $collector;
        $this->logging = true;
        $collector->start($this->client['label'] ?? null);

        // Yii calls afterAction() only when the action returns, so a refused or failing request
        // reaches Craft's error handler instead.
        $this->exceptionHandler = fn(ExceptionEvent $event) => $this->handleException($event);
        Craft::$app->getErrorHandler()->on(ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, $this->exceptionHandler);

        // Whatever else ends the request (a redirect to log in, a fatal error) only detaches the listeners.
        register_shutdown_function(fn() => $this->stopCollecting());
    }

    private function handleException(ExceptionEvent $event): void
    {
        if (!$this->logging) {
            return;
        }
        $this->logging = false;

        try {
            // On this POST route an HttpException comes from Craft's access checks or another filter,
            // before the action ran (web/Controller.php _enforceAllowAnonymous()): McpController::handle()
            // throws none for a POST and the SDK turns a failing handler into a JSON-RPC error.
            // Known limit: a third-party filter or listener that throws something else before the
            // action is logged as a failed call; Craft offers no hook between its access checks and
            // the action body to tell them apart.
            if (!$event->exception instanceof HttpException) {
                $this->log(null);
            }
        } catch (\Throwable $e) {
            Craft::error('Logging a failed MCP request failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
        }
        $this->stopCollecting();
    }

    /**
     * Detaches everything start() attached, also after it stopped halfway, without ever throwing.
     *
     * @return list<array<string, mixed>> the elements collected so far
     */
    private function stopCollecting(): array
    {
        if ($this->exceptionHandler !== null) {
            try {
                Craft::$app->getErrorHandler()->off(ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, $this->exceptionHandler);
            } catch (\Throwable $e) {
                Craft::error('Detaching the MCP activity error listener failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            }
            $this->exceptionHandler = null;
        }

        try {
            $elements = $this->collector?->stop() ?? [];
            // Kept until stopping succeeds, so the shutdown function tries once more.
            $this->collector = null;
            return $elements;
        } catch (\Throwable $e) {
            Craft::error('Stopping the MCP element collector failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            return [];
        }
    }

    /**
     * @return array{clientId: string, label: string}|null
     */
    private function resolveClient(string $authorization): ?array
    {
        try {
            return Craft::$container->get(ClientResolver::class)
                ->resolve(new ServerRequest('POST', '/', $authorization === '' ? [] : ['Authorization' => $authorization]));
        } catch (\Throwable $e) {
            Craft::error('Resolving the MCP client failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            return null;
        }
    }

    private function log(mixed $result): void
    {
        $elements = $this->stopCollecting();
        $durationMs = (int)round((microtime(true) - $this->startedAt) * 1000);

        $responseBody = '';
        $contentType = null;
        $sessionId = Craft::$app->getRequest()->getHeaders()->get('Mcp-Session-Id');
        if ($result instanceof Response) {
            $responseBody = is_string($result->data) ? $result->data : (string)$result->content;
            $contentType = $result->getHeaders()->get('Content-Type');
            // initialize gets its session ID only in the response.
            $sessionId = $result->getHeaders()->get('Mcp-Session-Id') ?? $sessionId;
        }
        $uriSanitizer = Craft::$container->get(UriSanitizer::class);
        $sessionId = is_string($sessionId) && preg_match(self::SESSION_ID_PATTERN, $sessionId) === 1 && !$uriSanitizer->containsIpLiteral($sessionId)
            ? $sessionId
            : null;

        $calls = Craft::$container->get(ExchangeParser::class)
            ->parse($this->requestBody, $responseBody, is_string($contentType) ? $contentType : null);
        if ($calls === []) {
            return;
        }

        $logReads = Plugin::getInstance()?->getSettings()->logReads ?? true;
        $summary = Craft::$container->get(ArgumentSummary::class);
        $repository = Craft::$container->get(CallRepository::class);
        $user = Craft::$app->getUser()->getIdentity();
        $userId = $user instanceof User ? $user->id : null;
        $requestUid = StringHelper::UUID();
        $sessionClientInfo = false;

        foreach ($calls as $call) {
            if (!$logReads && $call->outcome === ExchangeParser::OUTCOME_SUCCESS && $this->isReadOnly($call)) {
                continue;
            }

            $clientInfo = $call->clientInfo;
            if ($clientInfo === null && $sessionId !== null) {
                if ($sessionClientInfo === false) {
                    $sessionClientInfo = $this->sessionClientInfo($repository, $sessionId, $userId);
                }
                $clientInfo = $sessionClientInfo;
            }

            $capability = $call->capability;
            $errorMessage = $call->errorMessage;
            if ($call->method === 'resources/read') {
                $capability = $capability !== null ? $uriSanitizer->sanitizeCapability($capability) : null;
            } elseif ($capability !== null && (preg_match(self::CAPABILITY_PATTERN, $capability) !== 1 || $uriSanitizer->containsIpLiteral($capability))) {
                // The server echoes an unknown name in its error.
                if ($errorMessage !== null && $capability !== '') {
                    $errorMessage = str_replace($capability, self::INVALID, $errorMessage);
                }
                $capability = self::INVALID;
            }

            try {
                $repository->save([
                    'requestUid' => $requestUid,
                    'userId' => $userId,
                    'userLabel' => $user instanceof User ? $user->username : null,
                    'oauthClientId' => $this->client['clientId'] ?? null,
                    'clientLabel' => $this->limit($this->client['label'] ?? null),
                    'clientInfoName' => $this->limit($clientInfo['name'] ?? null),
                    'clientInfoVersion' => $this->limit($clientInfo['version'] ?? null),
                    'sessionId' => $sessionId,
                    'method' => $call->method,
                    'capability' => $this->limit($capability),
                    'outcome' => $call->outcome,
                    'errorMessage' => $this->errorMessage($errorMessage),
                    'arguments' => $summary->summarize($call->arguments),
                    'argumentsHash' => $summary->hash($call->arguments),
                    // A batch's elements and duration belong to the whole HTTP request; the
                    // filter cannot tell which message changed what.
                    'elements' => $elements,
                    'durationMs' => $durationMs,
                ]);
            } catch (\Throwable $e) {
                Craft::error('Logging an MCP call failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            }
        }
    }

    /**
     * A session ID comes from the client, so only the same user's initialize may lend its client name.
     *
     * @return array<string, mixed>|null the clientInfo of the latest initialize call in the session by this user
     */
    private function sessionClientInfo(CallRepository $repository, string $sessionId, ?int $userId): ?array
    {
        $row = $repository->query()
            ->select(['name' => 'clientInfoName', 'version' => 'clientInfoVersion'])
            ->where(['sessionId' => $sessionId, 'userId' => $userId, 'method' => 'initialize'])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        return is_array($row) ? $row : null;
    }

    private function isReadOnly(LoggedCall $call): bool
    {
        if ($call->method !== 'tools/call') {
            return $call->isReadOnly;
        }

        return $call->capability !== null && ($this->readOnlyTools()[$call->capability] ?? false);
    }

    /**
     * Discovers the tools the way the authenticated server did for this request, with its user and token scopes,
     * so a tool counts as read-only exactly when its `readOnlyHint` is true, as Craft's scope check reads it.
     *
     * @return array<string, bool>
     */
    private function readOnlyTools(): array
    {
        if ($this->readOnlyTools !== null) {
            return $this->readOnlyTools;
        }

        try {
            // ServerFactory::builder() discovers from its own directory's `capabilities` folder.
            $basePath = dirname((string)(new \ReflectionClass(ServerFactory::class))->getFileName()) . '/capabilities';
            $tools = Craft::$app->get('mcp')->getCapabilityContainer()->get(CapabilityDiscovery::class)
                ->discover($basePath, ['.'])
                ->getTools();
            $this->readOnlyTools = array_map(
                fn(ToolReference $reference) => $reference->tool->annotations?->readOnlyHint === true,
                $tools,
            );
        } catch (\Throwable $e) {
            // Unknown tools count as writes, so a failed lookup logs more, never less.
            Craft::error('Discovering read-only MCP tools failed: ' . get_class($e) . ': ' . $e->getMessage(), 'mcp-activity');
            $this->readOnlyTools = [];
        }

        return $this->readOnlyTools;
    }

    /**
     * The SDK can echo a requested URI in its error, so every URI in it loses what may be secret,
     * before the cut, which could otherwise end a URI inside its credentials.
     */
    private function errorMessage(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        return mb_substr(Craft::$container->get(UriSanitizer::class)->sanitizeErrorMessage($message), 0, self::MAX_ERROR_LENGTH);
    }

    private function limit(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        return mb_substr((string)$value, 0, self::MAX_STRING_LENGTH);
    }
}
