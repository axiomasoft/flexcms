# DDL 03: Единая вертикаль Media/DAM (`Vaulter` → `core/media` → `packages/media`)

> Владельцы: `vaulter/media` (read-only: `v_blobs`, `v_blob_references`), `core/media` (`med_*`), `packages/media` (`cms_med_*`). Заменяет legacy `mga_sources` и `mga_grants` ([ADR-007](../../adr/ADR-007-unified-media-dam-over-vaulter.md), [K06](../contracts/K06-media-dam-delivery-and-svg-security.md)).

## 1. Слой DAM-ядра (`core/media`, `corex/media:tenant`)

Существующие `med_files`, `med_relations`, `med_operations`, `med_conversions` расширяются под clean-slate DAM, плюс добавляются 4 таблицы: `med_folders`, `med_tags`, `med_file_tags`, **`med_tombstones`**.

```sql
CREATE TABLE med_folders (
    id                 uuid PRIMARY KEY,
    installation_id    uuid NOT NULL,
    scope_type         varchar(32) COLLATE "C" NOT NULL,
    scope_id           uuid NOT NULL,
    parent_id          uuid NULL,
    name               varchar(160) NOT NULL,
    path               text COLLATE "C" NOT NULL,
    default_visibility varchar(16) NOT NULL DEFAULT 'public',
    created_at         timestamptz(6) NOT NULL,
    updated_at         timestamptz(6) NOT NULL,
    CONSTRAINT med_folders_parent_fk FOREIGN KEY (parent_id) REFERENCES med_folders (id) ON DELETE RESTRICT,
    CONSTRAINT med_folders_path_uq UNIQUE (installation_id, scope_type, scope_id, path),
    CONSTRAINT med_folders_ck CHECK (default_visibility IN ('public', 'protected', 'private'))
);

CREATE TABLE med_files (
    id                 uuid PRIMARY KEY,
    installation_id    uuid NOT NULL,
    scope_type         varchar(32) COLLATE "C" NOT NULL,
    scope_id           uuid NOT NULL,
    folder_id          uuid NULL,
    short_id           varchar(22) COLLATE "C" NOT NULL,
    slug               varchar(160) COLLATE "C" NOT NULL,
    request_key        char(64) NOT NULL,
    blob_id            varchar(128) NULL,
    sha256             char(64) NOT NULL,
    mime_type          varchar(255) NOT NULL,
    kind               varchar(32) NOT NULL,
    size_bytes         bigint NOT NULL,
    width              integer NULL,
    height             integer NULL,
    focal_x            numeric(5,4) NOT NULL DEFAULT 0.5000,
    focal_y            numeric(5,4) NOT NULL DEFAULT 0.5000,
    visibility         varchar(16) NOT NULL DEFAULT 'public',
    status             varchar(16) NOT NULL DEFAULT 'active',
    alt_default        varchar(500) NOT NULL DEFAULT '',
    title              varchar(255) NOT NULL DEFAULT '',
    search_tsv         tsvector NULL,
    version            bigint NOT NULL DEFAULT 1,
    uploaded_by        uuid NULL,
    deleted_at         timestamptz(6) NULL,
    revoked_at         timestamptz(6) NULL,
    created_at         timestamptz(6) NOT NULL,
    updated_at         timestamptz(6) NOT NULL,
    CONSTRAINT med_files_folder_fk FOREIGN KEY (folder_id) REFERENCES med_folders (id) ON DELETE RESTRICT,
    CONSTRAINT med_files_short_uq UNIQUE (installation_id, scope_id, short_id),
    CONSTRAINT med_files_request_uq UNIQUE (installation_id, scope_type, scope_id, request_key),
    CONSTRAINT med_files_ck CHECK (
        visibility IN ('public', 'protected', 'private')
        AND status IN ('uploading', 'scanning', 'active', 'quarantined', 'revoked')
        AND focal_x BETWEEN 0 AND 1 AND focal_y BETWEEN 0 AND 1
        AND size_bytes >= 0 AND sha256 ~ '^[0-9a-f]{64}$'
    )
);
CREATE INDEX med_files_search_gin ON med_files USING gin (search_tsv);
CREATE INDEX med_files_title_trgm ON med_files USING gin (title gin_trgm_ops);
CREATE INDEX med_files_scope_folder_ix ON med_files (installation_id, scope_id, folder_id) WHERE deleted_at IS NULL;

CREATE TABLE med_tags (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    scope_id        uuid NOT NULL,
    slug            varchar(64) COLLATE "C" NOT NULL,
    label           varchar(120) NOT NULL,
    CONSTRAINT med_tags_uq UNIQUE (installation_id, scope_id, slug)
);

CREATE TABLE med_file_tags (
    file_id uuid NOT NULL REFERENCES med_files (id) ON DELETE CASCADE,
    tag_id  uuid NOT NULL REFERENCES med_tags (id) ON DELETE CASCADE,
    CONSTRAINT med_file_tags_pk PRIMARY KEY (file_id, tag_id)
);

-- Внеполосный журнал отзывов в core/media (не требует правок в extra/vendors/vaulter!)
CREATE TABLE med_tombstones (
    id              uuid PRIMARY KEY,
    installation_id uuid NOT NULL,
    scope_type      varchar(32) COLLATE "C" NOT NULL,
    scope_id        uuid NOT NULL,
    file_id         uuid NOT NULL,
    file_version    bigint NULL,
    reason          varchar(64) NOT NULL,
    restore_epoch   char(64) NOT NULL,
    revoked_by      uuid NULL,
    revoked_at      timestamptz(6) NOT NULL,
    replayed_at     timestamptz(6) NULL,
    CONSTRAINT med_tombstones_uq UNIQUE (installation_id, scope_type, scope_id, file_id),
    CONSTRAINT med_tombstones_ck CHECK (restore_epoch ~ '^[0-9a-f]{64}$' AND reason <> '')
);
CREATE INDEX med_tombstones_epoch_ix ON med_tombstones (installation_id, restore_epoch, revoked_at);
```

*(Существующие `med_relations`, `med_operations`, `med_conversions` сохраняют структуру `corex/media:tenant`, дополняются `scope_id uuid` и `focal_hash char(16)` в уникальном индексе `med_conversions`, чтобы смена `focal_x/y` гарантированно создавала новый `spec_hash`.)*

## 2. Веб-слой доставки (`packages/media`, `flexcms/media:tenant`)

```sql
CREATE TABLE cms_med_presets (
    installation_id uuid NOT NULL,
    site_id         uuid NOT NULL,
    preset_key      varchar(64) COLLATE "C" NOT NULL,
    width           integer NOT NULL,
    height          integer NULL,
    fit             varchar(16) NOT NULL DEFAULT 'cover',
    formats         jsonb NOT NULL DEFAULT '["webp","jpeg"]'::jsonb,
    quality         smallint NOT NULL DEFAULT 82,
    spec_hash       char(16) NOT NULL,
    CONSTRAINT cms_med_presets_pk PRIMARY KEY (installation_id, site_id, preset_key),
    CONSTRAINT cms_med_presets_ck CHECK (
        width BETWEEN 16 AND 4096
        AND (height IS NULL OR height BETWEEN 16 AND 4096)
        AND fit IN ('cover', 'contain', 'scale')
        AND quality BETWEEN 30 AND 95
    )
);

CREATE TABLE cms_med_placements (
    id                 uuid PRIMARY KEY,
    installation_id    uuid NOT NULL,
    site_id            uuid NOT NULL,
    file_id            uuid NOT NULL,
    file_version       bigint NOT NULL,
    owner_kind         varchar(32) COLLATE "C" NOT NULL,
    owner_id           varchar(191) COLLATE "C" NOT NULL,
    slot_key           varchar(128) COLLATE "C" NOT NULL,
    visibility         varchar(16) NOT NULL,
    first_published_at timestamptz(6) NULL,
    revoked_at         timestamptz(6) NULL,
    created_at         timestamptz(6) NOT NULL,
    CONSTRAINT cms_med_placements_uq UNIQUE (installation_id, site_id, owner_kind, owner_id, slot_key, file_id),
    CONSTRAINT cms_med_placements_ck CHECK (
        visibility IN ('public', 'protected', 'private') AND file_version > 0
    )
);
CREATE INDEX cms_med_placements_file_ix ON cms_med_placements (installation_id, site_id, file_id);
```

## 3. Критические SQL: отзыв с изоляцией сайтов и 5-этапный GC

```sql
-- Отзыв на сайте A: НЕ затрагивает сайт B даже при общем SHA-256 в v_blobs!
INSERT INTO med_tombstones (id, installation_id, scope_type, scope_id, file_id, reason, restore_epoch, revoked_by, revoked_at)
VALUES (:id, :inst, 'site', :site_a, :file_id, :reason, :epoch, :actor, clock_timestamp())
ON CONFLICT (installation_id, scope_type, scope_id, file_id) DO NOTHING;

UPDATE med_files
   SET status = 'revoked', revoked_at = clock_timestamp(), updated_at = clock_timestamp()
 WHERE installation_id = :inst AND scope_id = :site_a AND id = :file_id
   AND status <> 'revoked';

-- Выбор кандидатов 5-этапного GC (после проверки AssetUsageProvider и DeletionBlocker)
SELECT f.id, f.blob_id
  FROM med_files f
 WHERE f.deleted_at IS NOT NULL
   AND f.deleted_at < clock_timestamp() - make_interval(hours => :grace_hours)
   AND NOT EXISTS (
       SELECT 1 FROM med_relations r WHERE r.file_id = f.id
   )
 ORDER BY f.deleted_at ASC
 LIMIT :batch_size
   FOR UPDATE SKIP LOCKED;
-- После подтверждения 0 использований: BlobPins::releaseOwner('corex.media.file', ...) -> BlobGarbageCollector::collect()
```
