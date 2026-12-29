<?php

declare(strict_types=1);

namespace AzGuard\Storage\Internal;

use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Storage\StorageMismatchException;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use AzGuard\Storage\StorageDescriptor;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;

#[Internal]
final class StorageRegistry
{
    /** @var array<string, Storage> */
    private array $storages = [];

    /** @var array<string, class-string> */
    private readonly array $defaultModels;

    public function __construct(
        AzGuardConfig $config,
        private readonly DatabaseManager $database,
        private readonly ?Container $container = null,
    ) {
        $this->defaultModels = $config->defaultModels();
        $resolvers = $config->storageConnectionResolvers();
        $initializers = $config->storageTransactionInitializers();

        foreach ($config->storages() as $id => $parameters) {
            $resolverClass = $resolvers[$id] ?? null;
            $initializerClass = $initializers[$id] ?? null;

            $connectionResolver = $resolverClass === null
                ? null
                : function () use ($resolverClass): Connection {
                    $container = PanelRegistry::activeContainer($this->container);
                    $resolver = $container->make($resolverClass);

                    if (! $resolver instanceof ConnectionResolverInterface) {
                        throw new InvalidConfigurationException(
                            'azguard.storages.*.connection_resolver must implement '.ConnectionResolverInterface::class.', got '.get_debug_type($resolver).'.',
                        );
                    }

                    return $this->databaseFor($container)->connection($resolver->connectionName());
                };

            $initializerResolver = $initializerClass === null
                ? null
                : function () use ($initializerClass): TransactionContextInitializer {
                    $container = PanelRegistry::activeContainer($this->container);
                    $initializer = $container->make($initializerClass);

                    if (! $initializer instanceof TransactionContextInitializer) {
                        throw new InvalidConfigurationException(
                            'azguard.storages.*.transaction_initializer must implement '.TransactionContextInitializer::class.', got '.get_debug_type($initializer).'.',
                        );
                    }

                    return $initializer;
                };

            $this->register(new Storage(
                $id,
                $connectionResolver === null ? $database->connection($parameters['connection']) : null,
                $parameters['table_prefix'],
                $parameters['host_keys'],
                $connectionResolver,
                $initializerResolver,
                $resolverClass,
                $this->defaultModels,
            ));
        }
    }

    public function get(string $name): Storage
    {
        return $this->storages[$name] ?? throw InvalidConfigurationException::failing('storage', 'Unknown storage '.$name.'.');
    }

    public function own(?string $connection = null, string $prefix = 'azg_', string $hostKeys = 'string'): Storage
    {
        $resolved = $this->databaseFor(PanelRegistry::activeContainer($this->container))->connection($connection);
        $name = $resolved->getName() ?? throw InvalidConfigurationException::failing('storage', 'Storage requires a named connection.');
        $id = 'own-'.substr(hash('sha256', IdentityCodec::compose([$name, $prefix])), 0, 60);
        $storage = new Storage($id, $resolved, $prefix, $hostKeys, defaultModels: $this->defaultModels);

        foreach ($this->storages as $existing) {
            if (! $existing->isDynamic() && $existing->connectionName() === $name && $existing->prefix() === $prefix) {
                if ($existing->hostKeys() !== $hostKeys) {
                    throw InvalidConfigurationException::failing('host_keys', 'Storage connection/prefix is already registered with different host keys.');
                }

                return $existing;
            }
        }
        $this->register($storage);

        return $storage;
    }

    private function databaseFor(Container $container): DatabaseManager
    {
        if ($container->bound(DatabaseManager::class)) {
            return $container->make(DatabaseManager::class);
        }

        if ($container->bound('db')) {
            return $container->make('db');
        }

        return $this->database;
    }

    public function register(Storage $storage): void
    {
        foreach ($this->storages as $existing) {
            if ($existing->id() === $storage->id()) {
                throw new StorageMismatchException('Storage '.$storage->id().' names the physical storage of '.$existing->id().' (same connection and table prefix) or repeats its name.');
            }

            if ($storage->isDynamic() || $existing->isDynamic()) {
                if ($storage->isDynamic()
                    && $existing->isDynamic()
                    && $existing->connectionResolverClass() !== null
                    && $existing->connectionResolverClass() === $storage->connectionResolverClass()
                    && $existing->prefix() === $storage->prefix()) {
                    throw new StorageMismatchException('Storage '.$storage->id().' names the physical storage of '.$existing->id().' (same connection and table prefix) or repeats its name.');
                }

                continue;
            }

            if ($existing->connectionName() === $storage->connectionName() && $existing->prefix() === $storage->prefix()) {
                throw new StorageMismatchException('Storage '.$storage->id().' names the physical storage of '.$existing->id().' (same connection and table prefix) or repeats its name.');
            }
        }
        $this->storages[$storage->id()] = $storage;
    }

    /** @throws InvalidConfigurationException when no storage has the id */
    public function descriptor(string $id): StorageDescriptor
    {
        $storage = $this->get($id);

        return new StorageDescriptor(
            $storage->id(),
            $storage->connectionName(),
            $storage->prefix(),
            $storage->hostKeys(),
        );
    }

    /** @return list<StorageDescriptor> every storage, in registration order */
    public function descriptors(): array
    {
        return array_map($this->descriptor(...), array_keys($this->storages));
    }
}
