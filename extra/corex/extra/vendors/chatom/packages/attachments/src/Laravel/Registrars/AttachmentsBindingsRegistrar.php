<?php

declare(strict_types=1);

namespace Chatom\Attachments\Laravel\Registrars;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;

/** Registers internal repository bindings for Chatom attachments. */
#[Internal('Package registrar invoked by AttachmentsServiceProvider.')]
final class AttachmentsBindingsRegistrar implements PackageRegistrar
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if ($app->make(PluginInspector::class)->facetsOf(AttachmentsPlugin::ID) !== null) {
            $app->bind(AttachmentStoreRepository::class, EloquentAttachmentStoreRepository::class);
        }
    }
}
