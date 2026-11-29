<?php

namespace Dukecity\CommandSchedulerBundle\Command;

/**
 * Converts the untyped values returned by InputInterface::getArgument()/getOption() into scalars.
 *
 * @internal
 */
trait InputValueTrait
{
    private static function toString(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    private static function toInt(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }
}
