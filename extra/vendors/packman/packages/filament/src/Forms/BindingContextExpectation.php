<?php

declare(strict_types=1);

namespace Packman\Filament\Forms;

use Packman\Attributes\Api;

/**
 * Optional caller-supplied context assertions verified against an unsealed `BindingEditor` envelope before saving.
 */
#[Api(since: '1.1')]
final readonly class BindingContextExpectation
{
    public function __construct(
        public ?string $panelId = null,
        public ?string $slotKey = null,
        public ?string $targetId = null,
        public ?string $subjectId = null,
        public ?string $subjectType = null,
        public ?string $actorId = null,
        public ?int $authorityVersion = null,
        public ?int $maxAgeSeconds = null,
    ) {}
}
