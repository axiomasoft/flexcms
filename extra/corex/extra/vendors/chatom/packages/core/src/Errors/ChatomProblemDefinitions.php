<?php

declare(strict_types=1);

namespace Chatom\Errors;

use Chatom\Errors\Enums\ChatomErrorCode;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;

/** Registers Chatom core error definitions into Packman's problem registry. */
#[Internal('Problem definitions provider registered during package boot.')]
final readonly class ChatomProblemDefinitions implements ProblemDefinitionProvider
{
    /** @return iterable<ProblemDefinition> */
    public function definitions(): iterable
    {
        foreach (ChatomErrorCode::cases() as $code) {
            yield new ProblemDefinition(
                code: $code,
                type: 'urn:packman:problem:'.$code->value,
                defaultStatus: $code->httpStatus(),
                title: $code->title(),
                retryable: $code->retryable(),
                category: $code->category(),
            );
        }
    }
}
