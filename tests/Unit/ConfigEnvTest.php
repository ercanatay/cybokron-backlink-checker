<?php

declare(strict_types=1);

use BacklinkChecker\Config\Config;
use BacklinkChecker\Config\EnvLoader;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $withEnvFile = static function (string $contents, callable $fn): void {
        $root = sys_get_temp_dir() . '/backlink_checker_env_' . uniqid('', true);
        mkdir($root, 0775, true);
        file_put_contents($root . '/.env', $contents);

        try {
            $fn($root);
        } finally {
            unlink($root . '/.env');
            rmdir($root);
        }
    };

    $forget = static function (string ...$keys): void {
        foreach ($keys as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    };

    $t->test('every .env.example key is readable through Config::build', static function () use ($t): void {
        $example = (string) file_get_contents(dirname(__DIR__, 2) . '/.env.example');
        preg_match_all('/^([A-Z][A-Z0-9_]*)=/m', $example, $matches);
        $keys = $matches[1];
        $t->assertTrue(count($keys) > 30, '.env.example keys should be parsed');

        $originalEnv = $_ENV;
        try {
            foreach ($keys as $key) {
                $_ENV[$key] = 'sentinel-' . $key;
            }
            $config = Config::build('/tmp');
        } finally {
            $_ENV = $originalEnv;
        }

        $missing = array_values(array_filter($keys, static fn(string $key): bool => $config->get($key) !== 'sentinel-' . $key));
        $t->assertSame([], $missing, 'Keys ignored by Config::build');
    });

    $t->test('.env does not override variables that are already defined', static function () use ($t, $withEnvFile, $forget): void {
        $keys = ['BLC_T_ENV', 'BLC_T_SERVER', 'BLC_T_PUTENV', 'BLC_T_EMPTY'];
        $_ENV['BLC_T_ENV'] = 'preset';
        $_SERVER['BLC_T_SERVER'] = 'preset';
        putenv('BLC_T_PUTENV=preset');
        $_ENV['BLC_T_EMPTY'] = '';

        try {
            $withEnvFile("BLC_T_ENV=file\nBLC_T_SERVER=file\nBLC_T_PUTENV=file\nBLC_T_EMPTY=file\n", static function (string $root): void {
                EnvLoader::load($root);
            });

            $t->assertSame('preset', $_ENV['BLC_T_ENV']);
            $t->assertSame('preset', $_SERVER['BLC_T_SERVER']);
            $t->assertTrue(!isset($_ENV['BLC_T_SERVER']), 'file value must not shadow $_SERVER');
            $t->assertSame('preset', getenv('BLC_T_PUTENV'));
            $t->assertTrue(!isset($_ENV['BLC_T_PUTENV']), 'file value must not shadow getenv()');
            $t->assertSame('', $_ENV['BLC_T_EMPTY'], 'an explicitly empty variable counts as defined');
        } finally {
            $forget(...$keys);
        }
    });

    $t->test('.env fills undefined variables and the last duplicate wins', static function () use ($t, $withEnvFile, $forget): void {
        try {
            $withEnvFile("# comment\nBLC_T_QUOTED=\"a b=c\"\nBLC_T_DUP=first\nBLC_T_DUP=second\n", static function (string $root): void {
                EnvLoader::load($root);
            });

            $t->assertSame('a b=c', $_ENV['BLC_T_QUOTED']);
            $t->assertSame('a b=c', getenv('BLC_T_QUOTED'));
            $t->assertSame('second', $_ENV['BLC_T_DUP']);
        } finally {
            $forget('BLC_T_QUOTED', 'BLC_T_DUP');
        }
    });

    $t->test('test suite never points at the development database', static function () use ($t): void {
        $root = dirname(__DIR__, 2);
        $config = Config::build($root);

        $t->assertTrue($config->string('DB_ABSOLUTE_PATH') !== $root . '/data/app.sqlite', 'DB_PATH must be isolated');
        $t->assertSame('', $config->string('MOZ_SECRET_KEY'), 'Moz credentials must not reach tests');
    });
};
