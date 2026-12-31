<?php

declare(strict_types=1);

namespace Flex\Search\Internal;

use Flex\Search\Errors\Exceptions\SearchFeatureUnavailable;
use Flex\Search\Query\Contracts\CandidateDriver;
use Flex\Search\Query\Data\CandidatePage;
use Flex\Search\Query\Data\CandidateRequest;
use Flex\Search\Query\Data\DriverCapabilities;
use Packman\Attributes\Internal;

#[Internal]
final class UnavailableSearchProvider implements CandidateDriver
{
    public function capabilities(): DriverCapabilities
    {
        return new DriverCapabilities;
    }

    public function candidates(CandidateRequest $request): CandidatePage
    {
        throw SearchFeatureUnavailable::unsupported();
    }
}
