<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    protected function hasTables(): bool
    {
        return false;
    }

    public function up(): void
    {
        $this->create('pub_generations', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->bigInteger('generation');
            $table->bigInteger('base_generation')->nullable();
            $table->string('operation_key', 128);
            $table->string('input_hash', 64);
            $table->uuid('subject_id');
            $table->string('impact_hash', 64);
            $table->jsonb('manifest');
            $table->string('manifest_hash', 64);
            $table->uuid('event_id');
            $table->timestampTz('created_at', 6);
            $table->primary(['installation_id', 'site_id', 'generation'], 'pub_generations_pk');
            $table->unique(['installation_id', 'site_id', 'operation_key'], 'pub_generations_command_uq');
            $table->unique(['event_id'], 'pub_generations_event_id_uq');
            $table->foreign(['installation_id', 'site_id', 'base_generation'], 'pub_generations_base_fk')
                ->references(['installation_id', 'site_id', 'generation'])
                ->on('pub_generations')
                ->restrictOnDelete();
        });

        $this->check(
            'pub_generations',
            'chain',
            "generation > 0 AND operation_key <> '' AND ((generation = 1 AND base_generation IS NULL) OR (base_generation IS NOT NULL AND base_generation = generation - 1))",
        );
        $this->check(
            'pub_generations',
            'hashes',
            "input_hash ~ '^[0-9a-f]{64}$' AND manifest_hash ~ '^[0-9a-f]{64}$' AND impact_hash ~ '^[0-9a-f]{64}$'",
        );
        $this->check(
            'pub_generations',
            'manifest',
            "(jsonb_typeof(manifest) = 'object' AND jsonb_typeof(manifest->'nodes') = 'object' AND jsonb_typeof(manifest->'routes') = 'array' AND jsonb_typeof(manifest->'grants') = 'array') IS TRUE",
        );

        $this->create('pub_heads', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->bigInteger('generation')->nullable();
            $table->primary(['installation_id', 'site_id'], 'pub_heads_pk');
            $table->foreign(['installation_id', 'site_id', 'generation'], 'pub_heads_generation_fk')
                ->references(['installation_id', 'site_id', 'generation'])
                ->on('pub_generations')
                ->restrictOnDelete();
        });

        $this->create('pub_routes', function (Blueprint $table): void {
            $table->uuid('installation_id');
            $table->uuid('site_id');
            $table->string('locale', 16);
            $table->bigInteger('generation');
            $table->text('normalized_path')->collation('C');
            $table->string('owner', 64);
            $table->string('target', 191)->collation('C');
            $table->string('kind', 16);
            $table->boolean('indexable');
            $table->primary(['installation_id', 'site_id', 'locale', 'generation', 'normalized_path'], 'pub_routes_pk');
            $table->unique(['installation_id', 'site_id', 'generation', 'normalized_path'], 'pub_routes_external_uq');
            $table->foreign(['installation_id', 'site_id', 'generation'], 'pub_routes_generation_fk')
                ->references(['installation_id', 'site_id', 'generation'])
                ->on('pub_generations')
                ->restrictOnDelete();
        });

        $this->check(
            'pub_routes',
            'kind',
            "kind IN ('canonical','redirect','gone') AND (NOT indexable OR kind = 'canonical') AND owner <> '' AND target <> '' AND locale <> ''",
        );
        $this->check(
            'pub_routes',
            'path',
            "octet_length(normalized_path) BETWEEN 1 AND 1536 AND normalized_path IS NFC NORMALIZED AND left(normalized_path,1) = '/' AND position('//' IN normalized_path) = 0 AND (normalized_path = '/' OR right(normalized_path,1) <> '/')",
        );

        DB::statement(
            "CREATE UNIQUE INDEX pub_routes_canonical_uq ON pub_routes (installation_id, site_id, locale, generation, owner, target) WHERE kind = 'canonical'",
        );

        DB::statement(<<<'SQL'
CREATE FUNCTION pub_check_redirect() RETURNS trigger LANGUAGE plpgsql AS $fn$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pub_routes r
         WHERE (r.installation_id, r.site_id, r.locale, r.generation, r.owner, r.target) =
               (NEW.installation_id, NEW.site_id, NEW.locale, NEW.generation, NEW.owner, NEW.target)
           AND r.kind = 'canonical'
    ) THEN
        RAISE EXCEPTION 'missing_canonical' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$fn$;
SQL);

        DB::statement(<<<'SQL'
CREATE CONSTRAINT TRIGGER pub_routes_redirect_ck
    AFTER INSERT ON pub_routes DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW WHEN (NEW.kind = 'redirect') EXECUTE FUNCTION pub_check_redirect();
SQL);
    }
};
