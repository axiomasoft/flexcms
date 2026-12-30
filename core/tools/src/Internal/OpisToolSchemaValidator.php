<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Internal;

use FlexCMS\Operations\Validation\Data\JsonObject;
use FlexCMS\Operations\Validation\Data\JsonValue;
use FlexCMS\Operations\Validation\Data\SchemaHandle;
use FlexCMS\Operations\Validation\Data\SchemaValidation;
use FlexCMS\Operations\Validation\Laravel\JsonCanonical;
use FlexCMS\Operations\Validation\Laravel\SchemaBudget;
use FlexCMS\Operations\Validation\Laravel\SchemaProfile;
use InvalidArgumentException;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use Packman\Attributes\Internal;

/** Qualified Opis adapter for offline tool-schema/1 validation. */
#[Internal]
final readonly class OpisToolSchemaValidator
{
    private ?Validator $validator;

    public function __construct()
    {
        // Load the parser and its vocabularies during worker startup, before the request deadline.
        $this->validator = self::isAvailable() ? new Validator(max_errors: SchemaProfile::MAX_ERRORS, stop_at_first_error: false) : null;
    }

    public static function isAvailable(): bool
    {
        return class_exists(Validator::class);
    }

    public function admit(JsonObject $schema, string $profile): SchemaHandle
    {
        if ($profile !== SchemaProfile::TOOL_SCHEMA_V1) {
            throw new InvalidArgumentException('Unsupported schema profile: '.$profile);
        }

        if ($this->validator === null) {
            throw ToolSchemaFailure::unavailable();
        }

        $decoded = JsonCanonical::decode($schema->canonicalJson);

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Tool schema root must be an object.');
        }

        $resources = SchemaBudget::admit(schema: $decoded, rawJson: $schema->canonicalJson);
        $digest = hash('sha256', $schema->canonicalJson.'|'.$profile);

        return new SchemaHandle(
            digest: $digest,
            profile: $profile,
            localResources: $resources,
        );
    }

    public function validate(SchemaHandle $schema, JsonValue $value): SchemaValidation
    {
        if ($this->validator === null) {
            throw ToolSchemaFailure::unavailable();
        }

        $decoded = JsonCanonical::decode($value->canonicalJson);
        SchemaBudget::assertPayload(rawJson: $value->canonicalJson, decoded: $decoded);

        $rootSchema = json_decode(
            $schema->localResources['#'] ?? throw new InvalidArgumentException('Missing admitted schema root.'),
            false,
            512,
            JSON_THROW_ON_ERROR,
        );

        if (! is_object($rootSchema) && ! is_bool($rootSchema) && ! is_string($rootSchema)) {
            throw new InvalidArgumentException('Invalid admitted schema root.');
        }

        $result = $this->validator->validate(json_decode($value->canonicalJson, false, 512, JSON_THROW_ON_ERROR), $rootSchema);

        if ($result->isValid()) {
            return new SchemaValidation(valid: true, errors: []);
        }

        return new SchemaValidation(
            valid: false,
            errors: self::collectErrors($result->error()),
        );
    }

    /**
     * @return list<array{code: string, pointer: string}>
     */
    private static function collectErrors(?ValidationError $error): array
    {
        if ($error === null) {
            return [];
        }

        $errors = [];
        /** @var list<ValidationError> $queue */
        $queue = [$error];

        while ($queue !== [] && count($errors) < SchemaProfile::MAX_ERRORS) {
            $current = array_shift($queue);
            $children = $current->subErrors();

            if ($children === []) {
                // Opis wraps the same violation differently across minor/patch releases.
                $code = $current->keyword();
                $path = self::pointer(array_values($current->data()->fullPath()));

                if ($code !== '' && ! self::isDeclaredPropertyEcho($current)) {
                    $errors[$path."\0".$code] = ['code' => $code, 'pointer' => $path];
                }

                continue;
            }

            foreach ($children as $subError) {
                if (! $subError instanceof ValidationError) {
                    throw new InvalidArgumentException('Invalid schema validation suberror.');
                }
                $queue[] = $subError;
            }
        }

        ksort($errors, SORT_STRING);

        return array_values($errors);
    }

    private static function isDeclaredPropertyEcho(ValidationError $error): bool
    {
        if ($error->keyword() !== 'additionalProperties') {
            return false;
        }

        $schema = $error->schema()->info()->data();
        $reported = $error->args()['properties'] ?? null;
        $declared = is_object($schema) ? ($schema->properties ?? null) : null;

        // Older Opis releases can mark a failed declared property as also unchecked.
        return is_object($schema) && ($schema->additionalProperties ?? null) === false
            && is_object($declared) && is_array($reported) && $reported !== []
            && array_all($reported, static fn (mixed $name): bool => is_string($name) && property_exists($declared, $name));
    }

    /**
     * @param  list<int|string>  $segments
     */
    private static function pointer(array $segments): string
    {
        if ($segments === []) {
            return '';
        }

        $parts = array_map(static fn (int|string $segment): string => str_replace('~', '~0', str_replace('/', '~1', (string) $segment)), $segments);

        return '/'.implode('/', $parts);
    }
}
