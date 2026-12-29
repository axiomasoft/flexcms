<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * Thin stateful-extension child model for the in-tests `test.counter` kind,
 * mirroring owned child models: HasChatomKey, $guarded, and casts for the
 * jsonb `data` and the smallint `version`. Its row is keyed by the document
 * node's instance_id and written by PersistExtensionNodeState; an action handler would
 * advance its `data.count` through the action endpoint.
 *
 * A real stateful kind (chatom.poll) ships exactly this shape in its own
 * package; this fixture stands in so core can prove the generic mechanism without
 * a built-in stateful extension.
 *
 * @property string $instance_id
 * @property string $message_id
 * @property string $node_slug
 * @property int $version
 * @property array<string, mixed>|null $data
 * @property string|null $source_type
 * @property string|null $source_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class CounterExtension extends Model
{
    use HasChatomKey;

    /**
     * The fixture child table. A real kind resolves this through its space table
     * map / prefix; the fixture pins one default-space name.
     */
    protected $table = 'chatom_test_counter_extensions';

    protected $guarded = [];

    private ?SchemaSpace $schemaSpace = null;

    public static function forSpace(SchemaSpace $space): static
    {
        $model = new self;
        $model->schemaSpace = $space;
        $model->setConnection($space->connection);
        $model->setTable($space->table('test_counter_extensions'));
        $model->setIncrementing($space->idStrategy->value === 'bigint');
        $model->setKeyType($model->getIncrementing() ? 'int' : 'string');

        return $model;
    }

    public function newInstance($attributes = [], $exists = false): static
    {
        $model = parent::newInstance($attributes, $exists);
        $model->schemaSpace = $this->schemaSpace;
        $model->setKeyType($this->getKeyType());
        $model->setIncrementing($this->getIncrementing());

        return $model;
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->schemaSpace?->idStrategy->value ?? resolve(IdStrategySettings::class)->default->value;
    }

    public function getTable(): string
    {
        return $this->table ?? 'chatom_test_counter_extensions';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'data' => 'array',
        ];
    }
}
