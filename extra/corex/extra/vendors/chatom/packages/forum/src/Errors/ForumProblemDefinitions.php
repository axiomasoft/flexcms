<?php

declare(strict_types=1);

namespace Chatom\Forum\Errors;

use Chatom\Forum\Enums\ForumErrorCode;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;

/** Registers Chatom forum error definitions into Packman's problem registry. */
#[Internal('Problem definitions provider registered during package boot.')]
final readonly class ForumProblemDefinitions implements ProblemDefinitionProvider
{
    /** @return iterable<ProblemDefinition> */
    public function definitions(): iterable
    {
        foreach (ForumErrorCode::cases() as $code) {
            yield new ProblemDefinition(
                code: $code,
                type: 'urn:packman:problem:'.$code->value,
                defaultStatus: $code->httpStatus(),
                title: $code->title(),
                retryable: false,
                category: $code->problemCategory(),
            );
        }
    }
}
