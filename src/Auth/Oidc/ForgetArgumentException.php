<?php

declare(strict_types=1);

namespace ChitChat\Auth\Oidc;

use RuntimeException;

/**
 * Bad arguments to the forget hook, and only those: the command exits 2 for it, which
 * tells the account tool not to retry. Configuration or database errors exit 1.
 */
final class ForgetArgumentException extends RuntimeException
{
}
