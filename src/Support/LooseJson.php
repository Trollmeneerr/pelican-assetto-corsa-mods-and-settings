<?php

namespace AcManager\Support;

/** Assetto Corsa mods ship ui_*.json files that are frequently not valid JSON. Be forgiving. */
final class LooseJson
{
    public static function decode(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        $data = json_decode($raw, true);
        if (is_array($data)) {
            return $data;
        }

        $out = '';
        $inString = false;
        $escaped = false;
        for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
            $c = $raw[$i];
            if (! $inString) {
                if ($c === '"') {
                    $inString = true;
                }
                $out .= $c;

                continue;
            }
            if ($escaped) {
                $out .= $c;
                $escaped = false;
            } elseif ($c === '\\') {
                $out .= $c;
                $escaped = true;
            } elseif ($c === '"') {
                $inString = false;
                $out .= $c;
            } elseif ($c === "\n") {
                $out .= '\\n';
            } elseif ($c === "\t") {
                $out .= '\\t';
            } elseif (ord($c) >= 32) {
                $out .= $c;
            }
        }
        $out = preg_replace('/,\s*([}\]])/', '$1', $out) ?? $out;

        $data = json_decode($out, true);
        if (is_array($data)) {
            return $data;
        }

        $found = [];
        if (preg_match_all('/"(name|brand|class|country|city|length|year)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s', $raw, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $found[$x[1]] ??= trim(preg_replace('/\s+/', ' ', stripslashes($x[2])) ?? '');
            }
        }

        return $found;
    }
}
