<?php

declare(strict_types=1);

use Commerz\Schema\CommerzMigration;
use Illuminate\Database\Schema\Blueprint;
use Packman\Schema\Data\Compiler\ConstraintNames;

return new class extends CommerzMigration
{
    public function up(): void
    {
        $carts = $this->table('carts');

        $this->schema()->table($carts, static function (Blueprint $table): void {
            $table->integer('last_quoted_version')->nullable();
            $table->char('last_quoted_terms_hash', 64)->nullable();
        });

        $this->check($carts, 'last_quoted_version_positive', 'last_quoted_version is null or last_quoted_version >= 1');

        $offers = $this->create('checkout_offers', function (Blueprint $table): void {
            $this->uuidPrimary($table);
            $table->uuid('cart_id');
            $table->integer('cart_version');
            $table->text('scope_ref');
            $table->text('subject_ref');
            $table->string('terms_version', 32);
            $table->jsonb('terms');
            $table->char('terms_hash', 64);
            $table->jsonb('execution_refs');
            $table->char('currency', 3);
            $table->bigInteger('total_minor');
            $table->timestampTz('issued_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->uuid('accepted_order_id')->nullable();
            $table->timestampTz('accepted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $this->index($table, ['cart_id', 'issued_at']);
        });

        $this->check($offers, 'cart_version_positive', 'cart_version >= 1');
        $this->check($offers, 'total_non_negative', 'total_minor >= 0');
        $this->check($offers, 'currency_valid', "currency ~ '^[A-Z]{3}$'");
        $this->check($offers, 'terms_object', "jsonb_typeof(terms) = 'object'");
        $this->check($offers, 'execution_refs_object', "jsonb_typeof(execution_refs) = 'object'");
        $this->check($offers, 'window_valid', 'expires_at > issued_at');
        $this->check($offers, 'accepted_pair', '(accepted_order_id is null) = (accepted_at is null)');

        $orderUq = ConstraintNames::unique($offers, 'accepted_order_id');
        $cartUq = ConstraintNames::unique($offers, 'accepted_cart_id');
        $this->db()->statement("create unique index \"{$orderUq}\" on \"{$offers}\" (accepted_order_id) where accepted_order_id is not null");
        $this->db()->statement("create unique index \"{$cartUq}\" on \"{$offers}\" (cart_id) where accepted_order_id is not null");
    }

    public function down(): void
    {
        $this->drop('checkout_offers');

        $carts = $this->table('carts');
        $check = ConstraintNames::check($carts, 'last_quoted_version_positive');
        $this->db()->statement("alter table \"{$carts}\" drop constraint if exists \"{$check}\"");

        $this->schema()->table($carts, static function (Blueprint $table): void {
            $table->dropColumn(['last_quoted_version', 'last_quoted_terms_hash']);
        });
    }
};
