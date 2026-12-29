<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use CoreX\Operations\OperationsServiceProvider;
use CoreX\Scheduler\SchedulerModule;
use CoreX\Scheduler\SchedulerServiceProvider;
use CoreX\Search\Integration\CustomFields\Invalidation\Contracts\FieldSearchSubscriber;
use CoreX\Search\Integration\CustomFields\Laravel\SearchCustomFieldsOptions;
use CoreX\Search\Integration\CustomFields\SearchCustomFieldsServiceProvider;
use CoreX\Search\Integration\Intl\Contracts\LocalizedSearchValues;
use CoreX\Search\Integration\Intl\Contracts\SavedViewLabelReader;
use CoreX\Search\Integration\Intl\Internal\SearchIntlOptions;
use CoreX\Search\Integration\Intl\SearchIntlServiceProvider;
use CoreX\SearchMeilisearch\Contracts\MeilisearchCredentialProvider;
use CoreX\SearchMeilisearch\Enums\MeilisearchAccess;
use CoreX\SearchMeilisearch\Exceptions\InvalidMeilisearchConfiguration;
use CoreX\SearchMeilisearch\SearchMeilisearchServiceProvider;
use CoreX\Tools\Contracts\ToolCatalogue;
use CoreX\Tools\Contracts\ToolInvoker;
use CoreX\Tools\Data\ToolCall;
use CoreX\Tools\ToolsServiceProvider;
use CoreX\Workflow\Contracts\WorkflowBinding;
use CoreX\Workflow\Enums\CaptureStatus;
use CoreX\Workflow\Enums\StartOutcome;
use CoreX\Workflow\WorkflowModule;
use CoreX\Workflow\WorkflowServiceProvider;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;

final class CorePackagesSmokeTest extends TestCase
{
    /** @var list<string> */
    private const array TARGET_CORE_PACKAGES = [
        'core',
        'access',
        'media',
        'custom-fields',
        'intl',
        'search',
        'search-meilisearch',
        'notifications',
        'webhooks',
        'import-export',
        'scheduler',
        'workflow',
        'tenancy',
        'panels',
        'operations',
        'tools',
    ];

    /** @var list<string> */
    private const array EXCLUDED_CRM_PACKAGES = [
        'tasks',
        'tasks-workflow',
        'recurrence',
        'recurring-tasks',
    ];

    public function test_core_topology_contains_target_packages_and_excludes_chat_and_crm(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (self::TARGET_CORE_PACKAGES as $pkg) {
            self::assertFileExists("{$root}/core/{$pkg}/composer.json", "Missing core/{$pkg}/composer.json");
        }
        self::assertDirectoryDoesNotExist("{$root}/core/chat", 'core/chat must be removed after consolidation into products/chat.');

        foreach (self::EXCLUDED_CRM_PACKAGES as $pkg) {
            self::assertDirectoryDoesNotExist("{$root}/core/{$pkg}", "CRM-only package core/{$pkg} must not be absorbed.");
        }
    }

    public function test_core_search_absorbed_custom_fields_and_intl_integrations(): void
    {
        $root = dirname(__DIR__, 3);

        self::assertFileExists($root.'/core/search/config/corex-search-custom-fields.php');
        self::assertFileExists($root.'/core/search/config/corex-search-intl.php');

        self::assertServiceProvider(SearchCustomFieldsServiceProvider::class);
        self::assertTrue(interface_exists(FieldSearchSubscriber::class));
        self::assertServiceProvider(SearchIntlServiceProvider::class);
        self::assertTrue(interface_exists(LocalizedSearchValues::class));
        self::assertTrue(interface_exists(SavedViewLabelReader::class));

        $cfEnabled = SearchCustomFieldsOptions::fromArray(['enabled' => true]);
        self::assertTrue($cfEnabled->enabled);

        $intlDisabled = SearchIntlOptions::fromArray(['enabled' => false]);
        self::assertFalse($intlDisabled->enabled);
    }

    public function test_newly_absorbed_core_packages_autoload_providers_contracts_and_types(): void
    {
        self::assertServiceProvider(OperationsServiceProvider::class);

        self::assertServiceProvider(ToolsServiceProvider::class);
        self::assertTrue(interface_exists(ToolCatalogue::class));
        self::assertTrue(interface_exists(ToolInvoker::class));
        self::assertTrue(class_exists(ToolCall::class));

        self::assertServiceProvider(WorkflowServiceProvider::class);
        self::assertTrue(class_exists(WorkflowModule::class));
        self::assertTrue(interface_exists(WorkflowBinding::class));
        self::assertNotEmpty(CaptureStatus::cases());
        self::assertNotEmpty(StartOutcome::cases());

        self::assertServiceProvider(SchedulerServiceProvider::class);
        self::assertTrue(class_exists(SchedulerModule::class));

        self::assertServiceProvider(SearchMeilisearchServiceProvider::class);
        self::assertTrue(interface_exists(MeilisearchCredentialProvider::class));
        self::assertTrue(class_exists(InvalidMeilisearchConfiguration::class));
        self::assertNotEmpty(MeilisearchAccess::cases());
    }

    /** @param class-string $class */
    private static function assertServiceProvider(string $class): void
    {
        $reflection = new \ReflectionClass($class);
        self::assertTrue($reflection->isSubclassOf(ServiceProvider::class), "{$class} must extend ".ServiceProvider::class.'.');
    }
}
