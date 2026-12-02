<?php

namespace lameco\mcpactivity\log;

/**
 * Removes the parts of a URI that can hold credentials or private data: userinfo, port, query and fragment.
 */
final class UriSanitizer
{
    /**
     * A hierarchical URL anywhere in a text, also glued to a label (`Resource:https://…`) or with
     * JSON-escaped slashes. It runs up to whitespace: a quote or apostrophe may sit in userinfo,
     * so it cannot be allowed to end a URL early.
     */
    private const HIERARCHICAL_URL = '~([A-Za-z][A-Za-z0-9+.-]*:)(//|\\\\/\\\\/)(\S*)~';

    /**
     * An opaque `scheme:rest` token; it only applies to tokens that hold no hierarchical URL.
     */
    private const OPAQUE_URI = '~(?<![A-Za-z0-9+.-])[A-Za-z][A-Za-z0-9+.-]*:\S+~';

    private const HAS_HIERARCHICAL_URL = '~[A-Za-z][A-Za-z0-9+.-]*:(//|\\\\/\\\\/)~';

    /**
     * The authority ends at the first slash, escaped or not; an @ after it belongs to the path.
     */
    private const AUTHORITY = '~\A((?:(?!\\\\/)[^/])*)(.*)\z~s';

    private const VALID_AUTHORITY = '~\A(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(?::\d+)?\z~';

    private const TRAILING_PUNCTUATION = '.,;:)]}\'"';

    /**
     * Sanitizes every URI in a text, leaving the sentence punctuation that follows it.
     * Returns null when PCRE fails, so the caller can tell a lost text from an empty one.
     */
    public function sanitizeText(string $text): ?string
    {
        $text = preg_replace_callback(self::HIERARCHICAL_URL, function(array $match): string {
            $rest = rtrim($match[3], self::TRAILING_PUNCTUATION);

            return $this->sanitizeUrl($match[1], $match[2], $rest) . substr($match[3], strlen($rest));
        }, $text);
        if ($text === null) {
            return null;
        }

        return preg_replace_callback(self::OPAQUE_URI, function(array $match): string {
            if (preg_match(self::HAS_HIERARCHICAL_URL, $match[0])) {
                return $match[0];
            }
            $uri = rtrim($match[0], self::TRAILING_PUNCTUATION);

            return (string)preg_replace('~[?#].*~s', '', $uri) . substr($match[0], strlen($uri));
        }, $text);
    }

    /**
     * Keeps a URL's scheme, host and path; an authority that is no valid host[:port] once the
     * userinfo is gone (a password with a raw slash, say) may still hold credentials, so the whole
     * URL is replaced.
     */
    private function sanitizeUrl(string $scheme, string $separator, string $rest): string
    {
        $rest = (string)preg_replace('~[?#].*~s', '', $rest);
        preg_match(self::AUTHORITY, $rest, $parts);
        $authority = $parts[1] ?? '';
        $path = $parts[2] ?? '';

        $at = strrpos($authority, '@');
        $host = $at === false ? $authority : substr($authority, $at + 1);
        if (!preg_match(self::VALID_AUTHORITY, $host)) {
            return $scheme . $separator . '[redacted]';
        }

        return $scheme . $separator . preg_replace('~:\d+\z~', '', $host) . $path;
    }
}
