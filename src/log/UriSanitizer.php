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

        return implode('', $pieces);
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

            return $scheme . '://' . $host . (str_contains($path, '@') ? '' : $path);
        }

        $opaque = preg_match(self::OPAQUE, $uri, $parts);
        if ($opaque === false) {
            return $this->failed(null);
        }
        if ($opaque === 0 || str_contains($uri, '://')) {
            return '[redacted]';
        }

        $kept = $this->beforeQuery($uri);

        return str_contains($kept, '@') ? $parts[0] . '[redacted]' : $kept;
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
