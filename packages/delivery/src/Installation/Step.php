<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Installation;

enum Step: string
{
    case Marker = 'marker';
    case Route = 'route';
    case Site = 'site';
    case Admin = 'admin';
    case Module = 'module';
    case Role = 'role';
    case Page = 'page';
    case Publication = 'publication';
    case Ready = 'ready';

    /** @return array<string, mixed> */
    public function key(InstallPlan $plan): array
    {
        return ['installation_id' => $plan->installation, 'operation_id' => $plan->operation, 'step' => $this->value.'.v1',
            'site_id' => in_array($this, [self::Marker, self::Route], true) ? null : $plan->site,
            'input_hash' => hash('sha256', $plan->digest.'/'.$this->value.'.v1'), 'attempt' => 1];
    }
}
