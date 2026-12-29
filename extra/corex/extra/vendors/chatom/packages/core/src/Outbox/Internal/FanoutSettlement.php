<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use LogicException;
use Packman\Attributes\Internal;

/** One CAS for the fixed internal fanout protocol, including failures and cancellation races. */
#[Internal]
final readonly class FanoutSettlement implements Expression
{
    public function __construct(
        private DeliveryRecord $record,
        private DeliveryResult $result,
        private int $maxAttempts,
        private int $jitter,
        private string $driver,
        private string $column,
        private Expression $clock,
        private bool $fanout = true,
        private bool $dispatched = true,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $clock = Values::string($this->clock->getValue($grammar));
        $operatorCancel = 'cancel_requested_at IS NOT NULL';

        if (! $this->fanout) {
            return $this->standardValue($grammar, $clock, $operatorCancel);
        }

        $progress = $this->progress($grammar);
        $continued = $this->result->outcome === DeliveryOutcome::Continued;
        $retry = $this->result->outcome === DeliveryOutcome::Retry;
        $cancelled = $this->result->outcome === DeliveryOutcome::Cancelled ? '1 = 1' : '1 = 0';
        $succeeded = $this->result->outcome === DeliveryOutcome::Succeeded ? '1 = 1' : '1 = 0';
        $failure = $retry ? '1 = 1' : ($continued ? "NOT ({$progress})" : '1 = 0');
        $dead = $this->result->outcome === DeliveryOutcome::PermanentFailure ? '1 = 1' : "(({$failure}) AND attempts >= {$this->maxAttempts})";
        $reason = $grammar->escape($this->result->reason ?? 'DELIVERY_CANCELLED_BEFORE_SEND');
        $error = $grammar->escape($this->result->errorCode ?? 'DELIVERY_HANDLER_EXCEPTION');

        return match ($this->column) {
            'status' => "CASE WHEN {$operatorCancel} OR {$cancelled} THEN '".DeliveryRowStatus::Cancelled->value."' WHEN {$dead} THEN '".DeliveryRowStatus::Dead->value."' WHEN {$succeeded} THEN '".DeliveryRowStatus::Succeeded->value."' ELSE '".DeliveryRowStatus::Pending->value."' END",
            'last_error_code' => "CASE WHEN {$operatorCancel} THEN 'DELIVERY_CANCELLED_BEFORE_SEND' WHEN {$cancelled} THEN {$reason} "
                .($continued ? "WHEN NOT ({$progress}) THEN 'DELIVERY_CONTINUATION_WITHOUT_PROGRESS' " : '')
                .(($retry || $this->result->outcome === DeliveryOutcome::PermanentFailure) ? "ELSE {$error} END" : 'ELSE NULL END'),
            'completed_at' => "CASE WHEN {$operatorCancel} OR {$cancelled} OR {$dead} OR {$succeeded} THEN {$clock} ELSE NULL END",
            'available_at' => $continued
                ? "CASE WHEN {$progress} THEN ".$this->later($clock, $grammar).' ELSE '.$this->backoff($clock).' END'
                : ($retry ? $this->later($this->backoff($clock), $grammar) : $clock),
            default => throw new LogicException('FANOUT_SETTLEMENT_COLUMN_INVALID'),
        };
    }

    private function standardValue(Grammar $grammar, string $clock, string $operatorCancel): string
    {
        $cancelCode = $grammar->escape($this->dispatched ? 'cancel_requested_after_dispatch_possible' : 'DELIVERY_CANCELLED_BEFORE_SEND');
        $outcome = $this->result->outcome;

        if ($outcome === DeliveryOutcome::Succeeded) {
            return match ($this->column) {
                'status' => "CASE WHEN {$operatorCancel} THEN '".DeliveryRowStatus::Cancelled->value."' ELSE '".DeliveryRowStatus::Succeeded->value."' END",
                'last_error_code' => "CASE WHEN {$operatorCancel} THEN {$cancelCode} ELSE NULL END",
                'completed_at' => $clock,
                default => throw new LogicException('FANOUT_SETTLEMENT_COLUMN_INVALID'),
            };
        }

        if ($outcome === DeliveryOutcome::Cancelled) {
            $reason = $this->result->reason === null ? 'NULL' : $grammar->escape($this->result->reason);

            return match ($this->column) {
                'status' => "'".DeliveryRowStatus::Cancelled->value."'",
                'last_error_code' => "CASE WHEN {$operatorCancel} THEN {$cancelCode} ELSE {$reason} END",
                'completed_at' => $clock,
                default => throw new LogicException('FANOUT_SETTLEMENT_COLUMN_INVALID'),
            };
        }

        if ($outcome === DeliveryOutcome::PermanentFailure) {
            $error = $this->result->errorCode === null ? 'NULL' : $grammar->escape($this->result->errorCode);

            return match ($this->column) {
                'status' => "CASE WHEN {$operatorCancel} THEN '".DeliveryRowStatus::Cancelled->value."' ELSE '".DeliveryRowStatus::Dead->value."' END",
                'last_error_code' => "CASE WHEN {$operatorCancel} THEN {$cancelCode} ELSE {$error} END",
                'completed_at' => $clock,
                default => throw new LogicException('FANOUT_SETTLEMENT_COLUMN_INVALID'),
            };
        }

        $continued = $outcome === DeliveryOutcome::Continued;
        $code = $grammar->escape($continued ? 'DELIVERY_CONTINUATION_WITHOUT_PROGRESS' : ($this->result->errorCode ?? 'DELIVERY_HANDLER_EXCEPTION'));
        $exhausted = "attempts >= {$this->maxAttempts}";
        $nextAvailable = $continued ? $this->backoff($clock) : $this->later($this->backoff($clock), $grammar);

        return match ($this->column) {
            'status' => "CASE WHEN {$operatorCancel} THEN '".DeliveryRowStatus::Cancelled->value."' WHEN {$exhausted} THEN '".DeliveryRowStatus::Dead->value."' ELSE '".DeliveryRowStatus::Pending->value."' END",
            'last_error_code' => "CASE WHEN {$operatorCancel} THEN {$cancelCode} ELSE {$code} END",
            'completed_at' => "CASE WHEN {$operatorCancel} OR {$exhausted} THEN {$clock} ELSE NULL END",
            'available_at' => "CASE WHEN {$operatorCancel} OR {$exhausted} THEN available_at ELSE {$nextAvailable} END",
            default => throw new LogicException('FANOUT_SETTLEMENT_COLUMN_INVALID'),
        };
    }

    private function progress(Grammar $grammar): string
    {
        $previous = $this->record->progress['last_member_id'] ?? null;
        $condition = 'attempts = 0 AND progress IS NOT NULL';
        $cursor = match ($this->driver) {
            'pgsql' => "(progress->>'last_member_id')",
            'mysql' => "JSON_UNQUOTE(JSON_EXTRACT(progress, '$.last_member_id'))",
            default => "json_extract(progress, '$.last_member_id')",
        };
        $condition .= ' AND '.$cursor.' IS NOT NULL';

        if ($previous === null) {
            return $condition;
        }

        if (! is_string($previous) && ! is_int($previous)) {
            return '1 = 0';
        }
        // Compare decoded cursors as text on every engine, including numeric member keys.
        $type = $this->driver === 'mysql' ? 'CHAR' : 'TEXT';
        $old = $grammar->escape((string) $previous);

        return $condition." AND CAST({$cursor} AS {$type}) <> CAST({$old} AS {$type})";
    }

    private function later(string $value, Grammar $grammar): string
    {
        if (! $this->result->availableAt instanceof DateTimeImmutable) {
            return $value;
        }
        $requested = $grammar->escape($this->result->availableAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

        return "CASE WHEN {$value} > {$requested} THEN {$value} ELSE {$requested} END";
    }

    private function backoff(string $clock): string
    {
        $delay = "LEAST(3600, POWER(2, LEAST(12, GREATEST(1, attempts)))) + {$this->jitter}";

        return match ($this->driver) {
            'pgsql' => "({$clock} + (({$delay}) * INTERVAL '1 second'))",
            'mysql' => "DATE_ADD({$clock}, INTERVAL ({$delay}) SECOND)",
            default => "strftime('%Y-%m-%d %H:%M:%S', {$clock}, '+' || (min(3600, (1 << min(12, max(1, attempts)))) + {$this->jitter}) || ' seconds')",
        };
    }
}
