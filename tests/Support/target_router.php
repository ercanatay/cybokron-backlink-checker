<?php

declare(strict_types=1);

// A scanned site for TestServer. Every request leaves a line in "hits" next to the document root.
file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/hits', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);

if (str_starts_with($_SERVER['REQUEST_URI'], '/large')) {
    // Sent in pieces without a Content-Length.
    for ($i = 0; $i < 64; $i++) {
        echo str_repeat('x', 16_384);
        flush();
    }
    return;
}

header('Content-Type: text/html');
echo 'internal page';
