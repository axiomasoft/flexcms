<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Laravel;

use FlexCMS\CustomFields\Internal\CustomFieldsOptions;
use FlexCMS\CustomFields\Internal\FieldMessageRegistry;
use FlexCMS\CustomFields\Internal\OutboxSchemaFacts;
use FlexCMS\CustomFields\Query\Contracts\FieldFilter;
use FlexCMS\CustomFields\Query\Internal\SchemaFieldFilter;
use FlexCMS\CustomFields\Schemas\Contracts\SchemaFacts;
use FlexCMS\CustomFields\Types\Contracts\FieldConversions;
use FlexCMS\CustomFields\Types\Contracts\FieldConverterProvider;
use FlexCMS\CustomFields\Types\Contracts\FieldType;
use FlexCMS\CustomFields\Types\Contracts\FieldTypes;
use FlexCMS\CustomFields\Types\Internal\RegisteredFieldTypes;
use FlexCMS\CustomFields\Values\Contracts\FieldValues;
use FlexCMS\CustomFields\Values\Internal\JsonbFieldValues;
use FlexCMS\Foundation\Messaging\Contracts\MessageContractRegistry;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Internal]
final class FieldBindingsRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        $app->singleton(CustomFieldsOptions::class, static fn (Application $app): CustomFieldsOptions => CustomFieldsOptions::fromArray((array) $app->make(Repository::class)->get('corex-custom-fields', [])));
        $app->singleton(RegisteredFieldTypes::class, static fn (Application $app): RegisteredFieldTypes => new RegisteredFieldTypes(extensions: $app->tagged(FieldType::class), providers: $app->tagged(FieldConverterProvider::class)));
        $app->alias(RegisteredFieldTypes::class, FieldTypes::class);
        $app->alias(RegisteredFieldTypes::class, FieldConversions::class);
        $app->scoped(FieldValues::class, JsonbFieldValues::class);
        $app->scoped(FieldFilter::class, SchemaFieldFilter::class);
        $app->scoped(SchemaFacts::class, OutboxSchemaFacts::class);
        $app->extend(MessageContractRegistry::class, static fn (MessageContractRegistry $registry): FieldMessageRegistry => new FieldMessageRegistry($registry));
    }

    public function boot(Application $app): void
    {
        $app->make(CustomFieldsOptions::class);
        $app->make(FieldTypes::class);
    }
}
