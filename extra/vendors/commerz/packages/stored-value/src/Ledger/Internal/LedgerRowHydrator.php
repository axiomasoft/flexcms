<?php

declare(strict_types=1);

namespace Commerz\StoredValue\Ledger\Internal;

use Commerz\Identity\CustomerRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\StoredValue\Data\StoredValueHold;
use Commerz\Ports\StoredValue\Enums\StoredValueKind;
use Commerz\Schema\Rows;
use Commerz\StoredValue\Ledger\Data\AccountId;
use Commerz\StoredValue\Ledger\Data\AccountSnapshot;
use Commerz\StoredValue\Ledger\Data\LedgerEntry;
use Commerz\StoredValue\Ledger\Enums\AccountStatus;
use Commerz\StoredValue\Ledger\Enums\LedgerDirection;
use Commerz\StoredValue\Ledger\Enums\LedgerEntrySide;
use Commerz\StoredValue\Ledger\Enums\LedgerEntryType;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/**
 * Hydrates stored-value database rows into typed immutable DTOs.
 */
#[Internal]
final readonly class LedgerRowHydrator
{
    public static function account(object $row): AccountSnapshot
    {
        $currency = Currency::of(Rows::string($row, 'currency'));
        $customerRaw = Rows::nullableString($row, 'customer_ref');
        $expiresRaw = Rows::nullableString($row, 'expires_at');
        $metadataRaw = Rows::json($row, 'metadata');
        $metadata = [];

        foreach ($metadataRaw as $key => $value) {
            if (is_string($key)) {
                $metadata[$key] = $value;
            }
        }

        return new AccountSnapshot(
            id: AccountId::fromString(Rows::string($row, 'id')),
            kind: StoredValueKind::from(Rows::string($row, 'kind')),
            status: AccountStatus::from(Rows::string($row, 'status')),
            currency: $currency,
            codeLast4: Rows::nullableString($row, 'code_last4'),
            customer: $customerRaw !== null ? CustomerRef::fromString($customerRaw) : null,
            initialBalance: Money::ofMinor(Rows::int($row, 'initial_minor'), $currency),
            balance: Money::ofMinor(Rows::int($row, 'balance_minor'), $currency),
            held: Money::ofMinor(Rows::int($row, 'held_minor'), $currency),
            version: Rows::int($row, 'version'),
            expiresAt: $expiresRaw !== null ? new DateTimeImmutable($expiresRaw) : null,
            metadata: $metadata,
            createdAt: Rows::date($row, 'created_at'),
            updatedAt: Rows::date($row, 'updated_at'),
        );
    }

    public static function hold(object $row): StoredValueHold
    {
        $currency = Currency::of(Rows::string($row, 'currency'));
        $expiresRaw = Rows::nullableString($row, 'expires_at');

        return new StoredValueHold(
            holdId: Rows::string($row, 'id'),
            accountId: Rows::string($row, 'account_id'),
            orderRef: Rows::string($row, 'order_ref'),
            amount: Money::ofMinor(Rows::int($row, 'amount_minor'), $currency),
            captured: Money::ofMinor(Rows::int($row, 'captured_minor'), $currency),
            released: Money::ofMinor(Rows::int($row, 'released_minor'), $currency),
            state: Rows::string($row, 'state'),
            expiresAt: $expiresRaw !== null ? new DateTimeImmutable($expiresRaw) : null,
        );
    }

    public static function entry(object $row): LedgerEntry
    {
        $currency = Currency::of(Rows::string($row, 'currency'));

        return new LedgerEntry(
            id: Rows::int($row, 'id'),
            journalId: Rows::string($row, 'journal_id'),
            accountId: AccountId::fromString(Rows::string($row, 'account_id')),
            holdId: Rows::nullableString($row, 'hold_id'),
            entryType: LedgerEntryType::from(Rows::string($row, 'entry_type')),
            entrySide: LedgerEntrySide::from(Rows::string($row, 'entry_side')),
            direction: LedgerDirection::from(Rows::string($row, 'direction')),
            ledgerAccount: Rows::string($row, 'ledger_account'),
            amount: Money::ofMinor(Rows::int($row, 'amount_minor'), $currency),
            balanceDeltaMinor: Rows::int($row, 'balance_delta_minor'),
            heldDeltaMinor: Rows::int($row, 'held_delta_minor'),
            balanceAfter: Money::ofMinor(Rows::int($row, 'balance_after_minor'), $currency),
            heldAfter: Money::ofMinor(Rows::int($row, 'held_after_minor'), $currency),
            reference: Rows::nullableString($row, 'reference'),
            idempotencyKey: Rows::nullableString($row, 'idempotency_key'),
            actorRef: Rows::nullableString($row, 'actor_ref'),
            reason: Rows::nullableString($row, 'reason'),
            occurredAt: Rows::date($row, 'occurred_at'),
        );
    }
}
