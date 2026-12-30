<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use FlexCMS\Forms\Filament\FormsPanelContribution;
use FlexCMS\Forms\Http\SubmitFormController;
use FlexCMS\Forms\Operations\SubmitFormOperation;
use FlexCMS\Foundation\Modules\Contracts\WithBlocks;
use FlexCMS\Foundation\Modules\Contracts\WithEvents;
use FlexCMS\Foundation\Modules\Contracts\WithOperations;
use FlexCMS\Foundation\Modules\Contracts\WithPermissions;
use FlexCMS\Foundation\Modules\Contracts\WithRoutes;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

final class FormsModule extends ModuleDefinition implements WithBlocks, WithEvents, WithOperations, WithPanels, WithPermissions, WithRoutes, WithSchema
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

    /** @return array{publishes: list<string>} */
    public function events(): array
    {
        return [
            'publishes' => ['forms.submission.received.v1'],
        ];
    }

    /** @return list<class-string> */
    public function panelProviders(): array
    {
        return [
            FormsPanelContribution::class,
        ];
    }
}
