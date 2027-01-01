<?php

declare(strict_types=1);

namespace Tests\Support\Topology;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Scope\TenantBindingExpectation;
use Illuminate\Database\Connection;
use PDO;
use Tests\Support\TestEnvironment;

/** A disposable physical database and a login which cannot create objects or bypass RLS. */
final class AccountDatabase
{
    public readonly string $accountId;

    public readonly string $name;

    public readonly string $login;

    public readonly TenantBindingExpectation $binding;

    private readonly PDO $admin;

    private readonly string $password;

    private bool $ownsModuleRole = false;

    public function __construct(public readonly string $cluster)
    {
        $this->accountId = UuidV7::generate();
        $this->name = 'acc_'.str_replace('-', '', $this->accountId);
        $this->login = $this->name.'_runtime';
        $this->binding = new TenantBindingExpectation($this->name, bin2hex(random_bytes(64)), UuidV7::generate());
        $this->password = bin2hex(random_bytes(20));
        $this->admin = new PDO(TestEnvironment::pgDsn($cluster), TestEnvironment::pgUser(), TestEnvironment::pgPassword());
        $this->admin->exec("CREATE DATABASE {$this->name}");
        try {
            $this->admin->exec("CREATE ROLE {$this->login} LOGIN NOINHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS PASSWORD '{$this->password}'");
        } catch (\Throwable $e) {
            $this->admin->exec("DROP DATABASE {$this->name}");
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function ownerConfig(): array
    {
        return ['database' => $this->name] + TestEnvironment::pgConnectionConfig($this->cluster);
    }

    /** @return array<string, mixed> */
    public function loginConfig(string $schema = 'public'): array
    {
        return [
            'username' => $this->login,
            'password' => $this->password,
            'search_path' => [$schema, 'pg_temp'],
        ] + $this->ownerConfig();
    }

    public function installMarker(Connection $owner): void
    {
        $owner->statement(<<<'SQL'
            CREATE TABLE public.tenant_binding (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                protocol text NOT NULL,
                owner_id text NOT NULL,
                resource_ref text NOT NULL,
                incarnation text NOT NULL,
                recovery_generation text NOT NULL
            )
            SQL);
        $owner->table('public.tenant_binding')->insert([
            'protocol' => $this->binding->protocol,
            'owner_id' => $this->binding->ownerId,
            'resource_ref' => $this->binding->resourceRef,
            'incarnation' => $this->binding->incarnation,
            'recovery_generation' => $this->binding->recoveryGeneration,
        ]);
        $owner->statement("GRANT SELECT ON public.tenant_binding TO {$this->login}");
    }

    public function createContentRole(): void
    {
        $this->admin->exec('CREATE ROLE cms_runtime NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS');
        $this->ownsModuleRole = true;
        $this->admin->exec("GRANT cms_runtime TO {$this->login}");
    }

    public function drop(): void
    {
        $this->admin->exec("DROP DATABASE {$this->name} WITH (FORCE)");
        $this->admin->exec("DROP ROLE {$this->login}");
        if ($this->ownsModuleRole) {
            $this->admin->exec('DROP ROLE cms_runtime');
        }
    }
}
