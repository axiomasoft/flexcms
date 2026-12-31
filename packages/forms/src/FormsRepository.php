<?php

declare(strict_types=1);

namespace Flex\Forms;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Forms\Data\FormDefinition;
use Flex\Forms\Exceptions\FormException;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PostgreSQL repository over `frm_forms` and `frm_submissions`.
 */
final readonly class FormsRepository
{
    public function __construct(
        private ?ConnectionInterface $db = null,
    ) {}

    public function connection(): ConnectionInterface
    {
        return $this->db ?? DB::connection();
    }

    /**
     * @param  array<string, mixed>  $schemaJson
     * @param  array<string, mixed>  $notifyConfig
     */
    public function createForm(
        ExecutionContext $scope,
        string $handle,
        string $title,
        array $schemaJson,
        int $retentionDays = 90,
        array $notifyConfig = [],
        ?string $webhookEvent = null,
        bool $isActive = true,
        ?string $id = null,
    ): FormDefinition {
        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new FormException('invalid_retention_days', 422, 'retention_days must be between 1 and 3650.');
        }

        $formId = $id ?? (string) Str::uuid7();

        $this->connection()->table('frm_forms')->insert([
            'id' => $formId,
            'installation_id' => $scope->installationId,
            'site_id' => $scope->scope->scopeId,
            'handle' => $handle,
            'title' => $title,
            'schema_json' => json_encode($schemaJson, JSON_THROW_ON_ERROR),
            'retention_days' => $retentionDays,
            'notify_config' => json_encode($notifyConfig, JSON_THROW_ON_ERROR),
            'webhook_event' => $webhookEvent,
            'is_active' => $isActive,
            'version' => 1,
        ]);

        return new FormDefinition(
            id: $formId,
            installationId: $scope->installationId,
            siteId: $scope->scope->scopeId,
            handle: $handle,
            title: $title,
            schemaJson: $schemaJson,
            retentionDays: $retentionDays,
            notifyConfig: $notifyConfig,
            webhookEvent: $webhookEvent,
            isActive: $isActive,
            version: 1,
        );
    }

    public function findFormByHandle(ExecutionContext $scope, string $handle): ?FormDefinition
    {
        $row = $this->connection()->table('frm_forms')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('handle', $handle)
            ->first();

        return $row instanceof \stdClass ? $this->hydrateForm($row) : null;
    }

    /** @return list<FormDefinition> */
    public function listForms(ExecutionContext $scope): array
    {
        $rows = $this->connection()->table('frm_forms')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->orderBy('handle')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrateForm($row);
        }

        return $out;
    }

    /**
     * @return list<\stdClass>
     */
    public function listSubmissions(ExecutionContext $scope, ?string $formId = null, int $limit = 100): array
    {
        $query = $this->connection()->table('frm_submissions')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->orderByDesc('created_at')
            ->limit($limit);

        if ($formId !== null && $formId !== '') {
            $query->where('form_id', $formId);
        }

        return array_values($query->get([
            'id',
            'form_id',
            'sender_hash',
            'operation_key',
            'payload_json',
            'status',
            'created_at',
        ])->all());
    }

    public function deleteSubmission(ExecutionContext $scope, string $submissionId): bool
    {
        return $this->connection()->table('frm_submissions')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->scope->scopeId)
            ->where('id', $submissionId)
            ->delete() > 0;
    }

    /**
     * Deletes submissions older than their form's `retention_days`.
     */
    public function pruneExpired(
        ?DateTimeImmutable $now = null,
        ?string $installationId = null,
        ?string $siteId = null,
    ): int {
        $at = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.uP');

        $bindings = [$at];
        $filters = '';
        if ($installationId !== null && $installationId !== '') {
            $filters .= ' AND f.installation_id = ?::uuid';
            $bindings[] = $installationId;
        }
        if ($siteId !== null && $siteId !== '') {
            $filters .= ' AND f.site_id = ?::uuid';
            $bindings[] = $siteId;
        }

        $sql = <<<SQL
            DELETE FROM frm_submissions s
            USING frm_forms f
            WHERE s.form_id = f.id
              AND s.created_at < (?::timestamptz - make_interval(days => f.retention_days))
              {$filters}
            SQL;

        return $this->connection()->delete($sql, $bindings);
    }

    private function hydrateForm(\stdClass $row): FormDefinition
    {
        $schema = is_string($row->schema_json ?? null)
            ? json_decode($row->schema_json, true, flags: JSON_THROW_ON_ERROR)
            : [];
        $notify = is_string($row->notify_config ?? null)
            ? json_decode($row->notify_config, true, flags: JSON_THROW_ON_ERROR)
            : [];

        return new FormDefinition(
            id: is_string($row->id ?? null) ? $row->id : '',
            installationId: is_string($row->installation_id ?? null) ? $row->installation_id : '',
            siteId: is_string($row->site_id ?? null) ? $row->site_id : '',
            handle: is_string($row->handle ?? null) ? $row->handle : '',
            title: is_string($row->title ?? null) ? $row->title : '',
            schemaJson: self::normalizeAssoc($schema),
            retentionDays: is_int($row->retention_days ?? null) ? $row->retention_days : 90,
            notifyConfig: self::normalizeAssoc($notify),
            webhookEvent: is_string($row->webhook_event ?? null) ? $row->webhook_event : null,
            isActive: (bool) ($row->is_active ?? false),
            version: is_int($row->version ?? null) ? $row->version : 1,
        );
    }

    /** @return array<string, mixed> */
    private static function normalizeAssoc(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $normalized = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $normalized[$k] = $v;
            }
        }

        return $normalized;
    }
}
