<?php

namespace lameco\mcpactivity\log;

/**
 * Turns the bodies of one MCP HTTP exchange into the calls worth logging.
 */
final class ExchangeParser
{
    public const OUTCOME_SUCCESS = 'success';
    public const OUTCOME_TOOL_ERROR = 'toolError';
    public const OUTCOME_PROTOCOL_ERROR = 'protocolError';

    private const LOGGED_METHODS = ['initialize', 'tools/call', 'resources/read', 'prompts/get'];
    private const READ_ONLY_METHODS = ['resources/read', 'prompts/get'];
    private const CLIENT_INFO_META_KEY = 'io.modelcontextprotocol/clientInfo';
    private const MAX_ERROR_LENGTH = 500;

    /**
     * @return list<LoggedCall>
     */
    public function parse(string $requestBody, string $responseBody, ?string $responseContentType): array
    {
        $requests = array_values(array_filter(
            $this->messages(json_decode($requestBody, true)),
            fn(array $message) => $this->isLogged($message),
        ));
        if ($requests === []) {
            return [];
        }

        $responseMessages = $this->responseMessages($responseBody, $responseContentType);
        // An empty 202, an HTML error page or an unreadable stream still leaves a call to log.
        if ($responseMessages === null) {
            return array_map(fn(array $request) => $this->call($request, null, 'No readable response'), $requests);
        }

        $responses = [];
        foreach ($responseMessages as $message) {
            if (array_key_exists('id', $message) && (isset($message['result']) || isset($message['error']))) {
                $responses[$this->idKey($message['id'])] = $message;
            }
        }

        return array_map(
            fn(array $request) => $this->call($request, $responses[$this->idKey($request['id'])] ?? null, 'No response'),
            $requests,
        );
    }

    /**
     * Returns null when no part of the body decodes as JSON, so it tells nothing about any call.
     *
     * @return list<array<string, mixed>>|null
     */
    private function responseMessages(string $body, ?string $contentType): ?array
    {
        if ($contentType !== null && str_starts_with(strtolower(trim($contentType)), 'text/event-stream')) {
            $messages = null;
            foreach (preg_split('/\r?\n\r?\n/', $body) ?: [] as $event) {
                $data = [];
                foreach (preg_split('/\r?\n/', $event) ?: [] as $line) {
                    if (str_starts_with($line, 'data:')) {
                        $data[] = ltrim(substr($line, 5), ' ');
                    }
                }
                $decoded = $data === [] ? null : $this->decode(implode("\n", $data));
                if ($decoded !== null) {
                    $messages ??= [];
                    foreach ($decoded as $message) {
                        $messages[] = $message;
                    }
                }
            }

            return $messages;
        }

        return $this->decode($body);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function decode(string $json): ?array
    {
        try {
            return $this->messages(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Normalizes a decoded single message or batch to a list of message objects.
     *
     * @return list<array<string, mixed>>
     */
    private function messages(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        if (!array_is_list($decoded)) {
            $decoded = [$decoded];
        }

        return array_values(array_filter($decoded, fn($message) => is_array($message) && !array_is_list($message)));
    }

    /**
     * @param array<string, mixed> $message
     */
    private function isLogged(array $message): bool
    {
        // A message without an id is a notification, which gets no response and is never logged.
        return isset($message['method'])
            && in_array($message['method'], self::LOGGED_METHODS, true)
            && array_key_exists('id', $message)
            && (is_string($message['id']) || is_int($message['id']));
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed>|null $response
     */
    private function call(array $request, ?array $response, string $missingMessage): LoggedCall
    {
        $method = $request['method'];
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        [$outcome, $errorMessage] = $this->outcome($response, $missingMessage);

        return new LoggedCall(
            id: $request['id'],
            method: $method,
            capability: $this->capability($method, $params),
            arguments: is_array($params['arguments'] ?? null) ? $params['arguments'] : [],
            outcome: $outcome,
            errorMessage: $errorMessage === null ? null : mb_substr($errorMessage, 0, self::MAX_ERROR_LENGTH),
            clientInfo: $this->clientInfo($method, $params),
            isReadOnly: in_array($method, self::READ_ONLY_METHODS, true),
        );
    }

    /**
     * @param array<string, mixed>|null $response
     * @return array{string, string|null}
     */
    private function outcome(?array $response, string $missingMessage): array
    {
        if ($response === null) {
            return [self::OUTCOME_PROTOCOL_ERROR, $missingMessage];
        }

        if (isset($response['error'])) {
            $message = is_array($response['error']) ? ($response['error']['message'] ?? null) : null;

            return [self::OUTCOME_PROTOCOL_ERROR, is_string($message) ? $message : null];
        }

        $result = $response['result'];
        if (is_array($result) && ($result['isError'] ?? false) === true) {
            return [self::OUTCOME_TOOL_ERROR, $this->firstText($result['content'] ?? null)];
        }

        return [self::OUTCOME_SUCCESS, null];
    }

    private function firstText(mixed $content): ?string
    {
        if (!is_array($content)) {
            return null;
        }
        foreach ($content as $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null)) {
                return $item['text'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function capability(string $method, array $params): ?string
    {
        $value = match ($method) {
            'tools/call', 'prompts/get' => $params['name'] ?? null,
            'resources/read' => $params['uri'] ?? null,
            default => null,
        };

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function clientInfo(string $method, array $params): ?array
    {
        $clientInfo = $method === 'initialize'
            ? ($params['clientInfo'] ?? null)
            : (is_array($params['_meta'] ?? null) ? ($params['_meta'][self::CLIENT_INFO_META_KEY] ?? null) : null);

        return is_array($clientInfo) ? $clientInfo : null;
    }

    /**
     * Keeps id 1 and id "1" apart, as JSON-RPC does.
     */
    private function idKey(mixed $id): string
    {
        return get_debug_type($id) . ':' . (is_scalar($id) ? (string) $id : '');
    }
}
