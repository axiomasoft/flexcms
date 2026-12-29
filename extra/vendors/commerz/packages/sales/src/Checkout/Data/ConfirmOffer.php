<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Identity\ActorRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Packman\Attributes\Api;

/** Confirms a previously quoted offer inside a single PostgreSQL transaction (C7 / T1 -> T2). */
#[Api(since: '0.1')]
final readonly class ConfirmOffer
{
    /** @param  array<string, string>  $aliases  sellableRef string => public alias */
    public function __construct(
        public CartId $cart,
        public string $offerId,
        public int $cartVersion,
        public string $termsHash,
        public Money $expectedTotal,
        public IdempotencyKey $idempotencyKey,
        public string $scopeRef,
        public string $subjectRef,
        public bool $testMode = false,
        public ?ActorRef $actor = null,
        public array $aliases = [],
        public ?string $sellerRef = null,
        public string $saleTermsVersion = '1',
        public string $rulesVersion = '1',
    ) {
        if (trim($offerId) === '') {
            throw new InvalidCommand('offerId', 'must not be blank', 'sales.invalid_lines');
        }

        if ($cartVersion < 1) {
            throw new InvalidCommand('cartVersion', 'must be at least 1', 'sales.invalid_lines');
        }

        if (preg_match('/\A[0-9a-f]{64}\z/', $termsHash) !== 1) {
            throw new InvalidCommand('termsHash', 'must be a 64-character lowercase sha256 hex digest', 'sales.invalid_lines');
        }

        if (trim($scopeRef) === '') {
            throw new InvalidCommand('scopeRef', 'must not be blank', 'sales.invalid_lines');
        }

        if (trim($subjectRef) === '') {
            throw new InvalidCommand('subjectRef', 'must not be blank', 'sales.invalid_lines');
        }
    }
}
