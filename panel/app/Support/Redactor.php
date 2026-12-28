<?php

namespace App\Support;

class Redactor
{
    /** Buang rahasia dari teks bebas sebelum disimpan di log atau dikirim ke AI. */
    public static function clean(?string $text, array $known = []): string
    {
        $text = (string) $text;
        foreach ($known as $s) {
            if (is_string($s) && strlen($s) >= 4) {
                $text = str_replace($s, '[DISENSOR]', $text);
            }
        }
        $rules = [
            '/-----BEGIN [^-]*PRIVATE KEY-----.*?(?:-----END [^-]*PRIVATE KEY-----|\z)/s' => '[KUNCI DISENSOR]',
            '/((?:pass(?:word|phrase|wd)?|secret|token|api[_-]?key|authorization|cookie)["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|(?:Bearer|Basic)\s+\S+|\S+)/i' => '$1[DISENSOR]',
            '#(\b[a-z][a-z0-9+.-]*://[^\s:/@]+:)[^\s@/]+@#i' => '$1[DISENSOR]@',
            '#(?<![A-Za-z0-9+/=])[A-Za-z0-9+/]{80,}={0,2}#' => '[DATA DISENSOR]',
        ];

        return preg_replace(array_keys($rules), array_values($rules), $text) ?? '[DISENSOR]';
    }

    public static function deep(mixed $data, array $known = []): mixed
    {
        if (is_array($data)) {
            return array_map(fn ($v) => self::deep($v, $known), $data);
        }

        return is_string($data) ? self::clean($data, $known) : $data;
    }
}
