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
        $db = $this->db();
        if ($db->getDriverName() !== 'pgsql') {
            throw new LogicException('flexcms_publication_requires_pgsql');
        }

        $this->create('pub_releases', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->bigInteger('release_no');
            $table->bigInteger('base_release_no')->nullable();
            $table->string('operation_key', 128)->collation('C');
            $table->char('input_hash', 64);
            $table->uuid('subject_id');
            $table->char('impact_hash', 64);
            $table->jsonb('manifest');
            $table->char('manifest_hash', 64);
            $table->uuid('event_id');
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'site_id', 'release_no'], 'pub_releases_pk');
            $table->unique(['installation_id', 'site_id', 'operation_key'], 'pub_releases_cmd_uq');
            $table->unique(['event_id'], 'pub_releases_event_uq');
            $table->foreign(['installation_id', 'site_id', 'base_release_no'], 'pub_releases_base_fk')
                ->references(['installation_id', 'site_id', 'release_no'])
                ->on('pub_releases')
                ->restrictOnDelete();
        });

        $this->check(
            'pub_releases',
            'chain',
            "release_no > 0 AND operation_key <> '' AND ((release_no = 1 AND base_release_no IS NULL) OR (base_release_no = release_no - 1))",
        );
        $this->check(
            'pub_releases',
            'hash',
            "input_hash ~ '^[0-9a-f]{64}$' AND manifest_hash ~ '^[0-9a-f]{64}$' AND impact_hash ~ '^[0-9a-f]{64}$' "
            ."AND (jsonb_typeof(manifest) = 'object' "
            ."AND jsonb_typeof(manifest->'documents') = 'object' "
            ."AND jsonb_typeof(manifest->'routes') = 'array' "
            ."AND jsonb_typeof(manifest->'placements') = 'array') IS TRUE",
        );

        $this->create('pub_release_heads', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->bigInteger('release_no')->nullable();
            $table->timestampTz('updated_at', 6);
            $table->primary(['installation_id', 'site_id'], 'pub_release_heads_pk');
            $table->foreign(['installation_id', 'site_id', 'release_no'], 'pub_release_heads_rel_fk')
                ->references(['installation_id', 'site_id', 'release_no'])
                ->on('pub_releases')
                ->restrictOnDelete();
        });

        $this->create('pub_routes', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('locale', 16)->collation('C');
            $table->bigInteger('release_no');
            $table->text('normalized_path')->collation('C');
            $table->string('owner', 64)->collation('C');
            $table->string('target', 191)->collation('C');
            $table->string('kind', 16);
            $table->boolean('indexable');
            $table->primary(['installation_id', 'site_id', 'locale', 'release_no', 'normalized_path'], 'pub_routes_pk');
            $table->unique(['installation_id', 'site_id', 'release_no', 'normalized_path'], 'pub_routes_external_uq');
            $table->foreign(['installation_id', 'site_id', 'release_no'], 'pub_routes_rel_fk')
                ->references(['installation_id', 'site_id', 'release_no'])
                ->on('pub_releases')
                ->restrictOnDelete();
        });

        $this->check(
            'pub_routes',
            'kind',
            "kind IN ('canonical', 'redirect', 'gone') AND (NOT indexable OR kind = 'canonical') AND owner <> '' AND target <> '' AND locale <> ''",
        );
        $this->check(
            'pub_routes',
            'path',
            "octet_length(normalized_path) BETWEEN 1 AND 1536 "
            .'AND normalized_path IS NFC NORMALIZED '
            ."AND left(normalized_path, 1) = '/' "
            ."AND position('//' IN normalized_path) = 0 "
            ."AND (normalized_path = '/' OR right(normalized_path, 1) <> '/')",
        );

        $db->statement(
            "CREATE UNIQUE INDEX pub_routes_canonical_uq ON pub_routes (installation_id, site_id, locale, release_no, owner, target) WHERE kind = 'canonical'",
        );

        $db->statement(<<<'SQL'
CREATE FUNCTION pub_check_redirect() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pub_routes r
         WHERE (r.installation_id, r.site_id, r.locale, r.release_no, r.owner, r.target) =
               (NEW.installation_id, NEW.site_id, NEW.locale, NEW.release_no, NEW.owner, NEW.target)
           AND r.kind = 'canonical'
    ) THEN
        RAISE EXCEPTION 'missing_canonical' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$fn$;
SQL);

        $db->statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER pub_routes_redirect_ck
    AFTER INSERT ON pub_routes DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW WHEN (NEW.kind = 'redirect') EXECUTE FUNCTION pub_check_redirect();
SQL);

        $this->create('pub_redirects', function (Blueprint $table): void {
            $table->uuid('id')->primary('pub_redirects_pk');
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('locale', 16)->collation('C');
            $table->text('source_path')->collation('C');
            $table->text('target_path')->collation('C');
            $table->smallInteger('status_code')->default(301);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('created_at', 6);
            $table->unique(['installation_id', 'site_id', 'locale', 'source_path'], 'pub_redirects_uq');
        });
        $this->check('pub_redirects', 'ck', 'status_code IN (301, 302, 307, 308, 410)');

        $this->create('pub_preview_tokens', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary('pub_preview_tokens_pk');
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->uuid('document_id');
            $table->string('locale', 16)->collation('C');
            $table->bigInteger('draft_version');
            $table->uuid('issued_by');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('consumed_at', 6)->nullable();
        });
        $this->check('pub_preview_tokens', 'ck', "token_hash ~ '^[0-9a-f]{64}$'");
    }

    public function down(): void
    {
        $db = $this->db();
        $this->drop('pub_preview_tokens');
        $this->drop('pub_redirects');
        $db->statement('DROP TRIGGER IF EXISTS pub_routes_redirect_ck ON pub_routes');
        $db->statement('DROP FUNCTION IF EXISTS pub_check_redirect()');
        $this->drop('pub_routes');
        $this->drop('pub_release_heads');
        $this->drop('pub_releases');
    }
};
