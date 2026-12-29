<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $products = $this->table('products');
        $variants = $this->table('variants');
        $listings = $this->table('listings');
        $attrIndex = $this->table('attribute_index');
        $storefront = $this->table('storefront_products');
        $categoryProducts = $this->table('category_products');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($products, static function (Blueprint $table) use ($products): void {
                $table->index(['status', 'handle', 'id'], "{$products}_st_handle_id_ix");
                $table->index(['status', 'created_at', 'id'], "{$products}_st_created_id_ix");
                $table->index(['product_type_id', 'status', 'handle', 'id'], "{$products}_type_st_hdl_ix");
            });

            $this->schema()->table($variants, static function (Blueprint $table) use ($variants): void {
                $table->index(['product_id', 'status', 'position', 'id'], "{$variants}_prod_st_pos_ix");
            });

            $this->schema()->table($attrIndex, static function (Blueprint $table) use ($attrIndex): void {
                $table->index(['product_id', 'attribute_id', 'variant_id'], "{$attrIndex}_prod_attr_var_ix");
            });

            $this->schema()->table($storefront, static function (Blueprint $table) use ($storefront): void {
                $table->index(['channel_id', 'locale', 'in_stock', 'product_id'], "{$storefront}_ch_loc_st_id_ix");
                $table->index(['channel_id', 'locale', 'price_min_minor', 'price_max_minor', 'product_id'], "{$storefront}_ch_loc_pr_id_ix");
            });

            $this->schema()->table($categoryProducts, static function (Blueprint $table) use ($categoryProducts): void {
                $table->index(['product_id', 'category_id'], "{$categoryProducts}_prod_cat_ix");
            });

            return;
        }

        // Trigram GIN indexes accelerate substring ILIKE search across 1M+ products, SKUs, and terms.
        $this->db()->statement('create extension if not exists pg_trgm');

        // Maintain a trigger-backed searchable text column because jsonb::text is STABLE, not IMMUTABLE.
        $searchFn = "{$products}_sync_search_text_fn";
        $searchTrg = "{$products}_sync_search_text_tg";

        $this->db()->statement("alter table \"{$products}\" add column if not exists search_text text not null default ''");

        $this->db()->statement(<<<SQL
            create or replace function "{$searchFn}"() returns trigger language plpgsql as \$\$
            begin
                new.search_text := coalesce(new.handle, '')
                    || ' ' || coalesce(new.name::text, '')
                    || ' ' || coalesce(new.description::text, '');
                return new;
            end;
            \$\$
            SQL);

        $this->db()->statement("drop trigger if exists \"{$searchTrg}\" on \"{$products}\"");
        $this->db()->statement(<<<SQL
            create trigger "{$searchTrg}"
            before insert or update of handle, name, description on "{$products}"
            for each row execute function "{$searchFn}"()
            SQL);

        // Backfill any pre-existing rows when upgrading an existing catalog database.
        $this->db()->statement(<<<SQL
            update "{$products}"
            set search_text = coalesce(handle, '')
                || ' ' || coalesce(name::text, '')
                || ' ' || coalesce(description::text, '')
            where search_text = ''
            SQL);

        // Products: keyset browse & newest/oldest sorts + trigram search.
        $this->db()->statement("create index if not exists \"{$products}_st_handle_id_ix\" on \"{$products}\" (status, handle, id)");
        $this->db()->statement("create index if not exists \"{$products}_act_handle_id_ix\" on \"{$products}\" (handle, id) where status = 'active'");
        $this->db()->statement("create index if not exists \"{$products}_st_created_id_ix\" on \"{$products}\" (status, created_at desc, id desc)");
        $this->db()->statement("create index if not exists \"{$products}_act_created_id_ix\" on \"{$products}\" (created_at desc, id desc) where status = 'active'");
        $this->db()->statement("create index if not exists \"{$products}_type_st_hdl_ix\" on \"{$products}\" (product_type_id, status, handle, id)");
        $this->db()->statement("create index if not exists \"{$products}_handle_trgm_ix\" on \"{$products}\" using gin (handle gin_trgm_ops)");
        $this->db()->statement("create index if not exists \"{$products}_search_trgm_ix\" on \"{$products}\" using gin (search_text gin_trgm_ops)");

        // Variants: active variant lookups + SKU trigram search.
        $this->db()->statement("create index if not exists \"{$variants}_act_prod_id_ix\" on \"{$variants}\" (product_id, id) where status = 'active'");
        $this->db()->statement("create index if not exists \"{$variants}_prod_st_pos_ix\" on \"{$variants}\" (product_id, status, position, id)");
        $this->db()->statement("create index if not exists \"{$variants}_act_sku_trgm_ix\" on \"{$variants}\" using gin (sku gin_trgm_ops) where status = 'active'");

        // Listings: covering partial index for channel visibility checks and storefront projection scans.
        $this->db()->statement(<<<SQL
            create index if not exists "{$listings}_live_ch_prod_ix"
            on "{$listings}" (channel_id, product_id)
            include (available_from, available_until)
            where status = 'published'
            SQL);

        // Attribute index: partial covering indexes for index-only scans on 3M+ rows + term trigram search.
        $this->db()->statement("create index if not exists \"{$attrIndex}_choice_cov_ix\" on \"{$attrIndex}\" (attribute_id, choice_id, product_id, variant_id) where choice_id is not null");
        $this->db()->statement("create index if not exists \"{$attrIndex}_num_cov_ix\" on \"{$attrIndex}\" (attribute_id, num, product_id, variant_id) where num is not null");
        $this->db()->statement("create index if not exists \"{$attrIndex}_flag_cov_ix\" on \"{$attrIndex}\" (attribute_id, flag, product_id, variant_id) where flag is not null");
        $this->db()->statement("create index if not exists \"{$attrIndex}_day_cov_ix\" on \"{$attrIndex}\" (attribute_id, day, product_id, variant_id) where day is not null");
        $this->db()->statement("create index if not exists \"{$attrIndex}_term_cov_ix\" on \"{$attrIndex}\" (attribute_id, term, product_id, variant_id) where term is not null");
        $this->db()->statement("create index if not exists \"{$attrIndex}_prod_attr_var_ix\" on \"{$attrIndex}\" (product_id, attribute_id, variant_id)");
        $this->db()->statement("create index if not exists \"{$attrIndex}_term_trgm_ix\" on \"{$attrIndex}\" using gin (term gin_trgm_ops) where term is not null");

        // Storefront projection: functional handle lookup + filtered keyset pagination covering indexes.
        $this->db()->statement("create index if not exists \"{$storefront}_ch_loc_hdl_ix\" on \"{$storefront}\" (channel_id, locale, (snapshot ->> 'handle'))");
        $this->db()->statement("create index if not exists \"{$storefront}_ch_loc_st_id_ix\" on \"{$storefront}\" (channel_id, locale, in_stock, product_id)");
        $this->db()->statement("create index if not exists \"{$storefront}_ch_loc_pr_id_ix\" on \"{$storefront}\" (channel_id, locale, price_min_minor, price_max_minor, product_id)");

        // Category products: reverse covering lookup.
        $this->db()->statement("create index if not exists \"{$categoryProducts}_prod_cat_ix\" on \"{$categoryProducts}\" (product_id, category_id)");
    }

    public function down(): void
    {
        $products = $this->table('products');
        $variants = $this->table('variants');
        $listings = $this->table('listings');
        $attrIndex = $this->table('attribute_index');
        $storefront = $this->table('storefront_products');
        $categoryProducts = $this->table('category_products');

        if ($this->db()->getDriverName() !== 'pgsql') {
            $this->schema()->table($categoryProducts, static fn (Blueprint $t) => $t->dropIndex("{$categoryProducts}_prod_cat_ix"));
            $this->schema()->table($storefront, static function (Blueprint $t) use ($storefront): void {
                $t->dropIndex("{$storefront}_ch_loc_pr_id_ix");
                $t->dropIndex("{$storefront}_ch_loc_st_id_ix");
            });
            $this->schema()->table($attrIndex, static fn (Blueprint $t) => $t->dropIndex("{$attrIndex}_prod_attr_var_ix"));
            $this->schema()->table($variants, static fn (Blueprint $t) => $t->dropIndex("{$variants}_prod_st_pos_ix"));
            $this->schema()->table($products, static function (Blueprint $t) use ($products): void {
                $t->dropIndex("{$products}_type_st_hdl_ix");
                $t->dropIndex("{$products}_st_created_id_ix");
                $t->dropIndex("{$products}_st_handle_id_ix");
            });

            return;
        }

        $indexes = [
            "{$categoryProducts}_prod_cat_ix",
            "{$storefront}_ch_loc_pr_id_ix",
            "{$storefront}_ch_loc_st_id_ix",
            "{$storefront}_ch_loc_hdl_ix",
            "{$attrIndex}_term_trgm_ix",
            "{$attrIndex}_prod_attr_var_ix",
            "{$attrIndex}_term_cov_ix",
            "{$attrIndex}_day_cov_ix",
            "{$attrIndex}_flag_cov_ix",
            "{$attrIndex}_num_cov_ix",
            "{$attrIndex}_choice_cov_ix",
            "{$listings}_live_ch_prod_ix",
            "{$variants}_act_sku_trgm_ix",
            "{$variants}_prod_st_pos_ix",
            "{$variants}_act_prod_id_ix",
            "{$products}_search_trgm_ix",
            "{$products}_handle_trgm_ix",
            "{$products}_type_st_hdl_ix",
            "{$products}_act_created_id_ix",
            "{$products}_st_created_id_ix",
            "{$products}_st_handle_id_ix",
        ];

        foreach ($indexes as $index) {
            $this->db()->statement("drop index if exists \"{$index}\"");
        }

        $searchFn = "{$products}_sync_search_text_fn";
        $searchTrg = "{$products}_sync_search_text_tg";
        $this->db()->statement("drop trigger if exists \"{$searchTrg}\" on \"{$products}\"");
        $this->db()->statement("drop function if exists \"{$searchFn}\"()");
        $this->db()->statement("alter table \"{$products}\" drop column if exists search_text");
    }
};
