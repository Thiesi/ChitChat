<?php

declare(strict_types=1);

namespace ChitChat\Operator;

/**
 * Checks the operator API's bearer token (#497). Only the Authorization header is read, never
 * the query string. Both values are hashed first, so the comparison takes the same time
 * whatever the provided token's length.
 */
final class OperatorTokenAuthorizer
{
    public static function accepts(string $configuredToken, string $authorizationHeader): bool
    {
        if ($configuredToken === '') {
            return false;
        }
        $authorizationHeader = trim($authorizationHeader);
        // The scheme is case-insensitive (RFC 9110 §11.1).
        if (preg_match('/^Bearer +(\S+)$/Di', $authorizationHeader, $match) !== 1) {
            return false;
        }

        return hash_equals(hash('sha256', $configuredToken), hash('sha256', $match[1]));
    }
}
