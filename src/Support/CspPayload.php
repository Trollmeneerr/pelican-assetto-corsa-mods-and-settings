<?php

namespace AcManager\Support;

/**
 * Handles encoding and decoding CSP configuration payloads hidden in welcome.txt / cm_welcome.txt
 * for Vanilla Kunos acServer (Option B).
 *
 * Format: <visible welcome message>\t<32 spaces>$CSP0:<base64(zlib.compress(ini))>
 */
final class CspPayload
{
    public const PREFIX = '$CSP0:';

    public const TABS = 32;

    /**
     * Encodes visible welcome text and INI configuration into welcome.txt format.
     */
    public static function encode(string $visibleText, string $ini): string
    {
        $ini = trim($ini);
        if ($ini === '') {
            return rtrim($visibleText, " \t\r\n");
        }

        $compressed = gzcompress($ini, 9);
        if ($compressed === false) {
            return rtrim($visibleText, " \t\r\n");
        }

        $encoded = rtrim(base64_encode($compressed), '=');
        $cleanText = rtrim($visibleText, " \t\r\n");
        if ($cleanText === '') {
            $cleanText = 'Welcome to the server!';
        }

        // 1 tab followed by 32 spaces (Content Manager / CSP standard) to push payload out of the chat window
        return $cleanText . "\t" . str_repeat(' ', self::TABS) . self::PREFIX . $encoded;
    }

    /**
     * Decodes welcome.txt into visible text and decompressed INI configuration.
     *
     * @return array{visibleText:string,ini:string,hasPayload:bool}
     */
    public static function decode(string $raw): array
    {
        $pos = strpos($raw, self::PREFIX);
        if ($pos === false) {
            return [
                'visibleText' => trim($raw),
                'ini' => '',
                'hasPayload' => false,
            ];
        }

        $visibleText = trim(substr($raw, 0, $pos), " \t\r\n");
        $b64 = trim(substr($raw, $pos + strlen(self::PREFIX)));
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        $decompressed = '';
        $compressed = @base64_decode($b64, true);
        if ($compressed !== false) {
            $decomp = @gzuncompress($compressed);
            if ($decomp === false) {
                $decomp = @gzinflate($compressed);
            }
            if ($decomp !== false) {
                $decompressed = $decomp;
            }
        }

        return [
            'visibleText' => $visibleText,
            'ini' => $decompressed,
            'hasPayload' => $decompressed !== '',
        ];
    }
}

