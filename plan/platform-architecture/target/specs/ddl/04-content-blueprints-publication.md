# DDL 04: `content`, `Blueprints` и `publication` (`Draft → Revision → Release`)

> Владельцы: `packages/content` (`cms_*`), `packages/publication` (`pub_*`). Заменяют legacy `cms_nodes`, `pub_generations`, `pub_heads` (решение A2, [ADR-005](../../adr/ADR-005-content-model-blueprints-and-three-layer-storage.md), [K07](../contracts/K07-content-blueprints-publication-and-render.md)).

## 1. `packages/content` (`flexcms/content:tenant`)

```sql
CREATE TABLE cms_blueprints (
    installation_id uuid NOT NULL,
    handle          varchar(64) COLLATE "C" NOT NULL,
    physical_table  varchar(68) COLLATE "C" NOT NULL,
    schema_version  integer NOT NULL,
    definition_hash char(64) NOT NULL,
    storage_mode    varchar(16) NOT NULL,
    definition_json jsonb NOT NULL,
    compiled_at     timestamptz(6) NOT NULL,
    CONSTRAINT cms_blueprints_pk PRIMARY KEY (installation_id, handle),
    CONSTRAINT cms_blueprints_table_uq UNIQUE (installation_id, physical_table),
    CONSTRAINT cms_blueprints_ck CHECK (
        handle ~ '^[a-z][a-z0-9_]{0,62}$'
        AND physical_table = 'ct_' || handle
        AND storage_mode IN ('physical', 'document')
        AND schema_version > 0 AND definition_hash ~ '^[0-9a-f]{64}$'
    )
);

CREATE TABLE cms_documents (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    document_id     uuid NOT NULL,
    handle          varchar(96) COLLATE "C" NOT NULL,
    kind            varchar(16) NOT NULL,
    blueprint_key   varchar(64) COLLATE "C" NULL,
    parent_id       uuid NULL,
    sort_order      integer NOT NULL DEFAULT 0,
    lock_version    bigint NOT NULL DEFAULT 1,
    created_at      timestamptz(6) NOT NULL,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT cms_documents_pk PRIMARY KEY (installation_id, site_id, document_id),
    CONSTRAINT cms_documents_handle_uq UNIQUE (installation_id, site_id, handle),
    CONSTRAINT cms_documents_parent_fk FOREIGN KEY (installation_id, site_id, parent_id)
        REFERENCES cms_documents (installation_id, site_id, document_id) ON DELETE RESTRICT,
    CONSTRAINT cms_documents_ck CHECK (
        kind IN ('page', 'section', 'menu', 'global')
        AND handle <> '' AND lock_version > 0
    )
);

CREATE TABLE cms_document_variants (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    document_id     uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    slug            varchar(191) COLLATE "C" NOT NULL,
    title           varchar(255) NOT NULL,
    seo_meta        jsonb NOT NULL DEFAULT '{}'::jsonb,
    custom_attrs    jsonb NOT NULL DEFAULT '{}'::jsonb,
    status          varchar(16) NOT NULL DEFAULT 'draft',
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT cms_document_variants_pk PRIMARY KEY (installation_id, site_id, document_id, locale),
    CONSTRAINT cms_document_variants_doc_fk FOREIGN KEY (installation_id, site_id, document_id)
        REFERENCES cms_documents (installation_id, site_id, document_id) ON DELETE RESTRICT,
    CONSTRAINT cms_document_variants_ck CHECK (
        locale <> '' AND status IN ('draft', 'in_review', 'published', 'archived')
        AND (jsonb_typeof(seo_meta) = 'object' AND jsonb_typeof(custom_attrs) = 'object') IS TRUE
    )
);
CREATE INDEX cms_document_variants_attrs_gin
    ON cms_document_variants USING gin (custom_attrs jsonb_path_ops);

CREATE TABLE cms_revisions (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    document_id     uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    revision        bigint NOT NULL,
    format          smallint NOT NULL,
    schema_version  integer NOT NULL,
    document        jsonb NOT NULL,
    author_id       uuid NOT NULL,
    source          varchar(96) NOT NULL,
    document_hash   char(64) NOT NULL,
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT cms_revisions_pk PRIMARY KEY (installation_id, site_id, document_id, locale, revision),
    CONSTRAINT cms_revisions_variant_fk FOREIGN KEY (installation_id, site_id, document_id, locale)
        REFERENCES cms_document_variants (installation_id, site_id, document_id, locale) ON DELETE RESTRICT,
    CONSTRAINT cms_revisions_ck CHECK (
        revision > 0 AND format > 0 AND schema_version > 0 AND source <> ''
        AND document_hash ~ '^[0-9a-f]{64}$'
        AND (jsonb_typeof(document) = 'object'
          AND document @> jsonb_build_object('documentId', document_id::text, 'locale', locale, 'format', format, 'schemaVersion', schema_version)) IS TRUE
    )
);

CREATE TABLE cms_drafts (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    document_id     uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    base_revision   bigint NULL,
    version         bigint NOT NULL,
    document        jsonb NOT NULL,
    author_id       uuid NOT NULL,
    operation_key   varchar(128) COLLATE "C" NOT NULL,
    input_hash      char(64) NOT NULL,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT cms_drafts_pk PRIMARY KEY (installation_id, site_id, document_id, locale),
    CONSTRAINT cms_drafts_variant_fk FOREIGN KEY (installation_id, site_id, document_id, locale)
        REFERENCES cms_document_variants (installation_id, site_id, document_id, locale) ON DELETE RESTRICT,
    CONSTRAINT cms_drafts_base_fk FOREIGN KEY (installation_id, site_id, document_id, locale, base_revision)
        REFERENCES cms_revisions (installation_id, site_id, document_id, locale, revision) ON DELETE RESTRICT,
    CONSTRAINT cms_drafts_ck CHECK (
        version > 0 AND operation_key <> '' AND input_hash ~ '^[0-9a-f]{64}$'
        AND (jsonb_typeof(document) = 'object') IS TRUE
    )
);

CREATE TABLE cms_references (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    document_id     uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    revision        bigint NOT NULL,
    ordinal         integer NOT NULL,
    kind            varchar(32) COLLATE "C" NOT NULL,
    target          varchar(191) COLLATE "C" NOT NULL,
    location        jsonb NOT NULL,
    field_id        varchar(128) COLLATE "C" NOT NULL,
    CONSTRAINT cms_references_pk PRIMARY KEY (installation_id, site_id, document_id, locale, revision, ordinal),
    CONSTRAINT cms_references_rev_fk FOREIGN KEY (installation_id, site_id, document_id, locale, revision)
        REFERENCES cms_revisions (installation_id, site_id, document_id, locale, revision) ON DELETE RESTRICT,
    CONSTRAINT cms_references_ck CHECK (
        ordinal > 0 AND kind <> '' AND target <> '' AND field_id <> ''
        AND (jsonb_typeof(location) = 'object') IS TRUE
    )
);
CREATE INDEX cms_references_incoming_ix
    ON cms_references (installation_id, site_id, kind, target, locale, document_id, revision);
```

**Шаблон физической таблицы слоя 1 (`ct_{handle}` для `Blueprints`):**
```sql
-- Пример структуры, генерируемой off-web компилятором Blueprint (никакого runtime DDL из /admin!)
CREATE TABLE ct_article (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    id              uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    slug            varchar(191) COLLATE "C" NOT NULL,
    title           varchar(255) NOT NULL,
    custom_attrs    jsonb NOT NULL DEFAULT '{}'::jsonb,
    version         bigint NOT NULL DEFAULT 1,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT ct_article_pk PRIMARY KEY (installation_id, site_id, id, locale),
    CONSTRAINT ct_article_slug_uq UNIQUE (installation_id, site_id, locale, slug)
);
CREATE INDEX ct_article_attrs_gin ON ct_article USING gin (custom_attrs jsonb_path_ops);
```

**Критический SQL CAS-сохранения черновика (короткая память повтора):**
```sql
UPDATE cms_drafts
   SET document = CAST(:document AS jsonb),
       version = version + 1,
       author_id = :author_id,
       operation_key = :operation_key,
       input_hash = :input_hash,
       updated_at = clock_timestamp()
 WHERE installation_id = :i AND site_id = :s
   AND document_id = :doc AND locale = :l
   AND version = :expected_version
   AND operation_key <> :operation_key
RETURNING version;
-- При 0 строк перечитать под FOR UPDATE: различить exact replay, отзыв прав и 409 version_conflict!
```

**Критический SQL анализа влияния (CTE по точному `manifest` целевого `Release`):**
```sql
WITH selected AS (
    SELECT * FROM jsonb_to_recordset(CAST(:revision_map AS jsonb))
        AS x(document_id uuid, locale varchar(16), revision bigint)
)
SELECT r.document_id, r.locale, r.revision, r.ordinal, r.location, r.field_id
  FROM cms_references r
  JOIN selected x USING (document_id, locale, revision)
 WHERE r.installation_id = :i AND r.site_id = :s
   AND r.kind = :kind AND r.target = :target
 ORDER BY r.document_id, r.locale, r.ordinal;
```

## 2. `packages/publication` (`flexcms/publication:tenant`)

```sql
CREATE TABLE pub_releases (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    release_no      bigint NOT NULL,
    base_release_no bigint NULL,
    operation_key   varchar(128) COLLATE "C" NOT NULL,
    input_hash      char(64) NOT NULL,
    subject_id      uuid NOT NULL,
    impact_hash     char(64) NOT NULL,
    manifest        jsonb NOT NULL,
    manifest_hash   char(64) NOT NULL,
    event_id        uuid NOT NULL,
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT pub_releases_pk PRIMARY KEY (installation_id, site_id, release_no),
    CONSTRAINT pub_releases_cmd_uq UNIQUE (installation_id, site_id, operation_key),
    CONSTRAINT pub_releases_event_uq UNIQUE (event_id),
    CONSTRAINT pub_releases_base_fk FOREIGN KEY (installation_id, site_id, base_release_no)
        REFERENCES pub_releases (installation_id, site_id, release_no) ON DELETE RESTRICT,
    CONSTRAINT pub_releases_chain_ck CHECK (
        release_no > 0 AND operation_key <> ''
        AND ((release_no = 1 AND base_release_no IS NULL) OR (base_release_no = release_no - 1))
    ),
    CONSTRAINT pub_releases_hash_ck CHECK (
        input_hash ~ '^[0-9a-f]{64}$' AND manifest_hash ~ '^[0-9a-f]{64}$' AND impact_hash ~ '^[0-9a-f]{64}$'
        AND (jsonb_typeof(manifest) = 'object'
          AND jsonb_typeof(manifest->'documents') = 'object'
          AND jsonb_typeof(manifest->'routes') = 'array'
          AND jsonb_typeof(manifest->'placements') = 'array') IS TRUE
    )
);

CREATE TABLE pub_release_heads (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    release_no      bigint NULL,
    updated_at      timestamptz(6) NOT NULL,
    CONSTRAINT pub_release_heads_pk PRIMARY KEY (installation_id, site_id),
    CONSTRAINT pub_release_heads_rel_fk FOREIGN KEY (installation_id, site_id, release_no)
        REFERENCES pub_releases (installation_id, site_id, release_no) ON DELETE RESTRICT
);

CREATE TABLE pub_routes (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    release_no      bigint NOT NULL,
    normalized_path text COLLATE "C" NOT NULL,
    owner           varchar(64) COLLATE "C" NOT NULL,
    target          varchar(191) COLLATE "C" NOT NULL,
    kind            varchar(16) NOT NULL,
    indexable       boolean NOT NULL,
    CONSTRAINT pub_routes_pk PRIMARY KEY (installation_id, site_id, locale, release_no, normalized_path),
    CONSTRAINT pub_routes_external_uq UNIQUE (installation_id, site_id, release_no, normalized_path),
    CONSTRAINT pub_routes_rel_fk FOREIGN KEY (installation_id, site_id, release_no)
        REFERENCES pub_releases (installation_id, site_id, release_no) ON DELETE RESTRICT,
    CONSTRAINT pub_routes_kind_ck CHECK (
        kind IN ('canonical', 'redirect', 'gone')
        AND (NOT indexable OR kind = 'canonical')
        AND owner <> '' AND target <> '' AND locale <> ''
    ),
    CONSTRAINT pub_routes_path_ck CHECK (
        octet_length(normalized_path) BETWEEN 1 AND 1536
        AND normalized_path IS NFC NORMALIZED
        AND left(normalized_path, 1) = '/'
        AND position('//' IN normalized_path) = 0
        AND (normalized_path = '/' OR right(normalized_path, 1) <> '/')
    )
);

CREATE UNIQUE INDEX pub_routes_canonical_uq
    ON pub_routes (installation_id, site_id, locale, release_no, owner, target)
    WHERE kind = 'canonical';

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

CREATE CONSTRAINT TRIGGER pub_routes_redirect_ck
    AFTER INSERT ON pub_routes DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW WHEN (NEW.kind = 'redirect') EXECUTE FUNCTION pub_check_redirect();

CREATE TABLE pub_redirects (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    source_path     text COLLATE "C" NOT NULL,
    target_path     text COLLATE "C" NOT NULL,
    status_code     smallint NOT NULL DEFAULT 301,
    is_active       boolean NOT NULL DEFAULT true,
    created_at      timestamptz(6) NOT NULL,
    CONSTRAINT pub_redirects_uq UNIQUE (installation_id, site_id, locale, source_path),
    CONSTRAINT pub_redirects_ck CHECK (status_code IN (301, 302, 307, 308, 410))
);

CREATE TABLE pub_preview_tokens (
    token_hash      char(64) PRIMARY KEY,
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    document_id     uuid NOT NULL,
    locale          varchar(16) COLLATE "C" NOT NULL,
    draft_version   bigint NOT NULL,
    issued_by       uuid NOT NULL,
    expires_at      timestamptz(6) NOT NULL,
    consumed_at     timestamptz(6) NULL,
    CONSTRAINT pub_preview_tokens_ck CHECK (token_hash ~ '^[0-9a-f]{64}$')
);
```

**Атомарное переключение указателя `pub_release_heads`:**
```sql
UPDATE pub_release_heads
   SET release_no = :next_release_no, updated_at = clock_timestamp()
 WHERE installation_id = :i AND site_id = :s
   AND release_no IS NOT DISTINCT FROM CAST(:base_release_no AS bigint)
RETURNING release_no;
-- 0 строк -> полный ROLLBACK транзакции!
```
