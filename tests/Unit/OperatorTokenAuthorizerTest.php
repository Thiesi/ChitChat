<?php

declare(strict_types=1);

namespace ChitChat\Tests\Unit;

use ChitChat\Operator\OperatorTokenAuthorizer;
use PHPUnit\Framework\TestCase;

/** The operator API's bearer check (#497): header only, exact token, nothing when unset. */
final class OperatorTokenAuthorizerTest extends TestCase
{
    private const TOKEN = 'operator-token-with-at-least-32-characters';

    public function testAcceptsOnlyTheExactBearerToken(): void
    {
        self::assertTrue(OperatorTokenAuthorizer::accepts(self::TOKEN, 'Bearer ' . self::TOKEN));
        self::assertTrue(OperatorTokenAuthorizer::accepts(self::TOKEN, '  Bearer ' . self::TOKEN . ' '));
        // The scheme is case-insensitive; the token is not.
        self::assertTrue(OperatorTokenAuthorizer::accepts(self::TOKEN, 'bearer ' . self::TOKEN));
        self::assertTrue(OperatorTokenAuthorizer::accepts(self::TOKEN, 'BEARER ' . self::TOKEN));

        foreach ([
            '',
            self::TOKEN,
            'Basic ' . self::TOKEN,
            'Bearer ',
            'Bearer ' . self::TOKEN . 'x',
            'Bearer ' . substr(self::TOKEN, 0, -1),
            'Bearer ' . self::TOKEN . ' extra',
            'Bearer ' . strtoupper(self::TOKEN),
        ] as $header) {
            self::assertFalse(OperatorTokenAuthorizer::accepts(self::TOKEN, $header), $header);
        }
    }

    public function testAnUnsetTokenAcceptsNothing(): void
    {
        self::assertFalse(OperatorTokenAuthorizer::accepts('', 'Bearer '));
        self::assertFalse(OperatorTokenAuthorizer::accepts('', 'Bearer anything'));
    }
}
