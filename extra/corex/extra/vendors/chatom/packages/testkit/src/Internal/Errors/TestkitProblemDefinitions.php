<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Errors;

use Chatom\Testkit\Internal\Enums\TestkitErrorCode;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;
use Packman\Errors\Enums\ErrorCategory;

#[Internal]
final readonly class TestkitProblemDefinitions implements ProblemDefinitionProvider
{
    /** @return iterable<ProblemDefinition> */
    public function definitions(): iterable
    {
        yield new ProblemDefinition(
            code: TestkitErrorCode::UnsafeDatabase,
            type: 'urn:packman:problem:testkit.unsafe_database',
            defaultStatus: 500,
            title: 'Unsafe test database',
            retryable: false,
            category: ErrorCategory::Internal,
        );
    }
}
