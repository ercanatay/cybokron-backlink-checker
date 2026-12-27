<?php

declare(strict_types=1);

/**
 * Handles one request in its own process, because http_response_code() only works before any output.
 * Reads a JSON description from STDIN and prints the status, the body, the session and the queried rows as JSON.
 */

require_once __DIR__ . '/../../bootstrap/autoload.php';
require_once __DIR__ . '/record_headers.php';

use BacklinkChecker\App;
use BacklinkChecker\Http\Request;
use BacklinkChecker\Security\Csrf;

$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$recordedHeaders = [];
ob_start();
$app = new App($input['root']);
$_SESSION = $input['session'];
$post = $input['post'];
if ($input['csrf']) {
    $post['_csrf'] = (new Csrf())->token();
}
// The account is read from the database again on every request, so the given user has to exist there. "sql" can change it afterwards.
if (is_array($user = $input['session']['user'] ?? null)) {
    $app->db()->execute(
        'INSERT INTO users(id, email, password_hash, display_name, locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?) '
        . 'ON CONFLICT(id) DO UPDATE SET email = excluded.email, display_name = excluded.display_name, locale = excluded.locale',
        [$user['id'], $user['email'], 'x', $user['display_name'], $user['locale'], '2026-01-01', '2026-01-01']
    );
    $app->db()->execute('DELETE FROM user_roles WHERE user_id = ?', [$user['id']]);
    foreach ($user['roles'] as $role) {
        $app->db()->execute('INSERT INTO user_roles(user_id, role_id, created_at) SELECT ?, id, ? FROM roles WHERE name = ?', [$user['id'], '2026-01-01', $role]);
    }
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

echo json_encode(['status' => http_response_code(), 'headers' => $recordedHeaders, 'body' => $body, 'session' => $_SESSION, 'rows' => $rows], JSON_THROW_ON_ERROR);
