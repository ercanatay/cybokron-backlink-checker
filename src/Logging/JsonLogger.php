<?php

declare(strict_types=1);

namespace BacklinkChecker\Logging;

use BacklinkChecker\Support\PrivateFiles;

final class JsonLogger
{
    public function __construct(private readonly string $logFile)
    {
        PrivateFiles::directory(dirname($this->logFile));
        PrivateFiles::restrict($this->logFile);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        $line = [
            'timestamp' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];

        $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        PrivateFiles::create(fn (): int|false => file_put_contents($this->logFile, $json . PHP_EOL, FILE_APPEND));
    }
}
