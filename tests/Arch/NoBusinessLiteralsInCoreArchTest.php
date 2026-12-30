<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

final class NoBusinessLiteralsInCoreArchTest extends TestCase
{
    /** @var list<string> */
    private const array FORBIDDEN_PATTERNS = [
        '/\\bFlexChassis\\\\/i',
        '/\\bFlexCrm\\\\/i',
        '/\\bflexcrm\\//i',
        '/\\bcrm_(?:deal|lead|contact|pipeline|invoice|account|company|task)s?\\b/i',
        '/\\bCore'.'X\\\\/',
    ];

    public function test_core_sources_contain_zero_crm_business_literals_or_retired_namespaces(): void
    {
        $root = dirname(__DIR__, 2);
        $coreDirs = glob($root.'/core/*/src', GLOB_ONLYDIR);
        self::assertIsArray($coreDirs);
        self::assertNotEmpty($coreDirs);

        $violations = [];
        $scanned = 0;

        foreach ($coreDirs as $src) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $scanned++;
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $content = (string) file_get_contents($file->getPathname());
                array_push($violations, ...self::scan($content, $rel));
            }
        }

        self::assertGreaterThan(50, $scanned);
        self::assertSame([], $violations, 'core/*/src must not contain FlexCRM business literals or legacy Core'.'X\\ references.');
    }

    public function test_detector_flags_crm_literals_and_retired_namespaces(): void
    {
        self::assertNotEmpty(self::scan("<?php\nuse FlexChassis\\Kernel\\Json\\JcsCanonicalizer;\n", 'synthetic.php'));
        self::assertNotEmpty(self::scan("<?php\nuse FlexCrm\\Deals\\Deal;\n", 'synthetic.php'));
        self::assertNotEmpty(self::scan("<?php\n\$t = 'crm_deal';\n", 'synthetic.php'));
        self::assertNotEmpty(self::scan("<?php\n\$p = 'flexcrm/crm-sdk';\n", 'synthetic.php'));
        self::assertNotEmpty(self::scan("<?php\nuse Core".'X'."\\Context\\ExecutionContext;\n", 'synthetic.php'));
        self::assertSame([], self::scan("<?php\nuse FlexCMS\\Foundation\\Context\\ExecutionContext;\n", 'synthetic.php'));
    }

    /** @return list<string> */
    private static function scan(string $content, string $label): array
    {
        $violations = [];
        foreach (self::FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $content, $matches) === 1) {
                $violations[] = "{$label} matched forbidden literal '{$matches[0]}'";
            }
        }

        return $violations;
    }
}
