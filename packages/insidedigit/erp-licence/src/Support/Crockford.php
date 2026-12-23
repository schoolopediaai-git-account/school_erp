<?php

namespace Insidedigit\ErpLicence\Support;

/**
 * Crockford base32: the alphabet every licence string uses (the install id,
 * the IK1 installation key, the AC1 access code), because it has no I, L, O
 * or U - a key read out over the phone or copied from a WhatsApp message
 * cannot turn a 1 into an l.
 *
 * Standard 5-bit groups, most significant bit first, upper case, no padding:
 * the License Admin encodes and decodes exactly the same way.
 */
final class Crockford
{
    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function encode(string $bytes): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($bytes) as $byte) {
            if ($byte === '') {
                continue;
            }

            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::ALPHABET[($buffer >> $bits) & 31];
            }

            // Only the bits not yet written are kept, so the integer never grows.
            $buffer &= (1 << $bits) - 1;
        }

        if ($bits > 0) {
            $out .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $out;
    }

    /**
     * The bytes behind a Crockford string, or null when it is not one.
     *
     * Forgiving the way a person pastes: case, spaces, line breaks and
     * hyphens do not matter, and I/L read as 1 and O as 0 (Crockford's own
     * rule). The trailing bits that do not make a whole byte must be zero -
     * anything else was not produced by encode().
     */
    public static function decode(string $text): ?string
    {
        $text = strtr(strtoupper((string) preg_replace('/[\s-]+/', '', $text)), ['I' => '1', 'L' => '1', 'O' => '0']);

        if ($text === '') {
            return null;
        }

        $out = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($text) as $char) {
            $value = strpos(self::ALPHABET, $char);

            if ($value === false) {
                return null;
            }

            $buffer = ($buffer << 5) | $value;
            $bits += 5;

            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 255);
                $buffer &= (1 << $bits) - 1;
            }
        }

        return $buffer === 0 && $bits < 5 ? $out : null;
    }
}
