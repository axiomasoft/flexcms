<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use FlexCMS\Kernel\Scope\ScopeContext;

/** @internal */
final class TenantContextStatement
{
    /**
     * Builds the single-roundtrip CTE SQL and ordered parameter bindings.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public static function build(ScopeContext $ctx): array
    {
        $bindings = [];

        if ($ctx->binding !== null) {
            $recoveryClause = '';
            $bindings[] = $ctx->binding->protocol;
            $bindings[] = $ctx->binding->ownerId;
            $bindings[] = $ctx->binding->resourceRef;
            $bindings[] = $ctx->binding->incarnation;
            if ($ctx->binding->recoveryGeneration !== null) {
                $recoveryClause = "\n       AND b.recovery_generation = CAST(? AS text)";
                $bindings[] = $ctx->binding->recoveryGeneration;
            }

            $bindingCte = <<<SQL
                WITH binding AS (
                    SELECT true AS binding_ok
                      FROM public.tenant_binding b
                     WHERE b.singleton = true
                       AND b.protocol = CAST(? AS text)
                       AND b.owner_id = CAST(? AS text)
                       AND b.resource_ref = CAST(? AS text)
                       AND b.incarnation = CAST(? AS text){$recoveryClause}
                )
                SQL;
        } elseif ($ctx->verifyBinding) {
            $bindings[] = $ctx->incarnation;
            $bindingCte = <<<'SQL'
                WITH binding AS (
                    SELECT true AS binding_ok
                      FROM public.tenant_binding b
                     WHERE b.singleton = true
                       AND b.incarnation = CAST(? AS text)
                )
                SQL;
        } else {
            $bindingCte = "WITH binding AS (\n    SELECT true AS binding_ok\n)";
        }

        $gucNames = $ctx->gucNames();
        $ctxSelects = [
            "pg_catalog.set_config('search_path', CAST(? AS text), true) AS sp",
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS aid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS uid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS sid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS mode',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS vids',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS rid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS rslg',
        ];

        $bindings[] = $ctx->searchPath->toSetConfigValue();
        $bindings[] = $gucNames['account_id'];
        $bindings[] = $ctx->accountId;
        $bindings[] = $gucNames['actor_id'];
        $bindings[] = $ctx->actorId ?? '';
        $bindings[] = $gucNames['scope_id'];
        $bindings[] = $ctx->scopeId ?? '';
        $bindings[] = $gucNames['scope_mode'];
        $bindings[] = $ctx->scopeMode->value;
        $bindings[] = $gucNames['visible_scope_ids'];
        $bindings[] = $ctx->visibleScopeIdsPgArrayLiteral();
        $bindings[] = $gucNames['active_role_id'];
        $bindings[] = $ctx->activeRoleId ?? '';
        $bindings[] = $gucNames['active_role_slug'];
        $bindings[] = $ctx->activeRoleSlug ?? '';

        if ($ctx->statementTimeoutMs !== null) {
            $ctxSelects[] = "pg_catalog.set_config('statement_timeout', CAST(? AS text), true) AS stmt_to";
            $bindings[] = (string) $ctx->statementTimeoutMs;
        }

        $extIdx = 0;
        foreach ($ctx->extensionGucs as $key => $value) {
            $ctxSelects[] = sprintf(
                'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS ext_%d',
                $extIdx++,
            );
            $bindings[] = $key;
            // An empty local value masks any session value for an absent extension.
            $bindings[] = $value ?? '';
        }

        $ctxBody = implode(",\n        ", $ctxSelects);

        $sql = <<<SQL
            {$bindingCte},
            ctx AS (
                SELECT
                    {$ctxBody}
                FROM binding
            )
            SELECT COALESCE((SELECT binding_ok FROM binding), false) AS binding_ok,
                   pg_catalog.pg_backend_pid() AS backend_pid,
                   ctx.*
              FROM ctx
            SQL;

        return ['sql' => $sql, 'bindings' => $bindings];
    }
}
