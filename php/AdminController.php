<?php

declare(strict_types=1);

namespace Splitter;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Egg as PanelEgg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Tag;

final class AdminController
{
    private const int PAGE = 25;

    public function __construct(private readonly Book $book, private readonly Check $check, private readonly Lock $lock) {}

    /** All split servers. With wrong=1 only those where something is wrong. */
    public function families(Request $request): JsonResponse
    {
        $asked = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'search' => ['nullable', 'string', 'max:100'], 'wrong' => ['sometimes', 'boolean']]);
        $search = addcslashes(trim((string) ($asked['search'] ?? '')), '\\%_');
        $query = Family::query()->with(['parts.server.egg', 'server.user', 'server.node', 'server.egg'])->orderBy('name')->orderBy('id')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', "%$search%")
                ->orWhereHas('server', fn ($query) => $query->where('name', 'like', "%$search%")->orWhereHas('user', fn ($query) => $query->where('username', 'like', "%$search%")->orWhere('email', 'like', "%$search%")))
                ->orWhereHas('parts.server', fn ($query) => $query->where('name', 'like', "%$search%"))));
        $page = (int) ($asked['page'] ?? 1);
        $wrong = [];
        $count = $busy = 0;
        // The check is cheap (no node is asked), so it runs over all of them.
        (clone $query)->chunk(200, function ($families) use (&$wrong, &$count, &$busy): void {
            foreach ($families as $family) {
                $count++;
                $problems = $this->check->problems($family);
                if ($problems !== []) {
                    $wrong[] = $family->id;
                }
                // Not wrong, only not finished yet.
                $busy += $problems !== [] && array_column($problems, 'word') === ['unsettled'] ? 1 : 0;
            }
        });
        if ($request->boolean('wrong')) {
            $query->whereKey($wrong);
            $count = count($wrong);
        }

        return new JsonResponse([
            'count' => $count,
            'wrong' => count($wrong) - $busy,
            'busy' => $busy,
            'pages' => max(1, (int) ceil($count / self::PAGE)),
            'families' => $query->forPage($page, self::PAGE)->get()->map(fn (Family $family): array => $this->line($family)),
        ]);
    }

    /** For the page of one server in the administration: whether it is split or a part. */
    public function of(string $id): JsonResponse
    {
        // The administration opens a server by its number or its uuid.
        $id = (int) ((new Server)->resolveRouteBinding($id, 'admin_identifier')?->getKey() ?? abort(404));
        $part = Part::query()->with('family.server')->where('server_id', $id)->first();
        $family = $part->family ?? Book::family($id);

        return new JsonResponse($family ? ['role' => $part ? 'part' : 'main', 'main' => $family->server->name ?? $family->name, 'main_id' => $family->server?->id, 'whole' => $family->whole(), 'parts' => $family->parts->map(fn (Part $one): string => $one->server->name ?? $one->name)->values()] : ['role' => 'none']);
    }

    /** What each way to repair would change. */
    public function plan(int $family): JsonResponse
    {
        return new JsonResponse($this->check->plan(Family::query()->findOrFail($family)));
    }

    public function repair(Request $request, int $family): JsonResponse
    {
        ['how' => $how, 'seen' => $seen] = $request->validate(['how' => ['required', 'in:book,servers,forget'], 'seen' => ['required', 'string', 'size:40']]);
        $found = Family::query()->findOrFail($family);
        $this->lock->hold($found->server_id, function () use ($found, $how, $seen): void {
            $now = Family::query()->findOrFail($found->id);
            // The numbers that were read are the numbers that count.
            if ($this->check->plan($now)['seen'] !== $seen) {
                throw new Refused('changed');
            }
            match ($how) {
                'book' => $this->check->restore($now),
                'servers' => $this->check->adopt($now),
                'forget' => $now->delete(),
            };
        });
        Activity::event("admin:splitter.$how")->property('name', $found->name)->log();

        return new JsonResponse(status: 204);
    }

    public function rules(): JsonResponse
    {
        $own = Egg::query()->get()->keyBy('egg_id');
        $rules = array_map(fn (string $key): mixed => Rules::get($key), array_combine(array_keys(Rules::DEFAULTS), array_keys(Rules::DEFAULTS)));

        return new JsonResponse([
            'rules' => $rules,
            'eggs' => PanelEgg::query()->orderBy('name')->get(['id', 'name'])->map(fn (PanelEgg $egg): array => ['id' => $egg->id, 'name' => $egg->name, 'chosen' => $own->get($egg->id)->chosen ?? false,
                'memory' => $own->get($egg->id)?->memory, 'cpu' => $own->get($egg->id)?->cpu, 'disk' => $own->get($egg->id)?->disk]),
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name']),
            'nodes' => Node::query()->orderBy('name')->get(['id', 'name']),
            'servers' => Server::query()->whereKey($rules['who_servers'])->orderBy('name')->get(['id', 'name', 'uuidShort'])->map(self::named(...)),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $asked = $request->validate([
            ...array_combine(array_map(fn (string $key): string => "rules.$key", array_keys(Rules::checks())), array_values(Rules::checks())),
            'eggs' => ['present', 'array', 'max:5000'],
            'eggs.*.id' => ['required', 'integer', 'distinct', 'exists:eggs,id'],
            'eggs.*.chosen' => ['required', 'boolean'],
            'eggs.*.memory' => ['nullable', 'integer', 'between:1,10000000'],
            'eggs.*.cpu' => ['nullable', 'integer', 'between:1,100000'],
            'eggs.*.disk' => ['nullable', 'integer', 'between:1,100000000'],
        ]);
        $rules = $asked['rules'];
        foreach (['who_eggs', 'who_tags', 'who_servers', 'nodes'] as $list) {
            $rules[$list] = array_values(array_unique(array_map(intval(...), $rules[$list])));
        }
        foreach (['most', 'memory', 'cpu', 'disk'] as $number) {
            $rules[$number] = (int) $rules[$number];
        }
        foreach (['port_on_top', 'subusers'] as $switch) {
            $rules[$switch] = (bool) $rules[$switch];
        }
        DB::transaction(function () use ($asked, $rules): void {
            Extensions::settings('splitter')->setMany($rules);
            foreach ($asked['eggs'] as $egg) {
                $row = ['chosen' => (bool) $egg['chosen'], 'memory' => $egg['memory'] ?? null, 'cpu' => $egg['cpu'] ?? null, 'disk' => $egg['disk'] ?? null];
                array_filter($row) === [] ? Egg::query()->whereKey($egg['id'])->delete() : Egg::query()->updateOrCreate(['egg_id' => $egg['id']], $row);
            }
        });
        Activity::event('admin:splitter.rules')->log();

        return $this->rules();
    }

    /** For the list of servers that may be split. */
    public function servers(Request $request): JsonResponse
    {
        $search = addcslashes(trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? '')), '\\%_');

        return new JsonResponse(Server::query()->when($search !== '', fn ($query) => $query->where('name', 'like', "%$search%")->orWhere('uuidShort', 'like', "$search%"))
            ->orderBy('name')->limit(30)->get(['id', 'name', 'uuidShort'])->map(self::named(...)));
    }

    /** @return array{id: int, name: string} */
    private static function named(Server $server): array
    {
        return ['id' => $server->id, 'name' => "$server->name ($server->uuidShort)"];
    }

    /** @return array<string, mixed> */
    private function line(Family $family): array
    {
        $shares = fn (Server $server): array => array_combine(Shares::ALL, array_map(fn (string $what): int => Check::has($server, $what), Shares::ALL));
        $main = $family->server;

        return [
            'id' => $family->id, 'name' => $main->name ?? $family->name, 'server' => $main?->id, 'owner' => $main?->user->username, 'node' => $main?->node->name, 'suspended' => (bool) $main?->isSuspended(),
            'whole' => $family->whole(),
            'servers' => [
                ...($main ? [['id' => $main->id, 'name' => $main->name, 'egg' => $main->egg?->name, 'main' => true, 'shares' => $shares($main)]] : []),
                ...$family->parts->filter(fn (Part $part): bool => $part->server !== null)->map(fn (Part $part): array => ['id' => $part->server->id, 'name' => $part->server->name, 'egg' => $part->server->egg?->name, 'main' => false, 'shares' => $shares($part->server)])->values()->all(),
            ],
            'problems' => $this->check->problems($family),
        ];
    }
}
