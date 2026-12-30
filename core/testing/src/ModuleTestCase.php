<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use PHPUnit\Framework\TestCase;

abstract class ModuleTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('testing', getenv('APP_ENV'));
        foreach (['DB', 'REDIS'] as $target) {
            self::assertSame('127.0.0.1', getenv($target.'_HOST'));
            self::assertSame('1', getenv($target.'_PORT'));
            self::assertContains(getenv($target.'_URL'), ['', false], 'Unit tests forbid connection URLs.');
        }
    }
}
