<?php

declare(strict_types=1);

/**
 * Handles one request in its own process, because http_response_code() only works before any output.
 * Reads a JSON description from STDIN and prints the status, the body, the session and the queried rows as JSON.
 */

require_once __DIR__ . '/../../bootstrap/autoload.php';

use BacklinkChecker\App;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Security\Csrf;

$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

ob_start();
$app = new App($input['root']);
$_SESSION = $input['session'];
$post = $input['post'];
if ($input['csrf']) {
    $post['_csrf'] = (new Csrf())->token();
}
foreach ($input['sql'] as $sql) {
    $app->db()->execute($sql);
}
parse_str((string) parse_url($input['path'], PHP_URL_QUERY), $query);
$app->run(new Request(
    $input['server'] + ['REQUEST_METHOD' => $input['method'], 'REQUEST_URI' => $input['path'], 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
    $query,
    $post,
    [],
    ''
));
$body = (string) ob_get_clean();
$rows = isset($input['query']) ? $app->db()->fetchAll($input['query']) : [];

echo json_encode(['status' => http_response_code(), 'body' => $body, 'session' => $_SESSION, 'rows' => $rows], JSON_THROW_ON_ERROR);
