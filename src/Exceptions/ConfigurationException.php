<?php

declare(strict_types=1);

namespace BacklinkChecker\Exceptions;

/**
 * The installation cannot be used until a setting is changed. The message is for the operator and contains no secret.
 */
final class ConfigurationException extends \RuntimeException
{
}
