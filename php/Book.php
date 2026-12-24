<?php

declare(strict_types=1);

namespace Splitter;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Contracts\Servers\UpdatesServerBuild;
use Pterodactyl\Contracts\Servers\UpdatesServerDetails;
use Pterodactyl\Contracts\Subusers\CreatesSubusers;
use Pterodactyl\Contracts\Subusers\DeletesSubusers;
use Pterodactyl\Contracts\Subusers\UpdatesSubusers;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg as PanelEgg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Throwable;

/**
 * Who has how much. The book is written first, under a lock and only when the sums fit; then the servers get what it says, always taking away
 * before giving. So the servers together never have more than the whole, and whoever finds an unfinished change can finish it with settle().
 */
final class Book
{
    /** Processor shares have no natural end when the owner set none. */
    private const int CPU_END = 100_000;

    public function __construct(private readonly Lock $lock, private readonly Inside $inside) {}

    /** A server that is gone is taken out of the book. */
    public static function forget(int $server): void
    {
        Part::query()->where('server_id', $server)->delete();
        // With parts left it stays, so that the owner sees them in the overview.
        Family::query()->where('server_id', $server)->whereDoesntHave('parts')->delete();
    }

    /** The id every change of this server and its family is locked by. */
    public static function root(Server $server): int
    {
        return (int) (Part::query()->where('server_id', $server->id)->with('family')->first()?->family->server_id ?? $server->id);
    }

    public static function family(int $main): ?Family
    {
        return Family::query()->with('parts.server')->where('server_id', $main)->first();
    }

    /**
     * What one server can have at most of each thing when the whole has no limit.
     *
     * @return array{memory: int, cpu: int, disk: int}
     */
    public static function end(Server $server): array
    {
        return ['memory' => max(1, (int) $server->node->memory), 'cpu' => self::CPU_END, 'disk' => max(1, (int) $server->node->disk)];
    }

    /**
     * New shares for the parts that are named; the main server gets the rest.
     *
     * @param  array<int, array<string, int>>  $wanted  by part
     * @return list<string>|null names of running servers that use more memory now than they would get, when nobody agreed to that yet
     */
    public function change(Server $main, int $version, array $wanted, bool $agreed): ?array
    {
        return $this->lock->hold($main->id, function () use ($main, $version, $wanted, $agreed): ?array {
            $family = $this->ready($main) ?? throw new Refused('gone');
            $parts = $family->parts->keyBy('id');
            $after = [];
            foreach ($parts as $id => $part) {
                $after[$id] = [...$part->shares(), ...array_intersect_key($wanted[$id] ?? [], array_flip(Shares::ALL))];
            }
            if (array_diff_key($wanted, $after) !== []) {
                throw new Refused('gone');
            }
            $changed = $parts->filter(fn (Part $part): bool => $after[$part->id] !== $part->shares());
            // The same thing sent twice: it is so already.
            if ($changed->isEmpty()) {
                return null;
            }
            if ($family->version !== $version) {
                throw new Refused('changed');
            }
            $changed->each(fn (Part $part) => self::usable($part->server ?? throw new Refused('gone'), $part));
            $ask = $this->check($main, $family, array_values($after));
            if ($ask !== [] && ! $agreed) {
                return $ask;
            }
            $this->write($family, $after);
            $this->settle($family);

            return null;
        });
    }

    /**
     * A new part. Sent twice with the same key, it is made once.
     *
     * @param  array{key: string, name: string, node: int|null, shares: array<string, int>, environment: array<string, string>, people: bool}  $wanted
     * @return Part|list<string> the part, or names to ask about like in change()
     */
    public function create(Server $main, PanelEgg $egg, array $wanted, bool $agreed): Part|array
    {
        return $this->lock->hold($main->id, function () use ($main, $egg, $wanted, $agreed): Part|array {
            $family = $this->ready($main);
            $there = Part::query()->where('made_with', $wanted['key'])->first();
            if ($there) {
                return $there->family_id === $family?->id ? $there : throw new Refused('gone');
            }
            $family ??= Family::of($main)->setRelation('parts', (new Part)->newCollection());
            if ($family->parts->count() >= Rules::most($main)) {
                throw new Refused('most', ['count' => Rules::most($main)]);
            }
            $node = Rules::nodes($main)->firstWhere('id', $wanted['node'] ?? $main->node_id) ?? throw new Refused('node');
            $port = $this->port($main, $node->id) ?? throw new Refused('port');
            $part = new Part(['made_with' => $wanted['key'], 'name' => $wanted['name'], 'port_on_top' => (bool) Rules::get('port_on_top'), ...array_intersect_key($wanted['shares'], array_flip(Shares::ALL))]);
            $ask = $this->check($main, $family, [...$family->shares(), $part->shares()], $part, $egg);
            if ($ask !== [] && ! $agreed) {
                return $ask;
            }

            DB::transaction(function () use ($family, $part): void {
                $family->fill(['version' => $family->version + 1, 'unsettled_at' => CarbonImmutable::now()])->save();
                $part->fill(['family_id' => $family->id])->save();
            });
            try {
                // First the main server gives, then the part gets.
                $family = $this->reload($family);
                $target = $this->targets($family, $main->refresh());
                $this->lower($main, $target['main'], $family);
                $server = $this->make($main, $part, $egg, $node->id, $port, $wanted['environment'], $target['parts'][$part->id]);
            } catch (Throwable $trouble) {
                Part::query()->whereKey($part->id)->whereNull('server_id')->delete();
                $this->tidy($family);
                throw $trouble;
            }
            if ($wanted['people']) {
                $this->people($main, $server, $part);
            }
            $this->tidy($family);

            return $part->refresh();
        });
    }

    /**
     * Writes down that a part goes. The deleting itself is done by remove(), which may take a while: its share stays with it until its server is gone,
     * so the others can be changed meanwhile. Asked twice, it goes once.
     */
    public function dissolve(Server $main, int $id, string $name): void
    {
        $this->lock->hold($main->id, function () use ($main, $id, $name): void {
            $family = $this->ready($main);
            $server = $family?->parts->firstWhere('id', $id)?->server ?? throw new Refused('gone');
            if (trim($name) !== trim($server->name)) {
                throw new Refused('name');
            }
            $part = $family->parts->firstWhere('id', $id);
            if ($part->ending_at !== null) {
                return;
            }
            self::usable($server);
            self::reachable([$server]);
            $part->forceFill(['ending_at' => CarbonImmutable::now()])->save();
            $family->forceFill(['version' => $family->version + 1])->save();
        });
    }

    /** Deletes the server of a part that was given up, and gives back what it had. The family is locked only for the second. */
    public function remove(int $id): void
    {
        $part = Part::query()->with('family')->whereNotNull('ending_at')->find($id);
        if (! $part || $part->family->ending_at !== null) {
            return;
        }
        // One process at a time; the lock of a part's own server is used for nothing else.
        $this->lock->hold((int) $part->server_id, function () use ($part): void {
            $server = Server::query()->find($part->server_id);
            $server ? $this->inside->run(fn () => app(DeletesServers::class)->delete($server)) : $part->delete();
            Family::query()->whereKey($part->family_id)->update(['unsettled_at' => CarbonImmutable::now()]);
        }, 0);
        $this->lock->hold($part->family->server_id, function () use ($part): void {
            if ($family = Family::query()->find($part->family_id)) {
                $this->tidy($family);
            }
        });
    }

    /**
     * Whether the nodes answer now, so that nothing is begun that cannot be done.
     *
     * @param  list<Server>  $servers
     */
    private static function reachable(array $servers): void
    {
        foreach (array_column($servers, null, 'node_id') as $one) {
            try {
                Daemon::server($one)->details();
            } catch (DaemonConnectionException $trouble) {
                if (! self::unknown($trouble)) {
                    throw new Refused('end_away', ['name' => $one->name]);
                }
            }
        }
    }

    /** The node answered, but has no such server. The panel itself makes a timeout of every error when it asks for the state. */
    public static function unknown(DaemonConnectionException $trouble): bool
    {
        $why = $trouble->getPrevious();

        return $why instanceof RequestException && $why->response->status() === 404;
    }

    /**
     * Deletes a main server and its parts. First whether all of them can go: a node that is away is found out before anything is lost.
     * Which parts go is written down before the first one does; what fails after that is done by the next run of the command.
     */
    public function endAll(Family $family, Server $main, bool $force): void
    {
        if (! $force) {
            $servers = [$main, ...$family->parts->pluck('server')->filter()->all()];
            foreach ($servers as $one) {
                if ($one->transfer !== null) {
                    throw new Refused('moving', ['name' => $one->name]);
                }
            }
            self::reachable($servers);
        }
        DB::transaction(function () use ($family, $force): void {
            $family->parts()->update(['ending_at' => CarbonImmutable::now()]);
            $family->forceFill(['ending_at' => CarbonImmutable::now(), 'ending_force' => $force]);
            $this->open($family);
        });
        try {
            $this->finish($family);
        } catch (Throwable $trouble) {
            report($trouble);
            throw new Refused('end_half', ['names' => Server::query()->whereKey([$main->id, ...$family->parts()->pluck('server_id')->filter()])->orderBy('name')->pluck('name')->implode(', ')]);
        }
    }

    /** Goes on deleting: the parts that were marked, and the main server when no part is left. */
    private function finish(Family $family): void
    {
        $delete = fn (Server $server) => $this->inside->run(fn () => app(DeletesServers::class)->withForce($family->ending_force)->delete($server));
        $failed = null;
        foreach ($family->parts()->with('server')->whereNotNull('ending_at')->get() as $part) {
            try {
                $part->server ? $delete($part->server) : $part->delete();
            } catch (Throwable $trouble) {
                $failed = $trouble;
            }
        }
        if ($failed) {
            throw $failed;
        }
        $main = Server::query()->find($family->server_id);
        if ($main && $family->parts()->doesntExist()) {
            $delete($main);
        }
    }

    /**
     * Gives every server what the book says, and finishes or undoes what was left half done. The caller holds the lock.
     */
    public function settle(Family $family): void
    {
        $family = $this->reload($family);
        $main = Server::query()->find($family->server_id);
        if (! $main) {
            // The main server is gone without us. Without a part there is nothing left to say about it.
            foreach ($family->parts as $part) {
                if ($part->server === null) {
                    $part->delete();
                }
            }
            if ($family->parts()->doesntExist()) {
                $family->delete();

                return;
            }
            // What to do with the parts is for the owner to say, in the overview; asking again every minute changes nothing.
            $family->forceFill(['unsettled_at' => null])->save();

            return;
        }
        if ($family->ending_at !== null) {
            $this->finish($family);

            return;
        }
        // A part without a server: the making was cut off, or the server was removed behind our back.
        foreach ($family->parts as $part) {
            if ($part->server === null) {
                $part->delete();
            }
        }
        $family = $this->reload($family);
        $target = $this->takeAway($family, $main);
        $this->give($main, $target['main'], $family);
        foreach ($family->parts as $part) {
            $this->give($part->server, $target['parts'][$part->id], $part);
        }
        $done = $this->follow($main, $family);
        if ($family->parts->isEmpty()) {
            $family->delete();
        } elseif ($done) {
            $family->forceFill(['unsettled_at' => null])->save();
        }
    }

    /** After a step that cannot be taken back. What goes wrong here is done by the next run of the command. */
    public function tidy(Family $family): void
    {
        try {
            $this->settle($family);
        } catch (Throwable $trouble) {
            report($trouble);
        }
    }

    /** Owner, access and suspension of the parts follow the main server. False when a part could not follow yet. */
    private function follow(Server $main, Family $family): bool
    {
        $done = true;
        foreach ($family->parts as $part) {
            $server = $part->server;
            try {
                if ($server->owner_id !== $main->owner_id) {
                    $this->inside->run(fn () => app(UpdatesServerDetails::class)->update($server, ['name' => $server->name, 'description' => $server->description, 'external_id' => $server->external_id, 'owner_id' => $main->owner_id]));
                }
                $this->access($main, $part);
                if ($main->isSuspended() && ! $server->isSuspended()) {
                    // A server that is being installed or restored is suspended when that is over.
                    if (in_array($server->status, [Server::STATUS_INSTALLING, Server::STATUS_RESTORING_BACKUP], true)) {
                        $done = false;

                        continue;
                    }
                    $this->inside->run(fn () => app(TogglesServerSuspension::class)->toggle($server));
                    $part->forceFill(['held' => true])->save();
                } elseif (! $main->isSuspended() && $part->held) {
                    $this->inside->run(fn () => app(TogglesServerSuspension::class)->toggle($server, TogglesServerSuspension::ACTION_UNSUSPEND));
                    $part->forceFill(['held' => false])->save();
                }
            } catch (Throwable $trouble) {
                report($trouble);
                $done = false;
            }
        }

        return $done;
    }

    /** Whoever got into the part because he may use the main server loses there what he lost here. What was given to him by hand stays. */
    private function access(Server $main, Part $part): void
    {
        foreach ($part->people ?? [] as $id => $copied) {
            $has = $main->subusers()->where('user_id', $id)->first();
            $there = $part->server->subusers()->with('user')->where('user_id', $id)->first();
            $kept = array_values(array_intersect($copied, $has->permissions ?? []));
            if ($has && $there && $kept === $copied) {
                continue;
            }
            if ($there) {
                $left = $has ? array_values(array_diff($there->permissions, array_diff($copied, $kept))) : [];
                $left === [] ? app(DeletesSubusers::class)->delete($part->server, $there) : app(UpdatesSubusers::class)->update($part->server, $there, $left);
            }
            $people = $part->people;
            unset($people[$id]);
            $part->forceFill(['people' => $has && $there ? $people + [$id => $kept] : $people])->save();
        }
    }

    /** Marks that a change has begun. */
    public function open(Family $family): void
    {
        $family->forceFill(['unsettled_at' => CarbonImmutable::now(), 'version' => $family->version + 1])->save();
    }

    /**
     * Writes new shares, all of them or none.
     *
     * @param  array<int, array<string, int>>  $shares  by part
     */
    public function write(Family $family, array $shares): void
    {
        DB::transaction(function () use ($family, $shares): void {
            foreach ($family->parts as $part) {
                $part->fill($shares[$part->id] ?? [])->save();
            }
            // Throws when it does not fit, whoever asked.
            try {
                Shares::main($family->whole(), $family->shares());
            } catch (DomainException $problem) {
                throw new Refused('too_much', ['what' => Refused::thing($problem->getMessage())]);
            }
            $this->open($family);
        });
    }

    public function reload(Family $family): Family
    {
        return Family::query()->with('parts.server')->findOrFail($family->id);
    }

    /** Whether the server is in a state in which it can be changed. */
    private static function usable(Server $server, ?Part $part = null): void
    {
        match (true) {
            $part?->ending_at !== null => throw new Refused('leaving', ['name' => $server->name]),
            $server->isSuspended() => throw new Refused('suspended', ['name' => $server->name]),
            $server->transfer !== null => throw new Refused('moving', ['name' => $server->name]),
            $server->status === Server::STATUS_RESTORING_BACKUP, $server->status === Server::STATUS_INSTALLING => throw new Refused('working', ['name' => $server->name]),
            default => null,
        };
    }

    /** The family as it is now, with what was left half done settled first. Null: not split. */
    private function ready(Server $main): ?Family
    {
        $main->setRawAttributes(Server::query()->findOrFail($main->id)->getAttributes(), true);
        self::usable($main);
        if (Part::query()->where('server_id', $main->id)->exists()) {
            throw new Refused('is_part');
        }
        $family = self::family($main->id);
        if ($family?->ending_at !== null) {
            throw new Refused('ending');
        }
        if ($family && ($family->unsettled_at || $family->parts->contains(fn (Part $part): bool => $part->server === null))) {
            $this->settle($family);
            $family = self::family($main->id);
            $main->refresh();
        }

        return $family;
    }

    /**
     * Refuses what does not fit, what is too small, and what is less than a server holds already.
     *
     * @param  list<array<string, int>>  $after  the parts in their order, the new one last
     * @return list<string> names of running servers that use more memory than they would get
     */
    private function check(Server $main, Family $family, array $after, ?Part $new = null, ?PanelEgg $egg = null): array
    {
        $parts = [...$family->parts->all(), ...($new ? [$new] : [])];
        $whole = $family->whole();
        if ($new?->port_on_top) {
            $whole['ports']++;
        }
        $end = self::end($main);
        $eggOf = fn (Part $part): int => $part === $new ? $egg->id : $part->server->egg_id;
        $least = Rules::least([$main->egg_id, ...array_map($eggOf, $parts)]);
        foreach ($parts as $n => $part) {
            $before = $part === $new ? null : $part->shares();
            foreach (Shares::ALL as $what) {
                $value = $after[$n][$what];
                $smallest = $least[$eggOf($part)][$what] ?? ($what === 'ports' ? 1 : 0);
                if ($value !== ($before[$what] ?? null) && $value < $smallest) {
                    throw new Refused('small', ['name' => $part === $new ? $new->name : $part->server->name, 'what' => Refused::thing($what), 'least' => $smallest]);
                }
                if (isset($end[$what]) && $whole[$what] === 0 && $value > $end[$what]) {
                    throw new Refused('too_much', ['what' => Refused::thing($what)]);
                }
            }
        }
        try {
            $has = Shares::main($family->whole(), $family->shares());
            $gets = Shares::main($whole, $after);
        } catch (DomainException $problem) {
            throw new Refused('too_much', ['what' => Refused::thing($problem->getMessage())]);
        }
        foreach (Shares::SIZES as $what) {
            if ($gets[$what] < $has[$what] && $gets[$what] < $least[$main->egg_id][$what]) {
                throw new Refused('small', ['name' => $main->name, 'what' => Refused::thing($what), 'least' => $least[$main->egg_id][$what]]);
            }
        }

        $ask = $this->less($main, $has, $gets) ? [$main->name] : [];
        foreach ($family->parts as $n => $part) {
            if ($this->less($part->server, $part->shares(), $after[$n])) {
                $ask[] = $part->server->name;
            }
        }

        return $ask;
    }

    /** @return array{databases: int, backups: int, ports: int} */
    public static function used(Server $server): array
    {
        return ['databases' => $server->databases()->count(), 'backups' => $server->backups()->nonFailed()->count(), 'ports' => $server->allocations()->count()];
    }

    /**
     * Whether a server may go from one share to another; true when it needs more memory at this moment.
     *
     * @param  array<string, int>  $from
     * @param  array<string, int>  $to
     */
    private function less(Server $server, array $from, array $to): bool
    {
        foreach (self::used($server) as $what => $count) {
            if ($to[$what] < $from[$what] && $count > $to[$what]) {
                throw new Refused('used', ['name' => $server->name, 'what' => Refused::thing($what), 'count' => $count]);
            }
        }
        if ($to['disk'] >= $from['disk'] && $to['memory'] >= $from['memory']) {
            return false;
        }
        try {
            // The panel remembers it for 20 seconds. What is decided here needs what is true now.
            Cache::forget("resources:$server->uuid");
            $now = app(ReadsServerState::class)->read($server);
        } catch (DaemonConnectionException) {
            // Without the node nobody knows how full the disk is.
            throw new Refused('node_away');
        }
        if ($to['disk'] < $from['disk'] && $now->diskBytes > $to['disk'] * 1024 * 1024) {
            throw new Refused('full', ['name' => $server->name, 'size' => (string) (int) ceil($now->diskBytes / 1024 / 1024)]);
        }

        return $to['memory'] < $from['memory'] && $now->state !== 'offline' && $now->memoryBytes > $to['memory'] * 1024 * 1024;
    }

    /**
     * What each server has to have, in the words of UpdatesServerBuild.
     *
     * @return array{main: array<string, mixed>, parts: array<int, array<string, mixed>>}
     */
    public function targets(Family $family, Server $main): array
    {
        $shares = $family->shares();
        $left = Shares::main($family->whole(), $shares);
        $swap = Shares::swap($family->swap, $family->memory, array_column($shares, 'memory'));
        $same = ['io' => $main->io, 'threads' => $main->threads, 'oom_disabled' => $main->oom_disabled];
        $build = fn (array $has, int $swap): array => ['memory' => $has['memory'], 'cpu' => $has['cpu'], 'disk' => $has['disk'], 'swap' => $swap,
            'database_limit' => $has['databases'], 'backup_limit' => $has['backups'], 'allocation_limit' => $has['ports'], ...$same];
        $target = ['main' => $build($left, $swap['main']), 'parts' => []];
        // What the owner left empty stays empty.
        $target['main']['database_limit'] = $family->databases === null ? null : $left['databases'];
        $target['main']['allocation_limit'] = $family->ports === null ? null : $left['ports'];
        foreach ($family->parts->values() as $n => $part) {
            $target['parts'][$part->id] = $build($shares[$n], $swap['parts'][$n]);
        }

        return $target;
    }

    /**
     * Every server down to what the book says, nobody up yet.
     *
     * @return array{main: array<string, mixed>, parts: array<int, array<string, mixed>>}
     */
    public function takeAway(Family $family, Server $main): array
    {
        $target = $this->targets($family, $main);
        foreach ($family->parts as $part) {
            if ($part->server) {
                $this->lower($part->server, $target['parts'][$part->id], $part);
            }
        }
        $this->lower($main, $target['main'], $family);

        return $target;
    }

    /**
     * Takes away what is too much, and gives nothing yet.
     *
     * @param  array<string, mixed>  $target
     */
    private function lower(Server $server, array $target, Family|Part $row): void
    {
        $much = fn (string $key, ?int $value): int => match (true) {
            in_array($key, Shares::SIZES, true) && $value === 0, $key === 'swap' && $value === -1 => PHP_INT_MAX,
            default => (int) $value,
        };
        $next = [];
        foreach (['memory', 'cpu', 'disk', 'swap', 'database_limit', 'backup_limit', 'allocation_limit'] as $key) {
            $has = $server->getAttribute($key);
            $next[$key] = $much($key, $target[$key]) < $much($key, $has) ? $target[$key] : $has;
        }
        $this->give($server, $next, $row);
    }

    /** @param array<string, mixed> $target */
    private function give(Server $server, array $target, Family|Part $row): void
    {
        $differs = array_filter($target, fn (mixed $value, string $key): bool => $server->getAttribute($key) !== $value, ARRAY_FILTER_USE_BOTH);
        if ($differs === []) {
            return;
        }
        if (isset($differs['memory'])) {
            // A running program keeps its old memory setting until it starts again.
            $row->newQuery()->whereKey($row->getKey())->update(['changed_at' => CarbonImmutable::now()]);
        }
        $this->inside->run(fn () => app(UpdatesServerBuild::class)->update($server, [
            'database_limit' => $server->database_limit, 'allocation_limit' => $server->allocation_limit, 'backup_limit' => $server->backup_limit, ...$target,
        ]));
    }

    /** A free port on the node, on the address of the main server when it has one there. */
    private function port(Server $main, int $node): ?int
    {
        return Allocation::query()->where('node_id', $node)->whereNull('server_id')
            ->orderByRaw('ip = ? desc', [$main->allocation?->ip ?? ''])->orderBy('port')->value('id');
    }

    /**
     * @param  array<string, string>  $environment
     * @param  array<string, mixed>  $build
     */
    private function make(Server $main, Part $part, PanelEgg $egg, int $node, int $port, array $environment, array $build): Server
    {
        $same = $egg->id === $main->egg_id;
        for ($try = 1; ; $try++) {
            try {
                return $this->inside->run(fn (): Server => app(CreatesServers::class)->create([
                    ...$build,
                    'name' => $part->name,
                    'description' => '',
                    'owner_id' => $main->owner_id,
                    'egg_id' => $egg->id,
                    // The same game runs the way the owner set it up for the main server.
                    'image' => $same ? $main->image : (string) (array_values($egg->docker_images)[0] ?? ''),
                    'startup' => $same ? $main->startup : (string) $egg->startup,
                    'skip_scripts' => $same && $main->skip_scripts,
                    'environment' => $environment,
                    'allocation_id' => $port,
                ]), $part);
            } catch (QueryException|ValidationException $trouble) {
                // Somebody else took the port in the same moment: the panel says so before it writes, the database while it does.
                $port = $try < 6 ? $this->port($main, $node) : null;
                $taken = $trouble instanceof ValidationException ? isset($trouble->errors()['allocation_id']) : str_contains($trouble->getMessage(), 'allocation');
                if ($port === null || ! $taken) {
                    throw $trouble;
                }
            }
        }
    }

    private function people(Server $main, Server $server, Part $part): void
    {
        $all = $main->subusers()->with('user')->get();
        // Written down first: whoever gets in by the copy can always be found again.
        $part->forceFill(['people' => $all->mapWithKeys(fn (Subuser $one): array => [$one->user_id => $one->permissions])->all()])->save();
        foreach ($all as $one) {
            try {
                app(CreatesSubusers::class)->create($server, $one->user->email, $one->permissions);
            } catch (Throwable $trouble) {
                report($trouble);
            }
        }
    }
}
