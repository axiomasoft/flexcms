<?php

declare(strict_types=1);

namespace Tests\Arch;

use Flex\Access\Contracts\AccessChecker;
use Flex\Chat\ChatManager;
use Flex\Content\Editing\MediaPickerController;
use Flex\Content\ImportRevision;
use Flex\Content\Internal\ContentAuthorizer;
use Flex\Content\SaveDraft;
use Flex\Content\SavePageSeo;
use Flex\Content\SealRevision;
use Flex\Forms\Inbox;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Media\Delivery\MediaController;
use Flex\Operations\Invocation\LocalOperationExecutor;
use Flex\Publication\Internal\PublicationAuthorizer;
use Flex\Seo\Operations\UpdateSeoMetaOperation;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionNamedType;
use SplFileInfo;

/**
 * R-19 guard: ensures permission checks can never silently skip themselves because of
 * an optional AccessChecker or nullable Principal parameter.
 */
final class AuthorizationStrictnessArchTest extends TestCase
{
    public function test_no_instanceof_access_checker_remains_in_production_sources(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];

        foreach (['core', 'packages'] as $dir) {
            $base = $root.'/'.$dir;
            if (! is_dir($base)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base));
            foreach ($it as $file) {
                if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $path = $file->getPathname();
                if (str_contains($path, '/tests/')) {
                    continue;
                }
                $contents = (string) file_get_contents($path);
                if (str_contains($contents, 'instanceof AccessChecker')) {
                    $violations[] = substr($path, strlen($root) + 1);
                }
            }
        }

        self::assertSame([], $violations, 'Forbidden optional `instanceof AccessChecker` found in: '.implode(', ', $violations));
    }

    public function test_authorization_services_require_non_nullable_access_checker_and_principal(): void
    {
        $constructors = [
            [ContentAuthorizer::class, 'accessChecker'],
            [PublicationAuthorizer::class, 'accessChecker'],
            [UpdateSeoMetaOperation::class, 'accessChecker'],
            [ChatManager::class, 'accessChecker'],
            [MediaPickerController::class, 'accessChecker'],
            [Inbox::class, 'accessChecker'],
            [MediaController::class, 'accessChecker'],
            [LocalOperationExecutor::class, 'accessChecker'],
        ];

        foreach ($constructors as [$class, $paramName]) {
            $ref = new ReflectionMethod($class, '__construct');
            $param = $this->findParam($ref, $paramName);
            self::assertNotNull($param, "{$class}::__construct() missing \${$paramName}.");
            $type = $param->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type, "{$class}::__construct(\${$paramName}) must be strictly typed.");
            self::assertSame(AccessChecker::class, $type->getName(), "{$class}::__construct(\${$paramName}) must accept AccessChecker.");
            self::assertFalse($type->allowsNull(), "{$class}::__construct(\${$paramName}) must NOT be nullable.");
            self::assertFalse($param->isOptional(), "{$class}::__construct(\${$paramName}) must be required.");
        }

        $methods = [
            [SaveDraft::class, 'handle', 'viewer'],
            [SavePageSeo::class, 'handle', 'viewer'],
            [ImportRevision::class, 'handle', 'actor'],
            [SealRevision::class, 'handle', 'viewer'],
            [ContentAuthorizer::class, 'assertAllowed', 'viewer'],
            [PublicationAuthorizer::class, 'assertAllowed', 'viewer'],
            [UpdateSeoMetaOperation::class, 'handle', 'actor'],
            [ChatManager::class, 'openThread', 'principal'],
            [ChatManager::class, 'openSupportThread', 'principal'],
            [ChatManager::class, 'findThread', 'principal'],
            [ChatManager::class, 'listThreads', 'principal'],
            [ChatManager::class, 'sendMessage', 'principal'],
            [ChatManager::class, 'history', 'principal'],
        ];

        foreach ($methods as [$class, $method, $paramName]) {
            $ref = new ReflectionMethod($class, $method);
            $param = $this->findParam($ref, $paramName);
            self::assertNotNull($param, "{$class}::{$method}() missing \${$paramName}.");
            $type = $param->getType();
            self::assertInstanceOf(ReflectionNamedType::class, $type, "{$class}::{$method}(\${$paramName}) must be strictly typed.");
            self::assertSame(Principal::class, $type->getName(), "{$class}::{$method}(\${$paramName}) must accept Principal.");
            self::assertFalse($type->allowsNull(), "{$class}::{$method}(\${$paramName}) must NOT be nullable.");
            self::assertFalse($param->isOptional(), "{$class}::{$method}(\${$paramName}) must be required.");
        }
    }

    private function findParam(ReflectionMethod $method, string $name): ?\ReflectionParameter
    {
        foreach ($method->getParameters() as $param) {
            if ($param->getName() === $name) {
                return $param;
            }
        }

        return null;
    }
}
