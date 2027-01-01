<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaDiff;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Introspection\CatalogSnapshotDiffer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaDiff::class)]
#[CoversClass(SchemaCatalogSnapshot::class)]
final class SchemaDiffTest extends TestCase
{
    public function test_moving_a_claim_between_journals_is_ownership_drift(): void
    {
        $claim = ['module_name' => 'vendor/addon', 'record_type' => 'table', 'reference' => 'add_items'];
        $expected = SchemaCatalogSnapshot::fromNormalizedArray(['moduleRecords' => [['scope' => 'central'] + $claim]]);
        $actual = SchemaCatalogSnapshot::fromNormalizedArray(['moduleRecords' => [['scope' => 'tenant'] + $claim]]);
        self::assertNotSame($expected->catalogDigest, $actual->catalogDigest);

        $missing = $extra = $changed = $owners = [];
        (new CatalogSnapshotDiffer)->diffCatalogs($actual, $expected, [], $missing, $extra, $changed, $owners);
        self::assertSame(['central:table:add_items', 'tenant:table:add_items'], array_column($owners, 'name'));
        self::assertSame(['mod_record_missing', 'mod_record_extra'], array_column($owners, 'kind'));
    }

    public function test_rejects_claims_without_a_valid_scope(): void
    {
        $this->expectException(SchemaPlanException::class);
        SchemaCatalogSnapshot::fromNormalizedArray([
            'moduleRecords' => [['scope' => 'unknown', 'module_name' => 'vendor/addon', 'record_type' => 'table', 'reference' => 'add_items']],
        ]);
    }

    public function test_serializes_schema_diff_and_normalized_snapshot_deterministically(): void
    {
        $snapA = SchemaCatalogSnapshot::fromNormalizedArray([
            'relations' => [
                'migrations' => ['relkind' => 'r'],
                'z_table' => ['relkind' => 'r'],
                'a_table' => ['relkind' => 'r'],
            ],
            'columns' => [
                'z_table' => [['attname' => 'id']],
                'a_table' => [['attname' => 'id']],
            ],
            'constraints' => [],
            'indexes' => [],
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => [],
            'journal' => [['migration' => '2026_01_01_create_a', 'batch' => 1]],
        ], connection: 'app', database: 'flexcms_test', schema: 'public');

        $snapB = SchemaCatalogSnapshot::fromNormalizedArray([
            'relations' => [
                'a_table' => ['relkind' => 'r'],
                'migrations' => ['relkind' => 'r'],
                'z_table' => ['relkind' => 'r'],
            ],
            'columns' => [
                'a_table' => [['attname' => 'id']],
                'z_table' => [['attname' => 'id']],
            ],
            'constraints' => [],
            'indexes' => [],
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => [],
            'session' => ['pid' => 99999],
            'journal' => [['migration' => '2026_01_01_create_a', 'batch' => 9]],
        ], connection: 'app', database: 'flexcms_test', schema: 'public');

        self::assertSame($snapA->catalogDigest, $snapB->catalogDigest);
        self::assertSame(['a_table', 'z_table'], $snapA->schemaTables());
        self::assertSame(['2026_01_01_create_a'], $snapA->appliedMigrationNames());
        self::assertTrue($snapA->hasJournalTable);
        self::assertFalse($snapA->hasModuleRecordsTable);

        $diff = new SchemaDiff(
            matches: true,
            state: SchemaDiff::STATE_APPLIED_CLEAN,
            connection: 'app',
            database: 'flexcms_test',
            schema: 'public',
            actualDigest: $snapA->catalogDigest,
            expectedDigest: $snapB->catalogDigest,
            missing: [],
            extra: [],
            changed: [],
            ownerMismatch: [],
            journalApplied: ['2026_01_01_create_a'],
            journalPending: [],
            journalUnknown: [],
            journalDuplicates: [],
            firstDifference: null,
            snapshot: $snapA,
        );

        $array = $diff->toArray();
        self::assertTrue($array['matches']);
        self::assertSame(SchemaDiff::STATE_APPLIED_CLEAN, $array['state']);
        self::assertSame($snapA->catalogDigest, $array['actualDigest']);
        self::assertSame($snapA->toArray(), $array['snapshot']);
    }

    public function test_pinned_and_compose_verify_digests_and_ownership(): void
    {
        $base = SchemaCatalogSnapshot::fromNormalizedArray([
            'relations' => ['mod_records' => ['relkind' => 'r']],
            'columns' => [],
            'constraints' => [],
            'indexes' => [],
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => [],
        ]);

        $pinned = SchemaCatalogSnapshot::pinned($base->normalizedStructure(), $base->catalogDigest, 'app', 'db');
        self::assertSame($base->catalogDigest, $pinned->catalogDigest);

        try {
            SchemaCatalogSnapshot::pinned($base->normalizedStructure(), str_repeat('0', 64));
            self::fail('Expected SchemaPlanException on corrupt pin.');
        } catch (SchemaPlanException $e) {
            self::assertSame('catalog_baseline_corrupt', $e->errorCode);
        }

        $delta = SchemaCatalogSnapshot::fromNormalizedArray([
            'relations' => ['cst_pickup' => ['relkind' => 'r']],
            'columns' => ['cst_pickup' => [['attname' => 'id']]],
            'constraints' => [],
            'indexes' => ['cst_pickup' => ['idx_cst_pickup' => ['def' => 'btree']]],
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => [
                ['scope' => 'tenant', 'module_name' => 'studio/pickup', 'record_type' => 'table', 'reference' => 'cst_pickup'],
            ],
        ]);

        $composed = $base->compose(['studio/pickup' => $delta]);
        self::assertSame(['cst_pickup', 'mod_records'], $composed->schemaTables());
        self::assertCount(1, $composed->moduleRecords);

        // Missing owner claim must be rejected
        $unclaimed = SchemaCatalogSnapshot::fromNormalizedArray([
            'relations' => ['cst_unclaimed' => ['relkind' => 'r']],
            'columns' => [],
            'constraints' => [],
            'indexes' => [],
            'triggers' => [],
            'functions' => [],
            'moduleRecords' => [],
        ]);

        try {
            $base->compose(['studio/pickup' => $unclaimed]);
            self::fail('Expected SchemaPlanException on missing owner claim.');
        } catch (SchemaPlanException $e) {
            self::assertSame('owner_mismatch', $e->errorCode);
        }
    }
}
