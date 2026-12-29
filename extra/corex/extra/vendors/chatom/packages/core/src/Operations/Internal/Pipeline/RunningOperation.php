<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;
use ReflectionClass;
use SplObjectStorage;
use UnitEnum;

/**
 * The runner's own context object: the OperationContext stages see, plus the bookkeeping only the runner
 * calls (enter/finish). One instance per run; never shared, never bound in the container.
 */
#[Internal]
final class RunningOperation implements OperationContext
{
    private Phase $phase = Phase::Prepare;

    private string $stage = '-';

    private ?string $recordOwner = null;

    private object $command;

    /** @var array<class-string, object> */
    private array $facts = [];

    /**
     * Each fact's identity when it was put, like the command's baseline: the blackboard is write-once, and a later
     * stage may not retarget a fact in place either (a tag of a resolved taxonomy, the row a Persist stage wrote).
     *
     * @var array<class-string, array<string, string|int|null>>
     */
    private array $factBaselines = [];

    /** @var array<class-string, true> */
    private array $immutableFacts = [];

    /** @var array<string, mixed> */
    private array $validatedFingerprints = [];

    private bool $changed = true;

    private readonly int $started;

    private ?int $duration = null;

    private bool $finished = false;

    private bool $mayReplace = true;

    /**
     * The command's identity as plain values, taken when the command is set: a stage that alters the command's
     * objects in place (an actor's or a model's key) changes no reference replaceCommand() could compare.
     *
     * @var array<string, string|int|null>
     */
    private array $baseline;

    public function __construct(private readonly OperationStart $start, private readonly ?string $tenant = null)
    {
        $this->started = hrtime(true);
        $this->command = $start->command;
        $this->baseline = $this->identityOf($start->command);

        foreach ($start->facts as $fact) {
            $this->put($fact);
        }
    }

    public function operation(): string
    {
        return $this->start->operation;
    }

    public function operationId(): string
    {
        return $this->start->operationId;
    }

    public function space(): SpaceId
    {
        return $this->start->space;
    }

    public function connection(): string
    {
        return $this->start->connection;
    }

    public function actor(): ActorRef
    {
        return $this->start->actor;
    }

    public function origin(): ActorKind
    {
        return $this->start->origin;
    }

    public function channelType(): ?string
    {
        return $this->start->channelType;
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return $this->start->capabilities;
    }

    public function phase(): Phase
    {
        return $this->phase;
    }

    public function command(): object
    {
        return $this->command;
    }

    public function replaceCommand(object $command): void
    {
        if ($this->finished || ! $this->phase->mayReplaceCommand()) {
            throw $this->violation("replaced the command in phase [{$this->phase->value}]; only prepare and validate may");
        }

        if (! $this->mayReplace) {
            throw $this->violation('PIPELINE_IDENTITY_CHANGED replaced the command of a plugin operation; only the owning plugin may');
        }

        if ($command::class !== $this->command::class) {
            throw $this->violation('replaced the command with a '.get_debug_type($command).'; expected '.$this->command::class);
        }

        $identity = $this->identityOf($command);

        // Compared with the baseline, not the current command: one altered in place and passed back is no reference.
        if ($command instanceof OperationCommand) {
            if ($identity['@space'] !== $this->baseline['@space']) {
                throw $this->violation('PIPELINE_IDENTITY_CHANGED changed the target space of the operation');
            }

            $changed = $this->changedKeys($this->baseline, $identity);

            if ($changed !== []) {
                throw $this->violation('PIPELINE_IDENTITY_CHANGED changed the identity of the command ['.implode(', ', $changed).']');
            }
        }

        $this->command = $command;
        $this->baseline = $identity;
    }

    /**
     * @internal runner bookkeeping, after every stage: the command still has the identity it was set with, so a stage
     * that mutated an actor or a target model in place is refused before any later stage acts on it.
     */
    public function assertIdentityIntact(): void
    {
        $changed = $this->changedKeys($this->baseline, $this->identityOf($this->command));

        if ($changed !== []) {
            throw $this->violation('PIPELINE_IDENTITY_CHANGED altered the identity of the command in place ['.implode(', ', $changed).']');
        }

        foreach ($this->facts as $class => $fact) {
            if (isset($this->immutableFacts[$class])) {
                continue;
            }

            $changed = $this->changedKeys($this->factBaselines[$class] ?? [], $this->identityOf($fact));

            if ($changed !== []) {
                throw $this->violation('PIPELINE_IDENTITY_CHANGED altered the fact ['.$class.'] in place ['.implode(', ', $changed).']');
            }
        }
    }

    public function put(object $fact): void
    {
        if (isset($this->facts[$fact::class])) {
            throw $this->violation('overwrote the fact ['.$fact::class.']');
        }

        $this->facts[$fact::class] = $fact;
        $mutable = false;
        $baseline = $this->identityOf($fact, $mutable);
        $this->factBaselines[$fact::class] = $baseline;

        if (! $mutable && $baseline === []) {
            $this->immutableFacts[$fact::class] = true;
        }
    }

    /** @internal */
    public function alreadyValidated(string $key, mixed $fingerprint): bool
    {
        return array_key_exists($key, $this->validatedFingerprints) && $this->validatedFingerprints[$key] === $fingerprint;
    }

    /** @internal */
    public function markValidated(string $key, mixed $fingerprint): void
    {
        $this->validatedFingerprints[$key] = $fingerprint;
    }

    public function get(string $fact): object
    {
        $value = $this->facts[$fact] ?? throw $this->violation("read the absent fact [{$fact}]");
        assert($value instanceof $fact);

        return $value;
    }

    public function has(string $fact): bool
    {
        return isset($this->facts[$fact]);
    }

    public function markUnchanged(): void
    {
        if ($this->finished) {
            throw $this->violation('marked a completed operation unchanged');
        }

        if ($this->phase !== Phase::Persist) {
            throw $this->violation("marked the operation unchanged in phase [{$this->phase->value}]; only persist may");
        }

        $this->changed = false;
    }

    public function changed(): bool
    {
        return $this->changed;
    }

    /** @return array<class-string, object> the blackboard, for the operation result */
    public function facts(): array
    {
        return $this->facts;
    }

    /** @internal runner bookkeeping */
    public function enter(Phase $phase, string $stage, bool $mayReplace = true, ?string $owner = null): void
    {
        $this->phase = $phase;
        $this->stage = $stage;
        $this->mayReplace = $mayReplace;
        $this->recordOwner = $phase === Phase::Record ? ($owner ?? 'core') : null;
    }

    /** @internal Authority exists only while the dispatcher executes this stage. */
    public function recordOwner(): ?string
    {
        return $this->finished ? null : $this->recordOwner;
    }

    /** @internal Captured before any producer stage runs. */
    public function tenant(): ?string
    {
        return $this->tenant;
    }

    /** @internal */
    public function leave(): void
    {
        $this->recordOwner = null;
    }

    /** @internal runner bookkeeping: the command and the change flag are frozen from here on */
    public function finish(): void
    {
        $this->duration ??= max(0, (int) ((hrtime(true) - $this->started) / 1_000_000));
        $this->finished = true;
    }

    /** @internal Monotonic elapsed pipeline time, frozen at completion. */
    public function durationMilliseconds(): int
    {
        return $this->duration ?? max(0, (int) ((hrtime(true) - $this->started) / 1_000_000));
    }

    /**
     * @param  array<string, string|int|null>  $before
     * @param  array<string, string|int|null>  $after
     * @return list<string> the identity keys whose value differs
     */
    private function changedKeys(array $before, array $after): array
    {
        if ($before === $after) {
            return [];
        }

        $keys = array_unique([...array_keys($before), ...array_keys($after)]);

        return array_values(array_filter($keys, static fn (string $key): bool => ! array_key_exists($key, $before) || ! array_key_exists($key, $after) || $before[$key] !== $after[$key]));
    }

    /**
     * A core command's identity() and target space; for anything else — a plugin command, a fact — the actors, models
     * and collections it holds, also inside nested objects (a locked transition context), keyed by their property path
     * (readonly scalars and arrays cannot change in place). Actors become their refs, models their class, connection,
     * key and original key, a collection the list of its items.
     *
     * @return array<string, string|int|null>
     */
    private function identityOf(object $subject, bool &$mutable = false): array
    {
        $identity = [];

        if ($subject instanceof OperationCommand) {
            $mutable = true;
            foreach (['@space' => $subject->targetSpace(), ...$subject->identity()] as $key => $value) {
                $identity[$key] = $this->identityValue($value);
            }

            return $identity;
        }

        if ($subject instanceof Model || ! $this->isReadOnlyClass($subject::class)) {
            $mutable = true;
        }

        $this->collectIdentity($subject instanceof Model ? ['@model' => $subject] : get_object_vars($subject), '', $identity, new SplObjectStorage, 0, $mutable);

        return $identity;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, string|int|null>  $identity
     * @param  SplObjectStorage<object, null>  $seen
     */
    private function collectIdentity(array $values, string $prefix, array &$identity, SplObjectStorage $seen, int $depth, bool &$mutable): void
    {
        foreach ($values as $key => $value) {
            $path = $prefix.$key;

            if ($value instanceof Actor || $value instanceof ActorRef || $value instanceof Model || $value instanceof Collection) {
                $identity[$path] = $this->identityValue($value);
                if (! $value instanceof ActorRef) {
                    $mutable = true;
                }
            } elseif (is_object($value) && ! $value instanceof UnitEnum && ! $value instanceof DateTimeInterface && $depth < 3 && ! $seen->offsetExists($value)) {
                if (! $this->isReadOnlyClass($value::class)) {
                    $mutable = true;
                }
                $seen->offsetSet($value);
                $this->collectIdentity(get_object_vars($value), $path.'.', $identity, $seen, $depth + 1, $mutable);
            } elseif (is_object($value) && ! $value instanceof UnitEnum && ! $value instanceof DateTimeImmutable) {
                $mutable = true;
            }
        }
    }

    /** @param  class-string  $class */
    private function isReadOnlyClass(string $class): bool
    {
        /** @var array<class-string, bool> $cache */
        static $cache = [];

        return $cache[$class] ??= new ReflectionClass($class)->isReadOnly();
    }

    private function identityValue(mixed $value): string|int|null
    {
        if ($value instanceof Actor || $value instanceof ActorRef) {
            return 'actor:'.$this->ref($value);
        }

        // Everything save() and delete() address the row by: the table, the key column and the original key next to
        // the current one. A model moved to another table or key column with equal key values is another row.
        if ($value instanceof Model) {
            return 'model:'.$this->framed($value::class)
                .'@'.$this->framed($value->getConnectionName() ?? '')
                .'/'.$this->framed($value->getTable())
                .'#'.$this->framed($value->getKeyName())
                .'='.$this->framed(Values::string($value->getKey()))
                .'/'.$this->framed(Values::string($value->getRawOriginal($value->getKeyName())));
        }

        if ($value instanceof Collection) {
            return 'list:'.implode(',', $value->map(fn (mixed $item): string => $this->framed((string) $this->identityValue($item)))->all());
        }

        return is_string($value) || is_int($value) || $value === null ? $value : get_debug_type($value);
    }

    /** Length-prefix a component so a delimiter inside a value cannot alias another pair. */
    private function framed(string $value): string
    {
        return strlen($value).':'.$value;
    }

    private function ref(Actor|ActorRef $actor): ActorRef
    {
        if ($actor instanceof ActorRef) {
            return $actor;
        }

        return ($this->start->actors ?? resolve(ActorDirectory::class))->refOf($actor);
    }

    /** @internal */
    public function violation(string $rule): PipelineViolationException
    {
        return PipelineViolationException::because($this->operation(), $this->stage, $rule);
    }
}
