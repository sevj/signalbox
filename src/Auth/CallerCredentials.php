<?php

declare(strict_types=1);

namespace Signalbox\Auth;

/**
 * Whether a call already carries its own Authorization (a user's token on an API otherwise called as the
 * application): the partner's credentials do not replace it.
 *
 * @internal
 */
final class CallerCredentials
{
    /**
     * @param array<string, mixed> $options HttpClient options
     */
    public static function in(array $options): bool
    {
        if (isset($options['auth_basic']) || isset($options['auth_bearer'])) {
            return true;
        }

        // HttpClient takes headers as ['Name' => value] or as ['Name: value'], in any case.
        foreach (\is_array($options['headers'] ?? null) ? $options['headers'] : [] as $name => $value) {
            $name = \is_int($name) ? strstr(\is_string($value) ? $value : '', ':', true) : $name;
            if (\is_string($name) && 'authorization' === strtolower(trim($name))) {
                return true;
            }
        }

        return false;
    }
}
