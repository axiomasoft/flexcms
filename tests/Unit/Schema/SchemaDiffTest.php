<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaDiff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaDiff::class)]
#[CoversClass(SchemaCatalogSnapshot::class)]
final class SchemaDiffTest extends TestCase
{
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
                ['module_name' => 'studio/pickup', 'record_type' => 'table', 'reference' => 'cst_pickup'],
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
