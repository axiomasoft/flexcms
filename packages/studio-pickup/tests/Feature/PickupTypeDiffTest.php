<?php

declare(strict_types=1);

namespace Studio\Pickup\Tests\Feature;

use FlexCMS\SchemaTool\CompileType;
use PHPUnit\Framework\TestCase;
use Studio\Pickup\Exceptions\SchemaCompileException;
use Studio\Pickup\Generated\PickupPointFields;
use Studio\Pickup\Schema\CompilePickupType;
use Studio\Pickup\Schema\FormProposal;
use Studio\Pickup\Schema\ProposalImporter;
use Studio\Pickup\Schema\SchemaSnapshot;
use Studio\Pickup\Types\Field;
use Studio\Pickup\Types\PickupPointType;

require_once dirname(__DIR__, 2).'/src/autoload.php';

final class PickupTypeDiffTest extends TestCase
{
    private string $packageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->packageRoot = dirname(__DIR__, 2);
    }

    public function testGitAndFilamentProposalProduceByteIdenticalPlanAndCommittedArtifactsMatch(): void
    {
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json');

        // Permute associative object keys in v1 lock JSON and verify digest + plan remain identical
        $rawV1 = json_decode((string) file_get_contents($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $permutedV1 = array_reverse($rawV1, true);
        $permutedV1['fields'] = array_map(static fn (array $f): array => array_reverse($f, true), $permutedV1['fields']);
        $permutedLock = SchemaSnapshot::fromArray($permutedV1);
        self::assertSame($v1Lock->digest, $permutedLock->digest, 'Permuting associative object keys must not alter schema.lock digest');

        // Path 1: Git PHP PickupPointType v2
        $fromGit = $compiler->handle(PickupPointType::describeV2(), $v1Lock);

        // Path 2: Filament studio-mode FormProposal -> ProposalImporter -> same CompileType
        $proposal = new FormProposal(
            baseDigest: $permutedLock->digest,
            operation: 'add_field',
            fieldId: 'pickup.district',
            payload: [
                'column' => 'district',
                'kind' => 'text',
                'max' => 120,
                'label' => 'Район',
                'requiredOnCreate' => true,
                'nullableDuringTransition' => true,
                'exposeAs' => 'district',
                'checkName' => 'district',
                'checkExpression' => "district IS NULL OR btrim(district) <> ''",
            ],
        );
        $fromForm = (new ProposalImporter($compiler))->handle($proposal, PickupPointType::describeV1(), $permutedLock);

        self::assertSame($fromGit->planDigest, $fromForm->planDigest);
        self::assertSame($fromGit->lock->digest, $fromForm->lock->digest);
        self::assertSame($fromGit->lockJson, $fromForm->lockJson);
        self::assertSame($fromGit->migrationFilename, $fromForm->migrationFilename);
        self::assertSame($fromGit->migrationPhp, $fromForm->migrationPhp);
        self::assertSame($fromGit->sqlStatements, $fromForm->sqlStatements);
        self::assertSame($fromGit->generatedFieldsPhp, $fromForm->generatedFieldsPhp);
        self::assertSame($fromGit->formRules, $fromForm->formRules);
        self::assertSame($fromGit->readableFields, $fromForm->readableFields);
        self::assertSame($fromGit->affectedViews, $fromForm->affectedViews);
        self::assertNotNull($fromForm->phpPatch);
        self::assertStringContainsString("--- a/packages/studio-pickup/src/Types/PickupPointType.php\n+++ b/packages/studio-pickup/src/Types/PickupPointType.php\n", $fromForm->phpPatch);
        self::assertStringContainsString("Field::text(id: 'pickup.district', column: 'district', max: 120)", $fromForm->phpPatch);

        // T07-R1-03: verify generated unified diff applies cleanly with `git apply --check` + `git apply`,
        // and recompiling the patched PHP copy yields the exact same planDigest.
        $this->assertPatchAppliesAndRecompilesToSamePlan(
            basePhpFile: $this->packageRoot.'/tests/Fixtures/v1-code/PickupPointType.php',
            patch: $fromForm->phpPatch,
            targetVersion: 2,
            previousLock: $permutedLock,
            expectedPlanDigest: $fromForm->planDigest,
        );

        // Verify committed artifacts in packages/studio-pickup match compiler output byte-for-byte
        self::assertSame(
            file_get_contents($this->packageRoot.'/schema.lock.json'),
            $fromGit->lockJson,
        );
        self::assertSame(
            file_get_contents($this->packageRoot.'/database/migrations/tenant/2026_12_15_810020_add_cst_district.php'),
            $fromGit->migrationPhp,
        );
        self::assertSame(
            file_get_contents($this->packageRoot.'/src/Generated/PickupPointFields.php'),
            $fromGit->generatedFieldsPhp,
        );

        // Verify form rules & explicit readable field separation between v1 and v2
        self::assertArrayNotHasKey('district', PickupPointFields::formRules(1));
        self::assertSame(['required', 'string', 'max:120'], PickupPointFields::formRules(2)['district']);
        self::assertNotContains('district', PickupPointFields::readable(1));
        self::assertContains('district', PickupPointFields::readable(2));

        // Verify Studio facade CompilePickupType delegates identically
        $facadeOut = (new CompilePickupType($compiler))->handle(new PickupPointType(), $v1Lock->toArray());
        self::assertSame($fromGit->planDigest, $facadeOut['planDigest']);
        self::assertSame($fromGit->sqlStatements, $facadeOut['sqlStatements']);
    }

    public function testLabelOnlyRenameMatchesStableIdWithoutGeneratingMigrationOrColumn(): void
    {
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json');

        $proposal = new FormProposal(
            baseDigest: $v1Lock->digest,
            operation: 'rename_label',
            fieldId: 'pickup.title',
            payload: ['label' => 'Наименование пункта выдачи'],
        );
        $plan = (new ProposalImporter($compiler))->handle($proposal, PickupPointType::describeV1(), $v1Lock);

        self::assertFalse($plan->hasDdl());
        self::assertNull($plan->migrationFilename);
        self::assertNull($plan->migrationPhp);
        self::assertSame([], $plan->sqlStatements);
        self::assertCount(1, $plan->diff);
        self::assertSame('rename_label_only', $plan->diff[0]['op']);
        self::assertSame('pickup.title', $plan->diff[0]['fieldId']);
        self::assertNotNull($plan->phpPatch);
        $this->assertPatchAppliesAndRecompilesToSamePlan(
            basePhpFile: $this->packageRoot.'/tests/Fixtures/v1-code/PickupPointType.php',
            patch: $plan->phpPatch,
            targetVersion: 1,
            previousLock: $v1Lock,
            expectedPlanDigest: $plan->planDigest,
        );
    }

    public function testIntegerAddFieldPatchAppliesCleanlyAndRecompilesToIdenticalPlan(): void
    {
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json');

        $proposal = new FormProposal(
            baseDigest: $v1Lock->digest,
            operation: 'add_field',
            fieldId: 'pickup.locker_count',
            payload: [
                'column' => 'locker_count',
                'kind' => 'integer',
                'rangeMin' => 1,
                'rangeMax' => 500,
                'unit' => 'cells',
                'label' => 'Количество ячеек',
                'requiredOnCreate' => false,
                'nullableDuringTransition' => true,
                'exposeAs' => 'lockerCount',
            ],
        );

        $plan = (new ProposalImporter($compiler))->handle($proposal, PickupPointType::describeV1(), $v1Lock);
        self::assertNotNull($plan->phpPatch);
        self::assertStringContainsString("Field::integer(id: 'pickup.locker_count', column: 'locker_count', min: 1, max: 500, unit: 'cells')", $plan->phpPatch);
        self::assertStringNotContainsString("Field::text(id: 'pickup.locker_count'", $plan->phpPatch);
        self::assertContains('lockerCount', $plan->readableFields[2]);
        self::assertNotContains('lockerCount', $plan->readableFields[1]);

        $this->assertPatchAppliesAndRecompilesToSamePlan(
            basePhpFile: $this->packageRoot.'/tests/Fixtures/v1-code/PickupPointType.php',
            patch: $plan->phpPatch,
            targetVersion: 2,
            previousLock: $v1Lock,
            expectedPlanDigest: $plan->planDigest,
        );
    }

    public function testHideFieldExcludesClosedFieldFromOldVersionReadablePolicy(): void
    {
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json');

        $proposal = new FormProposal(
            baseDigest: $v1Lock->digest,
            operation: 'hide_field',
            fieldId: 'pickup.hours_text',
        );
        $plan = (new ProposalImporter($compiler))->handle($proposal, PickupPointType::describeV1(), $v1Lock);

        self::assertNotContains('hoursText', $plan->readableFields[1], 'hide_field must exclude closed field from readable[1]');
        $genNs = 'Studio\\Pickup\\Generated\\HideHoursCheck_'.bin2hex(random_bytes(5));
        $genFile = sys_get_temp_dir().'/t07-hide-check-'.bin2hex(random_bytes(5)).'.php';
        file_put_contents($genFile, str_replace('namespace Studio\\Pickup\\Generated;', "namespace {$genNs};", $plan->generatedFieldsPhp));
        try {
            require_once $genFile;
        } finally {
            @unlink($genFile);
        }
        $genClass = $genNs.'\\PickupPointFields';
        self::assertNotContains('hoursText', $genClass::readable(1), 'Generated PickupPointFields::readable(1) must not contain hidden hoursText');
        self::assertNotNull($plan->phpPatch);
        $this->assertPatchAppliesAndRecompilesToSamePlan(
            basePhpFile: $this->packageRoot.'/tests/Fixtures/v1-code/PickupPointType.php',
            patch: $plan->phpPatch,
            targetVersion: 1,
            previousLock: $v1Lock,
            expectedPlanDigest: $plan->planDigest,
        );
    }

    public function testAddingNonExposedColumnDoesNotLeakIntoPublicReadableFields(): void
    {
        $compiler = new CompileType();
        $v1Lock = SchemaSnapshot::fromFile($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json');

        $v1 = PickupPointType::describeV1();
        $internalNote = Field::text(id: 'pickup.internal_note', column: 'internal_note', max: 200)
            ->label('Служебная заметка')
            ->nullableDuringTransition()
            ->hidden()
            ->sinceVersion(2);

        $plan = $compiler->handle($v1->withFields([...$v1->fields, $internalNote], 2), $v1Lock);

        self::assertSame(['id', 'cityTitle', 'title', 'address', 'cityId', 'hoursText', 'pickupRef', 'photos'], $plan->readableFields[2]);
        self::assertNotContains('internal_note', $plan->readableFields[2]);
    }

    public function testOrderOfFieldsListIsSignificantForDigest(): void
    {
        $v1 = PickupPointType::describeV1();
        $compiler = new CompileType();
        $planA = $compiler->handle($v1, null);
        $reorderedFields = array_reverse($v1->fields);
        $planB = $compiler->handle($v1->withFields($reorderedFields), null);

        self::assertNotSame($planA->lock->digest, $planB->lock->digest, 'Reordering an ordered field list must change digest');
    }

    public function testNegativeCompilerAndProposalBoundariesRejectWithoutMutatingCommittedFiles(): void
    {
        $compiler = new CompileType();
        $importer = new ProposalImporter($compiler);
        $v1Lock = SchemaSnapshot::fromFile($this->packageRoot.'/tests/Fixtures/v1/schema.lock.json');
        $v1Type = PickupPointType::describeV1();

        $committedFiles = [
            $this->packageRoot.'/schema.lock.json',
            $this->packageRoot.'/src/Generated/PickupPointFields.php',
            $this->packageRoot.'/database/migrations/tenant/2026_12_15_810020_add_cst_district.php',
        ];
        $beforeHashes = array_map(static fn (string $f): string => (string) hash_file('sha256', $f), $committedFiles);

        $cases = [
            'duplicate_cst_prefix' => [
                'expectedCode' => 'prefix_conflict',
                'run' => static fn () => $compiler->handle(
                    type: PickupPointType::describeV2(),
                    previous: $v1Lock,
                    selectedPrefix: 'cst',
                    existingPrefixOwners: ['studio/other-vendor' => 'cst'],
                ),
            ],
            'duplicate_field_id' => [
                'expectedCode' => 'duplicate_field_id',
                'run' => static fn () => $compiler->handle(
                    type: $v1Type->withFields([
                        ...$v1Type->fields,
                        Field::text('pickup.title', 'title_copy', 120)->nullableDuringTransition()->sinceVersion(2),
                    ], 2),
                    previous: $v1Lock,
                ),
            ],
            'lossy_hours_text_to_integer_minutes' => [
                'expectedCode' => 'lossy_type_change',
                'run' => static function () use ($compiler, $v1Type, $v1Lock): void {
                    $fields = array_map(
                        static fn (Field $f): Field => $f->id === 'pickup.hours_text'
                            ? Field::integer('pickup.hours_text', 'hours_text', 0, 1439, 'minutes')->nullable()->sinceVersion(1)
                            : $f,
                        $v1Type->fields,
                    );
                    $compiler->handle($v1Type->withFields($fields, 2), $v1Lock);
                },
            ],
            'lossy_narrow_max_length' => [
                'expectedCode' => 'lossy_type_change',
                'run' => static function () use ($compiler, $v1Type, $v1Lock): void {
                    $fields = array_map(
                        static fn (Field $f): Field => $f->id === 'pickup.title'
                            ? Field::text('pickup.title', 'title', 40)->label('Название')->notNull()->requiredOnCreate()->exposeAs('title')->sinceVersion(1)
                            : $f,
                        $v1Type->fields,
                    );
                    $compiler->handle($v1Type->withFields($fields, 2), $v1Lock);
                },
            ],
            'implicit_public_json_exposure' => [
                'expectedCode' => 'implicit_public_exposure',
                'run' => static fn () => $compiler->handle(
                    type: $v1Type->withFields([
                        ...$v1Type->fields,
                        Field::text('pickup.secret_code', 'secret_code', 64)->nullableDuringTransition()->withImplicitExposure(true)->sinceVersion(2),
                    ], 2),
                    previous: $v1Lock,
                ),
            ],
            'direct_ddl_from_web_panel_proposal' => [
                'expectedCode' => 'web_ddl_forbidden',
                'run' => static fn () => $importer->handle(
                    proposal: new FormProposal(
                        baseDigest: $v1Lock->digest,
                        operation: 'add_field',
                        fieldId: 'pickup.district',
                        payload: ['column' => 'district', 'max' => 120, 'nullableDuringTransition' => true],
                        channel: 'web_panel',
                        executeDirectDdl: true,
                    ),
                    baseType: $v1Type,
                    previousLock: $v1Lock,
                ),
            ],
            'compiler_invoked_in_web_context' => [
                'expectedCode' => 'web_ddl_forbidden',
                'run' => static fn () => $compiler->handle(
                    type: PickupPointType::describeV2(),
                    previous: $v1Lock,
                    inWebContext: true,
                ),
            ],
            'stale_proposal_digest_same_field_name' => [
                'expectedCode' => 'stale_proposal_digest',
                'run' => static fn () => $importer->handle(
                    proposal: new FormProposal(
                        baseDigest: str_repeat('0', 64),
                        operation: 'add_field',
                        fieldId: 'pickup.district',
                        payload: ['column' => 'district', 'max' => 120, 'nullableDuringTransition' => true, 'exposeAs' => 'district'],
                    ),
                    baseType: $v1Type,
                    previousLock: $v1Lock,
                ),
            ],
            'disallowed_proposal_operation' => [
                'expectedCode' => 'disallowed_proposal_operation',
                'run' => static fn () => $importer->handle(
                    proposal: new FormProposal(
                        baseDigest: $v1Lock->digest,
                        operation: 'drop_column',
                        fieldId: 'pickup.hours_text',
                    ),
                    baseType: $v1Type,
                    previousLock: $v1Lock,
                ),
            ],
            'shipping_coupling_price_field' => [
                'expectedCode' => 'shipping_coupling_forbidden',
                'run' => static fn () => Field::text('pickup.shipping_address', 'shipping_address', 255),
            ],
            'non_nullable_column_addition_during_transition' => [
                'expectedCode' => 'non_nullable_expansion_forbidden',
                'run' => static fn () => $compiler->handle(
                    type: $v1Type->withFields([
                        ...$v1Type->fields,
                        Field::text('pickup.district', 'district', 120)->notNull()->requiredOnCreate()->sinceVersion(2),
                    ], 2),
                    previous: $v1Lock,
                ),
            ],
            'mismatched_base_type_v2_with_v1_lock_blocks_before_generation' => [
                'expectedCode' => 'base_type_lock_mismatch',
                'run' => static fn () => $importer->handle(
                    proposal: new FormProposal(
                        baseDigest: $v1Lock->digest,
                        operation: 'rename_label',
                        fieldId: 'pickup.title',
                        payload: ['label' => 'Другое название'],
                    ),
                    baseType: PickupPointType::describeV2(),
                    previousLock: $v1Lock,
                ),
            ],
            'tampered_schema_lock_digest' => [
                'expectedCode' => 'schema_lock_digest_mismatch',
                'run' => static function () use ($v1Lock): void {
                    $tampered = $v1Lock->toArray();
                    $tampered['digest'] = str_repeat('a', 64);
                    SchemaSnapshot::fromArray($tampered);
                },
            ],
        ];

        foreach ($cases as $name => $case) {
            try {
                ($case['run'])();
                self::fail("Expected SchemaCompileException ({$case['expectedCode']}) for case '{$name}'");
            } catch (SchemaCompileException $e) {
                self::assertSame($case['expectedCode'], $e->errorCode, "Wrong errorCode for case '{$name}': {$e->getMessage()}");
            }
        }

        $afterHashes = array_map(static fn (string $f): string => (string) hash_file('sha256', $f), $committedFiles);
        self::assertSame($beforeHashes, $afterHashes, 'Rejected compile/proposal runs must not alter committed files');
    }

    private function assertPatchAppliesAndRecompilesToSamePlan(
        string $basePhpFile,
        string $patch,
        int $targetVersion,
        SchemaSnapshot $previousLock,
        string $expectedPlanDigest,
    ): void {
        $tmpDir = sys_get_temp_dir().'/t07-patch-'.bin2hex(random_bytes(6));
        $targetRel = ProposalImporter::DEFAULT_SOURCE_RELATIVE_PATH;
        $targetFull = $tmpDir.'/'.$targetRel;
        mkdir(dirname($targetFull), 0755, true);
        copy($basePhpFile, $targetFull);
        $patchFile = $tmpDir.'/proposal.patch';
        file_put_contents($patchFile, $patch);

        try {
            $checkCmd = sprintf(
                'git -C %s apply --check %s 2>&1',
                escapeshellarg($tmpDir),
                escapeshellarg($patchFile),
            );
            $checkOut = [];
            $checkCode = 0;
            exec($checkCmd, $checkOut, $checkCode);
            self::assertSame(0, $checkCode, "git apply --check failed:\n".implode("\n", $checkOut)."\nPatch:\n{$patch}");

            $applyCmd = sprintf(
                'git -C %s apply %s 2>&1',
                escapeshellarg($tmpDir),
                escapeshellarg($patchFile),
            );
            $applyOut = [];
            $applyCode = 0;
            exec($applyCmd, $applyOut, $applyCode);
            self::assertSame(0, $applyCode, "git apply failed:\n".implode("\n", $applyOut));

            $patchedSource = (string) file_get_contents($targetFull);
            $ns = 'Studio\\Pickup\\Types\\GitApplyVerify_'.bin2hex(random_bytes(5));
            $isolated = str_replace(
                'namespace Studio\\Pickup\\Types;',
                "namespace {$ns};\n\nuse Studio\\Pickup\\Types\\Field;\nuse Studio\\Pickup\\Types\\TypeDefinition;",
                $patchedSource,
            );
            $isolatedFile = $tmpDir.'/IsolatedType.php';
            file_put_contents($isolatedFile, $isolated);
            require_once $isolatedFile;

            $fqcn = $ns.'\\PickupPointType';
            $reloadedType = $fqcn::describe($targetVersion);
            $recompiled = (new CompileType())->handle($reloadedType, $previousLock);
            self::assertSame($expectedPlanDigest, $recompiled->planDigest, 'Recompiling git-applied PHP must reproduce exact planDigest');
        } finally {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tmpDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $entry) {
                if ($entry->isDir()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($tmpDir);
        }
    }
}
