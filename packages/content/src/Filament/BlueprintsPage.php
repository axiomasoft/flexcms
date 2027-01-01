<?php

declare(strict_types=1);

namespace Flex\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Flex\Content\Blueprints\Compiler\FormProposal;
use Flex\Panels\Clusters\DeveloperCluster;

final class BlueprintsPage extends Page
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $cluster = DeveloperCluster::class;

    #[\Override]
    protected static ?string $slug = 'blueprints';

    protected static ?string $azguardKey = 'developer.blueprints';

    protected static bool $isLazy = false;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    #[\Override]
    protected static ?int $navigationSort = 20;

    #[\Override]
    protected string $view = 'content::filament.blueprints-page';

    public static function getNavigationLabel(): string
    {
        return 'Blueprints';
    }

    public function getTitle(): string
    {
        return 'Blueprints';
    }

    /**
     * Generates a non-executing FormProposal DTO (0 runtime DDL).
     *
     * @param  array<string, mixed>  $payload
     */
    public function proposeChange(string $baseDigest, string $operation, string $fieldId, array $payload = []): FormProposal
    {
        return new FormProposal(
            baseDigest: $baseDigest,
            operation: $operation,
            fieldId: $fieldId,
            payload: $payload,
            channel: 'studio_cli',
            executeDirectDdl: false,
        );
    }
}
