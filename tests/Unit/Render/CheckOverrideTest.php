<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use FlexCMS\Render\Data\OverrideDescriptor;
use FlexCMS\Render\Data\ViewContract;
use FlexCMS\Render\Themes\CheckOverride;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckOverride::class)]
final class CheckOverrideTest extends TestCase
{
    public function test_reports_compatible_override_when_contract_and_base_match(): void
    {
        $baseSource = "<div><h1>{{ \$view->title }}</h1></div>\n";
        $baseHash = hash('sha256', $baseSource);
        $localSource = "<section><h1>{{ \$view->title }}</h1></section>\n";

        $entry = (new CheckOverride)->handle(
            new OverrideDescriptor(
                block: 'hero',
                variant: 'default',
                owner: 'theme-a',
                baseRelease: 'b1',
                basePath: 'blocks/hero/default.blade.php',
                baseHash: $baseHash,
                viewContract: 1,
                assets: 'inherit',
                overridePath: 'themes/a/hero.blade.php',
                templateSource: $localSource,
                sourceHash: hash('sha256', $localSource),
                declaredSlots: ['title'],
            ),
            new ViewContract(
                block: 'hero',
                variant: 'default',
                version: 1,
                requiredSlots: ['title'],
                currentBaseHash: $baseHash,
                currentBaseSource: $baseSource,
                previousBaseHash: $baseHash,
                previousBaseSource: $baseSource,
                expectedBasePath: 'blocks/hero/default.blade.php',
            ),
        );

        self::assertTrue($entry->compatible);
        self::assertFalse($entry->requiresReview);
        self::assertTrue($entry->baseAvailable);
        self::assertFalse($entry->baseChanged);
        self::assertSame('compatible', $entry->status);
        self::assertSame('local_vs_base', $entry->sourceDiff['kind']);
        self::assertTrue($entry->sourceDiff['available']);
    }

    public function test_flags_review_required_when_upstream_base_changed_and_produces_ordered_diff(): void
    {
        $prevBase = "line1\nline2\n{{ \$view->title }}\n";
        $currBase = "line1\n{{ \$view->title }}\nline2\nline3\n";
        $prevHash = hash('sha256', $prevBase);

        $entry = (new CheckOverride)->handle(
            new OverrideDescriptor(
                block: 'hero',
                variant: 'default',
                owner: 'theme-a',
                baseRelease: 'b1',
                basePath: 'blocks/hero/default.blade.php',
                baseHash: $prevHash,
                viewContract: 1,
                assets: 'inherit',
                overridePath: 'themes/a/hero.blade.php',
                templateSource: $prevBase,
                sourceHash: $prevHash,
            ),
            new ViewContract(
                block: 'hero',
                variant: 'default',
                version: 1,
                requiredSlots: ['title'],
                currentBaseHash: hash('sha256', $currBase),
                currentBaseSource: $currBase,
                previousBaseHash: $prevHash,
                previousBaseSource: $prevBase,
            ),
        );

        self::assertTrue($entry->compatible);
        self::assertTrue($entry->requiresReview);
        self::assertTrue($entry->baseChanged);
        self::assertSame('review_required', $entry->status);
        self::assertSame('base_source_changed', $entry->reason);
        self::assertSame('base_upgrade', $entry->sourceDiff['kind']);
        self::assertNotEmpty($entry->sourceDiff['added']);
    }

    public function test_reports_contract_slot_asset_path_and_hash_mismatches(): void
    {
        $baseSource = '<div>{{ $view->title }}</div>';
        $baseHash = hash('sha256', $baseSource);
        $checker = new CheckOverride;

        $wrongContract = $checker->handle(
            $this->override($baseHash, $baseSource, viewContract: 2),
            $this->contract($baseHash, $baseSource, version: 1),
        );
        self::assertFalse($wrongContract->compatible);
        self::assertSame('view_contract_mismatch', $wrongContract->status);

        $missingSlot = $checker->handle(
            $this->override($baseHash, '<div>empty</div>'),
            $this->contract($baseHash, $baseSource, requiredSlots: ['title']),
        );
        self::assertFalse($missingSlot->compatible);
        self::assertSame('view_contract_mismatch', $missingSlot->status);
        self::assertSame(['title'], $missingSlot->expectedInputs['missingSlots']);

        $assetMismatch = $checker->handle(
            $this->override($baseHash, $baseSource, assets: 'replace', assetVersion: 2),
            $this->contract($baseHash, $baseSource, assetVersion: 1),
        );
        self::assertFalse($assetMismatch->compatible);
        self::assertSame('asset_version_mismatch', $assetMismatch->status);

        $pathMismatch = $checker->handle(
            $this->override($baseHash, $baseSource, basePath: 'wrong/path.blade.php'),
            $this->contract($baseHash, $baseSource, expectedBasePath: 'blocks/hero/default.blade.php'),
        );
        self::assertFalse($pathMismatch->compatible);
        self::assertSame('base_path_mismatch', $pathMismatch->status);

        $corruptSnapshot = $checker->handle(
            $this->override($baseHash, $baseSource),
            $this->contract($baseHash, 'tampered-source'),
        );
        self::assertFalse($corruptSnapshot->compatible);
        self::assertSame('base_hash_mismatch', $corruptSnapshot->status);
        self::assertSame('base_snapshot_digest_mismatch', $corruptSnapshot->reason);

        $incomplete = $checker->handle(
            $this->override($baseHash, $baseSource),
            new ViewContract(block: 'hero', variant: 'default', version: 1, requiredSlots: ['title']),
        );
        self::assertTrue($incomplete->compatible);
        self::assertTrue($incomplete->requiresReview);
        self::assertSame('incomplete_base', $incomplete->status);

        $staleDigest = $checker->handle(
            $this->override(str_repeat('0', 64), $baseSource),
            new ViewContract(
                block: 'hero',
                variant: 'default',
                version: 1,
                requiredSlots: ['title'],
                currentBaseHash: $baseHash,
                currentBaseSource: $baseSource,
            ),
        );
        self::assertFalse($staleDigest->compatible);
        self::assertSame('stale_base_digest', $staleDigest->status);
        self::assertSame('stale_base_digest', $staleDigest->reason);
    }

    private function override(
        string $baseHash,
        string $source,
        int $viewContract = 1,
        string $assets = 'inherit',
        int $assetVersion = 1,
        string $basePath = 'blocks/hero/default.blade.php',
    ): OverrideDescriptor {
        return new OverrideDescriptor(
            block: 'hero',
            variant: 'default',
            owner: 'theme-a',
            baseRelease: 'b1',
            basePath: $basePath,
            baseHash: $baseHash,
            viewContract: $viewContract,
            assets: $assets,
            overridePath: 'themes/a/hero.blade.php',
            templateSource: $source,
            sourceHash: hash('sha256', $source),
            assetVersion: $assetVersion,
        );
    }

    /** @param list<string> $requiredSlots */
    private function contract(
        string $baseHash,
        string $baseSource,
        int $version = 1,
        array $requiredSlots = ['title'],
        int $assetVersion = 1,
        ?string $expectedBasePath = null,
    ): ViewContract {
        return new ViewContract(
            block: 'hero',
            variant: 'default',
            version: $version,
            requiredSlots: $requiredSlots,
            currentBaseHash: $baseHash,
            currentBaseSource: $baseSource,
            previousBaseHash: $baseHash,
            previousBaseSource: $baseSource,
            assetVersion: $assetVersion,
            expectedBasePath: $expectedBasePath,
        );
    }
}
