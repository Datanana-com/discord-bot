<?php

declare(strict_types=1);

namespace App\Console;

use RuntimeException;

/**
 * The bot console could not be called: it is not set up, down, or too slow.
 */
final class ConsoleUnreachableException extends RuntimeException
{
}
