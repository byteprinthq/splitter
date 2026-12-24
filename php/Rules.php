<?php

declare(strict_types=1);

namespace Splitter;

use Illuminate\Support\Collection;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Egg as PanelEgg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What the owner of the panel decided. */
final class Rules
{
    public const array DEFAULTS = ['who' => 'all', 'who_eggs' => [], 'who_tags' => [], 'who_servers' => [], 'most' => 4, 'memory' => 512, 'cpu' => 25, 'disk' => 1024,
        'eggs' => 'same', 'port_on_top' => true, 'subusers' => false, 'nodes' => []];

    /** @return array<string, list<mixed>> */
    public static function checks(): array
    {
        return [
            'who' => ['required', 'in:all,eggs,tags,servers'],
            'who_eggs' => ['present', 'array', 'max:1000'], 'who_eggs.*' => ['integer', 'exists:eggs,id'],
            'who_tags' => ['present', 'array', 'max:1000'], 'who_tags.*' => ['integer', 'exists:tags,id'],
            'who_servers' => ['present', 'array', 'max:5000'], 'who_servers.*' => ['integer', 'exists:servers,id'],
            'most' => ['required', 'integer', 'between:1,50'],
            'memory' => ['required', 'integer', 'between:1,10000000'],
            'cpu' => ['required', 'integer', 'between:1,100000'],
            'disk' => ['required', 'integer', 'between:1,100000000'],
            'eggs' => ['required', 'in:same,chosen,all'],
            'nodes' => ['present', 'array', 'max:1000'], 'nodes.*' => ['integer', 'exists:nodes,id'],
            'port_on_top' => ['required', 'boolean'],
            'subusers' => ['required', 'boolean'],
        ];
    }

    public static function get(string $key): mixed
    {
        return Extensions::settings('splitter')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key];
    }

    /** Whether the owner lets this server be split. */
    public static function allows(Server $server): bool
    {
        $has = fn (string $key, array $values): bool => array_intersect(array_map(strval(...), (array) self::get($key)), array_map(strval(...), $values)) !== [];

        return match (self::get('who')) {
            'eggs' => $has('who_eggs', [$server->egg_id]),
            'tags' => $has('who_tags', $server->egg?->tags->modelKeys() ?? []),
            'servers' => $has('who_servers', [$server->id]),
            default => true,
        };
    }

    /** Most parts of one server: the number of the rules, or the one of the server's plan when that is lower. */
    public static function most(Server $server): int
    {
        return min((int) self::get('most'), (int) Allowed::limit($server, 'parts', 50));
    }

    /** Whether this person may change something here, beside the right for it. */
    public static function trusts(User $user, Server $server): bool
    {
        return $user->root_admin || $user->id === $server->owner_id || self::get('subusers');
    }

    /**
     * The smallest sizes for each of these eggs.
     *
     * @param  list<int>  $eggs
     * @return array<int, array{memory: int, cpu: int, disk: int}>
     */
    public static function least(array $eggs): array
    {
        $own = Egg::query()->whereKey($eggs)->get()->keyBy('egg_id');
        $least = [];
        foreach ($eggs as $egg) {
            $least[$egg] = ['memory' => $own->get($egg)?->memory ?? (int) self::get('memory'), 'cpu' => $own->get($egg)?->cpu ?? (int) self::get('cpu'), 'disk' => $own->get($egg)?->disk ?? (int) self::get('disk')];
        }

        return $least;
    }

    /** @return Collection<int, PanelEgg> */
    public static function eggs(Server $server): Collection
    {
        return PanelEgg::query()->with('variables')->orderBy('name')
            ->when(self::get('eggs') === 'same', fn ($query) => $query->whereKey($server->egg_id))
            ->when(self::get('eggs') === 'chosen', fn ($query) => $query->whereKey(Egg::query()->where('chosen', true)->pluck('egg_id')))
            ->get();
    }

    /**
     * The main server's own node first.
     *
     * @return Collection<int, Node>
     */
    public static function nodes(Server $server): Collection
    {
        return Node::query()->whereKey([$server->node_id, ...array_map(intval(...), (array) self::get('nodes'))])->get(['id', 'name'])->sortBy(fn (Node $node): int => $node->id === $server->node_id ? 0 : 1)->values();
    }
}
