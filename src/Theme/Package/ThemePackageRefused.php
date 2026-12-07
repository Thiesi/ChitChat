<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

use RuntimeException;

/**
 * A theme package that failed validation, with every problem found, not only the first
 * (#462, spec section 3).
 */
final class ThemePackageRefused extends RuntimeException
{
    /** @param non-empty-list<ThemeProblem> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('The theme package was refused: ' . implode('; ', array_map('strval', $problems)));
    }
}
