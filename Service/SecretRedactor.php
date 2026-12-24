<?php

namespace Dukecity\CommandSchedulerBundle\Service;

/**
 * Masks secrets in exception messages before they are stored (log file, execution history) or sent (API, failure
 * notification): credentials in URLs / DSNs, values of keys like "password" or "api_key", authorization headers.
 *
 * Best effort for the usual formats. The output of the commands themselves is not changed.
 */
final class SecretRedactor
{
    private const string MASK = '***';

    private const array PATTERNS = [
        // mysql://user:password@host, https://token@host
        '~(://)[^\s/"\'<>]+@~' => '$1'.self::MASK.'@',
        // Authorization: Basic dXNlcjpwYXNz
        '~\b(authorization["\']?\s*[:=]\s*["\']?(?:[a-z]+\s+)?)[^\s"\',;]+~i' => '$1'.self::MASK,
        '~\b(bearer\s+)[\w.\~+/=-]{16,}~i' => '$1'.self::MASK,
        // password=..., "api_key": "...", ?token=...; not Token::method() and MySQL's "using password: YES"
        '~([\w-]*(?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key)["\']?\s*(?:=>|=|:(?!:))\s*)(?!(?:YES|NO)\b)(?:"[^"]*"|\'[^\']*\'|[^\s&,;"\')]+)~i' => '$1'.self::MASK,
    ];

    public static function redact(string $message): string
    {
        // null (a regular expression failed): nothing instead of a possible secret
        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $message) ?? self::MASK;
    }
}
