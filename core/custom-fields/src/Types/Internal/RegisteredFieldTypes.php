<?php

declare(strict_types=1);

namespace Flex\CustomFields\Types\Internal;

use Flex\CustomFields\Errors\Enums\CustomFieldsErrorCode;
use Flex\CustomFields\Errors\Exceptions\FieldFailure;
use Flex\CustomFields\Schemas\Data\FieldDefinition;
use Flex\CustomFields\Types\Contracts\FieldConversions;
use Flex\CustomFields\Types\Contracts\FieldConverterProvider;
use Flex\CustomFields\Types\Contracts\FieldType;
use Flex\CustomFields\Types\Contracts\FieldTypes;
use Flex\CustomFields\Types\Contracts\FieldValueConverter;
use Flex\CustomFields\Types\Data\FieldInput;
use Flex\CustomFields\Types\Data\FieldTypeId;
use Flex\Foundation\Data\Data\JsonDocument;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class RegisteredFieldTypes implements FieldConversions, FieldTypes
{
    /** @var array<string,FieldType> */
    private array $types;

    /** @var array<string,FieldValueConverter> */
    private array $converters;

    /**
     * @param  iterable<mixed>  $extensions
     * @param  iterable<mixed>  $providers
     */
    public function __construct(iterable $extensions, iterable $providers)
    {
        $types = [];
        $codecs = [];
        foreach (BuiltinFieldType::IDS as $id) {
            $codecs[$id.'@1'] = true;
            $types[$id.'@1'] = new BuiltinFieldType(new FieldTypeId($id));
        }
        foreach ($extensions as $type) {
            if (! $type instanceof FieldType) {
                throw new InvalidArgumentException('Invalid tagged field type.');
            }
            $id = $type->id()->value;
            $descriptor = $type->definition();
            $key = $id.'@'.$descriptor->codecVersion;
            $codecKey = $descriptor->codecId.'@'.$descriptor->codecVersion;

            if (! str_contains($id, '.') || isset($types[$key])) {
                throw new InvalidArgumentException('Duplicate or unqualified field type.');
            }

            if (isset($codecs[$codecKey])) {
                throw new InvalidArgumentException('Duplicate field codec identity.');
            }
            $codecs[$codecKey] = true;
            $types[$key] = $type;
        }
        $this->types = $types;
        $converters = [];
        foreach ($providers as $provider) {
            if (! $provider instanceof FieldConverterProvider) {
                throw new InvalidArgumentException('Invalid tagged field converter.');
            }
            $key = $provider->id().'@'.$provider->version();

            if ($provider->id() === '' || $provider->version() < 1 || isset($converters[$key])) {
                throw new InvalidArgumentException('Invalid or duplicate field converter.');
            }
            $converters[$key] = $provider->converter();
        }
        $this->converters = $converters;
    }

    public function resolve(FieldTypeId $type, int $version): FieldType
    {
        return $this->types[$type->value.'@'.$version] ?? throw new FieldFailure(CustomFieldsErrorCode::FieldTypeUnavailable);
    }

    public function converter(string $id, int $version): FieldValueConverter
    {
        return $this->converters[$id.'@'.$version] ?? throw new FieldFailure(CustomFieldsErrorCode::FieldTypeUnavailable);
    }

    public function convert(JsonDocument $document, FieldDefinition $from, FieldDefinition $to, ?string $converterId, ?int $converterVersion): JsonDocument
    {
        $source = $this->resolve(type: $from->type, version: $from->codecVersion);
        $target = $this->resolve(type: $to->type, version: $to->codecVersion);
        $value = $source->definition()->codec->decode($document);

        if ($converterId !== null && $converterVersion !== null) {
            $value = $this->converter(id: $converterId, version: $converterVersion)->convert(value: $value, from: $from, to: $to);
        } elseif ($from->type->value !== $to->type->value || $from->codecVersion !== $to->codecVersion) {
            throw new InvalidArgumentException('A versioned field converter is required.');
        }

        return $target->definition()->codec->encode($target->normalize(input: new FieldInput($value->document), field: $to));
    }
}
