<?php

declare(strict_types=1);

namespace Flex\Intl\Territory\Internal\Address;

use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Intl\Territory\Contracts\AddressSuggestProvider;
use Flex\Intl\Territory\Data\AddressQuery;
use Flex\Intl\Territory\Data\SuggestionLimits;
use Flex\Intl\Territory\Data\SuggestionResult;
use Override;
use Packman\Attributes\Internal;

#[Internal]
final readonly class UnsupportedAddressSuggestProvider implements AddressSuggestProvider
{
    public function __construct(private AddressSuggestGuard $guard) {}

    #[Override]
    public function suggest(AddressQuery $query, SuggestionLimits $limits): SuggestionResult
    {
        if (($invalid = $this->guard->validateQuery($query)) !== null) {
            return $invalid;
        }

        if (($invalid = $this->guard->validateLimits($limits)) !== null) {
            return $invalid;
        }

        return new SuggestionResult(
            status: 'unsupported',
            suggestions: JsonDocuments::capture([]),
            source: null,
            provenance: JsonDocuments::capture(['driver' => 'absent']),
        );
    }
}
