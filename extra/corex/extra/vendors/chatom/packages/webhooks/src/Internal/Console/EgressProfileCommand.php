<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Operator authority, with the same revision and audit operation as the Gate path. */
#[Internal]
final class EgressProfileCommand extends Command
{
    protected $signature = 'chatom:webhooks:egress-profile
        {endpoint : Endpoint identifier in the selected space}
        {profile? : Configured profile name, or public}
        {--clear : Restore the implicit public profile}
        {--space=default : Space owning the endpoint ledger}';

    protected $description = 'Assign or clear an audited webhook egress profile';

    public function handle(EndpointAudience $audience, EgressProfiles $policy, SpaceDefinitions $spaces): int
    {
        $name = $this->argument('profile');

        if (($this->option('clear') && $name !== null) || (! $this->option('clear') && $name === null)) {
            $this->error('Specify one profile or --clear.');

            return self::FAILURE;
        }

        $profile = $this->option('clear') ? null : (string) $name;

        if (! $policy->profile($profile) instanceof EgressProfile) {
            $this->error('egress_profile_unknown');

            return self::FAILURE;
        }

        $space = $spaces->get(SpaceId::from((string) $this->option('space')));
        $model = WebhookStorage::endpoint($space);
        $id = StoredValue::string($this->argument('endpoint'));
        $endpoint = $model->acceptsChatomKey($id) ? $model->newQuery()->find($id) : null;

        if ($endpoint === null) {
            $this->error('endpoint_not_found');

            return self::FAILURE;
        }

        try {
            $audience->assignEgressProfile($endpoint, $profile, ActorRef::of('system', 'cli'), operator: true);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('egress_profile_changed');

        return self::SUCCESS;
    }
}
