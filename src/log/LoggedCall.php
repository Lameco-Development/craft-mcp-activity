<?php

namespace lameco\mcpactivity\log;

/**
 * One logged request from an MCP exchange, paired with the outcome of its response.
 */
final class LoggedCall
{
    /**
     * @param array<mixed> $arguments
     * @param array<string, mixed>|null $clientInfo
     */
    public function __construct(
        public string|int|null $id,
        public string $method,
        public ?string $capability,
        public array $arguments,
        public string $outcome,
        public ?string $errorMessage,
        public ?array $clientInfo,
        public bool $isReadOnly,
    ) {
    }
}
