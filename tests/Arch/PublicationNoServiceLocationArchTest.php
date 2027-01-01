<?php

declare(strict_types=1);

namespace Tests\Arch;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Publication\Internal\ReleaseStore;
use Flex\Publication\Queries\ResolvePage;
use Flex\Render\Data\BlockRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use SplFileInfo;

final class PublicationNoServiceLocationArchTest extends TestCase
{
    public function test_publication_and_render_src_have_zero_function_exists_app_calls(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];

        foreach ([
            $root.'/packages/publication/src',
            $root.'/packages/render/src',
        ] as $dir) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match('/function_exists\s*\(\s*[\'"]app[\'"]\s*\)/', $contents) === 1) {
                    $violations[] = str_replace($root.'/', '', $file->getPathname());
                }
            }
        }

        self::assertSame([], $violations, "Found forbidden function_exists('app') service location in:\n".implode("\n", $violations));
    }

    public function test_resolve_page_requires_document_repository_and_block_registry_without_revision_loader(): void
    {
        $ctor = (new ReflectionClass(ResolvePage::class))->getConstructor();
        self::assertNotNull($ctor);

        $params = [];
        foreach ($ctor->getParameters() as $param) {
            $params[$param->getName()] = $param;
        }

        self::assertArrayNotHasKey('revisionLoader', $params);

        foreach ([
            'documentRows' => DocumentRepository::class,
            'registry' => BlockRegistry::class,
        ] as $name => $expectedType) {
            self::assertArrayHasKey($name, $params);
            self::assertFalse($params[$name]->isOptional(), "ResolvePage::__construct param \${$name} must be required.");
            $type = $params[$name]->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type);
            self::assertFalse($type->allowsNull(), "ResolvePage::__construct param \${$name} must be non-nullable.");
            self::assertSame($expectedType, $type->getName());
        }
    }

    public function test_release_store_has_zero_app_service_location(): void
    {
        $file = (new ReflectionClass(ReleaseStore::class))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertDoesNotMatchRegularExpression('/\bapp\s*\(/', $source);
    }
}
