<?php

declare(strict_types=1);

namespace Commerz\Sales\Payments\Internal;

use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Sales\Gateways\Data\GatewayCaptureResult;
use Commerz\Sales\Gateways\Data\GatewayIncrementalAuthRequest;
use Commerz\Sales\Gateways\Data\GatewayPaymentResult;
use Commerz\Sales\Gateways\Enums\GatewayPaymentStatus;
use Commerz\Sales\Gateways\Exceptions\InvalidGatewayResult;
use Commerz\Sales\Payments\Enums\PaymentCaptureStatus;
use JsonException;
use Packman\Attributes\Internal;

/**
 * Validates gateway payment, capture, and incremental-authorization results against payment collection invariants.
 */
#[Internal]
final readonly class PaymentCollectionResultValidator
{
    /** @throws InvalidGatewayResult */
    public static function validatePayment(
        PaymentSessionRow $session,
        string $gateway,
        GatewayPaymentResult $result,
        bool $externalIdTaken,
    ): void {
        $reason = match (true) {
            $result->externalId !== null && ! self::isPrintable($result->externalId) => 'the external id must be 1..191 bytes of printable UTF-8',
            $result->externalId !== null && $session->externalId !== null && $result->externalId !== $session->externalId => 'the external id of the session changed',
            $result->externalId !== null && $externalIdTaken => 'the external id belongs to another session',
            ! self::fitsSession($result->authorized, $session) => 'the authorized amount is not within the session in its currency',
            ! self::fitsSession($result->captured, $session) => 'the captured amount is not within the session in its currency',
            $result->status === GatewayPaymentStatus::Captured && ($result->captured === null ? $session->amount <= 0 : ! $result->captured->isPositive()) => 'a captured result must be greater than zero',
            $result->actionUrl !== null && (strlen($result->actionUrl) > 2048 || preg_match('#\Ahttps?://[^\s\x00-\x1F\x7F]+\z#i', $result->actionUrl) !== 1) => 'the action url must be an http(s) url of at most 2048 bytes',
            $result->status === GatewayPaymentStatus::RequiresAction && $result->actionUrl === null => 'an action is required without an action url',
            ! self::isMeta($result->meta) => 'meta must map string keys to scalars representable as PostgreSQL JSON without NUL',
            default => null,
        };

        if ($reason !== null) {
            throw new InvalidGatewayResult($gateway, $reason);
        }
    }

    /** @throws InvalidGatewayResult */
    public static function validateCapture(PaymentCaptureRow $capture, string $gateway, GatewayCaptureResult $result): void
    {
        $reason = match (true) {
            $result->externalId !== null && ! self::isPrintable($result->externalId) => 'the capture external id must be 1..191 bytes of printable UTF-8',
            ! $result->captured->currency->equals($capture->currency) => 'the captured amount currency does not match the capture request',
            $result->captured->isNegative() => 'the captured amount must not be negative',
            $result->captured->amountMinor > $capture->amount => 'the captured amount is greater than the amount reserved for the capture',
            $result->status === GatewayPaymentStatus::Captured && ! $result->captured->isPositive() => 'a captured result must report a positive captured amount',
            ! self::isMeta($result->meta) => 'meta must map string keys to scalars representable as PostgreSQL JSON without NUL',
            default => null,
        };

        if ($reason !== null) {
            throw new InvalidGatewayResult($gateway, $reason);
        }
    }

    /** @throws InvalidGatewayResult */
    public static function incrementalAuthorizedMinor(
        PaymentSessionRow $session,
        string $gateway,
        GatewayIncrementalAuthRequest $request,
        GatewayPaymentResult $result,
    ): int {
        if ($result->status !== GatewayPaymentStatus::Authorized) {
            throw new InvalidGatewayResult($gateway, "incremental authorization must return status 'authorized', got '{$result->status->value}'");
        }

        if ($result->authorized !== null && ! $result->authorized->currency->equals($session->currency)) {
            throw new InvalidGatewayResult($gateway, 'incremental authorization returned mismatched currency');
        }

        $newAuthorizedMinor = $result->authorized !== null
            ? $result->authorized->amountMinor
            : $request->newAuthorizedTotal->amountMinor;

        if ($newAuthorizedMinor < $session->authorized) {
            throw new InvalidGatewayResult($gateway, 'incremental authorization decreased authorized amount');
        }

        if ($newAuthorizedMinor > $request->newAuthorizedTotal->amountMinor) {
            throw new InvalidGatewayResult($gateway, 'incremental authorization exceeds the requested total');
        }

        return $newAuthorizedMinor;
    }

    /**
     * Minor units already reserved by capture rows that have not reached a terminal success or failure.
     *
     * @param  list<PaymentCaptureRow>  $captures
     */
    public static function inFlightMinor(array $captures, Currency $currency): int
    {
        $total = Money::zero($currency);

        foreach ($captures as $capture) {
            if (! in_array($capture->status, [PaymentCaptureStatus::Initiating, PaymentCaptureStatus::Pending, PaymentCaptureStatus::Unknown], true)) {
                continue;
            }

            $total = $total->plus(Money::ofMinor($capture->amount, $currency));
        }

        return $total->amountMinor;
    }

    private static function isPrintable(string $value): bool
    {
        return $value !== '' && strlen($value) <= 191 && mb_check_encoding($value, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }

    /** @param  array<array-key, mixed>  $meta */
    private static function isMeta(array $meta): bool
    {
        foreach ($meta as $key => $value) {
            if (! is_string($key) || ! is_scalar($value) || str_contains($key, "\0") || (is_string($value) && str_contains($value, "\0"))) {
                return false;
            }
        }

        try {
            json_encode($meta, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return true;
    }

    private static function fitsSession(?Money $amount, PaymentSessionRow $session): bool
    {
        return $amount === null
            || ($amount->currency->equals($session->currency) && ! $amount->isNegative() && $amount->amountMinor <= $session->amount);
    }
}
