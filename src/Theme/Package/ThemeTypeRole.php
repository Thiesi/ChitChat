<?php

declare(strict_types=1);
namespace ChitChat\Theme\Package;

/**
 * One type role of a theme (#462, spec 1b): body, display, control or machine. A null field
 * keeps Lantern's value for that role.
 */
final class ThemeTypeRole
{
    public function __construct(
        public readonly ?string $font = null,
        public readonly ?int $weight = null,
        public readonly ?string $case = null,
        public readonly ?float $tracking = null,
    ) {
    }
}
