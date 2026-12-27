<?php

declare(strict_types=1);

namespace BacklinkChecker\Exceptions;

final class ValidationException extends AppException
{
    /**
     * @param array<string, mixed> $details `message_key` names the catalog text shown on web pages; API responses use $message.
     */
    public function __construct(string $message, array $details = [])
    {
        parent::__construct($message, 'validation_error', 422, $details);
    }
}
