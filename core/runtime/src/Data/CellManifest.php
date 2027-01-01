<?php

declare(strict_types=1);

namespace Flex\Runtime\Data;

use Flex\Kernel\Scope\SchemaSearchPath;
use RuntimeException;

/** A service manifest is admitted before the first database connection or queue worker can start. */
final readonly class CellManifest
{
    /** @param non-empty-list<string> $queues */
    private function __construct(
        public string $id,
        public SchemaSearchPath $searchPath,
        public array $queues,
        public string $runtimeRole,
        public ?string $plane,
    ) {}

    public static function load(string $basePath, string $serviceId): self
    {
        $manifestPath = $basePath.'/service.json';
        if (! is_file($manifestPath) || ($json = file_get_contents($manifestPath)) === false) {
            throw new RuntimeException('Missing service manifest.');
        }
        $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($manifest) || ($manifest['id'] ?? null) !== $serviceId || preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $serviceId) !== 1) {
            throw new RuntimeException('Invalid service manifest identity.');
        }
        $db = is_array($manifest['db'] ?? null) ? $manifest['db'] : [];
        $roles = is_array($db['roles'] ?? null) ? $db['roles'] : [];
        $processes = is_array($manifest['processes'] ?? null) ? $manifest['processes'] : [];
        $worker = is_array($processes['worker'] ?? null) ? $processes['worker'] : [];

        $rawSchemas = $db['schemas'] ?? null;
        $rawQueues = $worker['queues'] ?? null;
        $queueNamespace = $worker['queue_namespace'] ?? null;
        $role = $roles['runtime'] ?? null;
        $plane = $db['plane'] ?? null;

        if (! is_array($rawSchemas) || ! array_is_list($rawSchemas) || $rawSchemas === []
            || ! is_array($rawQueues) || ! array_is_list($rawQueues) || $rawQueues === []
            || ($queueNamespace !== null && (! is_string($queueNamespace) || preg_match('/\A[a-z][a-z0-9_]*\z/', $queueNamespace) !== 1))
            || ! is_string($role) || preg_match('/\A[a-z][a-z0-9_]{0,54}_runtime\z/', $role) !== 1
            || ($plane !== null && ! is_string($plane))) {
            throw new RuntimeException('Invalid service manifest schemas, queues or runtime role.');
        }

        $schemas = [];
        foreach ($rawSchemas as $schema) {
            if (! is_string($schema) || $schema === 'public' || $schema === 'pg_temp') {
                throw new RuntimeException('Invalid service schema.');
            }
            $schemas[] = $schema;
        }
        $queues = [];
        foreach ($rawQueues as $queue) {
            if (! is_string($queue) || preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $queue) !== 1) {
                throw new RuntimeException('Invalid service queue name.');
            }
            $queues[] = $queue;
        }

        $prefix = $queueNamespace ?? str_replace('-', '_', $serviceId);

        return new self(
            $serviceId,
            SchemaSearchPath::from(array_values(array_unique([...$schemas, 'ext']))),
            array_map(static fn (string $queue): string => $prefix.':'.$queue, $queues),
            $role,
            $plane,
        );
    }
}
