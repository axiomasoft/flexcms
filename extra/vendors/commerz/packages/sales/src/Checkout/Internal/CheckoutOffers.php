<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Internal;

use Commerz\Configuration\CommerzOptions;
use Commerz\Identity\Uuid7;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Data\AcceptedOffer;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Schema\Rows;
use Commerz\Schema\TableNames;
use Commerz\Time\PgTimestamp;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use JsonException;
use LogicException;
use Packman\Attributes\Internal;

/** Persistence gateway for `cmz_checkout_offers`. */
#[Internal]
final readonly class CheckoutOffers
{
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CommerzOptions $config,
        private TableNames $tables,
    ) {}

    /**
     * @param  array<string, mixed>  $terms
     * @param  array<string, mixed>  $executionRefs
     */
    public function issue(
        string $cartId,
        int $cartVersion,
        string $scopeRef,
        string $subjectRef,
        string $termsVersion,
        array $terms,
        string $termsHash,
        array $executionRefs,
        Money $total,
        DateTimeImmutable $issuedAt,
        DateTimeImmutable $expiresAt,
    ): CheckoutOfferRow {
        $offerId = Uuid7::generate();

        $this->db()->table($this->tables->table('checkout_offers'))->insert([
            'id' => $offerId,
            'cart_id' => $cartId,
            'cart_version' => $cartVersion,
            'scope_ref' => $scopeRef,
            'subject_ref' => $subjectRef,
            'terms_version' => $termsVersion,
            'terms' => json_encode($terms, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'terms_hash' => $termsHash,
            'execution_refs' => json_encode($executionRefs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'currency' => $total->currency->code,
            'total_minor' => $total->amountMinor,
            'issued_at' => PgTimestamp::format($issuedAt),
            'expires_at' => PgTimestamp::format($expiresAt),
            'created_at' => PgTimestamp::format($issuedAt),
        ]);

        return new CheckoutOfferRow(
            $offerId,
            $cartId,
            $cartVersion,
            $scopeRef,
            $subjectRef,
            $termsVersion,
            $terms,
            $termsHash,
            $executionRefs,
            $total,
            $issuedAt,
            $expiresAt,
            null,
            null,
        );
    }

    public function lock(string $offerId): ?CheckoutOfferRow
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $offerId) !== 1) {
            return null;
        }

        $row = $this->db()->table($this->tables->table('checkout_offers'))
            ->where('id', $offerId)
            ->lockForUpdate()
            ->first();

        return $row === null ? null : self::hydrate($row);
    }

    public function accept(string $offerId, string $orderId, DateTimeImmutable $acceptedAt): void
    {
        $updated = $this->db()->table($this->tables->table('checkout_offers'))
            ->where('id', $offerId)
            ->whereNull('accepted_order_id')
            ->update([
                'accepted_order_id' => $orderId,
                'accepted_at' => PgTimestamp::format($acceptedAt),
            ]);

        if ($updated !== 1) {
            throw new LogicException("Checkout offer '{$offerId}' could not be accepted once.");
        }
    }

    public function acceptedForOrder(OrderId $orderId): ?AcceptedOffer
    {
        $row = $this->db()->table($this->tables->table('checkout_offers'))
            ->where('accepted_order_id', $orderId->value)
            ->first();

        if ($row === null) {
            return null;
        }

        $offer = self::hydrate($row);

        if ($offer->acceptedOrderId === null || $offer->acceptedAt === null) {
            return null;
        }

        return new AcceptedOffer(
            $offer->offerId,
            new OrderId($offer->acceptedOrderId),
            new CartId($offer->cartId),
            $offer->cartVersion,
            $offer->termsVersion,
            $offer->terms,
            $offer->termsHash,
            $offer->total,
            $offer->issuedAt,
            $offer->acceptedAt,
        );
    }

    private static function hydrate(object $row): CheckoutOfferRow
    {
        $currency = Currency::of(Rows::string($row, 'currency'));
        $acceptedAtRaw = Rows::nullableString($row, 'accepted_at');

        return new CheckoutOfferRow(
            Rows::string($row, 'id'),
            Rows::string($row, 'cart_id'),
            Rows::int($row, 'cart_version'),
            Rows::string($row, 'scope_ref'),
            Rows::string($row, 'subject_ref'),
            Rows::string($row, 'terms_version'),
            self::decodeObject(Rows::string($row, 'terms'), 'terms'),
            Rows::string($row, 'terms_hash'),
            self::decodeObject(Rows::string($row, 'execution_refs'), 'execution_refs'),
            Money::ofMinor(Rows::int($row, 'total_minor'), $currency),
            Rows::date($row, 'issued_at'),
            Rows::date($row, 'expires_at'),
            Rows::nullableString($row, 'accepted_order_id'),
            $acceptedAtRaw === null ? null : new DateTimeImmutable($acceptedAtRaw),
        );
    }

    /** @return array<string, mixed> */
    private static function decodeObject(string $json, string $field): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LogicException("Stored checkout offer '{$field}' is not valid JSON.", previous: $e);
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new LogicException("Stored checkout offer '{$field}' is not a JSON object.");
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function db(): ConnectionInterface
    {
        return $this->connections->connection($this->config->connection);
    }
}
