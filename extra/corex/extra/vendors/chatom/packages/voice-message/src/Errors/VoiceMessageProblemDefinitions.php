<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Errors;

use Chatom\VoiceMessage\Enums\VoiceMessageProblemCode;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;

/** Registers Chatom voice-message error definitions into Packman's problem registry. */
#[Internal('Problem definitions provider registered during package boot.')]
final readonly class VoiceMessageProblemDefinitions implements ProblemDefinitionProvider
{
    /** @return iterable<ProblemDefinition> */
    public function definitions(): iterable
    {
        foreach (VoiceMessageProblemCode::cases() as $code) {
            yield new ProblemDefinition(
                code: $code,
                type: 'urn:packman:problem:'.$code->value,
                defaultStatus: $code->httpStatus(),
                title: $code->title(),
                retryable: true,
                category: $code->problemCategory(),
            );
        }
    }
}
