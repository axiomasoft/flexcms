<?php

declare(strict_types=1);

namespace FlexCMS\Wire\Signing;

/** Host-provided cell-scoped key ring. Keep both active and retiring keys available for verification. */
interface KeyRingInterface
{
    public function signingKey(string $issuerCell): WireKey;

    public function verificationKey(string $issuerCell, string $kid): ?WireKey;
}
