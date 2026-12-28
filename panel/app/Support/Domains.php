<?php

namespace App\Support;

class Domains
{
    /** Apakah $domain tercakup salah satu SAN (wildcard hanya satu label). */
    public static function covers(array $sans, string $domain): bool
    {
        $domain = strtolower($domain);
        foreach ($sans as $san) {
            $san = strtolower($san);
            if ($san === $domain) {
                return true;
            }
            if (str_starts_with($san, '*.') && ! str_starts_with($domain, '*') && str_contains($domain, '.')
                && substr($domain, strpos($domain, '.')) === substr($san, 1)) {
                return true;
            }
        }

        return false;
    }

    /** Nama untuk SNI: domain nyata, bukan wildcard dan bukan alamat IP. */
    public static function sni(array $domains): ?string
    {
        foreach ($domains as $d) {
            if (! filter_var($d, FILTER_VALIDATE_IP)) {
                return str_starts_with($d, '*.') ? 'www'.substr($d, 1) : $d;
            }
        }

        return null;
    }
}
