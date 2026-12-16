<?php

declare(strict_types=1);

namespace FlexCMS\Content;

use FlexCMS\Content\Documents\CollectReferences;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Internal\ContentAuthorizer;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Content\Preview\PreviewTicketStore;
use Illuminate\Support\ServiceProvider;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

/**
 * Registers CMS Content SchemaSetProvider, views, and stateless services.
 * Never loads migrations implicitly via loadMigrationsFrom(), never runs DDL in web requests,
 * and never imports Storefront or Publication from its constructor/register().
 */
final class ContentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag((new ContentModule())->schemaSetProviders(), SchemaSetProvider::class);

        $this->app->singleton(ResolveField::class);
        $this->app->singleton(CollectReferences::class);
        $this->app->singleton(ContentAuthorizer::class);
        $this->app->scoped(DocumentRows::class, static fn (): DocumentRows => new DocumentRows());
        $this->app->scoped(PreviewTicketStore::class, static fn (): PreviewTicketStore => new PreviewTicketStore());
    }

    public function boot(): void
    {
        if ($this->app->bound('view')) {
            $this->app['view']->addNamespace('content', dirname(__DIR__).'/resources/views');
        }
    }
}
