<?php

declare(strict_types=1);

namespace Chatom\Attachments\Errors;

use Chatom\Attachments\Enums\AttachmentsErrorCode;
use Packman\Attributes\Internal;
use Packman\Errors\Contracts\ProblemDefinitionProvider;
use Packman\Errors\Data\ProblemDefinition;

/** Registers Chatom attachments error definitions into Packman's problem registry. */
#[Internal('Problem definitions provider registered during package boot.')]
final readonly class AttachmentsProblemDefinitions implements ProblemDefinitionProvider
{
    /** @return iterable<ProblemDefinition> */
    public function definitions(): iterable
    {
        foreach (AttachmentsErrorCode::cases() as $code) {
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
