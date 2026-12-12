<?php

namespace App\Support;

/**
 * Privacy-safe email display for shared screens (e.g. PIN recovery confirmation).
 */
final class EmailMask
{
    public static function mask(string $email): string
    {
        $email = strtolower(trim($email));
        if ($email === '' || ! str_contains($email, '@')) {
            return '***';
        }

        [$local, $domain] = explode('@', $email, 2);
        $localMasked = strlen($local) <= 2
            ? str_repeat('*', max(3, strlen($local)))
            : substr($local, 0, 2).str_repeat('*', min(4, strlen($local) - 2));

        $domainParts = explode('.', $domain);
        $tld = array_pop($domainParts);
        $name = implode('.', $domainParts);
        $domainMasked = (strlen($name) <= 1)
            ? '***'
            : substr($name, 0, 1).'***';

        return $localMasked.'@'.$domainMasked.'.'.$tld;
    }
}
