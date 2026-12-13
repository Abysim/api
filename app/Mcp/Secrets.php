<?php

namespace App\Mcp;

/**
 * Removes secrets from text the MCP tools return (log lines, job errors, artisan output, image URLs): every configured
 * key, token, secret and password, also URL-encoded and JSON-escaped, plus the common shapes of ones not in config.
 */
class Secrets
{
    public const PLACEHOLDER = '<secret>';

    private const PATTERNS = [
        '#(api\.telegram\.org(?:/|\\\\/|%2F)(?:file(?:/|\\\\/|%2F))?bot)(?:[\w:-]|%3A)+#i' => '$1' . self::PLACEHOLDER,
        '#\b\d{6,12}:[A-Za-z0-9_-]{30,}#' => self::PLACEHOLDER,
        '#([?&](?:api_?key|apikey|key|token|access_token|secret|password|auth)=)[^&\s"\'\\\\]+#i' => '$1' . self::PLACEHOLDER,
        '#(Bearer\s+)[A-Za-z0-9._~+/=-]{10,}#i' => '$1' . self::PLACEHOLDER,
        '#("(?:secret|password|token|api_?key|access_?token|refresh_?token|accessJwt|refreshJwt)"\s*:\s*")[^"]*#i' => '$1' . self::PLACEHOLDER,
    ];

    private static ?array $values = null;

    public static function scrub(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        $values = self::values();
        $text = str_replace($values, self::PLACEHOLDER, $text);

        return preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }

    /** True if a value came back from scrub(): writing it would store the placeholder. */
    public static function hasPlaceholder(?string $text): bool
    {
        return $text !== null && (str_contains($text, self::PLACEHOLDER) || str_contains($text, '<token>'));
    }

    public static function forget(): void
    {
        self::$values = null;
    }

    private static function values(): array
    {
        if (self::$values === null) {
            $found = [];
            $walk = function (array $config) use (&$walk, &$found) {
                foreach ($config as $key => $value) {
                    if (is_array($value)) {
                        $walk($value);
                    } elseif (is_string($value) && strlen($value) >= 10 && preg_match('/key|token|secret|password/i', (string) $key)) {
                        array_push($found, $value, rawurlencode($value), urlencode($value), str_replace('/', '\/', $value));
                    }
                }
            };
            $walk(config()->all());
            $found = array_unique($found);
            // Longest first, so a secret that contains another is replaced whole.
            usort($found, fn ($a, $b) => strlen($b) <=> strlen($a));
            self::$values = $found;
        }

        return self::$values;
    }
}
