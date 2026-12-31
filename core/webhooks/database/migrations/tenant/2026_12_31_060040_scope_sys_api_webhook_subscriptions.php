<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $this->schema()->table($this->table('sys_api_webhook_subscriptions'), function (Blueprint $table): void {
            $table->string('account_id', 128)->default('');
            $table->string('account_incarnation', 128)->default('');
            $table->string('workspace_scope', 138)->default('account');
            $table->index(
                ['account_id', 'account_incarnation', 'workspace_scope', 'status', 'topic', 'topic_version'],
                'sys_api_webhook_subscriptions_scope_topic_ix',
            );
        });
    }

    public function down(): void
    {
        $this->schema()->table($this->table('sys_api_webhook_subscriptions'), function (Blueprint $table): void {
            $table->dropIndex('sys_api_webhook_subscriptions_scope_topic_ix');
            $table->dropColumn(['account_id', 'account_incarnation', 'workspace_scope']);
        });
    }
};
