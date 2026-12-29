<?php

declare(strict_types=1);

namespace FlexCMS\Blocks\FaqAccordion\Tests;

use FlexCMS\Blocks\FaqAccordion\Definition;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    public function test_block_contract_has_definition_view_asset_and_ru_lang(): void
    {
        $desc = Definition::describe();
        self::assertIsString($desc['key'] ?? null);
        self::assertGreaterThanOrEqual(1, $desc['schemaVersion'] ?? 0);
        self::assertGreaterThanOrEqual(1, $desc['viewContract'] ?? 0);

        $blockDir = dirname(__DIR__);
        self::assertFileExists($blockDir.'/views/default.blade.php');
        self::assertFileExists($blockDir.'/assets/default.css');
        self::assertFileExists($blockDir.'/lang/ru.php');

        $lang = require $blockDir.'/lang/ru.php';
        self::assertIsArray($lang);
        self::assertNotEmpty($lang['title'] ?? null);
    }
}
