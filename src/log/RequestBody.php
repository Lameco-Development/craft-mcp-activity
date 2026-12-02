<?php

namespace lameco\mcpactivity\log;

/**
 * Reads the body of the MCP request for the activity log, never more than the MCP server reads.
 *
 * PHP lets `php://input` be opened and read again, so the MCP SDK still reads the whole body
 * afterwards. Yii's getRawBody() would read any body whole, also one the server refuses.
 */
final class RequestBody
{
    // StreamableHttpTransport::DEFAULT_MAX_BODY_BYTES: the server answers a larger body without running it.
    public const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly string $source = 'php://input',
    ) {
    }

    /**
     * The body, or null when it is larger than the server reads or cannot be read.
     */
    public function read(): ?string
    {
        $length = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_numeric($length) && (int)$length > self::MAX_BYTES) {
            return null;
        }

        $stream = fopen($this->source, 'rb');
        if ($stream === false) {
            return null;
        }

        try {
            // One byte more than allowed tells a body at the limit from a larger one.
            $body = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }

        return $body === false || strlen($body) > self::MAX_BYTES ? null : $body;
    }
}
