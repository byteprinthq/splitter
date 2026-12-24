<?php

// Everything through the real panel and its node, on servers of its own that are deleted again.
// docker cp tests/panel.php <panel>:/tmp/splitter-test.php && docker exec <panel> php /tmp/splitter-test.php [steps] [seed]
// Tries to get more than allowed in every way we could think of: by hand, twice, at the same time, and with a node that fails in the middle.
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Contracts\Servers\UpdatesServerBuild;
use Pterodactyl\Contracts\Servers\UpdatesServerDetails;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Splitter\Family;
use Splitter\Part;
use Splitter\Rules;
use Splitter\Shares;

// Everything this run makes carries its own name, so that two runs on one panel leave each other's things alone.
define('RUN', getenv('SPLITTER_RUN') ?: 'splt'.bin2hex(random_bytes(3)));
putenv('SPLITTER_RUN='.RUN);

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

// Nothing of the panel's shared memory is touched, and a test may ask more often than a person.
config(['cache.default' => 'array', 'http.rate_limit.client' => 100000, 'http.rate_limit.admin' => 100000]);

$last = null;
// Servers of which the panel remembers, as it does for 20 seconds, that they were off and empty.
$stale = [];
$ask = function (?User $user, string $method, string $url, array $body = [], bool $after = true) use ($app, $kernel, &$last, &$stale): int {
    $app->forgetScopedInstances();
    $request = Request::create($url, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    // What the node said is remembered for a while; a test wants it fresh. This is the test's own memory, not the panel's.
    Cache::store('array')->flush();
    foreach ($stale as $uuid) {
        Cache::put("resources:$uuid", ['state' => 'offline', 'utilization' => []], 20);
    }
    $last = $kernel->handle($request);
    if ($last->getStatusCode() === 500) {
        echo "500 $url: ", $last->exception ?? null ? substr((string) $last->exception, 0, 900) : "", "\n";
    }

    $code = $last->getStatusCode();
    // What the panel does after its answer: deleting a part, for example.
    $after && $app->terminate();

    return $code;
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};
$url = fn (Server $server, string $path = ''): string => "/api/client/servers/$server->uuid/extensions/splitter$path";

// One request in a process of its own, at a given moment: used below to ask at the same time.
if (($argv[1] ?? '') === 'one') {
    [, , $who, $method, $to, $body, $at] = $argv;
    usleep(max(0, (int) (((float) $at - microtime(true)) * 1e6)));
    if ($method === 'BUILD') {
        $app->instance('request', Request::create('/api/application/servers/1/build', 'PATCH'));
        try {
            app(UpdatesServerBuild::class)->update(Server::query()->findOrFail((int) $to), json_decode($body, true));
            echo '200';
        } catch (Throwable $trouble) {
            echo '400 ', $trouble->getMessage();
        }
        exit;
    }
    echo $ask(User::query()->where('username', $who)->firstOrFail(), $method, $to, json_decode($body, true));
    exit;
}
/** @param list<array{string, string, string, array<string, mixed>}> $all */
$together = function (array $all): array {
    $at = (string) (microtime(true) + 2.5);
    $running = array_map(function (array $one) use ($at): array {
        $process = proc_open(['php', __FILE__, 'one', $one[0], $one[1], $one[2], json_encode($one[3]), $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        return [$process, $pipes];
    }, $all);

    return array_map(function (array $one): string {
        $said = stream_get_contents($one[1][1]);
        proc_close($one[0]);

        return trim((string) $said);
    }, $running);
};

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked, &$last): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
        // What the panel said to it, when it refused.
        if (is_int($got) && $got >= 400) {
            echo '  ', substr((string) preg_replace('/\s+/', ' ', (string) $last?->getContent()), 0, 300), "\n";
        }
    }
};
$ok = function (string $what, bool $yes) use ($is): void {
    $is($what, true, $yes);
};

// People and servers of our own.
$game = Egg::query()->where('name', 'Test game')->firstOrFail();
$admin = User::query()->where('username', 'admin')->firstOrFail();
$clean = function (): void {
    foreach (Server::query()->where('name', 'like', RUN.' %')->get() as $server) {
        if (Server::query()->whereKey($server->id)->exists()) {
            app(DeletesServers::class)->withForce()->delete($server->fresh());
        }
    }
    Server::query()->whereIn('owner_id', User::query()->where('username', 'like', RUN.'-%')->select('id'))->get()->each(fn (Server $server) => app(DeletesServers::class)->withForce()->delete($server));
    User::query()->where('username', 'like', RUN.'-%')->get()->each->delete();
};
// The rules count for the whole panel: a second run waits until this one is through.
if ((int) DB::selectOne('select get_lock(?, 1800) as got', ['splitter-test'])->got !== 1) {
    exit("Another run is still busy\n");
}
$clean();
$kept = Extensions::settings('splitter')->all();
register_shutdown_function(function () use ($clean, $kept): void {
    foreach (Rules::DEFAULTS as $key => $default) {
        array_key_exists($key, $kept) ? Extensions::settings('splitter')->set($key, $kept[$key]) : Extensions::settings('splitter')->forget($key);
    }
    $clean();
});
$rule = function (array $rules): void {
    Extensions::settings('splitter')->setMany($rules);
    app()->forgetScopedInstances();
};
$rule([...Rules::DEFAULTS, 'memory' => 64, 'cpu' => 10, 'disk' => 50]);
$person = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => RUN."-$name", 'email' => RUN."-$name@example.test", 'name_first' => 'Splt', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
[$owner, $other, $helper, $guest, $stranger] = [$person('owner'), $person('other'), $person('helper'), $person('guest'), $person('stranger')];
$serve = fn (string $name, array $has = []): Server => app(CreatesServers::class)->create([...['name' => RUN." $name", 'description' => '', 'owner_id' => $owner->id, 'egg_id' => $game->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 1024, 'swap' => 512, 'disk' => 1000, 'io' => 400, 'cpu' => 200, 'threads' => '0-1', 'oom_disabled' => false, 'database_limit' => 3, 'allocation_limit' => 4, 'backup_limit' => 3,
    'allocation_id' => Allocation::query()->whereNull('server_id')->orderByDesc('port')->value('id')], ...$has]);
$settled = function (Server $server): void {
    for ($n = 0; $n < 360 && Server::query()->whereKey($server->id)->value('status') === 'installing'; $n++) {
        usleep(500_000);
    }
};
$main = $serve('main');
$settled($main);
$given = ['memory' => 1024, 'cpu' => 200, 'disk' => 1000, 'databases' => 3, 'backups' => 3, 'ports' => 4, 'swap' => 512];

/** What the servers of a family really have, against what the whole was given. The one check that everything here is about. */
$sums = function (string $when) use (&$main, &$given, $ok, $is): array {
    $family = Family::query()->where('server_id', $main->id)->first();
    $rows = Server::query()->whereKey([$main->id, ...($family ? Part::query()->where('family_id', $family->id)->whereNotNull('server_id')->pluck('server_id') : [])])->orderBy('id')->get();
    $top = $family ? Part::query()->where('family_id', $family->id)->where('port_on_top', true)->count() : 0;
    foreach (['memory' => 'memory', 'cpu' => 'cpu', 'disk' => 'disk', 'databases' => 'database_limit', 'backups' => 'backup_limit', 'ports' => 'allocation_limit', 'swap' => 'swap'] as $what => $field) {
        $sum = (int) $rows->sum($field);
        $size = in_array($what, Shares::SIZES, true);
        if ($given[$what] === null) {
            // No number from the owner: nothing to add up, but no part gets a limit out of it that it did not have.
            continue;
        }
        $most = $given[$what] + ($what === 'ports' ? $top : 0);
        if ($size && $given[$what] === 0) {
            $ok("$when: parts have a limit ($what)", $rows->where('id', '!=', $main->id)->every(fn (Server $one): bool => $one->$field > 0));

            continue;
        }
        if ($what === 'swap' && $given[$what] < 0) {
            continue;
        }
        $ok("$when: $what $sum of $most", $sum <= $most);
        if ($size) {
            $ok("$when: nobody without a limit ($what)", $rows->every(fn (Server $one): bool => $one->$field > 0));
        }
    }
    $boss = $rows->firstWhere('id', $main->id);
    $ok("$when: the rest follows the main server", $rows->every(fn (Server $one): bool => [$one->io, $one->threads, $one->oom_disabled, $one->owner_id] === [$boss->io, $boss->threads, $boss->oom_disabled, $boss->owner_id]));

    return $rows->all();
};
/** Nothing is lost either, once a change is through. */
$whole = function (string $when) use (&$main, &$given, $sums, $is): void {
    $rows = collect($sums($when));
    foreach (['memory', 'cpu', 'disk', 'swap'] as $what) {
        if ($given[$what] > 0) {
            $is("$when: all of $what is with somebody", $given[$what], (int) $rows->sum($what));
        }
    }
    $is("$when: finished", 0, Family::query()->where('server_id', $main->id)->whereNotNull('unsettled_at')->count());
};
$new = fn (string $name, array $shares = [], array $more = []): array => [...['key' => (string) Str::uuid(), 'name' => RUN." $name", 'egg' => $game->id, 'shares' => [...['memory' => 256, 'cpu' => 50, 'disk' => 200, 'databases' => 1, 'backups' => 1, 'ports' => 1], ...$shares]], ...$more];
$line = function (int $n) use ($ask, $json, $url, &$main, $owner): array {
    $ask($owner, 'GET', $url($main));

    return $json("servers.$n") ?? [];
};

echo "Rights\n";
$may = fn (User $user, array $rights): Subuser => Subuser::query()->forceCreate(['user_id' => $user->id, 'server_id' => $main->id, 'permissions' => ['websocket.connect', ...$rights]]);
$may($helper, array_map(fn (string $right): string => "ext.splitter.$right", ['view', 'create', 'share', 'dissolve']));
$may($guest, ['control.console']);
$all = [['GET', ''], ['GET', '/states'], ['GET', '/choices'], ['POST', '/parts'], ['PUT', '/shares'], ['POST', '/parts/1/dissolve']];
foreach ($all as [$method, $path]) {
    $is("nobody $method $path", 401, $ask(null, $method, $url($main, $path)));
    $is("stranger $method $path", 404, $ask($stranger, $method, $url($main, $path)));
    $is("guest $method $path", 403, $ask($guest, $method, $url($main, $path)));
}
$is('helper looks', 200, $ask($helper, 'GET', $url($main)));
$is('helper is told what he may', ['create' => false, 'share' => false, 'dissolve' => false, 'people' => false], $json('can'));
$is('helper makes, not allowed by the owner', 403, $ask($helper, 'POST', $url($main, '/parts'), $new('helped')));
$is('helper shares', 403, $ask($helper, 'PUT', $url($main, '/shares'), ['version' => 0, 'parts' => [1 => ['memory' => 1]]]));
$is('helper dissolves', 403, $ask($helper, 'POST', $url($main, '/parts/1/dissolve'), ['name' => 'x']));
foreach (['families', 'rules', 'servers', "of/$main->id"] as $path) {
    $is("owner of a server in the administration: $path", 403, $ask($owner, 'GET', "/api/admin/extensions/splitter/$path"));
    $is("administrator: $path", 200, $ask($admin, 'GET', "/api/admin/extensions/splitter/$path"));
}
$is('owner of a server changes the rules', 403, $ask($owner, 'PUT', '/api/admin/extensions/splitter/rules', ['rules' => Rules::DEFAULTS, 'eggs' => []]));

echo "Making a part\n";
$is('not split', 1, count((function () use ($ask, $json, $url, $main, $owner) { $ask($owner, 'GET', $url($main)); return $json('servers'); })()));
foreach (['memory 0' => ['memory' => 0], 'cpu 0' => ['cpu' => 0], 'disk 0' => ['disk' => 0], 'less than nothing' => ['memory' => -5], 'half' => ['memory' => 1.5], 'words' => ['cpu' => 'all'], 'no port' => ['ports' => 0], 'huge' => ['memory' => 99999999999]] as $what => $shares) {
    $is("refused: $what", 422, $ask($owner, 'POST', $url($main, '/parts'), $new('x', $shares)));
}
$is('refused: an unknown thing', 422, $ask($owner, 'POST', $url($main, '/parts'), $new('x', ['io' => 1000])));
foreach (['all the memory' => ['memory' => 1024], 'more memory' => ['memory' => 5000], 'all the processor' => ['cpu' => 200], 'too little' => ['memory' => 63], 'too little left' => ['memory' => 1000], 'databases' => ['databases' => 4], 'backups' => ['backups' => 4], 'ports' => ['ports' => 6]] as $what => $shares) {
    $is("refused: $what", 400, $ask($owner, 'POST', $url($main, '/parts'), $new('x', $shares)));
}
$is('refused: an egg nobody allowed', 400, $ask($owner, 'POST', $url($main, '/parts'), $new('x', more: ['egg' => Egg::query()->where('id', '!=', $game->id)->value('id')])));
$is('refused: a node nobody allowed', 400, $ask($owner, 'POST', $url($main, '/parts'), $new('x', more: ['node' => 99999])));
$is('refused: a name with a line break', 422, $ask($owner, 'POST', $url($main, '/parts'), $new("x\ny")));
$is('nothing left behind', [0, 0], [Family::query()->where('server_id', $main->id)->count(), Server::query()->where('name', 'like', RUN.' x%')->count()]);
$whole('after refusals');

$first = $new('one');
$is('made', 201, $ask($owner, 'POST', $url($main, '/parts'), $first));
$id = $json('id');
$whole('one part');
$is('sent twice: the same', [201, $id], [$ask($owner, 'POST', $url($main, '/parts'), $first), $json('id')]);
$is('one part', 1, Part::query()->whereHas('family', fn ($query) => $query->where('server_id', $main->id))->count());
$one = Server::query()->where('uuidShort', $id)->firstOrFail();
$is('of the same person, node and game', [$owner->id, $main->node_id, $game->id], [$one->owner_id, $one->node_id, $one->egg_id]);
$is('nobody else was let in', 0, $one->subusers()->count());
$is('its numbers', [256, 50, 200, 1, 1, 1, 128, 400, '0-1', false], [$one->memory, $one->cpu, $one->disk, $one->database_limit, $one->backup_limit, $one->allocation_limit, $one->swap, $one->io, $one->threads, $one->oom_disabled]);
$settled($one);
$is('a part is not split again', 400, $ask($owner, 'POST', $url($one, '/parts'), $new('deeper')));
$is('the page of a part', ['part', RUN.' main'], [$ask($owner, 'GET', $url($one)) === 200 ? $json('role') : null, $json('main.name')]);
$is('states', 200, $ask($owner, 'GET', $url($main, '/states')));
$ok('states of both', array_key_exists($id, $json()) && array_key_exists($main->uuidShort, $json()));
$settled($one);

echo "Changing shares\n";
$part = $line(1)['part'];
$version = (function () use ($ask, $json, $url, $main, $owner) { $ask($owner, 'GET', $url($main)); return $json('version'); });
$share = fn (array $shares, ?int $of = null, ?int $at = null): int => $ask($owner, 'PUT', $url($main, '/shares'), ['version' => $at ?? $version(), 'parts' => [($of ?? $part) => $shares]]);
$before = $version();
$is('more memory', 204, $share(['memory' => 512]));
$whole('more memory');
$is('sent twice with the old version: it is so already', 204, $share(['memory' => 512], at: $before));
$is('something else with the old version', 400, $share(['memory' => 300], at: $before));
foreach (['memory' => 0, 'cpu' => 0, 'disk' => 0, 'ports' => 0] as $what => $value) {
    $is("refused: $what 0", 422, $share([$what => $value]));
}
foreach (['memory' => 1024, 'cpu' => 195, 'disk' => 999, 'databases' => 9, 'ports' => 9] as $what => $value) {
    $is("refused: too much $what", 400, $share([$what => $value]));
}
$is('refused: an unknown part', 400, $share(['memory' => 100], of: 999999));
$is('refused: no numbers', 422, $ask($owner, 'PUT', $url($main, '/shares'), ['version' => 1, 'parts' => [$part => 'all']]));
$whole('after refused changes');
$second = $serve('second main');
$settled($second);
$is('another family', 201, $ask($owner, 'POST', $url($second, '/parts'), $new('of second')));
$is("the part of another family", 400, $share(['memory' => 100], of: Part::query()->where('name', RUN.' of second')->value('id')));
$is('dissolving the part of another family', 400, $ask($owner, 'POST', $url($main, '/parts/'.Part::query()->where('name', RUN.' of second')->value('id').'/dissolve'), ['name' => RUN.' of second']));
$is('the number of parts has an end', 400, (function () use ($rule, $ask, $owner, $url, $main, $new) { $rule(['most' => 1]); $code = $ask($owner, 'POST', $url($main, '/parts'), $new('x')); $rule(['most' => 4]); return $code; })());
foreach (['eggs' => ['who' => 'eggs', 'who_eggs' => []], 'tags' => ['who' => 'tags', 'who_tags' => []], 'servers' => ['who' => 'servers', 'who_servers' => [$second->id]]] as $what => $rules) {
    $rule($rules);
    $is("not allowed by $what", 400, $ask($owner, 'POST', $url($main, '/parts'), $new('x')));
}
$rule(['who' => 'servers', 'who_servers' => [$main->id]]);
$ask($owner, 'GET', $url($main));
$is('allowed by a list', true, $json('allowed'));
$rule(['who' => 'all']);
foreach ([RUN.'-extra1', RUN.'-extra2'] as $name) {
    DB::table('backups')->insert(['server_id' => $main->id, 'uuid' => (string) Str::uuid(), 'name' => $name, 'ignored_files' => '[]', 'disk' => 'wings', 'is_successful' => true, 'bytes' => 1, 'completed_at' => now(), 'created_at' => now()->subDay(), 'updated_at' => now()]);
}
$is('refused: backups the main server has used', 400, $share(['backups' => 2]));
DB::table('backups')->where('server_id', $main->id)->delete();
$is('free again', 204, $share(['backups' => 2]));

echo "From outside\n";
$outside = function (Server $server, array $input, string $from) use ($app): string {
    $app->forgetScopedInstances();
    $app->instance('request', Request::create("$from/$server->id/build", 'PATCH'));
    try {
        app(UpdatesServerBuild::class)->update($server->fresh(), $input);

        return 'done';
    } catch (Throwable $trouble) {
        return class_basename($trouble).': '.$trouble->getMessage();
    }
};
$bill = function (array $input) use (&$main, &$given, $outside): string {
    return $outside($main, [...['memory' => $given['memory'], 'swap' => $given['swap'], 'disk' => $given['disk'], 'io' => 400, 'cpu' => $given['cpu'], 'threads' => '0-1', 'database_limit' => $given['databases'], 'allocation_limit' => $given['ports'], 'backup_limit' => $given['backups']], ...$input], '/api/application/servers');
};
$is('billing sends the same package again', 'done', $bill([]));
$whole('same package');
$given = [...$given, 'memory' => 2048, 'cpu' => 300, 'swap' => 1024];
$is('a bigger package', 'done', $bill([]));
$whole('bigger package');
$is('the part keeps its share', 512, $one->fresh()->memory);
$given = [...$given, 'memory' => 400, 'cpu' => 60, 'disk' => 150, 'databases' => 0, 'backups' => 1, 'ports' => 1, 'swap' => 100];
$is('a much smaller package', 'done', $bill([]));
$whole('smaller package');
$is('smaller than there are servers', true, str_starts_with($bill(['memory' => 1]), 'Refused'));
$is('words instead of numbers', true, str_starts_with($bill(['memory' => 'much']), 'Refused'));
$whole('after refused packages');
$is('IO out of range is refused by the panel, and all is as before', true, str_starts_with($bill(['io' => 5, 'memory' => 900]), 'ValidationException'));
$whole('after a package the panel refused');
$given = [...$given, 'memory' => 0, 'cpu' => 0, 'disk' => 0, 'databases' => 3, 'backups' => 3, 'ports' => 4, 'swap' => -1];
$is('a package without limits', 'done', $bill([]));
$sums('no limits');
$is('more than the node has', 400, $share(['memory' => 99_999_999]));
$is('a part of it', 204, $share(['memory' => 700, 'cpu' => 500, 'disk' => 5000]));
$sums('no limits, shared');
$given = [...$given, 'memory' => 1024, 'cpu' => 200, 'disk' => 1000, 'swap' => 512];
$is('limits again', 'done', $bill([]));
$whole('limits again');
$is('an administrator gives the main server more on its page', 200, $ask($admin, 'PUT', "/api/admin/servers/$main->uuid/build", ['allocation_id' => $main->allocation_id, 'memory' => $main->fresh()->memory + 100, 'swap' => $main->fresh()->swap, 'io' => 300, 'cpu' => $main->fresh()->cpu, 'threads' => null, 'disk' => $main->fresh()->disk, 'oom_disabled' => true,
    'database_limit' => $main->fresh()->database_limit, 'allocation_limit' => $main->fresh()->allocation_limit, 'backup_limit' => $main->fresh()->backup_limit]));
$given['memory'] += 100;
$whole('administrator');
$is('and the rest reaches the parts', [300, null, true], [$one->fresh()->io, $one->fresh()->threads, $one->fresh()->oom_disabled]);
$limits = fn (Server $server): array => ['database_limit' => $server->fresh()->database_limit, 'allocation_limit' => $server->fresh()->allocation_limit, 'backup_limit' => $server->fresh()->backup_limit];
$is('another extension changes nothing in size', 'done', $outside($main, ['io' => 350, 'memory' => $main->fresh()->memory, ...$limits($main)], '/somewhere'));
$whole('another extension');
$is('an administrator makes a part bigger', 'done', $outside($one, ['memory' => 600, ...$limits($one)], '/api/admin/servers'));
$whole('part by an administrator');
$is('it has it', 600, $one->fresh()->memory);
$is('a part without a limit', true, str_starts_with($outside($one, ['memory' => 0, ...$limits($one)], '/api/admin/servers'), 'Refused'));
$is('a part bigger than the whole', true, str_starts_with($outside($one, ['memory' => 9000, ...$limits($one)], '/api/admin/servers'), 'Refused'));
$whole('after refused parts');

$toggle = fn (Server $server, string $what) => (function () use ($server, $what, $app): string {
    $app->forgetScopedInstances();
    try {
        app(TogglesServerSuspension::class)->toggle($server->fresh(), $what);

        return 'done';
    } catch (Throwable $trouble) {
        return class_basename($trouble);
    }
})();
$status = fn (): array => [$main->fresh()->status, $one->fresh()->status];
$toggle($main, 'suspend');
$is('suspended together', ['suspended', 'suspended'], $status());
$is('a part alone cannot be freed', 'Refused', $toggle($one, 'unsuspend'));
$ok('nothing can be changed meanwhile', $share(['memory' => 300]) >= 400);
$toggle($main, 'unsuspend');
$is('free together', [null, null], $status());
$toggle($one, 'suspend');
$ok('a suspended part cannot be changed', $share(['memory' => 300]) === 400);
$is('nor dissolved', 400, $ask($owner, 'POST', $url($main, "/parts/$part/dissolve"), ['name' => RUN.' one']));
$toggle($main, 'suspend');
$toggle($main, 'unsuspend');
$is('what the owner suspended by itself stays so', [null, 'suspended'], $status());
$toggle($one, 'unsuspend');
app(UpdatesServerDetails::class)->update($main->fresh(), ['name' => RUN.' main', 'owner_id' => $other->id]);
$is('a new owner gets all', [$other->id, $other->id], [$main->fresh()->owner_id, $one->fresh()->owner_id]);
try {
    app(UpdatesServerDetails::class)->update($one->fresh(), ['name' => RUN.' one', 'owner_id' => $owner->id]);
    $is('a part given away alone', 'refused', 'done');
} catch (Splitter\Refused) {
    $asked++;
}
app(UpdatesServerDetails::class)->update($main->fresh(), ['name' => RUN.' main', 'owner_id' => $owner->id]);

echo "A node that fails\n";
$wire = Http::getFacadeRoot();
$quiet = ['state' => 'offline', 'is_suspended' => false, 'utilization' => ['memory_bytes' => 0, 'disk_bytes' => 0, 'cpu_absolute' => 0, 'uptime' => 0]];
$node = function (?callable $fails = null, array $state = []) use ($quiet): void {
    Http::swap((new Factory)->fake(function ($request) use ($fails, $state, $quiet) {
        if ($fails && $fails($request)) {
            throw new ConnectionException('away');
        }

        return $request->method() === 'GET' ? Http::response(array_replace_recursive($quiet, $state)) : Http::response('', 204);
    }));
};
$count = Server::query()->count();
$node(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/servers'));
$ok('the node does not take the new server', $ask($owner, 'POST', $url($main, '/parts'), $new('never')) >= 400);
$whole('after a failed making');
$is('and nothing is left of it', [$count, 0], [Server::query()->count(), Part::query()->where('name', RUN.' never')->count()]);
$node(fn (): bool => true);
$is('without an answer nobody gives away disk', 400, $ask($owner, 'POST', $url($main, '/parts'), $new('never')));
$ok('nor is a part deleted', $ask($owner, 'POST', $url($main, "/parts/$part/dissolve"), ['name' => RUN.' one']) >= 400);
$whole('after a failed end');
$ok('the part is still there', $one->fresh() !== null);
$node(null, ['utilization' => ['disk_bytes' => 700 * 1024 * 1024]]);
$is('refused: a disk smaller than its files', 400, $share(['disk' => 60]));
$stale = [$one->uuid];
$is('also when the panel remembers an empty one', 400, $share(['disk' => 60]));
$node(null, ['state' => 'running', 'utilization' => ['memory_bytes' => 590 * 1024 * 1024]]);
$is('less memory than in use: asks first', [409, [RUN.' one']], [$share(['memory' => 300]), $json('ask')]);
$stale = [];
$is('nothing happened before the yes', 600, $one->fresh()->memory);
$is('after the yes', 204, $ask($owner, 'PUT', $url($main, '/shares'), ['version' => $version(), 'agreed' => true, 'parts' => [$part => ['memory' => 300]]]));
$whole('after the yes');
// Cut off in the middle: the book says one thing, the servers another.
$family = Family::query()->where('server_id', $main->id)->firstOrFail();
Part::query()->whereKey($part)->update(['memory' => 450]);
Part::query()->forceCreate(['family_id' => $family->id, 'made_with' => (string) Str::uuid(), 'name' => RUN.' half', 'memory' => 100, 'cpu' => 10, 'disk' => 50, 'databases' => 0, 'backups' => 0, 'ports' => 1, 'port_on_top' => true]);
$family->forceFill(['unsettled_at' => now()])->save();
$sums('cut off');
Artisan::call('splitter:tick');
$whole('finished by the command');
$is('the half made part is gone', [0, 450], [Part::query()->where('name', RUN.' half')->count(), $one->fresh()->memory]);
Http::swap($wire);

echo "The administration\n";
$found = function () use ($ask, $admin, $json, $family): array {
    $ask($admin, 'GET', '/api/admin/extensions/splitter/families', ['search' => RUN.' main']);

    return array_column(collect($json('families'))->firstWhere('id', $family->id)['problems'] ?? [['word' => 'not found']], 'word');
};
$is('nothing wrong', [], $found());
Server::query()->whereKey($one->id)->update(['memory' => 5000, 'cpu' => 0]);
$ok('wrong sums are found', in_array('over', $found(), true) && in_array('unlimited', $found(), true) && in_array('differs', $found(), true));
$repairs = "/api/admin/extensions/splitter/families/$family->id/repair";
$plan = function () use ($ask, $admin, $json, $repairs): array {
    $ask($admin, 'GET', $repairs);

    return $json();
};
$repair = fn (string $how, ?string $seen = null): int => $ask($admin, 'POST', $repairs, ['how' => $how, 'seen' => $seen ?? $plan()['seen']]);
$is('the way of keeping sizes is closed while a part has no limit', [true, false], [isset($plan()['ways']['servers']['error']), isset($plan()['ways']['servers']['rows'])]);
$is('a repair nobody saw the numbers of', 422, $ask($admin, 'POST', $repairs, ['how' => 'book']));
$is('repaired from the book', 204, $repair('book'));
$whole('repaired');
$is('nothing wrong any more', [], $found());
Server::query()->whereKey($one->id)->update(['memory' => 500]);
$seen = $plan();
$is('the numbers before and after', [$given['memory'], $given['memory'] + 50], array_values(array_intersect_key(collect($seen['ways']['servers']['rows'])->firstWhere('what', 'memory'), ['before' => 0, 'after' => 0])));
$is('and for forgetting', $given['memory'] + 50, collect($seen['ways']['forget']['rows'])->firstWhere('what', 'memory')['after']);
Server::query()->whereKey($one->id)->update(['memory' => 2000]);
$is('other numbers than those that were read', 400, $repair('servers', $seen['seen']));
Server::query()->whereKey($one->id)->update(['memory' => 500]);
$is('taken over from the servers', 204, $repair('servers', $seen['seen']));
$given['memory'] += 50;
$whole('taken over');
$is('an unknown way', 422, $repair('magic'));
$rules = ['rules' => [...Rules::DEFAULTS, 'memory' => 64, 'cpu' => 10, 'disk' => 50], 'eggs' => [['id' => $game->id, 'chosen' => true, 'memory' => 200, 'cpu' => null, 'disk' => null]]];
$is('rules are saved', 200, $ask($admin, 'PUT', '/api/admin/extensions/splitter/rules', $rules));
$is('the least of an egg', 400, $share(['memory' => 150]));
$is('wrong rules are refused', 422, $ask($admin, 'PUT', '/api/admin/extensions/splitter/rules', ['rules' => [...$rules['rules'], 'memory' => 0], 'eggs' => []]));
Splitter\Egg::query()->whereKey($game->id)->delete();

echo "At the same time\n";
$json_id = $line(1)['part'];
$now = $version();
$said = $together([[RUN.'-owner', 'PUT', $url($main, '/shares'), ['version' => $now, 'agreed' => true, 'parts' => [$json_id => ['memory' => 700]]]], [RUN.'-owner', 'PUT', $url($main, '/shares'), ['version' => $now, 'agreed' => true, 'parts' => [$json_id => ['memory' => 800]]]], [RUN.'-owner', 'PUT', $url($main, '/shares'), ['version' => $now, 'agreed' => true, 'parts' => [$json_id => ['memory' => 900]]]]]);
sort($said);
$is('three tabs: one wins', ['204', '400', '400'], $said);
$whole('three tabs');
$is('smaller again', 204, $share(['memory' => 128, 'cpu' => 20, 'disk' => 100]));
$same = $new('twin', ['memory' => 128, 'disk' => 60, 'cpu' => 10, 'databases' => 0, 'backups' => 0]);
$said = $together(array_fill(0, 4, [RUN.'-owner', 'POST', $url($main, '/parts'), $same]));
// On a busy computer one may give up waiting for its turn (400); the browser can send it again.
$is('the same request four times', [true, 1], [in_array('201', $said, true) && array_diff($said, ['201', '400']) === [], Server::query()->where('name', RUN.' twin')->count()]);
$whole('four times the same');
// Each of these fits alone, two of them do not.
$said = $together(array_map(fn (int $n): array => [RUN.'-owner', 'POST', $url($main, '/parts'), $new("race $n", ['memory' => 500, 'disk' => 60, 'cpu' => 10, 'databases' => 0, 'backups' => 0])], range(1, 5)));
$is('five that fit only once', 1, count(array_filter($said, fn (string $one): bool => $one === '201')));
$whole('race of five');
$given = [...$given, 'memory' => 800];
$parts = Part::query()->whereHas('family', fn ($query) => $query->where('server_id', $main->id))->pluck('id');
$build = ['', 'BUILD', (string) $main->id, ['memory' => 800, 'swap' => $given['swap'], 'disk' => $given['disk'], 'cpu' => $given['cpu'], 'database_limit' => 3, 'allocation_limit' => 4, 'backup_limit' => 3]];
$said = $together([
    $build,
    [RUN.'-owner', 'PUT', $url($main, '/shares'), ['version' => $version(), 'agreed' => true, 'parts' => [$parts[0] => ['memory' => 200]]]],
    [RUN.'-owner', 'POST', $url($main, '/parts'), $new('late', ['memory' => 100, 'disk' => 60, 'cpu' => 10, 'databases' => 0, 'backups' => 0])],
]);
// On a busy computer it may give up waiting for its turn, and changes nothing then. A billing system sends it again.
for ($i = 0; $i < 5 && str_contains($said[0], 'Somebody is changing'); $i++) {
    $said = $together([$build]);
}
$is('billing among them', '200', $said[0]);
$whole('billing, tab and new part at once');

echo "Less than is in use, no limit, no number\n";
$third = $serve('third main', ['swap' => -1]);
$settled($third);
$is('a part of it', 201, $ask($owner, 'POST', $url($third, '/parts'), $new('of third', ['databases' => 2, 'backups' => 2, 'ports' => 2])));
$piece = fn (): Part => Part::query()->with('server')->whereHas('family', fn ($query) => $query->where('server_id', $third->id))->firstOrFail();
$settled($piece()->server);
$is('no limit of swap stays with the main server', [-1, 0], [$third->fresh()->swap, $piece()->server->swap]);
$package = fn (array $more = []): string => $outside($third, [...['memory' => 1024, 'swap' => -1, 'disk' => 1000, 'io' => 400, 'cpu' => 200, 'threads' => '0-1', 'database_limit' => 3, 'allocation_limit' => 4, 'backup_limit' => 3], ...$more], '/api/application/servers');
$counts = fn (Server $server): array => array_values($server->fresh()->only(['database_limit', 'backup_limit', 'allocation_limit']));
$is('a package without a number of databases and ports', 'done', $package(['database_limit' => null, 'allocation_limit' => null]));
$is('empty is not 0: the part keeps what it has', [[null, 1, null], [2, 2, 2]], [$counts($third), $counts($piece()->server)]);
$is('but nobody makes more out of it', 400, $ask($owner, 'PUT', $url($third, '/shares'), ['version' => $piece()->family->version, 'parts' => [$piece()->id => ['databases' => 3]]]));
$is('the same with an administrator', 'done', $outside($third, ['memory' => $third->fresh()->memory, 'database_limit' => null, 'allocation_limit' => null, 'backup_limit' => 1], '/api/admin/servers'));
$is('and still so', [[null, 1, null], [2, 2, 2]], [$counts($third), $counts($piece()->server)]);
$is('with numbers again', 'done', $package());
$is('the sum is the package', [3, 3, 5], array_map(fn (int $a, int $b): int => $a + $b, $counts($third), $counts($piece()->server)));
foreach (['a', 'b'] as $name) {
    DB::table('backups')->insert(['server_id' => $piece()->server_id, 'uuid' => (string) Str::uuid(), 'name' => RUN."-$name", 'ignored_files' => '[]', 'disk' => 'wings', 'is_successful' => 1, 'bytes' => 1, 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
}
$is('two backups for three', 'done', $package(['backup_limit' => 2]));
$is('who uses them keeps them', [0, 2], [$third->fresh()->backup_limit, $piece()->server->backup_limit]);
$is('fewer than there are', 'done', $package(['backup_limit' => 1]));
$is('the sum holds, and no backup is deleted', [1, 2], [$third->fresh()->backup_limit + $piece()->server->backup_limit, $piece()->server->backups()->count()]);
$is('back', 'done', $package());
DB::table('backups')->where('server_id', $piece()->server_id)->delete();
$rule(['memory' => 900]);
$had = $piece()->server->memory;
$is('the same package after the least was raised', 'done', $package());
$is('takes nothing from anybody', $had, $piece()->server->memory);
$rule(['memory' => 64]);

echo "People\n";
$perm = fn (User $user, Server $server): ?array => Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->first()?->permissions;
$give = fn (User $user, Server $server, array $rights): Subuser => app(Pterodactyl\Contracts\Subusers\CreatesSubusers::class)->create($server, $user->email, ['websocket.connect', ...$rights]);
$give($helper, $third, ['control.console', 'file.read', 'ext.splitter.view']);
$give($guest, $third, ['control.console']);
$give($guest, $piece()->server, ['control.console']);
$is('somebody who may not look into a part', 200, $ask($helper, 'GET', $url($third)));
$is('sees name and share, and nothing more', [RUN.' of third', 256, null, null, null, null, null, null, false], [$json('servers.1.name'), $json('servers.1.shares.memory'), $json('servers.1.id'), $json('servers.1.uuid'), $json('servers.1.address'), $json('servers.1.node'), $json('servers.1.egg'), $json('servers.1.used'), $json('servers.1.open')]);
$ask($helper, 'GET', $url($third, '/states'));
$is('nor what it is doing', [$third->uuidShort], array_map(strval(...), array_keys($json())));
$is('a copy with the people', 201, $ask($owner, 'POST', $url($third, '/parts'), $new('copied', ['memory' => 100, 'databases' => 0, 'backups' => 0], ['people' => true])));
$copy = Server::query()->where('name', RUN.' copied')->firstOrFail();
$settled($copy);
$is('both got in', [3, 2], [count($perm($helper, $copy) ?? []) - 1, count($perm($guest, $copy) ?? [])]);
$give($stranger, $copy, ['control.console', 'ext.splitter.view']);
$is('somebody of a part alone', 200, $ask($stranger, 'GET', $url($copy)));
$is('does not learn the name of the main server', ['part', null, false], [$json('role'), $json('main'), str_contains((string) $last->getContent(), RUN.' third')]);
$subuser = fn (User $user, Server $server): Subuser => Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->firstOrFail();
app(Pterodactyl\Contracts\Subusers\UpdatesSubusers::class)->update($third, $subuser($helper, $third), ['websocket.connect', 'control.console', 'ext.splitter.view']);
$is('a right taken away here is taken away there', false, in_array('file.read', $perm($helper, $copy) ?? ['file.read'], true));
app(Pterodactyl\Contracts\Subusers\DeletesSubusers::class)->delete($copy, $subuser($guest, $copy));
$give($guest, $copy, ['control.console']);
app(Pterodactyl\Contracts\Subusers\DeletesSubusers::class)->delete($third, $subuser($helper, $third));
app(Pterodactyl\Contracts\Subusers\DeletesSubusers::class)->delete($third, $subuser($guest, $third));
$is('whoever is removed here is removed there', null, $perm($helper, $copy));
$ok('whoever was let in by hand stays', $perm($guest, $copy) !== null && $perm($guest, $piece()->server) !== null && $perm($stranger, $copy) !== null);

echo "Two servers, one port\n";
$fourth = $serve('fourth main');
$settled($fourth);
foreach (range(1, 4) as $n) {
    $said = $together([[RUN.'-owner', 'POST', $url($third, '/parts'), $new("port a$n", ['memory' => 64, 'disk' => 50, 'cpu' => 10, 'databases' => 0, 'backups' => 0])], [RUN.'-owner', 'POST', $url($fourth, '/parts'), $new("port b$n", ['memory' => 64, 'disk' => 50, 'cpu' => 10, 'databases' => 0, 'backups' => 0])]]);
    $is("both get one ($n)", ['201', '201'], $said);
    foreach (Part::query()->with(['server', 'family.server'])->where('name', 'like', RUN.' port %')->get() as $row) {
        Server::query()->whereKey($row->server_id)->update(['status' => null]);
        $is('and it goes', 204, $ask($owner, 'POST', $url($row->family->server, "/parts/$row->id/dissolve"), ['name' => $row->name]));
    }
}
// Somebody takes the port after it was chosen and before the panel looks at it.
$thief = null;
DB::listen(function ($query) use (&$thief): void {
    if ($thief === null && str_contains($query->sql, 'order by ip = ?')) {
        $thief = 0;
        $thief = (int) Allocation::query()->whereNull('server_id')->orderBy('port')->value('id');
        DB::table('allocations')->where('id', $thief)->update(['server_id' => $GLOBALS['fourth']->id]);
    }
});
$is('a port that is taken away in between', 201, $ask($owner, 'POST', $url($fourth, '/parts'), $new('robbed', ['memory' => 64, 'disk' => 50, 'cpu' => 10, 'databases' => 0, 'backups' => 0])));
$ok('it was taken', $thief > 0 && (int) Allocation::query()->whereKey($thief)->value('server_id') === $fourth->id);
DB::table('allocations')->where('id', $thief)->update(['server_id' => null]);

echo "Deleting a main server\n";
// As on a panel where another listener for deleted servers answers false (File::deleteDirectory of a folder that is not
// there does): everything registered after it, ours too, hears nothing. The book has to be right all the same.
$deleted = 'eloquent.deleted: '.Server::class;
$listeners = Event::getRawListeners()[$deleted] ?? [];
Event::forget($deleted);
foreach ([array_shift($listeners), fn (): bool => false, ...$listeners] as $listener) {
    Event::listen($deleted, $listener);
}
$delete = function (Server $server) use ($app): string {
    $app->forgetScopedInstances();
    try {
        app(DeletesServers::class)->delete($server->fresh());

        return 'done';
    } catch (Throwable $trouble) {
        return $trouble instanceof Splitter\Refused ? $trouble->word : class_basename($trouble);
    }
};
$left = fn (): int => Server::query()->whereIn('name', [RUN.' third main', RUN.' of third', RUN.' copied'])->count();
$lost = $fourth->uuid;
Server::query()->whereKey($fourth->id)->update(['uuid' => (string) Str::uuid()]);
$ask($owner, 'GET', $url($fourth->fresh(), '/states'));
$is('a server the node does not know does not hide the others', [null, true], [$json($fourth->uuidShort), $json(Server::query()->where('name', RUN.' robbed')->value('uuidShort').'.state') !== null]);
Server::query()->whereKey($fourth->id)->update(['uuid' => $lost]);
$node(fn (): bool => true);
$is('a node that is away: nothing goes', ['end_away', 3], [$delete($third), $left()]);
$is('and nothing is marked', 0, Family::query()->where('server_id', $third->id)->whereNotNull('ending_at')->count());
$node(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), $copy->uuid));
$is('one that does not go', 'end_half', $delete($third));
$is('it and the main server are left', 2, $left());
$is('nothing new is made meanwhile', 400, $ask($owner, 'POST', $url($third, '/parts'), $new('too late', ['memory' => 64])));
$ask($owner, 'GET', $url($third));
$is('and the page says so', true, $json('ending'));
Artisan::call('splitter:tick');
$is('still there', 2, $left());
$node();
Artisan::call('splitter:tick');
$is('gone with the next run', [0, 0], [$left(), Family::query()->where('server_id', $third->id)->count()]);
Http::swap($wire);
$robbed = Part::query()->where('name', RUN.' robbed')->firstOrFail();
$node(fn ($request): bool => $request->method() === 'DELETE');
$is('a part given up while the node is busy', 204, (function () use ($ask, $owner, $url, $fourth, $robbed): int { Server::query()->whereKey($robbed->server_id)->update(['status' => null]); return $ask($owner, 'POST', $url($fourth, "/parts/$robbed->id/dissolve"), ['name' => $robbed->name]); })());
$ask($owner, 'GET', $url($fourth));
$is('the page shows it, with its share', ['ending', 64], [$json('servers.1.status'), $json('servers.1.shares.memory')]);
$is('the main server can go on meanwhile', 201, $ask($owner, 'POST', $url($fourth, '/parts'), $new('meanwhile', ['memory' => 64, 'disk' => 50, 'cpu' => 10])));
$is('the part itself cannot', 400, $ask($owner, 'PUT', $url($fourth, '/shares'), ['version' => Family::query()->where('server_id', $fourth->id)->value('version'), 'parts' => [$robbed->id => ['memory' => 70]]]));
$node();
Artisan::call('splitter:tick');
$is('gone, and its share is back', [0, 960], [Part::query()->whereKey($robbed->id)->count(), $fourth->fresh()->memory]);
Http::swap($wire);
$is('deleted with its part', ['done', 0], [$delete($fourth), Server::query()->whereIn('name', [RUN.' fourth main', RUN.' meanwhile'])->count()]);

echo "The end\n";
$ends = fn (int $of, string $name): int => $ask($owner, 'POST', $url($main, "/parts/$of/dissolve"), ['name' => $name]);
$is('a wrong name', 400, $ends($parts[0], RUN.' On'));
$is('no name', 422, $ask($owner, 'POST', $url($main, "/parts/$parts[0]/dissolve")));
$name = Server::query()->whereKey(Part::query()->whereKey($parts[0])->value('server_id'))->value('name');
$said = $together(array_fill(0, 3, [RUN.'-owner', 'POST', $url($main, "/parts/$parts[0]/dissolve"), ['name' => $name]]));
$is('asked three times, gone once', [true, 0], [in_array('204', $said, true) && array_diff($said, ['204', '400']) === [], Part::query()->whereKey($parts[0])->count()]);
$whole('one less');
$last_one = Part::query()->with('server')->whereHas('family', fn ($query) => $query->where('server_id', $main->id))->firstOrFail();
foreach ([Server::STATUS_INSTALLING, Server::STATUS_RESTORING_BACKUP] as $state) {
    Server::query()->whereKey($last_one->server_id)->update(['status' => $state]);
    $is("not deleted while $state", 400, $ends($last_one->id, $last_one->server->name));
}
Server::query()->whereIn('id', Part::query()->whereNotNull('server_id')->whereHas('family', fn ($query) => $query->where('server_id', $main->id))->pluck('server_id'))->update(['status' => null]);
foreach (Part::query()->with('server')->whereHas('family', fn ($query) => $query->where('server_id', $main->id))->get() as $row) {
    $is("{$row->server->name} ends", 204, $ends($row->id, $row->server->name));
    $whole('one less');
}
$is('the family is over', 0, Family::query()->where('server_id', $main->id)->count());
$is('and the main server has all of it', [800, 200, 1000, 512, 3, 4, 3], array_values($main->fresh()->only(['memory', 'cpu', 'disk', 'swap', 'database_limit', 'allocation_limit', 'backup_limit'])));
app(DeletesServers::class)->delete($second->fresh());
$is('deleted together', 0, Server::query()->whereIn('name', [RUN.' second main', RUN.' of second'])->count());
$is('nothing left in the book', 0, Part::query()->where('name', RUN.' of second')->count());

echo "Hundreds of steps by chance\n";
$steps = (int) ($argv[1] ?? 400);
$seed = (int) ($argv[2] ?? random_int(1, 1_000_000));
// A source of its own: the same seed takes the same steps, whatever else draws numbers in between.
$chance = new Random\Randomizer(new Random\Engine\Mt19937($seed));
$roll = fn (int $from, int $to): int => $chance->getInt($from, $to);
$some = fn ($of, int $count = 1) => collect($chance->pickArrayKeys($all = $of->values()->all(), $count))->map(fn (int $n) => $all[$n]);
$rule(['most' => 5]);
// Why the panel refused, without the names and numbers, so that equal reasons are counted together.
$reason = function () use (&$last): string {
    return trim((string) preg_replace('/“[^”]*”|\d+/u', '', (string) (json_decode((string) $last?->getContent(), true)['errors'][0]['detail'] ?? '')));
};
$done = [];
$trace = '';
for ($n = 1; $n <= $steps; $n++) {
    $broken = $roll(1, 6) === 1;
    // One request in six meets a node that answers only now and then.
    $node($broken ? fn (): bool => $roll(1, 3) === 1 : null);
    $ids = Part::query()->whereHas('family', fn ($query) => $query->where('server_id', $main->id))->with('server')->get();
    if ($roll(1, 6) !== 1) {
        // Installed, as far as the panel knows; waiting for each would take hours.
        Server::query()->whereKey($ids->pluck('server_id'))->where('status', Server::STATUS_INSTALLING)->update(['status' => null]);
    }
    $size = fn (): int => match ($roll(1, 14)) { 1 => 0, 2 => $roll(1, 3000), default => $roll(60, 400) };
    $pack = fn (): int => match ($roll(1, 14)) { 1 => 0, 2 => $roll(200, 1000), default => $roll(1500, 6000) };
    $what = $roll(1, 100);
    if ($what <= 30 || ($ids->isEmpty() && $what <= 75)) {
        $sent = ['memory' => $size(), 'cpu' => intdiv($size() * 2, 5), 'disk' => $size(), 'databases' => $roll(0, 3), 'backups' => $roll(0, 2), 'ports' => $roll(1, 2)];
        $answer = $ask($owner, 'POST', $url($main, '/parts'), $new("step $n", $sent, ['agreed' => true]));
        $code = "make $answer";
        $why = $reason();
        // 0 would mean "no limit": refused before anything is looked at, and nothing else is refused that way.
        $is("step $n: 422 for a 0 and only for that, seed $seed", in_array(0, [$sent['memory'], $sent['cpu'], $sent['disk']], true), $answer === 422);
    } elseif ($what <= 60 && $ids->isNotEmpty()) {
        // Mostly a little more or less than now, as a person does it; now and then anything at all.
        $wild = $roll(1, 5) === 1;
        $step = fn (int $now): int => max(1, $now + $roll(-intdiv($now, 3), intdiv($now, 4)));
        $sent = $some($ids, $roll(1, $ids->count()))->mapWithKeys(fn (Part $one): array => [$one->id => $wild
            ? ['memory' => $size(), 'cpu' => intdiv($size(), 5) + 1, 'disk' => $size(), 'databases' => $roll(0, 2)]
            : ['memory' => $step($one->memory), 'cpu' => $step($one->cpu), 'disk' => $step($one->disk), 'databases' => $roll(0, $one->databases)]])->all();
        $answer = $ask($owner, 'PUT', $url($main, '/shares'), ['version' => $version() - ($roll(1, 10) === 1 ? 1 : 0), 'agreed' => true, 'parts' => $sent]);
        $code = "share $answer";
        $why = $reason();
        $is("step $n: 422 for a 0 and only for that, seed $seed", collect($sent)->contains(fn (array $one): bool => in_array(0, [$one['memory'], $one['cpu'], $one['disk']], true)), $answer === 422);
    } elseif ($what <= 75 && $ids->isNotEmpty()) {
        $one = $some($ids)->first();
        $code = 'end '.$ask($owner, 'POST', $url($main, "/parts/$one->id/dissolve"), ['name' => $one->server->name]);
    } elseif ($what <= 90) {
        $next = ['memory' => $pack(), 'cpu' => intdiv($pack(), 5), 'disk' => $pack(), 'databases' => $roll(1, 8) === 1 ? null : $roll(0, 9), 'backups' => $roll(0, 9), 'ports' => $roll(0, 9), 'swap' => $roll(-1, 800)];
        $said = $outside($main, ['memory' => $next['memory'], 'cpu' => $next['cpu'], 'disk' => $next['disk'], 'swap' => $next['swap'], 'database_limit' => $next['databases'], 'backup_limit' => $next['backups'], 'allocation_limit' => $next['ports']], '/api/application/servers');
        if ($said === 'done') {
            $given = $next;
        }
        $code = 'package '.strtok($said, ':');
    } elseif ($what <= 95) {
        $code = 'suspend '.$toggle($main, 'suspend');
        $sums("step $n ($code), seed $seed");
        $node();
        $toggle($main, 'unsuspend');
    } else {
        $ids->isNotEmpty() ? $toggle($some($ids)->first()->server, $roll(0, 1) ? 'suspend' : 'unsuspend') : null;
        $code = 'part suspended or freed';
    }
    if (preg_match('/^(share|make) 4/', $code)) {
        $code .= ' '.$why;
    }
    $trace .= "$code;";
    $done[$code] = ($done[$code] ?? 0) + 1;
    $sums("step $n ($code), seed $seed");
    $node();
    Artisan::call('splitter:tick');
    // The panel's own scheduler runs splitter:tick too, every minute, in a process of its own. While it is at this
    // family ours passes it by, and the book is looked at half way. Then: wait until it let go, and run ours again.
    if (Family::query()->where('server_id', $main->id)->whereNotNull('unsettled_at')->exists()) {
        $held = DB::selectOne('select is_used_lock(?) as who', ['splitter-'.substr(sha1((string) DB::connection()->getDatabaseName()), 0, 12).'-'.$main->id], false)->who;
        echo "  step $n: not settled by the first run, the lock was ", $held === null ? 'free' : 'with another process', "\n";
        app(Splitter\Lock::class)->hold($main->id, fn () => null, 60);
        Artisan::call('splitter:tick');
    }
    $whole("after step $n ($code), seed $seed");
}
Http::swap($wire);
ksort($done);
echo "  $steps steps, seed $seed, way ", substr(sha1($trace), 0, 10), ": ", "\n    ", implode("\n    ", array_map(fn (string $code, int $count): string => "$code x$count", array_keys($done), $done)), "\n";
$is('and it still answers', 200, $ask($owner, 'GET', $url($main)));

echo $wrong ? "$wrong of $asked wrong\n" : "$asked right\n";
exit($wrong ? 1 : 0);
