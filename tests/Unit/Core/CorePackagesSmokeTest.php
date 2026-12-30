<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use FlexCMS\Kernel\Database\TenantSqlTransaction;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Operations\OperationsServiceProvider;
use FlexCMS\Outbox\Classic\ClassicOutboxDispatcher;
use FlexCMS\Outbox\Classic\ClassicOutboxDriver;
use FlexCMS\Outbox\Consumer\FencedConsumer;
use FlexCMS\Outbox\Intent\IntentWorker;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCMS\Outbox\Writer\PartitionedPgOutboxDriver;
use FlexCMS\Scheduler\SchedulerModule;
use FlexCMS\Scheduler\SchedulerServiceProvider;
use FlexCMS\Sdk\Hierarchy\LtreePathCodec;
use FlexCMS\Sdk\ModuleContract;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Search\Integration\CustomFields\Invalidation\Contracts\FieldSearchSubscriber;
use FlexCMS\Search\Integration\CustomFields\Laravel\SearchCustomFieldsOptions;
use FlexCMS\Search\Integration\CustomFields\SearchCustomFieldsServiceProvider;
use FlexCMS\Search\Integration\Intl\Contracts\LocalizedSearchValues;
use FlexCMS\Search\Integration\Intl\Contracts\SavedViewLabelReader;
use FlexCMS\Search\Integration\Intl\Internal\SearchIntlOptions;
use FlexCMS\Search\Integration\Intl\SearchIntlServiceProvider;
use FlexCMS\SearchMeilisearch\Contracts\MeilisearchCredentialProvider;
use FlexCMS\SearchMeilisearch\Enums\MeilisearchAccess;
use FlexCMS\SearchMeilisearch\Exceptions\InvalidMeilisearchConfiguration;
use FlexCMS\SearchMeilisearch\SearchMeilisearchServiceProvider;
use FlexCMS\Testing\GuardedPostgresProvisioner;
use FlexCMS\Tools\Contracts\ToolCatalogue;
use FlexCMS\Tools\Contracts\ToolInvoker;
use FlexCMS\Tools\Data\ToolCall;
use FlexCMS\Tools\ToolsServiceProvider;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Server\WireCommandStore;
use FlexCMS\Workflow\Contracts\WorkflowBinding;
use FlexCMS\Workflow\Enums\CaptureStatus;
use FlexCMS\Workflow\Enums\StartOutcome;
use FlexCMS\Workflow\WorkflowModule;
use FlexCMS\Workflow\WorkflowServiceProvider;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;

final class CorePackagesSmokeTest extends TestCase
{
    /** @var list<string> */
    private const array TARGET_CORE_PACKAGES = [
        'foundation',
        'sdk',
        'kernel',
        'access',
        'dam',
        'custom-fields',
        'intl',
        'search',
        'search-meilisearch',
        'notifications',
        'webhooks',
        'import-export',
        'scheduler',
        'schema',
        'workflow',
        'tenancy',
        'panels',
        'operations',
        'outbox',
        'tools',
        'testing',
        'wire',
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

        self::assertTrue(interface_exists(ModuleContract::class));
        self::assertTrue(class_exists(LtreePathCodec::class));
        self::assertTrue(class_exists(OperationContext::class));
        self::assertTrue(class_exists(JcsCanonicalizer::class));
        self::assertTrue(class_exists(TenantSqlTransaction::class));
        self::assertTrue(class_exists(GuardedPostgresProvisioner::class));
        self::assertTrue(class_exists(WireCommandStore::class));
        self::assertTrue(class_exists(WireClient::class));
        self::assertTrue(class_exists(ClassicOutboxDriver::class));
        self::assertTrue(class_exists(ClassicOutboxDispatcher::class));
        self::assertTrue(class_exists(OutboxWriter::class));
        self::assertTrue(class_exists(PartitionedPgOutboxDriver::class));
        self::assertTrue(class_exists(IntentWorker::class));
        self::assertTrue(class_exists(FencedConsumer::class));

        $root = dirname(__DIR__, 3);
        self::assertFileDoesNotExist($root.'/core/wire/src/Server/PgServerVersion.php');
        self::assertFileDoesNotExist($root.'/core/testing/src/Verticals/VerticalComplianceSuite.php');
        self::assertFileDoesNotExist($root.'/core/testing/src/LaravelDestructiveGuard.php');
        self::assertFileDoesNotExist($root.'/core/testing/src/PostgresAdmin.php');
        self::assertFileDoesNotExist($root.'/core/testing/src/ServiceComponentTestCase.php');
    }

    /** @param class-string $class */
    private static function assertServiceProvider(string $class): void
    {
        $reflection = new \ReflectionClass($class);
        self::assertTrue($reflection->isSubclassOf(ServiceProvider::class), "{$class} must extend ".ServiceProvider::class.'.');
    }
}
