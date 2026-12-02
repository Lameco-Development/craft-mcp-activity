<?php

use lameco\mcpactivity\log\UriSanitizer;
use yii\log\Logger;

/**
 * Runs one sanitizer method in a fresh PHP process with PCRE limited so far that matching fails.
 * Only patterns compiled without JIT fail that way, and this process has JIT-compiled the
 * sanitizer's patterns already. Returns the result and the level and category of each log message.
 *
 * @return array{0: string|null, 1: list<array{0: int, 1: string}>}
 */
function sanitizeWithFailingPcre(string $method, string $input): array
{
    $root = dirname(__DIR__, 2);
    $code = implode(' ', [
        sprintf('require %s;', var_export("$root/vendor/autoload.php", true)),
        sprintf('require %s;', var_export("$root/vendor/yiisoft/yii2/Yii.php", true)),
        sprintf('require %s;', var_export("$root/vendor/craftcms/cms/src/Craft.php", true)),
        sprintf('$result = (new %s())->%s(%s);', UriSanitizer::class, $method, var_export($input, true)),
        'echo json_encode([$result, array_map(fn($m) => [$m[1], $m[2]], Craft::getLogger()->messages)]);',
    ]);
    exec(escapeshellarg(PHP_BINARY) . ' -d pcre.jit=0 -d pcre.backtrack_limit=1 -r ' . escapeshellarg($code) . ' 2>&1', $output, $exit);
    expect($exit)->toBe(0, implode("\n", $output));

    return json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
}

it('replaces every piece of an error that may hold a URL or an address', function(string $text, string $expected) {
    expect((new UriSanitizer())->sanitizeErrorMessage($text))->toBe($expected);
})->with([
    'credentialed URL' => ['Resource "https://user:pw@example.test:8443/a?token=x#f" not found.', 'Resource [url] not found.'],
    'URL glued to a label' => ['Resource:https://user:pw@example.test/a', '[url]'],
    'second URL in the same run' => ['see https://a.test/x,https://user:pw@b.test/y', 'see [url]'],
    'JSON with escaped slashes' => ['{"uri":"https:\\/\\/a.test\\/x","next":"https:\\/\\/user:pw@b.test\\/y"}', '[url]'],
    'opaque URI whose query holds a URL' => ['Entry craft:entry/12?token=secret&next=https://example.test failed', 'Entry [url] failed'],
    'at sign without a scheme' => ['user:pw@example.test refused', '[url] refused'],
    'opaque URI with a query' => ['see craft:entry/12?token=x.', 'see craft:entry/12'],
    'opaque URI with a fragment' => ['see craft:entry/12#token', 'see craft:entry/12'],
    'quoted opaque URI from the MCP SDK' => ['Resource not found for uri: "craft:entry/12?token=x".', 'Resource not found for uri: "craft:entry/12'],
    'bracketed opaque URI with a fragment' => ['see (craft:entry/12#frag)', 'see (craft:entry/12'],
    'whitespace kept as it is' => ["a\t https://example.test/\nb", "a\t [url]\nb"],
    'plain text' => ['Why? See issue #3: entry not found.', 'Why? See issue #3: entry not found.'],
    'IPv4 address' => ['Connection to 10.0.0.5 refused (from 192.168.1.20).', 'Connection to [ip] refused (from [ip]).'],
    'IPv6 addresses' => ['Host fe80::1 and 2001:db8::2, not [::1]:8080.', 'Host [ip] and [ip], not [[ip]]:8080.'],
    'full IPv6 address' => ['peer 2001:0db8:0000:0000:0000:ff00:0042:8329 left', 'peer [ip] left'],
    'IPv4-mapped IPv6 address' => ['peer ::ffff:192.0.2.1 left', 'peer [ip] left'],
    'times and class names are no addresses' => ['At 12:30:45 Foo::bar() failed', 'At 12:30:45 Foo::bar() failed'],
]);

it('keeps only the scheme, host, port and path of a resource URI', function(string $uri, string $expected) {
    expect((new UriSanitizer())->sanitizeCapability($uri))->toBe($expected);
})->with([
    'userinfo, query and fragment' => ['https://user:pw@example.test:8443/a?token=x#f', 'https://example.test:8443/a'],
    'apostrophe and at sign in userinfo' => ["https://us'er:p@ss@example.test/a?token=x#f", 'https://example.test/a'],
    'slash inside userinfo' => ['https://user:part/part@example.test/a', 'https://[redacted]'],
    'empty host' => ['file:///etc/passwd', 'file://[redacted]'],
    'at sign in the path' => ['https://example.test/team@blue/item', 'https://example.test'],
    'IPv6 host' => ['https://[::1]:8080/a?x=1', 'https://[ip]:8080/a'],
    'IPv4 host' => ['https://10.0.0.5/x', 'https://[ip]/x'],
    'IPv4 host with userinfo and port' => ['https://u:p@192.168.1.20:8443/x?y', 'https://[ip]:8443/x'],
    'decimal IPv4 host' => ['http://2130706433/x', 'http://[ip]/x'],
    'hexadecimal IPv4 host' => ['http://0x7f.0.0.1/x', 'http://[ip]/x'],
    'IPv4 address in the path' => ['https://example.test/10.0.0.1/x', 'https://example.test/[ip]/x'],
    'IPv6 address in the path' => ['https://example.test/peer/fe80::1/x?y', 'https://example.test/peer/[ip]/x'],
    'opaque URI with an IPv4 address' => ['craft:host/192.168.1.20/entry', 'craft:host/[ip]/entry'],
    'version number in the path' => ['https://example.test/v1.2.3/12:30:45', 'https://example.test/v1.2.3/12:30:45'],
    'host name with digits' => ['https://web1.example.test/x', 'https://web1.example.test/x'],
    'surrounding whitespace' => ["  https://example.test/a \n", 'https://example.test/a'],
    'opaque URI with a query' => ['craft:entry/12?token=x', 'craft:entry/12'],
    'opaque URI with an at sign' => ['craft:user@entry/12?token=x', 'craft:[redacted]'],
    'opaque URI whose query holds a URL' => ['craft:entry/12?token=secret&next=https://example.test', '[redacted]'],
    'URL after a prefix' => [' x:https://user:pw@example.test/a', '[redacted]'],
    'second URL' => ['https://a.test/x,https://user:pw@b.test/y', '[redacted]'],
    'JSON-escaped second URL' => ['https://a.test/x?next=https:\\/\\/user:pw@b.test', '[redacted]'],
    'whitespace inside' => ['https://user:pw@exa mple.test/a', '[redacted]'],
    'no scheme' => ['user:pw@example.test', 'user:[redacted]'],
    'no URI at all' => ['entry/12', '[redacted]'],
]);

it('logs a PCRE failure and returns the fallback', function(string $method, string $input, ?string $fallback) {
    expect(sanitizeWithFailingPcre($method, $input))->toBe([$fallback, [[Logger::LEVEL_ERROR, 'mcp-activity']]]);
})->with([
    'error message, split fails' => ['sanitizeErrorMessage', 'see https://user:pw@example.test/a now', ''],
    'error message, scheme check fails' => ['sanitizeErrorMessage', 'craft:entry/12?token=x', ''],
    'capability' => ['sanitizeCapability', 'https://user:pw@example.test/a', null],
]);
