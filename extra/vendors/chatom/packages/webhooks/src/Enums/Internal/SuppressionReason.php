<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums\Internal;

use Packman\Attributes\Internal;

/**
 * Bounded reasons stored on a suppressed delivery. These are metric labels:
 * never an exception message, URL, or secret.
 */
#[Internal]
enum SuppressionReason: string
{
    case EndpointDisabled = 'endpoint_disabled';
    case EndpointRevoked = 'endpoint_revoked';
    case DestinationRevised = 'destination_revised';
    case EventUnsubscribed = 'event_unsubscribed';
    case ScopeDenied = 'scope_denied';
    case SchemeDenied = 'scheme_denied';
    case UserinfoDenied = 'userinfo_denied';
    case UrlAmbiguous = 'url_ambiguous';
    case PortDenied = 'port_denied';
    case DnsFailed = 'dns_failed';
    case EgressProfileUnknown = 'egress_profile_unknown';
    case AddressDenied = 'address_denied';
    case RebindingDenied = 'rebinding_denied';
    case RedirectDenied = 'redirect_denied';
    case RedirectLimit = 'redirect_limit';
    case PayloadTooLarge = 'payload_too_large';
    case PayloadInvalid = 'payload_invalid';
}
