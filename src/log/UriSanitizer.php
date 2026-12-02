<?php

namespace lameco\mcpactivity\log;

use Craft;

/**
 * Redacts URIs before they are stored. Every narrower rule tried before kept producing an edge
 * case where a credential survived, so this one is deliberately coarse: whatever it cannot
 * prove harmless is replaced, at the cost of detail in the log.
 */
final class UriSanitizer
{
    private const SCHEME = '[A-Za-z][A-Za-z0-9+.-]*';

    private const HIERARCHICAL = '~\A(' . self::SCHEME . ')://([^/?#]*)([^?#]*)~';

    private const OPAQUE = '~\A' . self::SCHEME . ':~';

    private const SCHEME_ANYWHERE = '~' . self::SCHEME . ':~';

    private const VALID_AUTHORITY = '~\A(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(?::\d+)?\z~';

    // A run of hex digits, dots and colons with a colon in it, not glued to a word or another
    // colon; whether it is an IPv6 address is left to filter_var(), so times such as 12:30:45 stay.
    private const IPV6_CANDIDATE = '~(?<![\w:])[0-9A-Fa-f.:]*:[0-9A-Fa-f.:]*(?![\w:])~';

    private const IPV4 = '~\b\d{1,3}(?:\.\d{1,3}){3}\b~';

    private const IP = '[ip]';

    /**
     * Replaces each whitespace-separated piece that may hold a URL or an address with `[url]`,
     * and cuts a piece holding a scheme at the first query or fragment after it. The scheme may
     * sit anywhere in the piece, as the MCP SDK quotes the URI in its error text. Returns '' when
     * PCRE fails, as the text may still hold credentials.
     */
    public function sanitizeErrorMessage(string $text): string
    {
        // Byte mode on purpose: invalid UTF-8 cannot make the split fail, and a non-ASCII space
        // that does not split only makes a piece, and thus the redaction, larger.
        $pieces = preg_split('~(\s+)~', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($pieces === false) {
            return $this->failed('');
        }

        foreach ($pieces as $i => $piece) {
            if ($i % 2 === 1) {
                continue;
            }
            if (str_contains($piece, '://') || str_contains($piece, ':\/\/') || str_contains($piece, '@')) {
                $pieces[$i] = '[url]';
                continue;
            }
            $scheme = preg_match(self::SCHEME_ANYWHERE, $piece, $match, PREG_OFFSET_CAPTURE);
            if ($scheme === false) {
                return $this->failed('');
            }
            if ($scheme === 1) {
                $afterScheme = $match[0][1] + strlen($match[0][0]);
                $pieces[$i] = substr($piece, 0, $afterScheme) . $this->beforeQuery(substr($piece, $afterScheme));
            }
        }

        return $this->redactIpAddresses(implode('', $pieces)) ?? $this->failed('');
    }

    /**
     * Whether a client-sent name or ID holds an IP address, or is a host that URL parsers read as
     * one (2130706433, 0x7f.0.0.1). True when PCRE fails, so the value is refused.
     */
    public function containsIpLiteral(string $value): bool
    {
        $redacted = $this->redactIpAddresses($value);
        if ($redacted === null) {
            $this->failed(null);

            return true;
        }

        return $redacted !== $value || (str_contains($value, '.') && $this->isNumericHost($value));
    }

    /**
     * Reduces a resources/read URI to `scheme://host[:port][/path]` or an opaque `scheme:rest`
     * without query and fragment; anything else becomes `[redacted]`. Returns null when PCRE fails.
     */
    public function sanitizeCapability(string $uri): ?string
    {
        $uri = trim($uri);
        $whitespace = preg_match('~\s~', $uri);
        if ($whitespace === false) {
            return $this->failed(null);
        }
        if ($whitespace === 1) {
            return '[redacted]';
        }

        $hierarchical = preg_match(self::HIERARCHICAL, $uri, $parts);
        if ($hierarchical === false) {
            return $this->failed(null);
        }
        if ($hierarchical === 1) {
            [, $scheme, $authority, $path] = $parts;
            $afterScheme = substr($uri, strlen($scheme) + 3);
            if (str_contains($afterScheme, '://') || str_contains($afterScheme, ':\/\/')) {
                return '[redacted]';
            }

            $at = strrpos($authority, '@');
            $host = $at === false ? $authority : substr($authority, $at + 1);
            $valid = preg_match(self::VALID_AUTHORITY, $host);
            if ($valid === false) {
                return $this->failed(null);
            }
            if ($valid === 0) {
                return $scheme . '://[redacted]';
            }

            $path = str_contains($path, '@') ? '' : $this->redactIpAddresses($path);

            return $path === null ? $this->failed(null) : $scheme . '://' . $this->withoutIpLiteral($host) . $path;
        }

        $opaque = preg_match(self::OPAQUE, $uri, $parts);
        if ($opaque === false) {
            return $this->failed(null);
        }
        if ($opaque === 0 || str_contains($uri, '://')) {
            return '[redacted]';
        }

        $kept = $this->beforeQuery($uri);
        if (str_contains($kept, '@')) {
            return $parts[0] . '[redacted]';
        }

        return $this->redactIpAddresses($kept) ?? $this->failed(null);
    }

    /**
     * Replaces a host that is an IP literal, keeping the port. Besides dotted and bracketed forms,
     * a host made only of decimal or 0x-prefixed labels (2130706433, 0x7f.0.0.1) is one too, as
     * URL parsers read it as an IPv4 address.
     */
    private function withoutIpLiteral(string $authority): string
    {
        if (str_starts_with($authority, '[')) {
            return self::IP . substr($authority, (int)strpos($authority, ']') + 1);
        }

        $colon = strpos($authority, ':');
        $host = $colon === false ? $authority : substr($authority, 0, $colon);

        return $this->isNumericHost($host) ? self::IP . ($colon === false ? '' : substr($authority, $colon)) : $authority;
    }

    /**
     * A host made only of decimal or 0x-prefixed labels.
     */
    private function isNumericHost(string $host): bool
    {
        $labels = explode('.', str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
        foreach ($labels as $label) {
            if (!ctype_digit($label) && !(strlen($label) >= 2 && strncasecmp($label, '0x', 2) === 0 && ctype_xdigit(substr($label, 2) ?: '0'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replaces each IPv6 and dotted IPv4 address in the text. Null when PCRE fails.
     */
    private function redactIpAddresses(string $text): ?string
    {
        // IPv6 first: an IPv4-mapped address would otherwise lose only its IPv4 tail.
        $text = preg_replace_callback(self::IPV6_CANDIDATE, function(array $match): string {
            $address = rtrim($match[0], '.');

            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ? self::IP . substr($match[0], strlen($address))
                : $match[0];
        }, $text);

        return $text !== null ? preg_replace(self::IPV4, self::IP, $text) : null;
    }

    private function beforeQuery(string $uri): string
    {
        return substr($uri, 0, strcspn($uri, '?#'));
    }

    /**
     * @template T of string|null
     * @param T $fallback
     * @return T
     */
    private function failed(?string $fallback): ?string
    {
        Craft::error('Sanitizing URIs in an MCP call failed: ' . preg_last_error_msg(), 'mcp-activity');

        return $fallback;
    }
}
