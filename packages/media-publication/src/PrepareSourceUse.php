<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication;

use FlexCMS\MediaPublication\Internal\Access;
use FlexCMS\Sites\{Denied, SiteScope, Viewer};
use Illuminate\Support\Facades\DB;

final readonly class PrepareSourceUse
{
    public function handle(SiteScope $site, Viewer $viewer, string $fileId, string $consumer, string $instance, string $slot = 'image'): PreparedGrant
    {
        // Admission precedes lookup/conversion. Conversion must start outside a write transaction.
        $revision = Access::write($site, $viewer, 'publish', function () use ($site, $viewer, $consumer) {
            app(\FlexCMS\Sites\Authorize::class)->handle($site, $viewer,
                new \FlexCMS\Sites\ActionRequest('pages', 'edit', ['title'], $consumer))->enforce();
            return DB::table('sit_nodes')->where($site->key()->columns())->where('id', $consumer)->value('version')
                ?? throw new Denied('consumer', 404);
        });
        $source = app(SourceLibrary::class)->source($site, $viewer, $fileId);
        $conversion = app(AllowPublication::class)->handle($site, $viewer, $source);
        $useId = hash('sha256', json_encode(['library.use.v1', $site->locale, $consumer, $instance, $slot,
            $source->fileId, $source->version], JSON_THROW_ON_ERROR));
        return app(PrepareGrant::class)->handle($site, $viewer,
            new ImageUse($source, $conversion, $consumer, $revision, $useId, $instance, $slot));
    }
}
