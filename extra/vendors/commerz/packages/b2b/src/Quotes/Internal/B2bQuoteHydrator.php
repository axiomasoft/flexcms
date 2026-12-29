<?php

declare(strict_types=1);

namespace Commerz\B2b\Quotes\Internal;

use Commerz\B2b\Approvals\Data\ApprovalFlowId;
use Commerz\B2b\BusinessUnits\Data\BusinessUnitId;
use Commerz\B2b\Internal\B2bCodec;
use Commerz\B2b\PaymentTerms\Internal\PaymentTermsCodec;
use Commerz\B2b\Quotes\Data\NegotiatedQuoteId;
use Commerz\B2b\Quotes\Data\NegotiatedQuoteView;
use Commerz\B2b\Quotes\Data\QuoteRequestId;
use Commerz\B2b\Quotes\Data\QuoteRequestView;
use Commerz\B2b\Quotes\Data\StagedQuoteId;
use Commerz\B2b\Quotes\Data\StagedQuoteView;
use Commerz\B2b\Quotes\Enums\NegotiatedQuoteStatus;
use Commerz\B2b\Quotes\Enums\QuoteRequestStatus;
use Commerz\B2b\Quotes\Enums\StagedQuoteStatus;
use Commerz\Context\CommerceContext;
use Commerz\Identity\ActorRef;
use Commerz\Identity\CustomerRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Quotes\Data\QuoteTotals;
use Commerz\Schema\Rows;
use Commerz\Stores\Data\ChannelId;
use Packman\Attributes\Internal;

/**
 * Hydrates B2B quote request, staged quote, and negotiated quote database rows into immutable view DTOs.
 */
#[Internal]
final readonly class B2bQuoteHydrator
{
    public static function request(object $row): QuoteRequestView
    {
        $currency = Currency::of(Rows::string($row, 'currency'));
        $buyer = CustomerRef::fromString(Rows::string($row, 'buyer_ref'));
        $createdAt = B2bCodec::parseDate(Rows::string($row, 'created_at'));
        $context = new CommerceContext(
            channel: ChannelId::fromString(Rows::string($row, 'channel_id')),
            currency: $currency,
            locale: Rows::string($row, 'locale'),
            customer: $buyer,
            customerGroups: B2bCodec::decodeStrings(Rows::string($row, 'customer_groups')),
            at: $createdAt,
        );

        return new QuoteRequestView(
            id: QuoteRequestId::fromString(Rows::string($row, 'id')),
            number: Rows::string($row, 'number'),
            businessUnitId: BusinessUnitId::fromString(Rows::string($row, 'business_unit_id')),
            buyer: $buyer,
            context: $context,
            sourceCartId: Rows::nullableString($row, 'source_cart_id'),
            lines: QuoteLineCodec::decodeRequestLines(Rows::string($row, 'lines'), $currency),
            requestedPaymentTerms: PaymentTermsCodec::decode(Rows::nullableString($row, 'requested_payment_terms')),
            purchaseOrderNumber: Rows::nullableString($row, 'purchase_order_number'),
            buyerNote: Rows::nullableString($row, 'buyer_note'),
            shippingAddress: B2bCodec::decodeAddress(Rows::nullableString($row, 'shipping_address')),
            billingAddress: B2bCodec::decodeAddress(Rows::nullableString($row, 'billing_address')),
            deliveryMethod: Rows::nullableString($row, 'delivery_method'),
            codes: B2bCodec::decodeStrings(Rows::string($row, 'codes')),
            status: QuoteRequestStatus::from(Rows::string($row, 'status')),
            revision: Rows::int($row, 'revision'),
            createdAt: $createdAt,
            updatedAt: B2bCodec::parseDate(Rows::string($row, 'updated_at')),
        );
    }

    public static function staged(object $row): StagedQuoteView
    {
        $currency = Currency::of(Rows::string($row, 'currency'));
        $totals = new QuoteTotals(
            subtotal: Money::ofMinor(Rows::int($row, 'subtotal_minor'), $currency),
            discountTotal: Money::ofMinor(Rows::int($row, 'discount_total_minor'), $currency),
            deliveryTotal: Money::ofMinor(Rows::int($row, 'delivery_total_minor'), $currency),
            taxTotal: Money::ofMinor(Rows::int($row, 'tax_total_minor'), $currency),
            total: Money::ofMinor(Rows::int($row, 'total_minor'), $currency),
        );

        return new StagedQuoteView(
            id: StagedQuoteId::fromString(Rows::string($row, 'id')),
            quoteRequestId: QuoteRequestId::fromString(Rows::string($row, 'quote_request_id')),
            businessUnitId: BusinessUnitId::fromString(Rows::string($row, 'business_unit_id')),
            revision: Rows::int($row, 'revision'),
            status: StagedQuoteStatus::from(Rows::string($row, 'status')),
            sellerActor: ActorRef::fromString(Rows::string($row, 'seller_actor_ref')),
            lineOverrides: QuoteLineCodec::decodeOverrides(Rows::string($row, 'line_overrides'), $currency),
            lines: QuoteLineCodec::decodeStagedLines(Rows::string($row, 'priced_lines'), $currency),
            totals: $totals,
            paymentTerms: PaymentTermsCodec::decode(Rows::nullableString($row, 'payment_terms')),
            validUntil: B2bCodec::parseDate(Rows::string($row, 'valid_until')),
            sellerNote: Rows::nullableString($row, 'seller_note'),
            createdAt: B2bCodec::parseDate(Rows::string($row, 'created_at')),
            updatedAt: B2bCodec::parseDate(Rows::string($row, 'updated_at')),
        );
    }

    public static function negotiated(object $row): NegotiatedQuoteView
    {
        $currency = Currency::of(Rows::string($row, 'currency'));
        $buyer = CustomerRef::fromString(Rows::string($row, 'buyer_ref'));
        $sentAt = B2bCodec::parseDate(Rows::string($row, 'sent_at'));
        $context = new CommerceContext(
            channel: ChannelId::fromString(Rows::string($row, 'channel_id')),
            currency: $currency,
            locale: Rows::string($row, 'locale'),
            customer: $buyer,
            customerGroups: B2bCodec::decodeStrings(Rows::string($row, 'customer_groups')),
            at: $sentAt,
        );
        $totals = new QuoteTotals(
            subtotal: Money::ofMinor(Rows::int($row, 'subtotal_minor'), $currency),
            discountTotal: Money::ofMinor(Rows::int($row, 'discount_total_minor'), $currency),
            deliveryTotal: Money::ofMinor(Rows::int($row, 'delivery_total_minor'), $currency),
            taxTotal: Money::ofMinor(Rows::int($row, 'tax_total_minor'), $currency),
            total: Money::ofMinor(Rows::int($row, 'total_minor'), $currency),
        );
        $terms = PaymentTermsCodec::decode(Rows::nullableString($row, 'payment_terms'));
        $convertedAt = B2bCodec::parseNullableDate(Rows::nullableString($row, 'converted_at'));
        $schedule = $terms?->schedule($totals->total, $convertedAt ?? $sentAt);
        $approvalId = Rows::nullableString($row, 'approval_flow_id');

        return new NegotiatedQuoteView(
            id: NegotiatedQuoteId::fromString(Rows::string($row, 'id')),
            quoteRequestId: QuoteRequestId::fromString(Rows::string($row, 'quote_request_id')),
            stagedQuoteId: StagedQuoteId::fromString(Rows::string($row, 'staged_quote_id')),
            businessUnitId: BusinessUnitId::fromString(Rows::string($row, 'business_unit_id')),
            buyer: $buyer,
            revision: Rows::int($row, 'revision'),
            status: NegotiatedQuoteStatus::from(Rows::string($row, 'status')),
            context: $context,
            lines: QuoteLineCodec::decodeNegotiatedLines(Rows::string($row, 'locked_lines'), $currency),
            lockedTotals: $totals,
            paymentTerms: $terms,
            paymentSchedule: $schedule,
            shippingAddress: B2bCodec::decodeAddress(Rows::nullableString($row, 'shipping_address')),
            billingAddress: B2bCodec::decodeAddress(Rows::nullableString($row, 'billing_address')),
            deliveryMethod: Rows::nullableString($row, 'delivery_method'),
            codes: B2bCodec::decodeStrings(Rows::string($row, 'codes')),
            validUntil: B2bCodec::parseDate(Rows::string($row, 'valid_until')),
            sellerNote: Rows::nullableString($row, 'seller_note'),
            renegotiationComment: Rows::nullableString($row, 'renegotiation_comment'),
            approvalFlowId: $approvalId === null ? null : ApprovalFlowId::fromString($approvalId),
            convertedOrderRef: Rows::nullableString($row, 'converted_order_ref'),
            sentAt: $sentAt,
            convertedAt: $convertedAt,
        );
    }
}
