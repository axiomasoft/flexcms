<?php

declare(strict_types=1);

namespace Flex\Setup\Http;

use Symfony\Component\HttpFoundation\Response;

final class ClosedInstallController
{
    public function __invoke(): Response
    {
        return new Response('Installer is closed.', 403, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
