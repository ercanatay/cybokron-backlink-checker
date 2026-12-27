<?php

declare(strict_types=1);

namespace BacklinkChecker\Http;

/**
 * On the command line PHP drops headers and headers_list() is empty. Unqualified calls in this namespace end up here instead.
 */
function header(string $line): void
{
    [$name, $value] = explode(':', $line, 2);
    $GLOBALS['recordedHeaders'][strtolower($name)] = trim($value);
}
