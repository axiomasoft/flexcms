<?php

declare(strict_types=1);

namespace Tests\Unit\Qa;

use FilesystemIterator;
use FlexQa\Architecture\ReachabilityGraph;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

require_once dirname(__DIR__, 3).'/tools/qa/architecture/ReachabilityGraph.php';

final class ReachabilityGraphTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/flex-reach-'.bin2hex(random_bytes(5));
        $this->write('packages/sample/composer.json', json_encode([
            'name' => 'flexcms/sample',
            'extra' => [
                'laravel' => ['providers' => ['Flex\\Sample\\SampleServiceProvider']],
                'packman' => ['module' => 'Flex\\Sample\\SampleModule'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->write('packages/sample/src/SampleServiceProvider.php', "<?php\nnamespace Flex\\Sample;\nfinal class SampleServiceProvider {}\n");
        $this->write('packages/sample/src/SampleModule.php', "<?php\nnamespace Flex\\Sample;\nfinal class SampleModule {\n    public array \$consumers = ['Flex\\\\Sample\\\\StringConsumer'];\n}\n");
        $this->write('packages/sample/src/StringConsumer.php', "<?php\nnamespace Flex\\Sample;\nfinal class StringConsumer {}\n");
        $this->write('packages/sample/blocks/Hero/Definition.php', "<?php\nreturn ['class' => \\Flex\\Sample\\BlockTarget::class];\n");
        $this->write('packages/sample/src/BlockTarget.php', "<?php\nnamespace Flex\\Sample;\nfinal class BlockTarget {}\n");
        $this->write('packages/sample/src/PublicApi.php', "<?php\nnamespace Flex\\Sample;\nuse Packman\\Attributes\\Api;\n#[Api]\nfinal class PublicApi {}\n");
        $this->write('packages/sample/src/UnusedPublic.php', "<?php\nnamespace Flex\\Sample;\nfinal class UnusedPublic {}\n");
        $this->write('packages/sample/src/Internal/UnusedImpl.php', "<?php\nnamespace Flex\\Sample\\Internal;\nfinal class UnusedImpl implements \\Stringable {\n    public function __toString(): string { return ''; }\n}\n");
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $item) {
                if ($item instanceof SplFileInfo) {
                    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                }
            }
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function test_detects_unreachable_internal_and_classifies_public_api_blocks_and_consumers(): void
    {
        // With exemption off, Internal class implementing Stringable is caught.
        self::assertSame(
            ['Flex\\Sample\\Internal\\UnusedImpl'],
            ReachabilityGraph::unreachableInternal($this->dir, exemptImplements: false),
        );

        // With exemption on, it stays temporarily exempted until CA-06.
        self::assertSame(
            [],
            ReachabilityGraph::unreachableInternal($this->dir, exemptImplements: true),
        );

        $report = ReachabilityGraph::reportUnreachable($this->dir);

        // BlockTarget (blocks/) and StringConsumer (consumers string) MUST be reachable.
        self::assertNotContains('packages/sample/src/BlockTarget.php', $report['files']);
        self::assertNotContains('packages/sample/src/StringConsumer.php', $report['files']);

        // PublicApi (#[Api]) goes into apiSpi bucket, not regular unreachable.
        self::assertSame(1, $report['summary']['apiSpi']['files']);
        self::assertNotContains('packages/sample/src/PublicApi.php', $report['files']);

        // UnusedPublic and UnusedImpl are reported in regular unreachable files + loc.
        self::assertSame([
            'packages/sample/src/Internal/UnusedImpl.php',
            'packages/sample/src/UnusedPublic.php',
        ], $report['files']);
        self::assertSame(2, $report['summary']['files']);
        self::assertSame(8, $report['summary']['loc']);
        self::assertSame(2, $report['packages']['packages/sample']['files']);
    }

    private function write(string $rel, string $content): void
    {
        $path = $this->dir.'/'.$rel;
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $content);
    }
}
