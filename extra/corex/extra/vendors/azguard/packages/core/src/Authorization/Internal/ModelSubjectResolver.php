<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Panel;
use AzGuard\Support\ModelKey;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Packman\Attributes\Internal;
use WeakMap;

#[Internal]
final class ModelSubjectResolver
{
    /** @var WeakMap<Panel, array{morphMap: array<string, class-string<Model>>, map: array<string, class-string<Model>>}>|null */
    private static ?WeakMap $morphMaps = null;

    public function __construct(private readonly ?Container $container = null) {}

    /**
     * Resolves a subject value to its reference using the panel's custom SubjectResolver when configured,
     * falling back to default Eloquent / SubjectRef conversion.
     */
    public function resolveSubject(Panel $panel, mixed $subject): SubjectRef
    {
        $custom = $this->custom($panel);

        if ($custom !== null) {
            return $custom->resolve($subject);
        }

        if ($subject instanceof SubjectRef) {
            return $subject;
        }

        if ($subject instanceof Model) {
            return SubjectRef::of($subject->getMorphClass(), ModelKey::of($subject));
        }

        throw new SubjectNotAcceptedException(get_debug_type($subject).' is not a subject of panel "'.$panel->id().'".');
    }

    /** The model the caller passed with the request, or a fresh read for a bare reference. */
    public function forRequest(Panel $panel, AccessRequest $request): ?Model
    {
        return self::given($panel, $request->subjectModel(), $request->subject()) ?? $this->resolve($panel, $request->subject());
    }

    /**
     * The stored model whose key is exactly the id of the reference. When the panel declares a custom SubjectResolver,
     * hydration delegates to it; otherwise default Eloquent lookup runs without coercing non-integer keys.
     */
    public function resolve(Panel $panel, SubjectRef $subject): ?Model
    {
        $custom = $this->custom($panel);

        if ($custom !== null) {
            return $custom->model($subject);
        }

        $class = self::subjectModelMap($panel)[$subject->type()] ?? null;

        if ($class === null) {
            return null;
        }

        return ModelKey::find((new $class)->newQuery(), $subject->id());
    }

    public function custom(Panel $panel): ?SubjectResolver
    {
        $declared = $panel->subjectResolver();

        if ($declared === null) {
            return null;
        }

        if ($declared instanceof SubjectResolver) {
            return $declared;
        }

        $container = $this->container ?? $panel->sourceContainer();
        $resolved = $container->make($declared);

        if (! $resolved instanceof SubjectResolver) {
            throw new DefinitionException('Subject resolver '.$declared.' must implement '.SubjectResolver::class.'.');
        }

        return $resolved;
    }

    /**
     * Cached morph-class to model-class map per panel, automatically invalidated when `Relation::morphMap()` changes.
     *
     * @return array<string, class-string<Model>>
     */
    public static function subjectModelMap(Panel $panel): array
    {
        $currentMorphMap = Relation::morphMap();

        if (self::$morphMaps === null) {
            /** @var WeakMap<Panel, array{morphMap: array<string, class-string<Model>>, map: array<string, class-string<Model>>}> $morphMaps */
            $morphMaps = new WeakMap;
            self::$morphMaps = $morphMaps;
        }

        $entry = self::$morphMaps[$panel] ?? null;

        if ($entry !== null && $entry['morphMap'] === $currentMorphMap) {
            return $entry['map'];
        }

        $map = [];

        foreach ($panel->subjectModels() as $class) {
            $morph = (new $class)->getMorphClass();
            $map[$morph] ??= $class;
        }

        self::$morphMaps[$panel] = ['morphMap' => $currentMorphMap, 'map' => $map];

        return $map;
    }

    /**
     * The given model when it is a stored instance of the very class a read would return for the reference (a subclass
     * or another model with the same morph alias is read again), otherwise null.
     */
    public static function given(Panel $panel, mixed $model, SubjectRef $subject): ?Model
    {
        if (! $model instanceof Model || ! $model->exists) {
            return null;
        }

        $expected = self::subjectModelMap($panel)[$subject->type()] ?? null;

        if ($expected === null || $model::class !== $expected) {
            return null;
        }

        if ($model->getMorphClass() !== $subject->type() || ! ModelKey::matches($model, $subject->id())) {
            return null;
        }

        return $model;
    }
}
