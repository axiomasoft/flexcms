<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * Doctor slice `forum.context`: the forum is one closed context per connection. Definitions refuse a second space that
 * claims the forum topic table (FORUM_MULTIPLE_CONTEXTS) when they compile; this check reports the same finding for an
 * already-running application, so a doctor run on any space shows it.
 */
#[Internal]
final readonly class ForumContextHealthCheck implements HealthCheck
{
    public function __construct(
        private ForumCompanionContext $context,
        private SpaceDefinitions $spaces,
    ) {}

    public function code(): string
    {
        return 'forum.context';
    }

    public function slice(Space $space): array
    {
        $findings = [];

        try {
            $this->context->assertSingleContext($this->spaces->all());
        } catch (ForumSpaceMisconfiguredException $exception) {
            $findings[] = new DoctorFinding(
                code: 'FORUM_MULTIPLE_CONTEXTS',
                severity: Severity::Error,
                slice: $this->code(),
                message: $exception->getMessage(),
                remediation: 'Give the other space a distinct connection or its own table names, or make it an alias of the forum space.',
            );
        }

        return [$findings, ['single_context' => $findings === []]];
    }
}
