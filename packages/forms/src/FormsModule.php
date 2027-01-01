<?php

declare(strict_types=1);

namespace Flex\Forms;

use Flex\Forms\Events\DeliverFormSubmissionConsumer;
use Flex\Forms\Filament\FormsPanelContribution;
use Flex\Forms\Http\SubmitFormController;
use Flex\Forms\Operations\SubmitFormOperation;
use Flex\Foundation\Modules\Contracts\WithBlocks;
use Flex\Foundation\Modules\Contracts\WithEvents;
use Flex\Foundation\Modules\Contracts\WithOperations;
use Flex\Foundation\Modules\Contracts\WithPanelContributions;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Foundation\Modules\Contracts\WithRoutes;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class FormsModule extends ModuleDefinition implements WithBlocks, WithEvents, WithOperations, WithPanelContributions, WithPermissions, WithRoutes, WithSchema
{
    use OwnsSchema;

    public const string PACKAGE = 'flexcms/forms';

    public const string PREFIX = 'frm';

    public const string SET_ID = 'flexcms/forms:tenant';

    public const string ENTITY_FORM = 'frm.form';

    public const string ENTITY_SUBMISSION = 'frm.submission';

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make(self::PACKAGE)
            ->title('Обратная связь')
            ->description('Компактный модуль форм поверх core/operations, notifications, webhooks и scheduler')
            ->tablePrefix($this->tablePrefix())
            ->components([Blocks\Contact\Definition::class]);
    }

    public function tablePrefix(): string
    {
        return self::PREFIX;
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SchemaSets::class];
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return [
            'forms.read',
            'forms.manage',
            'submissions.read',
            'submissions.delete',
        ];
    }

    /** @return list<array{key: string, definition: class-string, variants: list<string>}> */
    public function blocks(): array
    {
        return [
            [
                'key' => 'forms.contact',
                'definition' => Blocks\Contact\Definition::class,
                'variants' => ['default'],
            ],
        ];
    }

    /** @return list<array{operationId: string, handler: class-string, mcpExposure: bool}> */
    public function operations(): array
    {
        return [
            [
                'operationId' => SubmitFormOperation::OPERATION_ID,
                'handler' => SubmitFormOperation::class,
                'mcpExposure' => false,
            ],
        ];
    }

    /** @return list<array{method: string, uri: string, action: class-string, name: string}> */
    public function routes(): array
    {
        return [
            [
                'method' => 'POST',
                'uri' => '/api/v1/forms/submit',
                'action' => SubmitFormController::class,
                'name' => 'forms.api.submit',
            ],
        ];
    }

    /**
     * @return array{
     *     publishes: list<string>,
     *     consumers: list<array{event: string, version: int, handler: class-string, consumer: string}>,
     * }
     */
    public function events(): array
    {
        return [
            'publishes' => ['forms.submission.received.v1'],
            'consumers' => [
                [
                    'event' => SubmitFormOperation::EVENT_SUBMISSION_RECEIVED,
                    'version' => SubmitFormOperation::EVENT_VERSION,
                    'handler' => DeliverFormSubmissionConsumer::class,
                    'consumer' => DeliverFormSubmissionConsumer::CONSUMER_NAME,
                ],
            ],
        ];
    }

    /** @return list<class-string> */
    public function panelContributions(): array
    {
        return [
            FormsPanelContribution::class,
        ];
    }
}
