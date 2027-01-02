<?php

declare(strict_types=1);

namespace Flex\Render\Blocks;

/**
 * What an author declares about a block. Return it from Definition::describe().
 *
 * views/default.blade.php and assets/default.css are found by name. The template data
 * follows from the fields: a required field is always there, any other one may be absent.
 */
final class Block
{
    /** @var array<string, mixed> */
    private array $spec;

    /** @var list<Field> */
    private array $fields = [];

    /** @var array<string, bool> */
    private array $data = [];

    /** @var array<string, mixed> */
    private array $publicData = [];

    private function __construct(string $key)
    {
        $this->spec = ['key' => $key, 'schemaVersion' => 1, 'viewContract' => 1, 'slots' => ['main']];
        $this->variant('default');
    }

    /** @param string $key package.name, for example studio.price-table */
    public static function make(string $key): self
    {
        return new self($key);
    }

    /** Raise the schema for a change of stored fields and the view for a change of template data. */
    public function version(int $schema = 1, int $view = 1): self
    {
        return $this->set(['schemaVersion' => $schema, 'viewContract' => $view]);
    }

    /** A name that an editing client may send in place of the block key. */
    public function schemaRef(string $name): self
    {
        return $this->set(['schemaRef' => $name]);
    }

    /** Page areas that accept the block. */
    public function slots(string ...$slots): self
    {
        return $this->set(['slots' => array_values($slots)]);
    }

    public function fields(Field ...$fields): self
    {
        $seen = [];
        foreach ($fields as $field) {
            if (isset($seen[$field->name])) {
                throw new \InvalidArgumentException("Duplicate block field '{$field->name}'.");
            }
            $seen[$field->name] = true;
        }
        $this->fields = array_values($fields);

        return $this;
    }

    /** Areas inside the block that hold other blocks. */
    public function children(string ...$slots): self
    {
        return $this->set(['childSlots' => array_values($slots)]);
    }

    /**
     * Template data that differs from the fields, such as values added by a presenter.
     *
     * @param  list<string>  $required
     * @param  list<string>  $optional
     */
    public function data(array $required = [], array $optional = []): self
    {
        $this->data = array_fill_keys($required, true) + array_fill_keys($optional, false) + $this->data;

        return $this;
    }

    /**
     * The block shows records of a reader. The template receives each one as $as.
     *
     * @param  class-string  $reader
     * @param  non-empty-list<string>  $required
     * @param  list<string>  $optional
     */
    public function reads(string $reader, string $as, array $required, array $optional = []): self
    {
        $this->publicData = array_replace($this->publicData, [
            'reader' => $reader,
            'entityPrefix' => $as,
            'required' => $required,
            'optional' => $optional,
        ]);

        return $this;
    }

    /** The wrapper groups blocks in the editor. A filled one publishes its children without itself. */
    public function decorative(): self
    {
        $this->publicData['decorative'] = true;

        return $this;
    }

    /** Values that every template of the block, including a theme override, must print. */
    public function mustShow(string ...$names): self
    {
        return $this->set(['requiredSlots' => array_values($names)]);
    }

    /** @param list<string> $css */
    public function variant(string $name, array $css = []): self
    {
        $this->spec['variants'][$name] = ['view' => "views/{$name}.blade.php", 'css' => $css];

        return $this;
    }

    /** Replaces assets/default.css. */
    public function css(string ...$files): self
    {
        return $this->set(['baseCss' => array_values($files)]);
    }

    public function js(string ...$files): self
    {
        return $this->set(['baseJs' => array_values($files)]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $fields = [];
        $data = $this->data;
        foreach ($this->fields as $field) {
            $fields[$field->name] = $field->spec;
            $data += [$field->name => $field->alwaysPresent()];
        }

        return $this->spec + [
            'fields' => $fields,
            'publicData' => $this->publicData + [
                'required' => array_keys($data, true, true),
                'optional' => array_keys($data, false, true),
            ],
        ];
    }

    /** @param array<string, mixed> $values */
    private function set(array $values): self
    {
        $this->spec = array_replace($this->spec, $values);

        return $this;
    }
}
