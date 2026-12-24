<?php

declare(strict_types=1);

namespace Splitter;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg as PanelEgg;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Exceptions\DisplayException;
use Throwable;

/** The page of a server. Every action asks for its own right, and for the owner's word on subusers. */
final class PartsController
{
    public function __construct(private readonly Book $book) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        $user = $this->may($request, $server, 'view');
        if ($part = Part::query()->with('family.server')->where('server_id', $server->id)->first()) {
            $main = $part->family->server;

            return new JsonResponse(['role' => 'part', 'shares' => $part->shares(), 'main' => $main && $this->opens($user, $main) ? ['name' => $main->name, 'open' => $main->uuidShort] : null]);
        }
        $family = Book::family($server->id);
        $whole = $family ?? Family::of($server)->setRelation('parts', (new Part)->newCollection());
        $here = $whole->parts->filter(fn (Part $part): bool => $part->server !== null)->values();
        try {
            $left = Shares::main($whole->whole(), $whole->shares());
        } catch (DomainException) {
            throw new Refused('book');
        }
        $least = Rules::least([$server->egg_id, ...$here->map(fn (Part $part): int => $part->server->egg_id)->all()]);
        $ending = $whole->ending_at !== null;
        $can = fn (string $right): bool => ! $ending && $user->can("ext.splitter.$right", $server) && Rules::trusts($user, $server);

        return new JsonResponse([
            'role' => 'main',
            // Both the rules here and the server's plan have a say.
            'allowed' => Rules::allows($server) && Allowed::open($server) && Rules::most($server) > 0,
            'can' => ['create' => $can('create'), 'share' => $can('share'), 'dissolve' => $can('dissolve'), 'people' => $user->root_admin || $user->id === $server->owner_id],
            'version' => $whole->version,
            'ending' => $ending,
            'unsettled' => $whole->unsettled_at !== null,
            'long' => ($whole->ending_at ?? $whole->unsettled_at)?->lt(now()->subMinutes(2)) ?? false,
            'most' => Rules::most($server),
            'port_on_top' => (bool) Rules::get('port_on_top'),
            'whole' => $whole->whole(),
            'end' => Book::end($server),
            'servers' => [
                $this->line($user, $server, null, $left, $least[$server->egg_id]),
                ...$here->map(fn (Part $part): array => $this->line($user, $part->server, $part, $part->shares(), $least[$part->server->egg_id]))->all(),
            ],
        ]);
    }

    /** What the node says, apart from the rest: it may take a while or not answer. */
    public function states(Request $request, Server $server, ReadsServerState $states): JsonResponse
    {
        $user = $this->may($request, $server, 'view');
        $family = Book::family($server->id);
        $all = [[$server, $family?->changed_at], ...($family?->parts->filter(fn (Part $part): bool => $part->server !== null)->map(fn (Part $part): array => [$part->server, $part->changed_at])->all() ?? [])];
        $away = [];
        $answer = [];
        foreach ($all as [$one, $changed]) {
            // What a server is doing is for those who may look at that server itself.
            if (! $user->can('websocket.connect', $one)) {
                continue;
            }
            // One question to a node that does not answer is enough.
            if (isset($away[$one->node_id])) {
                $answer[$one->uuidShort] = null;

                continue;
            }
            try {
                $now = $states->read($one);
                $answer[$one->uuidShort] = ['state' => $now->state, 'memory' => $now->memoryBytes, 'disk' => $now->diskBytes, 'cpu' => round((float) $now->cpuAbsolute, 1),
                    'old' => $changed !== null && in_array($now->state, ['starting', 'running'], true) && now()->subMilliseconds($now->uptime)->lt($changed)];
            } catch (DaemonConnectionException $trouble) {
                $answer[$one->uuidShort] = null;
                if (! Book::unknown($trouble)) {
                    $away[$one->node_id] = true;
                }
            }
        }

        return new JsonResponse($answer);
    }

    /** What a new part can be. */
    public function choices(Request $request, Server $server): JsonResponse
    {
        $this->changes($request, $server, 'create');
        $eggs = Rules::eggs($server);
        $least = Rules::least($eggs->modelKeys());

        return new JsonResponse([
            'eggs' => $eggs->map(fn (PanelEgg $egg): array => ['id' => $egg->id, 'name' => $egg->name, 'least' => $least[$egg->id], ...$this->questions($egg)])->values(),
            'nodes' => Rules::nodes($server)->map(fn (Node $node): array => ['id' => $node->id, 'name' => $node->name, 'free' => Allocation::query()->where('node_id', $node->id)->whereNull('server_id')->exists()]),
            'people' => $server->subusers()->count(),
        ]);
    }

    public function create(Request $request, Server $server): JsonResponse
    {
        $user = $this->changes($request, $server, 'create');
        if (! Rules::allows($server) || ! Allowed::open($server)) {
            throw new Refused('not_allowed');
        }
        $asked = $request->validate([
            'key' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:191', 'not_regex:/[\x00-\x1f\x7f]/'],
            'egg' => ['required', 'integer'],
            'node' => ['nullable', 'integer'],
            'people' => ['sometimes', 'boolean'],
            'agreed' => ['sometimes', 'boolean'],
            'environment' => ['sometimes', 'array', 'max:200'],
            'environment.*' => ['nullable', 'string', 'max:5000'],
            ...$this->numbers('shares', 'required'),
        ]);
        $people = $request->boolean('people');
        abort_if($people && ! $user->root_admin && $user->id !== $server->owner_id, 403);
        $egg = Rules::eggs($server)->firstWhere('id', (int) $asked['egg']) ?? throw new Refused('egg');
        try {
            $part = $this->book->create($server, $egg, [
                'key' => strtolower((string) $asked['key']),
                'name' => trim((string) $asked['name']),
                'node' => isset($asked['node']) ? (int) $asked['node'] : null,
                'shares' => array_map(intval(...), $asked['shares']),
                'environment' => $this->environment($egg, $asked['environment'] ?? []),
                'people' => $people,
            ], $request->boolean('agreed'));
        } catch (Throwable $trouble) {
            // What the person can put right is said on the page. The rest is a part that could not be made.
            if (! $trouble instanceof DisplayException && ! $trouble instanceof ValidationException) {
                $this->tell('part_failed', $user, $server, trim((string) $asked['name']));
            }
            throw $trouble;
        }
        if (is_array($part)) {
            return new JsonResponse(['ask' => $part], 409);
        }
        if ($part->server && $part->wasRecentlyCreated) {
            Activity::event('server:splitter.create')->subject($server, $part->server)->property(['name' => $part->server->name, ...$part->shares()])->log();
            $this->tell('part_made', $user, $server, $part->server->name);
        }

        return new JsonResponse(['id' => $part->server?->uuidShort], 201);
    }

    public function change(Request $request, Server $server): JsonResponse
    {
        $this->changes($request, $server, 'share');
        $asked = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'agreed' => ['sometimes', 'boolean'],
            'parts' => ['required', 'array', 'min:1', 'max:100'],
            'parts.*' => ['required', 'array'],
            ...$this->numbers('parts.*', 'sometimes'),
        ]);
        $wanted = [];
        foreach ($asked['parts'] as $id => $shares) {
            if (! ctype_digit((string) $id)) {
                throw new Refused('gone');
            }
            $wanted[(int) $id] = array_map(intval(...), $shares);
        }
        $before = (int) Family::query()->where('server_id', $server->id)->value('version');
        if ($ask = $this->book->change($server, (int) $asked['version'], $wanted, $request->boolean('agreed'))) {
            return new JsonResponse(['ask' => $ask], 409);
        }
        $family = Book::family($server->id);
        if ($family && $family->version !== $before) {
            Activity::event('server:splitter.share')->subject($server)->property('names', $family->parts->whereIn('id', array_keys($wanted))->map(fn (Part $part): string => (string) $part->server?->name)->implode(', '))->log();
        }

        return new JsonResponse(status: 204);
    }

    public function dissolve(Request $request, Server $server, int $part): JsonResponse
    {
        $this->changes($request, $server, 'dissolve');
        $asked = $request->validate(['name' => ['required', 'string', 'max:191']]);
        $this->book->dissolve($server, $part, (string) $asked['name']);
        // After the answer: a busy node may need minutes to stop and delete a server. When this is cut off, the command goes on with it.
        app()->terminating(fn () => rescue(fn () => $this->book->remove($part)));
        Activity::event('server:splitter.dissolve')->subject($server)->property('name', trim((string) $asked['name']))->log();

        return new JsonResponse(status: 204);
    }

    /** Through Zrzur Bot, where it is there: to the owner of the main server, and to whoever asked when that is somebody else. */
    private function tell(string $kind, User $asker, Server $main, string $part): void
    {
        foreach (collect([$main->user, $asker])->filter()->unique('id') as $who) {
            rescue(fn () => Zrzur::person($who, $kind, ['part' => $part, 'server' => $main->name], url("/server/$main->uuidShort/splitter")));
        }
    }

    private function may(Request $request, Server $server, string $right): User
    {
        $user = $request->user();
        abort_unless($user->can("ext.splitter.$right", $server), 403);

        return $user;
    }

    private function changes(Request $request, Server $server, string $right): User
    {
        $user = $this->may($request, $server, $right);
        abort_unless(Rules::trusts($user, $server), 403, (string) trans('ext-splitter::ui.no.subusers', [], request()->user()?->language));

        return $user;
    }

    /** @return array<string, list<string>> */
    private function numbers(string $in, string $need): array
    {
        $rules = [$in => ['required', 'array:'.implode(',', Shares::ALL)]];
        foreach (Shares::ALL as $what) {
            // Here 0 is refused already where the panel would read it as "no limit".
            $rules["$in.$what"] = [$need, 'integer', in_array($what, Shares::COUNTS, true) && $what !== 'ports' ? 'min:0' : 'min:1', 'max:2000000000'];
        }

        return $rules;
    }

    private function opens(User $user, Server $server): bool
    {
        return $user->root_admin || $user->id === $server->owner_id || $server->subusers()->where('user_id', $user->id)->exists();
    }

    /**
     * Name and share are for everybody who may see the page. The rest of a part is for those who get into it, or who may change it here.
     *
     * @param  array<string, int>  $shares
     * @param  array<string, int>  $least
     * @return array<string, mixed>
     */
    private function line(User $user, Server $server, ?Part $part, array $shares, array $least): array
    {
        $open = $this->opens($user, $server);
        $main = $part?->family->server ?? $server;
        $changes = $open || (Rules::trusts($user, $main) && ($user->can('ext.splitter.share', $main) || $user->can('ext.splitter.dissolve', $main)));
        $status = $server->transfer ? 'moving' : $server->status;

        return ['part' => $part?->id, 'name' => $server->name, 'shares' => $shares, 'least' => $least, 'open' => $open,
            'status' => $part?->ending_at ? 'ending' : ($changes ? $status : null),
            'on_top' => $part->port_on_top ?? false,
            'long' => $part?->ending_at?->lt(now()->subMinutes(2)) ?? false,
            'used' => $changes ? Book::used($server) : null,
            'id' => $open ? $server->uuidShort : null, 'uuid' => $open ? $server->uuid : null, 'egg' => $open ? $server->egg?->name : null, 'node' => $open ? $server->node->name : null,
            'address' => $open && $server->allocation ? ($server->allocation->ip_alias ?: $server->allocation->ip).':'.$server->allocation->port : null];
    }

    /**
     * What has to be filled in because the egg has no fitting value for it. An egg whose gap only the owner can fill cannot be chosen.
     *
     * @return array{ask: list<array<string, string>>, closed: bool}
     */
    private function questions(PanelEgg $egg): array
    {
        $open = $egg->variables->filter(fn (EggVariable $one): bool => Validator::make(['v' => $one->default_value], ['v' => $one->rules])->fails());

        return [
            'ask' => $open->filter(fn (EggVariable $one): bool => $one->user_editable && $one->user_viewable)->map(fn (EggVariable $one): array => ['key' => $one->env_variable, 'name' => $one->name, 'about' => (string) $one->description])->values()->all(),
            'closed' => $open->contains(fn (EggVariable $one): bool => ! $one->user_editable || ! $one->user_viewable),
        ];
    }

    /**
     * The egg's own values, with what the person may fill in.
     *
     * @param  array<string, string|null>  $given
     * @return array<string, string>
     */
    private function environment(PanelEgg $egg, array $given): array
    {
        $values = [];
        foreach ($egg->variables as $one) {
            $values[$one->env_variable] = (string) ($one->user_editable && $one->user_viewable && isset($given[$one->env_variable]) ? $given[$one->env_variable] : $one->default_value);
        }

        return $values;
    }
}
