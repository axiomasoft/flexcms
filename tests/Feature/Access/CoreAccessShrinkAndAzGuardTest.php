<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use FlexCMS\Access\Access\Internal\CoreXAccessContextMapper;
use FlexCMS\Access\Data\AccessDecision;
use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Access\GuestPrincipal;
use FlexCMS\Access\Principal;
use FlexCMS\Access\Sources\ModuleManifestPermissionSource;
use FlexCMS\Foundation\Context\ContextStateHolder;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Modules\Contracts\WithPermissions;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class CoreAccessShrinkAndAzGuardTest extends TestCase
{
    public function test_core_access_has_at_most_22_files_and_six_principal_kinds(): void
    {
        $dir = dirname(__DIR__, 3).'/core/access/src';
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $count++;
            }
        }
        self::assertLessThanOrEqual(22, $count, "core/access/src must have <= 22 PHP files, found {$count}.");
        self::assertCount(6, PrincipalKind::cases());
        self::assertSame(
            ['staff', 'customer', 'guest', 'api_key', 'service', 'ai_agent'],
            array_map(static fn (PrincipalKind $k): string => $k->value, PrincipalKind::cases()),
        );
        self::assertSame(GuestPrincipal::instance(), GuestPrincipal::instance());
        self::assertSame(200, AccessDecision::Allow->httpStatus());
        self::assertSame(403, AccessDecision::Deny->httpStatus());
        self::assertSame(404, AccessDecision::NotFound->httpStatus());
    }

    public function test_context_mapper_maps_execution_context_and_ai_agent_requires_dual_identity(): void
    {
        $holder = new ContextStateHolder;
        $holder->bind(new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('0', 63).'1',
            appId: '01950000-0000-7000-8000-000000000002',
        ));

        $mapper = new CoreXAccessContextMapper(contextHolder: $holder);
        $scope = $mapper->scope();
        self::assertNotNull($scope);
        self::assertSame('tenant:01950000-0000-7000-8000-000000000010', $scope->tenant->key());
        self::assertSame('site:01950000-0000-7000-8000-000000000100', $scope->context->key());

        $agent = Principal::aiAgent('01950000-0000-7000-8000-000000000999', 'mcp-editor-bot', '01950000-0000-7000-8000-000000000777');
        self::assertSame('mcp-editor-bot@01950000-0000-7000-8000-000000000777', $agent->auditIdentity());

        $module = new class implements WithPermissions
        {
            public function permissions(): array
            {
                return ['cms.pages.read', ['key' => 'cms.pages.edit', 'group' => 'cms']];
            }
        };
        $source = new ModuleManifestPermissionSource([$module]);
        self::assertSame('corex-modules', $source->id());
        self::assertFalse($source->isDynamic());

        $this->expectException(InvalidArgumentException::class);
        new Principal(PrincipalKind::AiAgent, '01950000-0000-7000-8000-000000000999');
    }
}
