<?php

declare(strict_types=1);

namespace BacklinkChecker\Exceptions;

/**
 * A request field has the wrong type, for example a list where text is expected.
 */
final class InvalidInputException extends \RuntimeException
{
    public function __construct(string $field)
    {
        parent::__construct('Invalid value for "' . $field . '"');
    }
}
