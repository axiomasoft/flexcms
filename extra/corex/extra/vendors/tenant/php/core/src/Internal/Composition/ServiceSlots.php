<?php

declare(strict_types=1);

namespace Tenant\Internal\Composition;

use Packman\Attributes\Internal;
use Tenant\Contracts\Context\ContextCodec;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Internal\Validation\Validate;

/** @internal Canonical composition service slot identifiers and expected contracts. */
#[Internal]
final class ServiceSlots
{
    public const string RUNTIME_DEFAULT = 'tenant:runtime/default';

    public const string RESOLVER_DEFAULT = 'tenant:resolver/default';

    public const string CODEC_DEFAULT = 'tenant:codec/default';

    public const string BINDING_DEFAULT = 'tenant:binding/default';

    public const string EXTENSION_PREFIX = 'tenant:extension/';

    /** @var array<string, class-string> */
    private const array FIXED_SLOTS = [
        self::RUNTIME_DEFAULT => TenantRuntime::class,
        self::RESOLVER_DEFAULT => ContextResolver::class,
        self::CODEC_DEFAULT => ContextCodec::class,
        self::BINDING_DEFAULT => BindingVerifier::class,
    ];

    public static function extension(string $type, int $version): string
    {
        return self::EXTENSION_PREFIX.$type.'/'.$version;
    }

    /** @return class-string|null */
    public static function expectedInterface(string $slot): ?string
    {
        if (isset(self::FIXED_SLOTS[$slot])) {
            return self::FIXED_SLOTS[$slot];
        }

        if (preg_match('~^tenant:extension/([a-z][a-z0-9._-]*:[a-z][a-z0-9._/-]*)/([1-9][0-9]*)$~D', $slot, $matches) === 1
            && Validate::isQualifiedId($matches[1])) {
            return ExtensionDecoder::class;
        }

        return null;
    }
}
