<?php

namespace lameco\mcpactivity\log;

use Craft;
use JsonException;

/**
 * Describes the arguments of an MCP call without storing content or secrets: identifiers,
 * numbers and booleans stay, every other string is reduced to its length.
 */
final class ArgumentSummary
{
    private const MAX_BYTES = 8192;
    // Craft's own marker repeats one bullet per byte, which reveals the secret's length.
    private const REDACTED = '••••••••';
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    // A key only marks its value as a candidate; the value must also look like that kind of
    // identifier, or editor text sent under a key such as `operation` would be stored verbatim.
    private const KIND_ID = 'id';
    private const KIND_UID = 'uid';
    private const KIND_HANDLE = 'handle';
    private const KIND_TOKEN = 'token';
    private const TOKEN_KEYS = ['type', 'elementType', 'operation', 'mode', 'status'];
    private const PATTERNS = [
        // \z, not $: $ also matches before a final newline.
        self::KIND_ID => '/^\d{1,20}\z/',
        self::KIND_UID => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
        // Craft's handle rule, at the length of its handle columns.
        self::KIND_HANDLE => '/^[a-zA-Z][a-zA-Z0-9_]{0,63}\z/',
        // No dots or colons, so no IPv4/IPv6 address, host name or host:port passes as a token.
        self::KIND_TOKEN => '/^[A-Za-z][A-Za-z0-9_\\\\\/-]{0,63}\z/',
    ];
    // A key is stored as sent only when it reads as a name; anything else (a sentence, a value
    // sent as a key) could carry what the summary exists to keep out.
    private const KEY_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.-]{0,63}\z/';

    /**
     * @param array<array-key, mixed> $arguments
     * @return array<array-key, mixed>
     */
    public function summarize(array $arguments): array
    {
        $summary = [];
        $position = 0;
        foreach ($arguments as $key => $value) {
            $summary[$this->storedKey($key, $position++)] = $this->summarizeValue($key, $value, null, false);
        }

        try {
            if ($this->fits($summary)) {
                return $summary;
            }

            // From the summary, not the arguments: its keys already passed the key rule.
            $summary = array_map(fn() => ['truncated' => true], $summary);

            // Thousands of top-level keys can exceed the cap on their own.
            return $this->fits($summary) ? $summary : ['truncated' => true];
        } catch (JsonException) {
            // Nesting deeper than json_encode() allows.
            return ['unencodable' => true];
        }
    }

    /**
     * Null when the arguments cannot be encoded: a hash of anything else would make distinct
     * arguments look identical.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function hash(array $arguments): ?string
    {
        try {
            $json = $this->canonicalJson($this->normalizeNonFinite($arguments));
        } catch (JsonException) {
            return null;
        }

        return hash_hmac('sha256', $json, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /**
     * Sensitivity is Craft's decision by key; a sensitive value is replaced whole, whatever its
     * type, so neither a length nor a list size survives.
     *
     * Custom field handles are chosen by the site, so inside `fields` a key such as `operation`
     * or `twitterHandle` says nothing about its value and no string is kept.
     *
     * @param string|null $inheritedKind identifier kind of the scalar list this value is a direct item of
     */
    private function summarizeValue(int|string $key, mixed $value, ?string $inheritedKind, bool $inFields): mixed
    {
        if (is_string($key) && Craft::$app->getSecurity()->isSensitive($key)) {
            return self::REDACTED;
        }
        $kind = $inFields ? null : (is_string($key) ? $this->identifierKind($key) : $inheritedKind);

        if (is_array($value)) {
            $childKind = $kind !== null && $this->isScalarList($value) ? $kind : null;
            $childInFields = $inFields || $key === 'fields';
            $summary = [];
            $position = 0;
            foreach ($value as $childKey => $child) {
                $summary[$this->storedKey($childKey, $position++)] = $this->summarizeValue($childKey, $child, $childKind, $childInFields);
            }

            return $summary;
        }

        if (is_string($value)) {
            return $kind !== null && preg_match(self::PATTERNS[$kind], $value) === 1
                ? $value
                : ['length' => mb_strlen($value)];
        }

        if (is_float($value) && !is_finite($value)) {
            return ['nonFinite' => true];
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        // JSON-decoded arguments hold nothing else; keep the summary free of objects regardless.
        return ['type' => get_debug_type($value)];
    }

    /**
     * List positions are integers and say nothing; a string key that is no plain name becomes
     * `#<position>`, which no plain name can collide with.
     */
    private function storedKey(int|string $key, int $position): int|string
    {
        return is_int($key) || preg_match(self::KEY_PATTERN, $key) === 1 ? $key : '#' . $position;
    }

    private function identifierKind(string $key): ?string
    {
        if ($key === 'id' || $key === 'siteId' || str_ends_with($key, 'Id') || str_ends_with($key, 'Ids')) {
            return self::KIND_ID;
        }
        if ($key === 'uid' || str_ends_with($key, 'Uid')) {
            return self::KIND_UID;
        }
        if (str_ends_with($key, 'handle') || str_ends_with($key, 'Handle')) {
            return self::KIND_HANDLE;
        }

        return in_array($key, self::TOKEN_KEYS, true) ? self::KIND_TOKEN : null;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function isScalarList(array $value): bool
    {
        if (!array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (is_array($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * json_encode() cannot represent INF or NAN, which PHP decodes from exponents such as 1e400.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function normalizeNonFinite(array $data): array
    {
        return array_map(function(mixed $value): mixed {
            if (is_array($value)) {
                return $this->normalizeNonFinite($value);
            }
            if (is_float($value) && !is_finite($value)) {
                return is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF');
            }

            return $value;
        }, $data);
    }

    /**
     * @param array<array-key, mixed> $summary
     * @throws JsonException
     */
    private function fits(array $summary): bool
    {
        return strlen($this->canonicalJson($summary)) <= self::MAX_BYTES;
    }

    /**
     * @param array<array-key, mixed> $data
     * @throws JsonException
     */
    private function canonicalJson(array $data): string
    {
        return json_encode($this->sortKeys($data), self::JSON_FLAGS);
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
