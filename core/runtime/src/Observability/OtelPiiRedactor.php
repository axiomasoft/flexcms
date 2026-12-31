<?php

declare(strict_types=1);

namespace Flex\Runtime\Observability;

use InvalidArgumentException;

/**
 * Product-neutral OpenTelemetry & structured-log PII / secret redactor (S17 compliant).
 *
 * Redacts sensitive HTTP headers/keys, PII patterns with mathematical checksum verification
 * (email, phone, 12-digit personal tax ID, 11-digit social insurance ID, passport numbers,
 * Luhn-validated payment cards), inline SQL literals/bind arguments, and stack-trace call
 * arguments into deterministic `[REDACTED:<kind>]` markers while preserving safe correlation
 * identifiers (`operation_id`, `traceparent`, `delivery_id`, `account_id`, UUIDv7) and
 * configurable legal-entity 10-digit tax ID policy.
 */
final readonly class OtelPiiRedactor
{
    /** @var list<string> */
    public const array DEFAULT_PRESERVE_KEYS = [
        'operation_id',
        'traceparent',
        'tracestate',
        'delivery_id',
        'account_id',
        'trace_id',
        'span_id',
        'correlation_id',
        'request_id',
        'idempotency_key',
        'event_id',
        'job_id',
        'tenant_id',
        'uuid',
    ];

    /** @var list<string> */
    private const array DEFAULT_SECRET_KEY_PATTERNS = [
        '/\A(?:proxy-)?authorization\z/',
        '/\A(?:set-)?cookie\z/',
        '/(?:^|[._-])signature\z/',
        '/(?:^|[._-])secret\z/',
        '/(?:^|[._-])(?:password|passwd|pwd)\z/',
        '/(?:^|[._-])token\z/',
        '/(?:^|[._-])api[_-]?key\z/',
        '/\Aapikey\z/',
        '/(?:^|[._-])private[_-]?key\z/',
    ];

    /** @var list<string> */
    private const array DEFAULT_DSN_KEY_PATTERNS = [
        '/(?:^|[._-])dsn\z/',
        '/(?:^|[._-])connection[_-]?string\z/',
        '/(?:^|[._-])database[_-]?url\z/',
    ];

    /** @var list<string> */
    private const array SQL_STATEMENT_KEY_PATTERNS = [
        '/\Adb\.statement\z/',
        '/\Adb\.query\.text\z/',
        '/(?:^|[._-])sql\z/',
        '/\Aquery\z/',
    ];

    /** @var list<string> */
    private const array SQL_BIND_KEY_PATTERNS = [
        '/\Adb\.query\.parameter(?:\..+)?\z/',
        '/(?:^|[._-])(?:sql[_.]?)?(?:binds|bindings|params|parameters)\z/',
    ];

    /** @var list<string> */
    private const array STACKTRACE_KEY_PATTERNS = [
        '/(?:^|[._-])(?:stack[_-]?trace|stacktrace|backtrace)\z/',
        '/\Aexception\.stacktrace\z/',
    ];

    private const string UUID_PATTERN = '/(?<![0-9a-fA-F-])[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?![0-9a-fA-F-])/i';

    private const string TRACEPARENT_PATTERN = '/\b[0-9a-f]{2}-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}\b/i';

    private const string URL_DSN_PATTERN = '/\b(?:postgres(?:ql)?|mysql|mariadb|redis|rediss|amqp|amqps|mongodb(?:\+srv)?|https?):\/\/[^\s:@\/]+:[^\s@\/]+@[^\s]+/i';

    private const string BEARER_PATTERN = '/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i';

    private const string JWT_PATTERN = '/\beyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/';

    private const string EMAIL_PATTERN = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    private const string CARD_CANDIDATE_PATTERN = '/(?<![0-9A-Za-z+])(?:\d[ -]?){13,19}(?![0-9A-Za-z])/';

    private const string TAX_ID_12_PATTERN = '/(?<![0-9A-Za-z])(\d{12})(?![0-9A-Za-z])/';

    private const string TAX_ID_10_PATTERN = '/(?<![0-9A-Za-z])(\d{10})(?![0-9A-Za-z])/';

    private const string SOCIAL_ID_11_PATTERN = '/(?<![0-9A-Za-z+])(\d{3}[-\s]?\d{3}[-\s]?\d{3}[-\s]?\d{2})(?![0-9A-Za-z])/';

    private const string PHONE_PATTERN = '/(?<![0-9A-Za-z])(?:\+\d{1,3}[\s\-.]?(?:\(\d{2,4}\)|\d{2,4})(?:[\s\-.]?\d{2,4}){2,4}|8[\s\-.]?\(?\d{3}\)?[\s\-.]?\d{3}[\s\-.]?\d{2}[\s\-.]?\d{2}|(?:\+7|7)[\s\-.]?\(\d{3}\)[\s\-.]?\d{3}[\s\-.]?\d{2}[\s\-.]?\d{2}|(?:\+7|7)[\s\-.]\d{3}[\s\-.]\d{3}[\s\-.]\d{2}[\s\-.]\d{2}|(?:7|8)9\d{9})(?![0-9A-Za-z])/';

    private const string PASSPORT_PATTERN = '/(?<![0-9A-Za-z])(?:\d{2}\s\d{2}\s\d{6}|\d{4}[\s\-№#]+\d{6})(?![0-9A-Za-z])/u';

    /** @var array<string, true> */
    private array $preserveKeyLookup;

    /**
     * @param  list<string>  $extraSensitiveKeyPatterns  Additional regex patterns for sensitive attribute keys
     * @param  array<string, string>  $extraValueDetectors  Additional kind => regex pattern detectors supplied by host policy
     * @param  list<string>  $preserveKeys  Safe correlation ID keys left open when holding valid identifiers
     * @param  bool  $redactTenDigitTaxId  When false (default), 10-digit legal-entity tax IDs stay unredacted per host policy
     * @param  int  $maxDepth  Maximum recursion depth for nested attribute arrays
     */
    public function __construct(
        private array $extraSensitiveKeyPatterns = [],
        private array $extraValueDetectors = [],
        array $preserveKeys = self::DEFAULT_PRESERVE_KEYS,
        private bool $redactTenDigitTaxId = false,
        private int $maxDepth = 16,
        private int $maxInputBytes = 16_384,
    ) {
        foreach ($this->extraSensitiveKeyPatterns as $pattern) {
            if ($pattern !== '' && @preg_match($pattern, '') === false) {
                throw new InvalidArgumentException("Invalid extraSensitiveKeyPatterns regex: [{$pattern}].");
            }
        }
        foreach ($this->extraValueDetectors as $kind => $pattern) {
            if ($pattern !== '' && @preg_match($pattern, '') === false) {
                throw new InvalidArgumentException("Invalid extraValueDetectors regex for [{$kind}]: [{$pattern}].");
            }
        }
        $lookup = [];
        foreach ($preserveKeys as $key) {
            $normalized = strtolower(trim($key));
            if ($normalized !== '') {
                $lookup[$normalized] = true;
            }
        }
        $this->preserveKeyLookup = $lookup;
    }

    /**
     * Recursively redacts sensitive keys, PII values, SQL binds/literals, and stack-trace arguments.
     *
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function sanitizeAttributes(array $attributes): array
    {
        return $this->sanitizeArray($attributes, 0);
    }

    /**
     * Redacts PII, credentials, SQL literals, and stack-trace arguments inside a standalone text value.
     */
    #[\NoDiscard]
    public function sanitizeString(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (strlen($value) > $this->maxInputBytes) {
            return '[REDACTED:oversize]';
        }

        $sanitized = $value;
        if (self::looksLikeSqlStatement($sanitized)) {
            $sanitized = $this->sanitizeSqlStatement($sanitized);
            if ($sanitized === '[REDACTED:unscannable]') {
                return $sanitized;
            }
        }
        if (self::looksLikeStackTrace($sanitized)) {
            $sanitized = $this->sanitizeStackTrace($sanitized);
            if ($sanitized === '[REDACTED:unscannable]') {
                return $sanitized;
            }
        }

        return $this->redactPiiInText($sanitized);
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @return array<array-key, mixed>
     */
    private function sanitizeArray(array $attributes, int $depth): array
    {
        if ($depth >= $this->maxDepth) {
            return ['_truncated' => '[REDACTED:max_depth]'];
        }

        $result = [];
        foreach ($attributes as $key => $value) {
            $keyString = is_string($key) ? $key : (string) $key;
            $result[$key] = $this->sanitizeEntry($keyString, $value, $depth);
        }

        return $result;
    }

    private function sanitizeEntry(string $key, mixed $value, int $depth): mixed
    {
        $normalizedKey = $this->normalizeAttributeKey($key);

        $sensitiveKind = $this->matchSensitiveKeyKind($normalizedKey);
        if ($sensitiveKind !== null) {
            return '[REDACTED:'.$sensitiveKind.']';
        }

        if ($this->matchesAnyPattern($normalizedKey, self::SQL_BIND_KEY_PATTERNS)) {
            return $this->redactSqlBindings($value, $depth);
        }

        if ($this->matchesAnyPattern($normalizedKey, self::SQL_STATEMENT_KEY_PATTERNS) && is_string($value)) {
            return $this->redactPiiInText($this->sanitizeSqlStatement($value));
        }

        if ($this->matchesAnyPattern($normalizedKey, self::STACKTRACE_KEY_PATTERNS) && is_string($value)) {
            return $this->redactPiiInText($this->sanitizeStackTrace($value));
        }

        if (is_array($value)) {
            return $this->sanitizeArray($value, $depth + 1);
        }

        if (! is_string($value)) {
            return $value;
        }

        if ($this->isPreservedSafeCorrelationValue($normalizedKey, $value)) {
            return $value;
        }

        return $this->sanitizeString($value);
    }

    private function redactSqlBindings(mixed $value, int $depth): mixed
    {
        if (is_array($value)) {
            if ($depth >= $this->maxDepth) {
                return '[REDACTED:sql_bind]';
            }
            $out = [];
            foreach ($value as $k => $item) {
                $out[$k] = is_array($item) ? $this->redactSqlBindings($item, $depth + 1) : '[REDACTED:sql_bind]';
            }

            return $out;
        }

        return '[REDACTED:sql_bind]';
    }

    private function sanitizeSqlStatement(string $sql): string
    {
        if (strlen($sql) > $this->maxInputBytes) {
            return '[REDACTED:oversize]';
        }

        // Replace tagged/untagged dollar-quoted, PostgreSQL E'...', and single-quoted string literals first.
        $steps = [
            ['/\$([A-Za-z_]\w*)?\$[\s\S]*?\$\1\$/', "'[REDACTED:sql_literal]'"],
            ["/\\bE'(?:\\\\.|''|[^'\\\\])*'/i", "'[REDACTED:sql_literal]'"],
            ["/'(?:''|[^'])*'/", "'[REDACTED:sql_literal]'"],
            ['/(?i)\b(IN|VALUES)\s*\(([^()]+)\)/', '$1([REDACTED:sql_bind])'],
            ['/([=<>!]\s*)(-?\d+(?:\.\d+)?)\b/', '$1[REDACTED:sql_bind]'],
        ];

        foreach ($steps as [$pattern, $replacement]) {
            $replaced = self::safePregReplace($pattern, $replacement, $sql);
            if ($replaced === null) {
                return '[REDACTED:unscannable]';
            }
            $sql = $replaced;
        }

        return $sql;
    }

    private function sanitizeStackTrace(string $trace): string
    {
        if (strlen($trace) > $this->maxInputBytes) {
            return '[REDACTED:oversize]';
        }

        // Strip call arguments from PHP stack trace frames like: #0 /app/foo.php(42): Bar->baz('pii', 123)
        // Match greedily to the frame's closing parenthesis at end-of-line so nested ')' in arguments never leak.
        $replaced = self::safePregReplace(
            '/(#\d+\s+[^\r\n]+?:\s+[^\r\n(]+)\([^\r\n]*\)(?=\r?$)/m',
            '$1([REDACTED:trace_args])',
            $trace,
        );

        return $replaced ?? '[REDACTED:unscannable]';
    }

    private function redactPiiInText(string $text): string
    {
        if ($text === '') {
            return '';
        }
        if (strlen($text) > $this->maxInputBytes) {
            return '[REDACTED:oversize]';
        }

        // 1. Shield valid W3C traceparent and UUIDs (including UUIDv7) so numeric PII checks never corrupt them.
        /** @var array<string, string> $shields */
        $shields = [];
        $shieldIndex = 0;
        $shieldCallback = static function (array $match) use (&$shields, &$shieldIndex): string {
            $token = "\x1FSHIELD_".($shieldIndex++)."\x1F";
            $shields[$token] = $match[0];

            return $token;
        };

        $work = self::safePregReplaceCallback(self::TRACEPARENT_PATTERN, $shieldCallback, $text);
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }
        $work = self::safePregReplaceCallback(self::UUID_PATTERN, $shieldCallback, $work);
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }

        // 2. Redact credentials/DSNs/tokens embedded in values.
        foreach ([
            [self::URL_DSN_PATTERN, '[REDACTED:dsn]'],
            [self::BEARER_PATTERN, '[REDACTED:secret]'],
            [self::JWT_PATTERN, '[REDACTED:secret]'],
            [self::EMAIL_PATTERN, '[REDACTED:email]'],
        ] as [$pattern, $replacement]) {
            $work = self::safePregReplace($pattern, $replacement, $work);
            if ($work === null) {
                return '[REDACTED:unscannable]';
            }
        }

        // 4. Redact Luhn-valid payment card numbers (13..19 digits).
        $work = self::safePregReplaceCallback(
            self::CARD_CANDIDATE_PATTERN,
            static function (array $match): string {
                $digits = preg_replace('/\D+/', '', $match[0]);
                if ($digits === null) {
                    return '[REDACTED:card]';
                }

                return self::isValidLuhn($digits) ? '[REDACTED:card]' : $match[0];
            },
            $work,
        );
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }

        // 5. Redact 12-digit personal tax IDs with valid 2-digit control checksum.
        $work = self::safePregReplaceCallback(
            self::TAX_ID_12_PATTERN,
            static fn (array $match): string => self::isValidTaxId12($match[1]) ? '[REDACTED:inn_12]' : $match[0],
            $work,
        );
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }

        // 6. Redact 11-digit social insurance IDs with valid control checksum.
        $work = self::safePregReplaceCallback(
            self::SOCIAL_ID_11_PATTERN,
            static function (array $match): string {
                $digits = preg_replace('/\D+/', '', $match[1]);
                if ($digits === null) {
                    return '[REDACTED:snils]';
                }

                return self::isValidSocialId11($digits) ? '[REDACTED:snils]' : $match[0];
            },
            $work,
        );
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }

        // 7. Redact phone numbers (10..15 digits in E.164 / local telephone formats).
        $work = self::safePregReplaceCallback(
            self::PHONE_PATTERN,
            static function (array $match): string {
                $digits = preg_replace('/\D+/', '', $match[0]);
                if ($digits === null) {
                    return '[REDACTED:phone]';
                }
                $len = strlen($digits);

                return ($len >= 10 && $len <= 15) ? '[REDACTED:phone]' : $match[0];
            },
            $work,
        );
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }

        // 8. Redact passport series + number (4+6 or 2+2+6 format).
        $work = self::safePregReplace(self::PASSPORT_PATTERN, '[REDACTED:passport]', $work);
        if ($work === null) {
            return '[REDACTED:unscannable]';
        }

        // 9. Optional 10-digit legal-entity tax ID redaction controlled by host policy.
        if ($this->redactTenDigitTaxId) {
            $work = self::safePregReplaceCallback(
                self::TAX_ID_10_PATTERN,
                static fn (array $match): string => self::isValidTaxId10($match[1]) ? '[REDACTED:inn_10]' : $match[0],
                $work,
            );
            if ($work === null) {
                return '[REDACTED:unscannable]';
            }
        }

        // 10. Extra host-configured regex detectors injected via DI (fail closed on PCRE errors).
        foreach ($this->extraValueDetectors as $kind => $pattern) {
            if ($kind === '' || $pattern === '') {
                continue;
            }
            $work = self::safePregReplace($pattern, '[REDACTED:'.$kind.']', $work);
            if ($work === null) {
                return '[REDACTED:unscannable]';
            }
        }

        // 11. Restore shielded correlation identifiers.
        if ($shields !== []) {
            $work = strtr($work, $shields);
        }

        return $work;
    }

    private static function safePregReplace(string $pattern, string $replacement, string $subject): ?string
    {
        $replaced = @preg_replace($pattern, $replacement, $subject);
        if ($replaced === null || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        return $replaced;
    }

    /**
     * @param  callable(array<int|string, string>): string  $callback
     */
    private static function safePregReplaceCallback(string $pattern, callable $callback, string $subject): ?string
    {
        $replaced = @preg_replace_callback($pattern, $callback, $subject);
        if ($replaced === null || preg_last_error() !== PREG_NO_ERROR) {
            return null;
        }

        return $replaced;
    }

    private function normalizeAttributeKey(string $key): string
    {
        $lower = strtolower(trim($key));
        foreach (['http.request.header.', 'http.response.header.', 'messaging.header.'] as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return substr($lower, strlen($prefix));
            }
        }

        return $lower;
    }

    private function matchSensitiveKeyKind(string $normalizedKey): ?string
    {
        if ($this->matchesAnyPattern($normalizedKey, self::DEFAULT_DSN_KEY_PATTERNS)) {
            return 'dsn';
        }
        if ($this->matchesAnyPattern($normalizedKey, self::DEFAULT_SECRET_KEY_PATTERNS)) {
            return 'secret';
        }
        if ($this->matchesAnyPattern($normalizedKey, $this->extraSensitiveKeyPatterns)) {
            return 'secret';
        }

        return null;
    }

    private function isPreservedSafeCorrelationValue(string $normalizedKey, string $value): bool
    {
        $leaf = $normalizedKey;
        $dotPos = strrpos($normalizedKey, '.');
        if ($dotPos !== false) {
            $leaf = substr($normalizedKey, $dotPos + 1);
        }

        if (! isset($this->preserveKeyLookup[$normalizedKey]) && ! isset($this->preserveKeyLookup[$leaf])) {
            return false;
        }

        if (preg_match('/\A[0-9a-f]{2}-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}\z/i', $value) === 1) {
            return true;
        }

        return preg_match(
            '/\A(?:[A-Za-z][A-Za-z0-9_.:-]{0,31}[:_-])?[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
            $value,
        ) === 1;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matchesAnyPattern(string $subject, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern !== '' && preg_match($pattern, $subject) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function looksLikeSqlStatement(string $text): bool
    {
        return preg_match('/\A\s*(?:SELECT|INSERT|UPDATE|DELETE|WITH|MERGE)\b/i', $text) === 1;
    }

    private static function looksLikeStackTrace(string $text): bool
    {
        return preg_match('/#\d+\s+\S+\(\d+\):\s+/', $text) === 1;
    }

    public static function isValidTaxId12(string $digits): bool
    {
        if (preg_match('/\A\d{12}\z/', $digits) !== 1 || str_starts_with($digits, '00')) {
            return false;
        }

        $w11 = [7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
        $sum11 = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum11 += ((int) $digits[$i]) * $w11[$i];
        }
        $d11 = ($sum11 % 11) % 10;
        if ($d11 !== (int) $digits[10]) {
            return false;
        }

        $w12 = [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8];
        $sum12 = 0;
        for ($i = 0; $i < 11; $i++) {
            $sum12 += ((int) $digits[$i]) * $w12[$i];
        }
        $d12 = ($sum12 % 11) % 10;

        return $d12 === (int) $digits[11];
    }

    public static function isValidTaxId10(string $digits): bool
    {
        if (preg_match('/\A\d{10}\z/', $digits) !== 1 || str_starts_with($digits, '00')) {
            return false;
        }

        $weights = [2, 4, 10, 3, 5, 9, 4, 6, 8];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $digits[$i]) * $weights[$i];
        }

        return (($sum % 11) % 10) === (int) $digits[9];
    }

    public static function isValidSocialId11(string $digits): bool
    {
        if (preg_match('/\A\d{11}\z/', $digits) !== 1) {
            return false;
        }

        $number = (int) substr($digits, 0, 9);
        if ($number <= 1001998) {
            return false;
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $digits[$i]) * (9 - $i);
        }

        if ($sum < 100) {
            $expected = $sum;
        } elseif ($sum === 100 || $sum === 101) {
            $expected = 0;
        } else {
            $rem = $sum % 101;
            $expected = $rem === 100 ? 0 : $rem;
        }

        return $expected === (int) substr($digits, 9, 2);
    }

    public static function isValidLuhn(string $digits): bool
    {
        $len = strlen($digits);
        if ($len < 13 || $len > 19 || preg_match('/\A\d+\z/', $digits) !== 1 || preg_match('/\A0+\z/', $digits) === 1) {
            return false;
        }

        $sum = 0;
        $double = false;
        for ($i = $len - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return ($sum % 10) === 0;
    }
}
