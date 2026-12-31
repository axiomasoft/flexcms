<?php

declare(strict_types=1);

namespace Flex\CustomFields\Laravel;

use Flex\CustomFields\Internal\CustomFieldsOptions;
use Flex\CustomFields\Internal\FieldMessageRegistry;
use Flex\CustomFields\Internal\OutboxSchemaFacts;
use Flex\CustomFields\Query\Contracts\FieldFilter;
use Flex\CustomFields\Query\Internal\SchemaFieldFilter;
use Flex\CustomFields\Schemas\Contracts\SchemaFacts;
use Flex\CustomFields\Types\Contracts\FieldConversions;
use Flex\CustomFields\Types\Contracts\FieldConverterProvider;
use Flex\CustomFields\Types\Contracts\FieldType;
use Flex\CustomFields\Types\Contracts\FieldTypes;
use Flex\CustomFields\Types\Internal\RegisteredFieldTypes;
use Flex\CustomFields\Values\Contracts\FieldValues;
use Flex\CustomFields\Values\Internal\JsonbFieldValues;
use Flex\Foundation\Messaging\Contracts\MessageContractRegistry;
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
