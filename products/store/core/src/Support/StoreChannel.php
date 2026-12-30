<?php

declare(strict_types=1);

namespace FlexStore\Core\Support;

use FlexCMS\Foundation\Context\ExecutionContext;

final class StoreChannel
{
    /** @return array<string, mixed>|null */
    public static function fromContext(ExecutionContext $context): ?array
    {
        if (function_exists('app') && app()->bound('store.channel.attributes')) {
            $attr = app('store.channel.attributes');
            if (is_array($attr)) {
                /** @var array<string, mixed> $attr */
                return $attr;
            }
        }

        $configured = config('store.channels.'.$context->scope->scopeId);
        if (is_array($configured)) {
            /** @var array<string, mixed> $configured */
            return $configured;
        }

        $defaultChannel = config('store.channel');
        if (is_string($defaultChannel) && $defaultChannel !== '' && $context->channel === $defaultChannel) {
            return [
                'storeId' => $context->scope->scopeId,
                'sellerId' => $context->tenantId,
                'channel' => $context->channel,
            ];
        }

        return null;
    }
}
