<?php

declare(strict_types=1);

namespace BacklinkChecker\Exceptions;

/**
 * Too many attempts for one account.
 */
final class LoginLimitException extends \RuntimeException
{
}
