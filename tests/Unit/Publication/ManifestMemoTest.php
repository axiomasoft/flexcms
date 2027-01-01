<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Internal\ManifestMemo;
use Flex\Publication\Internal\ReleaseRows;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tenant\Enums\IsolationMode;

final class ManifestMemoTest extends TestCase
{
    public function test_shared_document_index_is_hashed_without_rewriting_historical_manifests(): void
    {
        $original = Manifest::create('installation', 'site', 'ru', 1, null, 'r1', 'agency', ['home' => ['ru' => 1], 'nav' => ['ru' => 1]], []);
        self::assertArrayNotHasKey('sharedDocumentIds', $original->toArray());
        self::assertSame('05f739bb65f654bb543379497913a8b5d8783f457c2b3dd79da1b05a8165e2f6', $original->manifestHash);
        self::assertSame($original->manifestHash, Manifest::fromArray($original->toArray())->manifestHash);
        $indexed = Manifest::fromArray(['sharedDocumentIds' => ['nav']] + $original->toArray());
        self::assertNotSame($original->manifestHash, $indexed->manifestHash);
        self::assertSame(['nav'], $indexed->sharedDocumentIds);
        self::assertSame($indexed->manifestHash, Manifest::fromArray($indexed->toArray())->manifestHash);
        $this->expectException(\InvalidArgumentException::class);
        Manifest::fromArray(['sharedDocumentIds' => ['missing']] + $original->toArray());
    }

    public function test_release_rows_load_hits_database_once_per_immutable_release_and_clear_forces_reload(): void
    {
        $ctx = $this->makeContext();
        $manifest1 = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: 1,
            baseReleaseNo: null,
            release: 'b1',
            theme: 'agency',
            documents: [],
            routes: [],
            canonicalDomain: 'example.test',
        );
        $manifest2 = Manifest::create(
            installationId: $ctx->installationId,
            siteId: $ctx->scope->scopeId,
            locale: $ctx->locale,
            releaseNo: 2,
            baseReleaseNo: 1,
            release: 'b1',
            theme: 'agency',
            documents: [],
            routes: [],
            canonicalDomain: 'example.test',
        );

        $rows = [
            1 => (object) [
                'manifest' => json_encode($manifest1->toArray(), JSON_THROW_ON_ERROR),
                'manifest_hash' => $manifest1->manifestHash,
            ],
            2 => (object) [
                'manifest' => json_encode($manifest2->toArray(), JSON_THROW_ON_ERROR),
                'manifest_hash' => $manifest2->manifestHash,
            ],
        ];
        $queries = 0;

        $conn = new class($rows, $queries) extends Connection
        {
            /** @param array<int, stdClass> $rows */
            public function __construct(
                public array $rows,
                public int &$queries,
            ) {
                parent::__construct(static fn (): never => throw new RuntimeException('No PDO expected.'));
            }

            public function query(): QueryBuilder
            {
                $conn = $this;

                return new class($conn) extends QueryBuilder
                {
                    public function __construct(private readonly Connection $connRef)
                    {
                        parent::__construct($connRef);
                    }

                    /** @param array<int|string, mixed>|string $columns */
                    public function first($columns = ['*']): ?stdClass
                    {
                        if (property_exists($this->connRef, 'queries') && is_int($this->connRef->queries)) {
                            $this->connRef->queries++;
                        }
                        $releaseNo = null;
                        foreach ($this->wheres as $where) {
                            if (is_array($where) && ($where['column'] ?? null) === 'release_no' && is_int($where['value'] ?? null)) {
                                $releaseNo = $where['value'];
                            }
                        }
                        if (property_exists($this->connRef, 'rows') && is_array($this->connRef->rows) && $releaseNo !== null) {
                            $row = $this->connRef->rows[$releaseNo] ?? null;

                            return $row instanceof stdClass ? $row : null;
                        }

                        return null;
                    }
                };
            }
        };

        $memo = new ManifestMemo(maxEntries: 1);
        $repo = new ReleaseRows(connection: $conn, manifestMemo: $memo);

        $ref1 = new ReleaseRef($ctx->installationId, $ctx->scope->scopeId, 1);
        $loaded1 = $repo->load($ctx, $ref1);
        $loaded1Again = $repo->load($ctx, $ref1);

        self::assertSame($manifest1->manifestHash, $loaded1?->manifestHash);
        self::assertSame($loaded1, $loaded1Again);
        self::assertSame(1, $queries);
        self::assertSame(1, $memo->count());

        // Bounded capacity evicts release 1 when release 2 is loaded.
        $ref2 = new ReleaseRef($ctx->installationId, $ctx->scope->scopeId, 2);
        $loaded2 = $repo->load($ctx, $ref2);
        self::assertSame($manifest2->manifestHash, $loaded2?->manifestHash);
        self::assertSame(2, $queries);
        self::assertSame(1, $memo->count());

        $memo->clear();
        self::assertSame(0, $memo->count());
        $repo->load($ctx, $ref2);
        self::assertSame(3, $queries);

        // Changing restoreEpoch for the same releaseNo must miss the cache and reload from DB.
        $restoredCtx = $this->makeContext(restoreEpoch: str_repeat('b', 64));
        $reloaded = $repo->load($restoredCtx, $ref2);
        self::assertSame($manifest2->manifestHash, $reloaded?->manifestHash);
        self::assertSame(4, $queries);
    }

    private function makeContext(?string $restoreEpoch = null): ExecutionContext
    {
        return new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: 'tenant-1',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('tenant-1', 'site', 'site-1'),
            locale: 'en',
            channel: 'web',
            restoreEpoch: $restoreEpoch ?? str_repeat('a', 64),
            appId: 'app-cms',
        );
    }
}
