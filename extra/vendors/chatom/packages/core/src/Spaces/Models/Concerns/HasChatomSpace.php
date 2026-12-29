<?php

declare(strict_types=1);

namespace Chatom\Spaces\Models\Concerns;

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use UnexpectedValueException;

/**
 * Makes a concrete per-space model space-aware.
 *
 * A default-space model (Chatom\Models\*) resolves its table through
 * Support\Config (the shared chatom_* schema) and its key strategy through the
 * global chatom.ids.default. That is correct for the shipped messenger, but a
 * PREFIXED space (e.g. crm_chat_*) needs CONCRETE per-space models so a queued
 * job / broadcast / Scout rehydrate to the right table — not a runtime $table
 * footgun.
 *
 * A consumer model opts in by declaring the space and entity it belongs to:
 *
 *     final class DemoMessage extends Chatom\Messages\Models\Message
 *     {
 *         use HasChatomSpace;
 *
 *         protected string $chatomSpace = 'demo';
 *         protected string $chatomEntity = 'messages';
 *     }
 *
 * Then getTable() resolves to app(SpaceRegistry)->get('demo')->table('messages')
 * (e.g. demo_chat_messages) and the key strategy comes from the same space via
 * idStrategyKey(), overriding HasChatomKey's global default. Base models do NOT
 * use this concern, so their behaviour — and the Unit 4 tests — are untouched.
 *
 * The host model already declares $chatomEntity; this concern reads it. When a
 * space is not declared (empty string) the concern is inert and behaviour falls
 * back to the inherited default-space resolution.
 *
 * @mixin Model
 *
 * @property string $chatomSpace
 * @property string $chatomEntity
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
trait HasChatomSpace
{
    /**
     * Resolve the physical table from the space's table map  instead of the
     * shared default-space config. Falls back to the parent resolution when no
     * space is declared.
     */
    public function getTable(): string
    {
        if ($this->chatomSpaceName() === '') {
            return parent::getTable();
        }

        return $this->chatomSpace()->table($this->chatomEntityKey());
    }

    /** Route the model's queries to the same connection as its space table. */
    public function getConnectionName(): ?string
    {
        if ($this->chatomSpaceName() === '') {
            return parent::getConnectionName();
        }

        return $this->chatomSpace()->connectionName();
    }

    /**
     * Resolve the key strategy from the declared space  so the per-space
     * model uses the space's uuid7|ulid|bigint, not the global default. Falls
     * back to the parent (global) strategy when no space is declared.
     */
    protected function chatomIdStrategyKey(): string
    {
        if ($this->chatomSpaceName() === '') {
            return parent::chatomIdStrategyKey();
        }

        return $this->chatomSpace()->idStrategyKey();
    }

    /**
     * The resolved Space value object for this model's declared space.
     */
    protected function chatomSpace(): Space
    {
        return resolve(SpaceRegistry::class)->get($this->chatomSpaceName());
    }

    /**
     * The declared space name, or an empty string when none is set (concern is
     * inert).
     */
    protected function chatomSpaceName(): string
    {
        return self::declaredSpaceName($this);
    }

    /**
     * The base entity key this model maps to (channels|members|messages|
     * reactions|pins|mentions), used to look up the space table.
     */
    protected function chatomEntityKey(): string
    {
        return self::declaredEntityKey($this);
    }

    private static function declaredSpaceName(object $model): string
    {
        if (! property_exists($model, 'chatomSpace')) {
            return '';
        }
        $value = $model->chatomSpace;

        if (! is_string($value)) {
            throw new UnexpectedValueException('Declared chatom model property must be a string.');
        }

        return $value;
    }

    private static function declaredEntityKey(object $model): string
    {
        if (! property_exists($model, 'chatomEntity')) {
            return '';
        }
        $value = $model->chatomEntity;

        if (! is_string($value)) {
            throw new UnexpectedValueException('Declared chatom model property must be a string.');
        }

        return $value;
    }
}
