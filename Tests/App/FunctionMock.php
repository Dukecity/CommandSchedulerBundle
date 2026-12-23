<?php

namespace App\Tests\App;

/**
 * Replaces a PHP function called without a leading backslash in a namespace (e.g. pcntl_fork() failing), for failures
 * that can't be provoked otherwise.
 *
 * Only for tests in separate processes: the function stays defined, and calls that ran before keep the original.
 */
final class FunctionMock
{
    /** @var array<string, \Closure> */
    private static array $callbacks = [];

    public static function replace(string $namespace, string $function, \Closure $callback): void
    {
        $name = $namespace.'\\'.$function;
        self::$callbacks[$name] = $callback;

        if (!\function_exists($name)) {
            eval(sprintf('namespace %s; function %s(mixed ...$arguments): mixed { return \\%s::call(__FUNCTION__, $arguments); }', $namespace, $function, self::class));
        }
    }

    /**
     * @param array<mixed> $arguments
     */
    public static function call(string $name, array $arguments): mixed
    {
        return (self::$callbacks[$name])(...$arguments);
    }
}
