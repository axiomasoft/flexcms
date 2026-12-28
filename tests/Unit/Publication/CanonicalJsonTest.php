<?php

declare(strict_types=1);

namespace Tests\Unit\Publication;

use FlexCMS\Publication\Internal\CanonicalJson;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(CanonicalJson::class)]
final class CanonicalJsonTest extends TestCase
{
    public function test_sorts_object_keys_recursively_preserves_array_order_and_unicode(): void
    {
        $a = [
            'z' => 'Привет/мир',
            'a' => [
                'c' => 1,
                'b' => [3, 2, 1],
                'a' => new stdClass,
            ],
            'empty' => [],
        ];
        $b = [
            'empty' => [],
            'a' => [
                'a' => new stdClass,
                'b' => [3, 2, 1],
                'c' => 1,
            ],
            'z' => 'Привет/мир',
        ];

        $encodedA = CanonicalJson::encode($a);
        $encodedB = CanonicalJson::encode($b);

        self::assertSame('{"a":{"a":{},"b":[3,2,1],"c":1},"empty":[],"z":"Привет/мир"}', $encodedA);
        self::assertSame($encodedA, $encodedB);
        self::assertSame(hash('sha256', $encodedA), CanonicalJson::hash($b));
    }

    public function test_normalizes_std_class_objects_deterministically(): void
    {
        $obj = new stdClass;
        $obj->b = 2;
        $obj->a = 1;

        self::assertSame('{"a":1,"b":2}', CanonicalJson::encode($obj));
    }
}
