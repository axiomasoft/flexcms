<?php

declare(strict_types=1);

namespace Packman\Doctor\Internal;

use Packman\Attributes\Internal;
use Packman\Config\Data\SecretRef;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Contracts\DoctorRegistryContract;
use Packman\Doctor\Contracts\RequiresDatabaseCheck;
use Packman\Doctor\Data\CheckResult;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Packman\Doctor\Data\DoctorReport;
use Packman\Doctor\Enums\CheckStatus;
use Throwable;

/**
 * Runs selected DoctorCheck and HealthCheck instances with exception isolation,
 * secret message stripping, evidence bounding, and database-failure cascade skipping.
 */
#[Internal]
final readonly class DoctorReportBuilder
{
    public const int MAX_EVIDENCE_ENTRIES = 20;

    public const int MAX_EVIDENCE_LENGTH = 200;

    public const int MAX_SLICE_ENTRIES = 50;

    public const int MAX_SLICE_DEPTH = 4;

    public const int MAX_SLICE_STRING_LENGTH = 500;

    private const string URL_WITH_CREDENTIALS = '/([a-z][a-z0-9+.-]*:\/\/)([^\/\s@]*:[^\/\s@]*@)/i';

    private const string SECRET_KEY = '/(?:^|[_-])(?:secrets?|passwords?|passwds?|passphrases?|tokens?|credentials?|dsn|pems?|api[_-]?keys?|private[_-]?keys?)(?:$|[_-])|(?:secrets?|passwords?|tokens?|keys?)$/i';

    private const string SECRET_ASSIGNMENT = '/\b(password|passwd|passphrase|secret|token|api_?key|access_?key|private_?key|client_?secret|authorization)\b(\s*[=:]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;\}\]]+)/i';

    private const string BEARER_TOKEN = '/\b(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i';

    public function __construct(private DoctorRegistryContract $registry) {}

    /**
     * @param  list<string>  $prefixes  `--prefix` / `--check` filter; empty runs all checks
     * @param  bool  $exposeMessages  keep failed check exception message in `CheckResult::$detail` (verbose mode only)
     */
    public function build(DoctorContext $context, array $prefixes = [], bool $exposeMessages = false): DoctorReport
    {
        $results = [];
        $connectionFailed = false;

        foreach ($this->registry->matching($prefixes) as $check) {
            $result = $this->runCheck($check, $context, $exposeMessages, $connectionFailed);
            $results[] = $result;

            if ($this->hasConnectionFailure($result->findings)) {
                $connectionFailed = true;
            }
        }

        $slices = [];

        if ($prefixes === []) {
            foreach ($this->registry->healthChecks() as $healthCheck) {
                $code = $healthCheck->code();
                $normalizedKey = $this->normalizeHealthKey($code);

                if ($connectionFailed && $healthCheck->requiresDatabase()) {
                    $slices[$code] = ['status' => 'skipped_connection_failed'];
                    $results[] = new CheckResult(
                        key: $normalizedKey,
                        title: $code,
                        status: CheckStatus::Skipped,
                        findings: [
                            DoctorFinding::skipped(
                                code: 'doctor.skipped_connection_failed',
                                message: 'Skipped because database connection failed.',
                                slice: $code,
                            ),
                        ],
                    );

                    continue;
                }

                try {
                    [$sliceFindings, $payload] = $healthCheck->slice($context);
                    $bounded = array_map($this->boundedFinding(...), $sliceFindings);
                    $slices[$code] = self::sanitizeSlice($payload);

                    if ($this->hasConnectionFailure($bounded)) {
                        $connectionFailed = true;
                    }

                    if ($bounded !== []) {
                        $results[] = new CheckResult(
                            key: $normalizedKey,
                            title: $code,
                            status: $this->worstStatus($bounded),
                            findings: $bounded,
                        );
                    }
                } catch (Throwable $exception) {
                    $slices[$code] = ['status' => 'failed'];
                    $results[] = new CheckResult(
                        key: $normalizedKey,
                        title: $code,
                        status: CheckStatus::Error,
                        findings: [
                            DoctorFinding::error(
                                code: 'doctor.check_failed',
                                message: $exception::class,
                                remediation: 'Run with -v to inspect the exception detail.',
                                slice: $code,
                            ),
                        ],
                        detail: $exposeMessages ? self::redactText($exception->getMessage()) : null,
                    );
                }
            }
        }

        return new DoctorReport(
            production: $context->production,
            generatedAt: $context->now,
            checks: $results,
            slices: $slices,
        );
    }

    private function runCheck(
        DoctorCheck $check,
        DoctorContext $context,
        bool $exposeMessages,
        bool $connectionFailed,
    ): CheckResult {
        $key = $check->key();

        $requiresDatabase = $check instanceof RequiresDatabaseCheck
            ? $check->requiresDatabase()
            : str_contains($key, '.schema');

        if ($connectionFailed && $requiresDatabase) {
            return new CheckResult(
                key: $key,
                title: $this->titleOrKey($check),
                status: CheckStatus::Skipped,
                findings: [
                    DoctorFinding::skipped(
                        code: 'doctor.skipped_connection_failed',
                        message: 'Skipped because the database connection failed.',
                    ),
                ],
            );
        }

        try {
            $title = $check->title();
            $findings = [];
            foreach ($check->run($context) as $finding) {
                $findings[] = $this->boundedFinding($finding);
            }
        } catch (Throwable $exception) {
            return new CheckResult(
                key: $key,
                title: $this->titleOrKey($check),
                status: CheckStatus::Error,
                findings: [
                    DoctorFinding::error(
                        code: 'doctor.check_failed',
                        message: $exception::class,
                        remediation: 'run with -v',
                    ),
                ],
                detail: $exposeMessages ? self::redactText($exception->getMessage()) : null,
            );
        }

        if ($findings === []) {
            $findings = [
                DoctorFinding::error(
                    code: 'doctor.no_findings',
                    message: 'The check returned no findings.',
                    remediation: 'Return at least one ok finding when no issues are found.',
                ),
            ];
        }

        return new CheckResult(
            key: $key,
            title: $title,
            status: $this->worstStatus($findings),
            findings: $findings,
        );
    }

    private function titleOrKey(DoctorCheck $check): string
    {
        try {
            return $check->title();
        } catch (Throwable) {
            return $check->key();
        }
    }

    private function boundedFinding(DoctorFinding $finding): DoctorFinding
    {
        $evidence = [];
        foreach (array_slice($finding->evidence, 0, self::MAX_EVIDENCE_ENTRIES, true) as $name => $value) {
            $evidence[$name] = preg_match(self::SECRET_KEY, $name) === 1
                ? '<redacted>'
                : self::scalar($value);
        }

        return new DoctorFinding(
            status: $finding->status,
            severity: $finding->severity,
            code: $finding->code,
            message: self::redactText($finding->message),
            remediation: self::redactText($finding->remediation),
            evidence: $evidence,
            slice: $finding->slice,
        );
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        if ($value instanceof SecretRef) {
            return '<redacted>';
        }

        if (is_string($value)) {
            $value = self::redactText($value);

            return mb_strlen($value) > self::MAX_EVIDENCE_LENGTH
                ? mb_substr($value, 0, self::MAX_EVIDENCE_LENGTH - 1).'…'
                : $value;
        }

        if (is_float($value) && ! is_finite($value)) {
            return 'non-finite-float';
        }

        return is_scalar($value) || $value === null ? $value : get_debug_type($value);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function sanitizeSlice(array $payload): array
    {
        $sanitized = [];

        foreach (array_slice($payload, 0, self::MAX_SLICE_ENTRIES, true) as $key => $value) {
            if (preg_match(self::SECRET_KEY, $key) === 1 && $value !== null && $value !== '') {
                $sanitized[$key] = '<redacted>';

                continue;
            }

            $sanitized[$key] = self::sanitizeSliceValue($value, 0);
        }

        return $sanitized;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private static function sanitizeSliceArray(array $payload, int $depth): array
    {
        $sanitized = [];

        foreach (array_slice($payload, 0, self::MAX_SLICE_ENTRIES, true) as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1 && $value !== null && $value !== '') {
                $sanitized[$key] = '<redacted>';

                continue;
            }

            $sanitized[$key] = self::sanitizeSliceValue($value, $depth);
        }

        return $sanitized;
    }

    private static function sanitizeSliceValue(mixed $value, int $depth): mixed
    {
        if ($value instanceof SecretRef) {
            return '<redacted>';
        }

        if (is_array($value)) {
            return $depth >= self::MAX_SLICE_DEPTH
                ? '[truncated]'
                : self::sanitizeSliceArray($value, $depth + 1);
        }

        if (is_string($value)) {
            $redacted = self::redactText($value);

            return mb_strlen($redacted) > self::MAX_SLICE_STRING_LENGTH
                ? mb_substr($redacted, 0, self::MAX_SLICE_STRING_LENGTH - 1).'…'
                : $redacted;
        }

        if (is_float($value) && ! is_finite($value)) {
            return 'non-finite-float';
        }

        return is_scalar($value) || $value === null ? $value : get_debug_type($value);
    }

    private static function redactText(string $text): string
    {
        $text = preg_replace(self::URL_WITH_CREDENTIALS, '$1<redacted>@', $text) ?? $text;
        $text = preg_replace(self::BEARER_TOKEN, '$1<redacted>', $text) ?? $text;

        return preg_replace(self::SECRET_ASSIGNMENT, '$1$2<redacted>', $text) ?? $text;
    }

    /** @param non-empty-list<DoctorFinding> $findings */
    private function worstStatus(array $findings): CheckStatus
    {
        $status = CheckStatus::Ok;
        foreach ($findings as $finding) {
            if ($finding->status === CheckStatus::Error) {
                return CheckStatus::Error;
            }

            if ($finding->status === CheckStatus::Warning) {
                $status = CheckStatus::Warning;
            } elseif ($finding->status === CheckStatus::Skipped && $status === CheckStatus::Ok) {
                $status = CheckStatus::Skipped;
            }
        }

        return $status;
    }

    /** @param list<DoctorFinding> $findings */
    private function hasConnectionFailure(array $findings): bool
    {
        return array_any($findings, fn (DoctorFinding $finding): bool => $finding->status === CheckStatus::Error && $this->isConnectionFailureCode($finding->code));
    }

    private function isConnectionFailureCode(string $code): bool
    {
        return str_ends_with($code, 'connection_failed') || $code === 'DOC-CONNECT-001';
    }

    private function normalizeHealthKey(string $code): string
    {
        $normalized = preg_replace('/[^a-z0-9_.]+/', '_', strtolower($code));
        $normalized = trim($normalized ?? 'health', '._');

        return $normalized !== '' ? $normalized : 'health';
    }
}
