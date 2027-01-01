<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Content\Editing\MediaPickerController;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Filament\EditPage;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Dam\Contracts\AssetPicker;
use Flex\Dam\Data\AssetPickerPage;
use Flex\Dam\Data\AssetPlacementUse;
use Flex\Dam\Data\AssetRecord;
use Flex\Dam\Data\AssetUpload;
use Flex\Dam\Revocation\RevokeAsset;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Tenant\Enums\IsolationMode;

final class MediaPickerControllerTest extends TestCase
{
    public function test_revoke_single_use_calls_picker_revoke_use_and_never_tombstones_asset(): void
    {
        $picker = new FakeAssetPicker([
            new AssetPlacementUse(
                placementId: 'place-1',
                fileVersion: 2,
                ownerKind: 'page',
                ownerId: 'doc-1',
                slotKey: 'hero',
                locale: 'ru',
                revoked: false,
            ),
        ]);
        $denyChecker = new FakeMediaAccessChecker(allowRevoke: false);
        $controller = new MediaPickerController(
            accessChecker: $denyChecker,
            authorizer: new ContentAuthorizer($denyChecker),
            picker: $picker,
        );

        $page = new EditPage;
        $page->nodeId = 'doc-1';
        $page->reviewedImage = 'asset-1';

        $controller->revokeImageUse($page, $this->makeContext(), $this->makePrincipal(), 'place-1', sourceWide: false);

        self::assertSame(['place-1'], $picker->revokedPlacements);
    }

    public function test_revoke_single_use_on_other_document_fails_closed_with_403(): void
    {
        $picker = new FakeAssetPicker([
            new AssetPlacementUse(
                placementId: 'place-other',
                fileVersion: 1,
                ownerKind: 'page',
                ownerId: 'doc-other',
                slotKey: 'hero',
                locale: 'ru',
                revoked: false,
            ),
        ]);
        $denyChecker = new FakeMediaAccessChecker(allowRevoke: false);
        $controller = new MediaPickerController(
            accessChecker: $denyChecker,
            authorizer: new ContentAuthorizer($denyChecker),
            picker: $picker,
        );

        $page = new EditPage;
        $page->nodeId = 'doc-1';
        $page->reviewedImage = 'asset-1';

        try {
            $controller->revokeImageUse($page, $this->makeContext(), $this->makePrincipal(), 'place-other', sourceWide: false);
            self::fail('Expected 403 ContentException when revoking a placement owned by another document without authorizer.');
        } catch (ContentException $e) {
            self::assertSame(403, $e->httpStatus);
            self::assertSame('forbidden', $e->errorCode);
        }

        self::assertSame([], $picker->revokedPlacements);
    }

    public function test_source_wide_revoke_fails_closed_without_dam_revoke_permission(): void
    {
        $picker = new FakeAssetPicker([
            new AssetPlacementUse('place-1', 1, 'page', 'doc-1', 'hero', 'ru', false),
        ]);
        $checker = new FakeMediaAccessChecker(allowRevoke: false);
        $checker = new FakeMediaAccessChecker(allowRevoke: false);
        $controller = new MediaPickerController(
            accessChecker: $checker,
            authorizer: new ContentAuthorizer($checker),
            picker: $picker,
        );

        $page = new EditPage;
        $page->reviewedImage = 'asset-1';

        try {
            $controller->revokeImageUse($page, $this->makeContext(), $this->makePrincipal(), 'place-1', sourceWide: true);
            self::fail('Expected 403 ContentException without media.asset.revoke permission.');
        } catch (ContentException $e) {
            self::assertSame(403, $e->httpStatus);
            self::assertSame('forbidden', $e->errorCode);
        }

        self::assertSame([], $picker->revokedPlacements);
        self::assertSame([['media.asset', 'read'], [RevokeAsset::PERMISSION_ENTITY, RevokeAsset::PERMISSION_ACTION]], $checker->checks);
    }

    public function test_source_wide_revoke_records_actor_on_tombstone_when_permitted(): void
    {
        $picker = new FakeAssetPicker([
            new AssetPlacementUse('place-1', 1, 'page', 'doc-1', 'hero', 'ru', false),
        ]);
        $capturedTombstone = null;
        $connection = new class($capturedTombstone) extends Connection
        {
            /** @param array<string, mixed>|null $captured */
            public function __construct(public ?array &$captured)
            {
                parent::__construct(static fn (): never => throw new RuntimeException('No PDO expected.'));
            }

            /**
             * @param  \Closure(static): mixed  $callback
             * @param  int  $attempts
             */
            public function transaction(\Closure $callback, $attempts = 1)
            {
                return $callback($this);
            }

            public function query(): QueryBuilder
            {
                $conn = $this;

                return new class($conn) extends QueryBuilder
                {
                    public function __construct(
                        private readonly Connection $connRef,
                    ) {
                        parent::__construct($connRef);
                    }

                    public function lockForUpdate()
                    {
                        return $this;
                    }

                    /** @param array<int|string, mixed>|string $columns */
                    public function first($columns = ['*'])
                    {
                        if ($this->from === 'med_files') {
                            return (object) [
                                'id' => 'asset-1',
                                'short_id' => 'ab12cd34',
                                'version' => 1,
                                'status' => 'ready',
                                'revoked_at' => null,
                            ];
                        }

                        return null;
                    }

                    /** @param array<array-key, mixed> $values */
                    public function insert(array $values)
                    {
                        if ($this->from === 'med_tombstones' && property_exists($this->connRef, 'captured')) {
                            $this->connRef->captured = $values;
                        }

                        return true;
                    }

                    /** @param array<array-key, mixed> $values */
                    public function update(array $values)
                    {
                        return 1;
                    }
                };
            }
        };
        $clock = new class implements ClockInterface
        {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-31T12:00:00Z');
            }
        };

        $allowChecker = new FakeMediaAccessChecker(allowRevoke: true);
        $controller = new MediaPickerController(
            accessChecker: $allowChecker,
            authorizer: new ContentAuthorizer($allowChecker),
            picker: $picker,
            revoke: new RevokeAsset($connection, $clock),
        );

        $page = new EditPage;
        $page->reviewedImage = 'asset-1';

        $controller->revokeImageUse($page, $this->makeContext(), $this->makePrincipal('editor-99'), 'place-1', sourceWide: true);

        self::assertSame([], $picker->revokedPlacements);
        self::assertIsArray($capturedTombstone);
        self::assertSame('editor-99', $capturedTombstone['revoked_by']);
        self::assertSame('panel_revoke_asset', $capturedTombstone['reason']);
    }

    public function test_editor_without_media_read_cannot_enumerate_images(): void
    {
        $checker = new FakeMediaAccessChecker(allowRevoke: false, allowRead: false);
        $controller = new MediaPickerController($checker, new ContentAuthorizer($checker), new FakeAssetPicker([]));
        try {
            $controller->imageSourcePage(new EditPage, $this->makeContext(), $this->makePrincipal());
            self::fail('Document access cannot grant access to media.');
        } catch (ContentException $error) {
            self::assertSame(403, $error->httpStatus);
        }
    }

    public function test_unbound_asset_picker_throws_501_media_unavailable(): void
    {
        $denyChecker = new FakeMediaAccessChecker(allowRevoke: false);
        $controller = new MediaPickerController(
            accessChecker: $denyChecker,
            authorizer: new ContentAuthorizer($denyChecker),
        );
        $page = new EditPage;
        $page->reviewedImage = 'asset-1';

        try {
            $controller->imageSourcePage($page, $this->makeContext(), $this->makePrincipal());
            self::fail('Expected 501 ContentException when AssetPicker is unbound.');
        } catch (ContentException $e) {
            self::assertSame(501, $e->httpStatus);
            self::assertSame('media_unavailable', $e->errorCode);
        }
    }

    private function makeContext(): ExecutionContext
    {
        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: 'tenant-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('tenant-1', 'site', 'site-1'),
            locale: 'ru',
            channel: 'admin',
            restoreEpoch: str_repeat('a', 64),
            appId: 'app-cms',
        );
    }

    private function makePrincipal(string $id = 'editor-1'): Principal
    {
        return AccessPrincipal::staff($id, 'tenant-1');
    }
}

final class FakeAssetPicker implements AssetPicker
{
    /** @var list<string> */
    public array $revokedPlacements = [];

    /** @param list<AssetPlacementUse> $uses */
    public function __construct(private readonly array $uses) {}

    public function page(ExecutionContext $ctx, ?string $after = null, ?string $search = null, int $limit = 30): AssetPickerPage
    {
        return new AssetPickerPage([]);
    }

    public function find(ExecutionContext $ctx, string $fileId): ?AssetRecord
    {
        return null;
    }

    public function upload(ExecutionContext $ctx, AssetUpload $upload): AssetRecord
    {
        throw new RuntimeException('Not used in test.');
    }

    public function uses(ExecutionContext $ctx, string $fileId): array
    {
        return $this->uses;
    }

    public function revokeUse(ExecutionContext $ctx, string $placementId): bool
    {
        $this->revokedPlacements[] = $placementId;

        return true;
    }
}

final class FakeMediaAccessChecker implements AccessChecker
{
    /** @var list<array{0: string, 1: string}> */
    public array $checks = [];

    public function __construct(private readonly bool $allowRevoke, private readonly bool $allowRead = true) {}

    public function allowed(Principal $p, string $entityKey, string $action): bool
    {
        $this->checks[] = [$entityKey, $action];

        if ($entityKey === 'media.asset' && $action === 'read') {
            return $this->allowRead;
        }

        return $this->allowRevoke && $entityKey === RevokeAsset::PERMISSION_ENTITY && $action === RevokeAsset::PERMISSION_ACTION;
    }

    public function canOnRecord(Principal $p, string $action, object $record): bool
    {
        return false;
    }
}
