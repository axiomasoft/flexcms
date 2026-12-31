<?php

declare(strict_types=1);

namespace Flex\Search\Query\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Search\Errors\Exceptions\GenerationChanged;
use Flex\Search\Errors\Exceptions\IndexNotReady;
use Flex\Search\Errors\Exceptions\InvalidSearchCursor;
use Flex\Search\Errors\Exceptions\SearchFeatureUnavailable;
use Flex\Search\Errors\Exceptions\SearchWitnessChanged;
use Flex\Search\Query\Contracts\Search;
use Flex\Search\Query\Data\SearchPage;
use Flex\Search\Query\Data\SearchQuery;
use Packman\Attributes\Internal;
use Packman\Errors\Exceptions\CodedException;

#[Internal]
final readonly class AuthorizedSearch implements Search
{
    /** @param Closure(DataScope,SearchQuery):QuerySession $session */
    public function __construct(private WorkScopeRunner $runner, private CurrentWorkScope $current, private Closure $session) {}

    public function query(DataScope $scope, SearchQuery $query): SearchPage
    {
        $outcome = $this->runner->run(scope: $scope, work: function () use ($scope, $query): SearchPage|CodedException {
            $this->current->assert($scope);

            try {
                return ($this->session)($scope, $query)->run();
            } catch (GenerationChanged|IndexNotReady|InvalidSearchCursor|SearchFeatureUnavailable|SearchWitnessChanged $refusal) {
                // A read-only refusal settles this local admission before the caller receives its error.
                return $refusal;
            }
        });

        if ($outcome instanceof CodedException) {
            throw $outcome;
        }

        return $outcome;
    }
}
