<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Flex\Sdk\Hierarchy\LtreePathCodec;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SharedSdkHierarchyTest extends TestCase
{
    public function test_subtree_moves_preserve_labels_and_use_component_boundaries(): void
    {
        $path = LtreePathCodec::encode(['ops', 'north', 'team'], 3);
        self::assertSame(['ops', 'north', 'team'], LtreePathCodec::decode($path));
        self::assertFalse(LtreePathCodec::isAncestorOf('ops.n', $path));
        self::assertSame('north', LtreePathCodec::reparentPath('ops.north', null));
        self::assertSame('hr.north', LtreePathCodec::reparentPath('ops.north', 'hr', 2));
        self::assertSame('hr.north.team', LtreePathCodec::rewriteDescendantPath($path, 'ops.north', 'hr.north', 3));
        self::assertSame('ops.team', LtreePathCodec::appendChild('ops', 'team', 2));
        self::assertSame(str_repeat('x', 255), LtreePathCodec::validatePath(str_repeat('x', 255), 1));
    }

    /** @return iterable<string, array{\Closure(): string}> */
    public static function invalidPaths(): iterable
    {
        yield 'oversized path' => [static fn (): string => LtreePathCodec::validatePath(str_repeat('x', 256), 1)];
        yield 'empty label' => [static fn (): string => LtreePathCodec::validatePath('a..b')];
        yield 'query in label' => [static fn (): string => LtreePathCodec::appendChild('a', 'b.*')];
        yield 'cycle' => [static fn (): string => LtreePathCodec::reparentPath('a.b', 'a.b.c')];
        yield 'deep parent' => [static fn (): string => LtreePathCodec::reparentPath('a.b', 'c.d', 2)];
        yield 'deep child' => [static fn (): string => LtreePathCodec::appendChild('a.b', 'c', 2)];
        yield 'deep subtree' => [static fn (): string => LtreePathCodec::rewriteDescendantPath('a.b', 'a', 'x.y', 2)];
        yield 'unrelated subtree' => [static fn (): string => LtreePathCodec::rewriteDescendantPath('a.bc', 'a.b', 'x')];
    }

    /** @param \Closure(): string $operation */
    #[DataProvider('invalidPaths')]
    public function test_invalid_paths_fail_before_they_reach_persistence(\Closure $operation): void
    {
        $this->expectException(InvalidArgumentException::class);
        $operation();
    }
}
