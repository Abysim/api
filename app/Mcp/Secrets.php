<?php

namespace App\Mcp;

/**
 * Removes secrets from text that leaves the app or is kept: every log line (App\Logging\ScrubbedLineFormatter), what the
 * MCP tools return (log lines, job errors, artisan output, image URLs), Telegram notes. That is every configured key,
 * token, secret and password, also URL-encoded and JSON-escaped, plus the common shapes of ones not in config.
 */
class Secrets
{
    public const PLACEHOLDER = '<secret>';

    /** What scrub() returns when the text could not be checked: never the text itself. */
    public const UNCHECKED = self::PLACEHOLDER . ' (text withheld: it could not be checked for secrets)';

    /** A configured value this long is masked wherever it stands; a shorter one only as a whole word. */
    private const LONG = 10;
    private const SHORT = 6;

    /** Names that can only be a credential: masked with or without a ? or & before them (a form-encoded reply). */
    private const NAMES = 'client_secret|oauth_token_secret|oauth_token|access_token|refresh_token';

    private const PATTERNS = [
        '#(api\.telegram\.org(?:/|\\\\/|%2F)(?:file(?:/|\\\\/|%2F))?bot)(?:[\w:-]|%3A)+#i' => '$1' . self::PLACEHOLDER,
        '#\b\d{6,12}:[A-Za-z0-9_-]{30,}#' => self::PLACEHOLDER,
        '#((?:[?&]|&amp;)(?:api_?key|apikey|key|token|secret|password|auth)=)[^&\s"\'\\\\]+#i' => '$1' . self::PLACEHOLDER,
        '#(?<![\w-])((?:' . self::NAMES . ')=(?:\\\\*")?)[^&\s"\'\\\\]+#i' => '$1' . self::PLACEHOLDER,
        '#(Bearer\s+)[A-Za-z0-9._~+/=-]{10,}#i' => '$1' . self::PLACEHOLDER,
        // Basic only as a header's value: "Basic information" is ordinary text.
        '#(\bAuthorization[\s"\'\\\\:=>\[]{1,12}Basic\s+)[A-Za-z0-9+/=_-]+#i' => '$1' . self::PLACEHOLDER,
        // user:password@ of any address, also with JSON's \/ slashes.
        '#(:(?:\\\\*/){2}[^/\s:@"\'\\\\<>]*:)[^/\s@"\'\\\\]+(?=@)#' => '$1' . self::PLACEHOLDER,
        // A JSON field, then the same inside a JSON string (\"token\":\"...\"). Within its line: a body that was cut in
        // the middle of the value has no closing quote, and the next lines of the log must stay.
        '#("(?:' . self::NAMES . '|secret|password|token|api_?key|accessToken|refreshToken|accessJwt|refreshJwt)"\s*:\s*")(?:[^"\\\\\r\n]++|\\\\.)*+#i' => '$1' . self::PLACEHOLDER,
        '#(\\\\+"(?:' . self::NAMES . '|secret|password|token|api_?key|accessToken|refreshToken|accessJwt|refreshJwt)\\\\+"\s*:\s*\\\\+")(?:[^"\\\\\r\n]++|\\\\++(?!"))*+#i' => '$1' . self::PLACEHOLDER,
    ];

    /** Configured values: [long ones as they are, a pattern for the short ones or null]. */
    private static ?array $values = null;

    public static function scrub(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        [$long, $short] = self::$values ??= self::values();
        $text = str_replace($long, self::PLACEHOLDER, $text);
        $patterns = self::PATTERNS + ($short === null ? [] : [$short => self::PLACEHOLDER]);
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text);
            if ($text === null) {
                return self::UNCHECKED;
            }
        }

        return $text;
    }

    /**
     * The last $chars characters of a file, scrubbed before the cut: a value cut in half is no longer recognised.
     */
    public static function tail(string $path, int $chars = 20000): string
    {
        $size = (int) filesize($path);
        $from = max(0, $size - 20 * $chars);
        $text = (string) file_get_contents($path, false, null, $from);
        if ($from > 0) {
            $line = strpos($text, "\n");
            $text = $line === false ? '(a line of more than ' . 20 * $chars . ' characters, left out)' : substr($text, $line + 1);
        }

        return mb_substr((string) self::scrub($text), -$chars);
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
        $long = $short = [];
        $walk = function (array $config) use (&$walk, &$long, &$short) {
            foreach ($config as $key => $value) {
                if (is_array($value)) {
                    $walk($value);
                } elseif (is_string($value) && preg_match('/key|token|secret|password/i', (string) $key) && !self::isPlain((string) $key, $value)) {
                    $json = substr((string) json_encode($value), 1, -1);
                    $forms = [$value, rawurlencode($value), urlencode($value), $json, substr((string) json_encode($json), 1, -1)];
                    if (strlen($value) >= self::LONG) {
                        array_push($long, ...$forms);
                    } elseif (strlen($value) >= self::SHORT) {
                        array_push($short, ...$forms);
                    }
                }
            }
        };
        $walk(config()->all());
        // Longest first, so a secret that contains another is replaced whole.
        $sort = function (array $values) {
            $values = array_unique(array_filter($values));
            usort($values, fn ($a, $b) => strlen($b) <=> strlen($a));

            return $values;
        };
        $short = array_map(fn ($value) => preg_quote($value, '#'), $sort($short));

        return [$sort($long), $short === [] ? null : '#(?<![A-Za-z0-9])(?:' . implode('|', $short) . ')(?![A-Za-z0-9])#'];
    }

    /**
     * Config values under such a key that are no secret: a class name (sanctum's verify_csrf_token), a short word in
     * letters only (auth's "users"), which would mask ordinary text, and a service's address (Twitter's
     * access_token_url).
     */
    private static function isPlain(string $key, string $value): bool
    {
        return preg_match('/^[A-Z]\w*(\\\\[A-Z]\w*)+$/D', $value) === 1
            || (strlen($value) < self::LONG && preg_match('/^[A-Za-z]?[a-z]*$/D', $value) === 1)
            || (str_ends_with($key, '_url') && preg_match('#^https?://[^\s@?]+$#D', $value) === 1);
    }
}
