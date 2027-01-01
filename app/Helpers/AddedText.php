<?php

namespace App\Helpers;

/**
 * Tells whether a text that was only to be cut (CleanNewsContentJob: whole sentences removed, the rest word for word)
 * got something new. Only the letters and digits are compared, so spaces, punctuation, headings, HTML tags and entities
 * don't matter; nor does a slip of a word or two, or what was left out.
 */
class AddedText
{
    /** A piece of this many letters found in the original is taken from it. */
    private const PIECE = 8;

    /** This many letters in a row that the original doesn't have are new text; a digit counts as three (phones). */
    private const NEW = 16;

    public static function has(string $original, string $cut): bool
    {
        if (self::hasNewAddress($original, $cut)) {
            return true;
        }

        $from = self::letters($original);
        $to = self::letters($cut);
        $allowed = max(40, intdiv(mb_strlen($to), 50));
        $total = $row = 0;
        for ($at = 0, $end = strlen($to); $at < $end;) {
            $found = self::longestPiece($from, substr($to, $at, 400));
            if ($found > 0) {
                $row = 0;
                $at += $found;
                continue;
            }
            $row += ctype_digit($to[$at]) ? 3 : 1;
            $at += strlen(mb_substr(substr($to, $at, 4), 0, 1));
            if ($row >= self::NEW || ++$total > $allowed) {
                return true;
            }
        }

        return false;
    }

    /** An address or a domain that the original doesn't have: too short to count as new text, and the worst of it. */
    private static function hasNewAddress(string $original, string $cut): bool
    {
        $original = mb_strtolower(html_entity_decode($original, ENT_QUOTES | ENT_HTML5));
        preg_match_all('#(?:https?://|www\.|t\.me/)[^\s<>()\[\]"\'«»]+|[a-z0-9-]+\.[a-z]{2,}#iu', html_entity_decode($cut, ENT_QUOTES | ENT_HTML5), $m);
        foreach ($m[0] as $address) {
            if (!str_contains($original, mb_strtolower(preg_replace('/[.,;:!?…*_]+$/u', '', $address)))) {
                return true;
            }
        }

        return false;
    }

    /** How many bytes at the start of $text stand in $from in one piece; 0 when fewer than PIECE letters. */
    private static function longestPiece(string $from, string $text): int
    {
        $piece = mb_substr($text, 0, self::PIECE);
        if (mb_strlen($piece) < self::PIECE) {
            return 0;
        }
        $longest = 0;
        for ($pos = -1, $tries = 0; $tries < 20 && ($pos = strpos($from, $piece, $pos + 1)) !== false; $tries++) {
            $longest = max($longest, strspn(substr($from, $pos, strlen($text)) ^ $text, "\0"));
        }

        // The pieces can part in the middle of a two-byte letter.
        return $longest === 0 ? 0 : strlen(mb_strcut($text, 0, $longest));
    }

    private static function letters(string $text): string
    {
        $text = preg_replace('#</?[a-z][^<>]*>#i', '', html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
        $text = mb_strtolower(normalizer_normalize($text) ?: $text);

        // U+02BC, the apostrophe that counts as a letter.
        return preg_replace('/[^\p{L}\p{N}]+|\x{02BC}/u', '', $text) ?? '';
    }
}
