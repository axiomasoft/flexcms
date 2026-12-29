<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Contracts\Runtime\DiagnosticSink;
use Tenant\Contracts\Runtime\ObservationSink;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Runtime\Diagnostic;
use Tenant\Data\Runtime\RuntimeObservation;
use Tenant\Enums\ObservationKind;
use Tenant\Errors\Enums\TenantErrorCode;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Validation\ArraySnapshot;
use Throwable;

/**
 * @internal Delivers runtime observations to every sink. A failing sink never changes the outcome
 * of a transition; it is reported to the optional diagnostic sink instead.
 */
#[Internal]
final readonly class ObservationDispatcher
{
    /** @var list<ObservationSink> */
    private array $observers;

    /** @param array<mixed> $observers */
    public function __construct(array $observers, private ?DiagnosticSink $diagnostics)
    {
        $snapshot = [];
        foreach (ArraySnapshot::copy($observers) as $observer) {
            if (! $observer instanceof ObservationSink) {
                throw new InvalidArgumentException('Observers must implement ObservationSink');
            }
            $snapshot[] = $observer;
        }
        $this->observers = $snapshot;
    }

    public function emit(ObservationKind $kind, ?Frame $frame, ?ContextState $subject, ?Throwable $failure = null): void
    {
        if ($this->observers === []) {
            return;
        }
        $reason = $failure === null ? null : self::sanitizeReason($failure);
        $causes = self::extractCauses($failure);
        $correlation = $frame?->correlation() ?? self::fallbackCorrelation();
        $observation = new RuntimeObservation(1, $kind, $correlation, $subject, $reason, $causes);
        foreach ($this->observers as $id => $observer) {
            try {
                $observer->observe($observation);
            } catch (Throwable) {
                try {
                    $this->diagnostics?->report(new Diagnostic('observer_failed', (string) $id, $observation->frameCorrelation));
                } catch (Throwable) { /* Do not recursively diagnose a dead diagnostic transport. */
                }
            }
        }
    }

    private static function sanitizeReason(Throwable $failure): string
    {
        if (! $failure instanceof TenantFailure) {
            return 'switch_failed';
        }
        try {
            $reason = $failure->reason();
        } catch (Throwable) {
            return 'switch_failed';
        }

        return TenantErrorCode::tryFrom('tenant.'.$reason) !== null ? $reason : 'switch_failed';
    }

    /** @return list<string> */
    private static function extractCauses(?Throwable $failure): array
    {
        if (! $failure instanceof TenantFailure) {
            return [];
        }
        try {
            return self::normalizeCauses($failure->causes());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<mixed>  $rawCauses
     * @return list<string>
     */
    private static function normalizeCauses(array $rawCauses): array
    {
        $reasons = [];
        foreach ($rawCauses as $cause) {
            $reasons[] = $cause instanceof Throwable ? self::sanitizeReason($cause) : 'switch_failed';
        }

        return $reasons;
    }

    private static function fallbackCorrelation(): string
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (Throwable) {
            return '00000000000000000000000000000000';
        }
    }
}
