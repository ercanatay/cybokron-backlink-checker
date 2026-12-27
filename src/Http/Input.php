<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

use BacklinkChecker\Exceptions\InvalidInputException;

/**
 * Typed access to request fields. Clients choose the type of every field ("name[]=x"), so casting them directly is not safe.
 */
final class Input
{
    /**
     * @param array<array-key, mixed> $values
     */
    public function __construct(private readonly array $values)
    {
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /**
     * @throws InvalidInputException
     */
    public function string(string $key, string $default = ''): string
    {
        $value = $this->values[$key] ?? $default;
        if (!is_scalar($value)) {
            throw new InvalidInputException($key);
        }

        return (string) $value;
    }

    /**
     * @throws InvalidInputException
     */
    public function int(string $key, int $default = 0): int
    {
        return (int) $this->string($key, (string) $default);
    }

    /**
     * A list of texts, or one text with an entry per line.
     *
     * @return array<int, string>
     * @throws InvalidInputException
     */
    public function lines(string $key): array
    {
        $value = $this->values[$key] ?? [];
        if (!is_array($value)) {
            return preg_split('/\r\n|\r|\n/', $this->string($key)) ?: [];
        }

        return array_map(
            static fn (mixed $entry): string => is_scalar($entry) ? (string) $entry : throw new InvalidInputException($key),
            array_values($value)
        );
    }
}
