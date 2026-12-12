<?php

namespace AcManager\Support;

/** Minimal parser/writer for the INI flavour Assetto Corsa uses (KEY=VALUE, [SECTION]). */
final class Ini
{
    /** @return array<string, array<string, string>> */
    public static function parse(string $text): array
    {
        $out = [];
        $section = '';
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $t = trim($line);
            if ($t === '' || $t[0] === ';' || $t[0] === '#') {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $t, $m)) {
                $section = trim($m[1]);
                $out[$section] ??= [];

                continue;
            }
            $pos = strpos($t, '=');
            if ($pos === false) {
                continue;
            }
            $out[$section][trim(substr($t, 0, $pos))] = trim(substr($t, $pos + 1));
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $data */
    public static function dump(array $data): string
    {
        $out = '';
        foreach ($data as $section => $pairs) {
            if ((string) $section !== '') {
                $out .= '[' . $section . "]\n";
            }
            foreach ($pairs as $key => $value) {
                $out .= $key . '=' . self::clean($value) . "\n";
            }
            $out .= "\n";
        }

        return rtrim($out) . "\n";
    }

    public static function clean(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim(str_replace(["\r", "\n"], ' ', (string) $value));
    }
}
