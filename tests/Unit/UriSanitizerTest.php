<?php

use lameco\mcpactivity\log\UriSanitizer;

it('returns null instead of an empty text when PCRE fails', function() {
    $jit = ini_get('pcre.jit');
    $limit = ini_get('pcre.backtrack_limit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');
    try {
        $result = (new UriSanitizer())->sanitizeText(str_repeat('a', 1000) . ' https://user:pw@example.test/a');
    } finally {
        ini_set('pcre.jit', (string)$jit);
        ini_set('pcre.backtrack_limit', (string)$limit);
    }

    expect($result)->toBeNull();
});
