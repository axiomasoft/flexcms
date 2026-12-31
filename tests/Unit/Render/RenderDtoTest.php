<?php

declare(strict_types=1);

namespace Tests\Unit\Render;

use Flex\Render\Data\BlockRenderTrace;
use Flex\Render\Data\CompiledViewMeta;
use Flex\Render\Data\ResolvedVariant;
use Flex\Render\Data\SelectedViewEntry;
use Flex\Render\Data\SelectedViews;
use Flex\Render\ResolveVariant;
use PHPUnit\Framework\TestCase;

final class RenderDtoTest extends TestCase
{
    public function test_render_dtos_preserve_exact_array_contracts(): void
    {
        $meta = CompiledViewMeta::fromArray(['path' => 'b1/public/x.php', 'sha256' => 'abc', 'bytes' => 128]);
        self::assertSame(['path' => 'b1/public/x.php', 'sha256' => 'abc', 'bytes' => 128], $meta->toArray());

        $entry = SelectedViewEntry::fromArray([
            'instanceId' => 'i1',
            'blockKey' => 'core.text',
            'layer' => 'theme',
            'variant' => 'default',
            'assetKeys' => ['a1'],
        ]);
        self::assertSame([], $entry->jsKeys);

        $selected = new SelectedViews(siteId: 's1', theme: 'agency', entries: [$entry, $entry->toArray()]);
        $typed = $selected->typedEntries();
        self::assertCount(2, $typed);
        self::assertSame('core.text', $typed[1]->blockKey);

        $trace = new BlockRenderTrace(
            instanceId: 'i1',
            blockKey: 'core.text',
            requestedVariant: 'hero',
            layer: 'package',
            variant: 'default',
            view: 'default.blade.php',
            fallback: true,
            sourceHash: 'hash',
            assetKeys: ['a1'],
        );
        self::assertTrue($trace->toArray()['fallback']);

        $resolver = new ResolveVariant;
        $layers = [
            'package' => [
                'default' => ['viewContract' => 1, 'assetsReady' => true, 'path' => 'pkg/default.blade.php'],
            ],
        ];
        $resolved = $resolver->resolve($layers, ['default' => false, 'compact' => true], 1, 'compact');
        self::assertInstanceOf(ResolvedVariant::class, $resolved);
        self::assertSame($resolved->toArray(), $resolver->handle($layers, ['default' => false, 'compact' => true], 1, 'compact'));
        self::assertTrue($resolved->fallback);
    }
}
