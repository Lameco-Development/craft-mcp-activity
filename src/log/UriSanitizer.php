<?php

namespace lameco\mcpactivity\log;

/**
 * Removes the parts of a URI that can hold credentials or private data: userinfo, port, query and fragment.
 */
final class UriSanitizer
{
    /**
     * A scheme followed by anything up to whitespace: a quote or apostrophe may sit in userinfo,
     * so it cannot be allowed to end a URI early.
     */
    private const URI_IN_TEXT = '~(?<![A-Za-z0-9+.-])[A-Za-z][A-Za-z0-9+.-]*:\S+~';

    private const TRAILING_PUNCTUATION = '.,;:)]}\'"';

    /**
     * Keeps a URI's scheme, host and path, or for an opaque `scheme:rest` URI everything before its query.
     */
    public function sanitize(string $uri): string
    {
        $uri = (string)preg_replace('~[?#].*~s', '', $uri);
        if (!preg_match('~\A([A-Za-z][A-Za-z0-9+.-]*:)//([^/]*)(.*)\z~s', $uri, $parts)) {
            return $uri;
        }

        [, $scheme, $authority, $path] = $parts;
        // Only the authority can hold userinfo; an @ in the path is part of the path.
        $at = strrpos($authority, '@');
        $host = $at === false ? $authority : substr($authority, $at + 1);

        return $scheme . '//' . preg_replace('~:\d*\z~', '', $host) . $path;
    }

    /**
     * Sanitizes every URI in a text, leaving the sentence punctuation that follows it.
     */
    public function sanitizeText(string $text): string
    {
        return (string)preg_replace_callback(self::URI_IN_TEXT, function(array $match) {
            $uri = rtrim($match[0], self::TRAILING_PUNCTUATION);

            return $this->sanitize($uri) . substr($match[0], strlen($uri));
        }, $text);
    }
}
