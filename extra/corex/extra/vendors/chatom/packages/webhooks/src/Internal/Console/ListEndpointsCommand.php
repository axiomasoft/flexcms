<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Illuminate\Console\Command;
use Packman\Attributes\Internal;

/** One keyset page of the endpoints of a space; the signing secret is never read into the output. */
#[Internal]
final class ListEndpointsCommand extends Command
{
    private const int LIMIT_CAP = 100;

    protected $signature = 'chatom:webhooks:list
        {--space=default : Space owning the endpoints}
        {--limit=20 : Page size, at most 100}
        {--cursor= : Identifier the previous page ended on}
        {--json : Print the page as JSON}';

    protected $description = 'List webhook endpoints of a space, one page at a time';

    public function handle(SpaceDefinitions $spaces): int
    {
        $space = SpaceId::from(StoredValue::string($this->option('space')));
        $limit = max(1, min(self::LIMIT_CAP, StoredValue::integer($this->option('limit'))));
        $cursor = StoredValue::string($this->option('cursor') ?? '');
        $model = WebhookStorage::endpoint($spaces->get($space));
        $query = $model->newQuery()
            ->select([$model->getKeyName(), 'url', 'events', 'is_active', 'revoked_at', 'secret_version'])
            ->where('space', $space->value)
            ->orderBy($model->getKeyName())
            ->limit($limit + 1);

        if ($cursor !== '') {
            if (! $model->acceptsChatomKey($cursor)) {
                $this->error('cursor_invalid');

                return self::FAILURE;
            }

            $query->where($model->getKeyName(), '>', $model->getKeyType() === 'int' ? (int) $cursor : $cursor);
        }

        $endpoints = $query->get();
        $more = $endpoints->count() > $limit;
        $rows = [];

        foreach ($endpoints->take($limit) as $endpoint) {
            $rows[] = [
                'id' => StoredValue::string($endpoint->getKey()),
                'url' => $endpoint->url,
                'events' => $endpoint->events,
                'active' => $endpoint->is_active,
                'revoked_at' => $endpoint->revoked_at?->toAtomString(),
                'secret_version' => $endpoint->secret_version,
            ];
        }

        $next = $more && $rows !== [] ? $rows[array_key_last($rows)]['id'] : null;

        if ($this->option('json')) {
            $this->line(json_encode(['data' => $rows, 'next_cursor' => $next], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($rows as $row) {
            $this->line(sprintf('%s %s %s [%s]', $row['id'], $row['active'] ? 'active' : 'disabled', $row['url'], implode(',', $row['events'])));
        }

        if ($next !== null) {
            $this->line("next-cursor: {$next}");
        }

        return self::SUCCESS;
    }
}
