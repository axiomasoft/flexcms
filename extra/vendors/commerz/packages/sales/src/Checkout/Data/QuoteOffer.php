<?php

declare(strict_types=1);

namespace Commerz\Sales\Checkout\Data;

use Commerz\Errors\InvalidCommand;
use Commerz\Sales\Carts\Data\CartId;
use Packman\Attributes\Api;

/** Requests a persisted confirmation offer snapshot for an open cart at an expected version. */
#[Api(since: '0.1')]
final readonly class QuoteOffer
{
    /** @param  array<string, string>  $aliases  sellableRef string => public alias */
    public function __construct(
        public CartId $cart,
        public int $expectedVersion,
        public string $scopeRef,
        public string $subjectRef,
        public bool $testMode = false,
        public int $ttlSeconds = 900,
        public array $aliases = [],
        public ?string $sellerRef = null,
        public string $saleTermsVersion = '1',
        public string $rulesVersion = '1',
    ) {
        if ($expectedVersion < 1) {
            throw new InvalidCommand('expectedVersion', 'must be at least 1', 'sales.invalid_lines');
        }

        if (trim($scopeRef) === '') {
            throw new InvalidCommand('scopeRef', 'must not be blank', 'sales.invalid_lines');
        }

        if (trim($subjectRef) === '') {
            throw new InvalidCommand('subjectRef', 'must not be blank', 'sales.invalid_lines');
        }

        if ($ttlSeconds < 1) {
            throw new InvalidCommand('ttlSeconds', 'must be at least 1', 'sales.invalid_lines');
        }
    }
}
