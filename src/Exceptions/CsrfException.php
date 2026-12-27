<?php

declare(strict_types=1);

namespace BacklinkChecker\Exceptions;

final class CsrfException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Security token mismatch');
    }
}
