<?php

declare(strict_types=1);

namespace AzGuard\Filament;

use AzGuard\Filament\Configuration\AzGuardFilamentOptions;
use Packman\Attributes\Api;

/** Validated, unique action names, local to the resource that declares them. */
#[Api(since: '2.1')]
final readonly class ResourceAbilities
{
    /** @var list<string> */
    public const array STANDARD = [
        'view_any', 'view', 'create', 'update', 'delete', 'delete_any',
        'force_delete', 'force_delete_any', 'restore', 'restore_any', 'replicate', 'reorder',
    ];

    /** @var list<string> */
    public array $names;

    public function __construct(string ...$names)
    {
        $this->names = AzGuardFilamentOptions::abilityNames($names);
    }
}
