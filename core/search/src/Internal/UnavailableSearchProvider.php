<?php

declare(strict_types=1);

namespace FlexCMS\Search\Internal;

use FlexCMS\Search\Errors\Exceptions\SearchFeatureUnavailable;
use FlexCMS\Search\Query\Contracts\CandidateDriver;
use FlexCMS\Search\Query\Data\CandidatePage;
use FlexCMS\Search\Query\Data\CandidateRequest;
use FlexCMS\Search\Query\Data\DriverCapabilities;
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
