#!/usr/bin/env php
<?php

declare(strict_types=1);

use BacklinkChecker\Exceptions\ValidationException;

require_once __DIR__ . '/../bootstrap/app.php';

const USAGE = <<<'TEXT'
Usage: php bin/user.php <command>
  list                        Accounts with their status and roles
  passwd <email>              New password from STDIN; ends all sessions and revokes all API tokens
  deactivate <email>          Ends all sessions and revokes all API tokens
  activate <email>
  tokens <email>              Active API tokens
  revoke-token <email> <id>
  revoke-all <email>          Ends all sessions and revokes all API tokens, without a new password

TEXT;

$command = strtolower((string) ($argv[1] ?? ''));
$email = (string) ($argv[2] ?? '');
$needsEmail = ['passwd', 'deactivate', 'activate', 'tokens', 'revoke-token', 'revoke-all'];
if ($command !== 'list' && (!in_array($command, $needsEmail, true) || $email === '')) {
    fwrite(STDERR, USAGE);
    exit(2);
}

$app = backlink_checker_app();

if ($command === 'list') {
    foreach ($app->db()->fetchAll('SELECT id, email, is_active FROM users ORDER BY id') as $row) {
        printf("#%d  %s  %s  %s\n", $row['id'], $row['email'], (int) $row['is_active'] === 1 ? 'active' : 'inactive', implode(',', $app->auth()->rolesForUser((int) $row['id'])));
    }
    exit(0);
}

$userId = $app->auth()->userIdByEmail($email);
if ($userId === null) {
    fwrite(STDERR, "There is no account with this e-mail address.\n");
    exit(1);
}

try {
    switch ($command) {
        case 'passwd':
            $isTerminal = stream_isatty(STDIN);
            if ($isTerminal) {
                fwrite(STDERR, 'New password: ');
                shell_exec('stty -echo');
            }
            $password = rtrim((string) fgets(STDIN), "\r\n");
            if ($isTerminal) {
                shell_exec('stty echo');
                fwrite(STDERR, "\n");
            }
            $app->auth()->setPassword($userId, $password);
            $app->tokens()->revokeAll($userId);
            break;

        case 'deactivate':
            $app->auth()->setActive($userId, false);
            $app->tokens()->revokeAll($userId);
            break;

        case 'activate':
            $app->auth()->setActive($userId, true);
            break;

        case 'tokens':
            foreach ($app->tokens()->listForUser($userId) as $token) {
                printf("#%d  %s  %s  expires %s  last used %s\n", $token['id'], json_encode($token['name'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), implode(',', (array) $token['scopes']), $token['expires_at'] ?? 'never', $token['last_used_at'] ?? 'never');
            }
            exit(0);

        case 'revoke-token':
            if (!$app->tokens()->revoke((int) ($argv[3] ?? 0), $userId)) {
                fwrite(STDERR, "This account has no such active token.\n");
                exit(1);
            }
            break;

        case 'revoke-all':
            $app->auth()->endSessions($userId);
            $app->tokens()->revokeAll($userId);
            break;
    }
} catch (ValidationException $e) {
    fwrite(STDERR, $e->getMessage() . ".\n");
    exit(1);
}

$app->audit()->log(null, 'user.' . $command, 'user', (string) $userId, $command === 'revoke-token' ? ['token_id' => (int) $argv[3]] : []);
$app->logger()->info('user.' . $command, ['user_id' => $userId]);
echo "Done.\n";
