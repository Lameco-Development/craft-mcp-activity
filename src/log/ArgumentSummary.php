<?php

namespace lameco\mcpactivity\log;

use Craft;

/**
 * Describes the arguments of an MCP call without storing content or secrets: identifiers,
 * numbers and booleans stay, every other string is reduced to its length.
 */
final class ArgumentSummary
{
    private const MAX_BYTES = 8192;
    private const IDENTIFIER_KEYS = ['id', 'uid', 'handle', 'type', 'elementType', 'operation', 'mode', 'status', 'siteId'];
    private const IDENTIFIER_SUFFIXES = ['Id', 'Ids', 'Uid', 'Handle'];
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param array<array-key, mixed> $arguments
     * @return array<array-key, mixed>
     */
    public function summarize(array $arguments): array
    {
        $summary = [];
        foreach ($arguments as $key => $value) {
            $summary[$key] = $this->summarizeValue($key, $value, false, null);
        }

        if ($this->fits($summary)) {
            return $summary;
        }

        $summary = array_map(fn() => ['truncated' => true], $arguments);

        // Thousands of top-level keys can exceed the cap on their own.
        return $this->fits($summary) ? $summary : ['truncated' => true];
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    public function hash(array $arguments): string
    {
        return hash_hmac(
            'sha256',
            $this->canonicalJson($arguments),
            Craft::$app->getConfig()->getGeneral()->securityKey,
        );
    }

    /**
     * List items have no key of their own, so they are judged by their parent's key; once a key
     * is sensitive, everything below it is redacted.
     */
    private function summarizeValue(int|string $key, mixed $value, bool $parentIsIdentifier, ?string $sensitiveKey): mixed
    {
        $security = Craft::$app->getSecurity();
        if ($sensitiveKey === null && is_string($key) && $security->isSensitive($key)) {
            $sensitiveKey = $key;
        }
        $isIdentifier = is_string($key) ? $this->isIdentifierKey($key) : $parentIsIdentifier;

        if (is_array($value)) {
            $summary = [];
            foreach ($value as $childKey => $child) {
                $summary[$childKey] = $this->summarizeValue($childKey, $child, $isIdentifier, $sensitiveKey);
            }

            return $summary;
        }

        if ($sensitiveKey !== null && (is_string($value) || is_int($value) || is_float($value))) {
            // Craft redacts only strings; a numeric secret is redacted as its string form.
            return $security->redactIfSensitive($sensitiveKey, (string)$value);
        }

        if (is_string($value)) {
            return $isIdentifier ? $value : ['length' => mb_strlen($value)];
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        // JSON-decoded arguments hold nothing else; keep the summary free of objects regardless.
        return ['type' => get_debug_type($value)];
    }

    private function isIdentifierKey(string $key): bool
    {
        if (in_array($key, self::IDENTIFIER_KEYS, true)) {
            return true;
        }

        foreach (self::IDENTIFIER_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $summary
     */
    private function fits(array $summary): bool
    {
        return strlen($this->canonicalJson($summary)) <= self::MAX_BYTES;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function canonicalJson(array $data): string
    {
        return (string)json_encode($this->sortKeys($data), self::JSON_FLAGS);
    }

    /**
     * Lists keep their order: it is part of what was sent.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function sortKeys(array $data): array
    {
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return array_map(fn(mixed $value) => is_array($value) ? $this->sortKeys($value) : $value, $data);
    }
}
