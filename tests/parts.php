<?php

// Real parts on the panel's node under a plan: the number is reached, and two requests at once. Its servers are its own and deleted again.
// docker cp . <panel>:/tmp/wire-splitter && docker exec <panel> php /tmp/wire-splitter/tests/parts.php   (the extension has to be installed)
declare(strict_types=1);

use Illuminate\Support\Str;
use Plans\Plans;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Splitter\Family;
use Splitter\Part;
use Splitter\Rules;

// Loaded first, so that the real one is not.
require __DIR__.'/told.php';
require __DIR__.'/stand.php';

config(['cache.default' => 'redis']);
$url = fn (Server $server): string => "/api/client/servers/$server->uuid/extensions/splitter/parts";
$wanted = fn (string $name, int $egg): array => ['key' => (string) Str::uuid(), 'name' => $name, 'egg' => $egg, 'agreed' => true, 'shares' => ['memory' => 256, 'cpu' => 50, 'disk' => 200, 'databases' => 0, 'backups' => 0, 'ports' => 1]];

if (($argv[1] ?? '') === 'one') {
    installed(true);
    Plans::$limits = ['parts' => 1];
    $main = Server::query()->findOrFail((int) $argv[3]);
    time_sleep_until(max((float) $argv[2], microtime(true) + 0.01));
    [$status, $said] = ask($main->user, 'POST', $url($main), $wanted($argv[4].' '.getmypid(), $main->egg_id));
    echo $status, ' ', $said['errors'][0]['detail'] ?? '';
    exit;
}

$run = 'wire'.bin2hex(random_bytes(3));
$kept = Extensions::settings('splitter')->all();
$clean = function () use ($run): void {
    foreach (Server::query()->where('name', 'like', "$run%")->orderByDesc('id')->pluck('id') as $id) {
        if ($server = Server::query()->find($id)) {
            app(DeletesServers::class)->withForce()->delete($server);
        }
    }
};
register_shutdown_function(function () use ($clean, $kept): void {
    foreach (Rules::DEFAULTS as $key => $default) {
        array_key_exists($key, $kept) ? Extensions::settings('splitter')->set($key, $kept[$key]) : Extensions::settings('splitter')->forget($key);
    }
    $clean();
});
Extensions::settings('splitter')->setMany([...Rules::DEFAULTS, 'memory' => 64, 'cpu' => 10, 'disk' => 50]);
$admin = User::query()->where('username', 'admin')->firstOrFail();
$game = Egg::query()->where('name', 'Test game')->firstOrFail();
$main = app(CreatesServers::class)->create(['name' => "$run main", 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $game->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 1024, 'swap' => 0, 'disk' => 1000, 'io' => 400, 'cpu' => 200, 'oom_disabled' => false, 'database_limit' => 0, 'allocation_limit' => 4, 'backup_limit' => 0,
    'allocation_id' => Allocation::query()->whereNull('server_id')->orderByDesc('port')->value('id')]);
for ($n = 0; $n < 240 && Server::query()->whereKey($main->id)->value('status') === 'installing'; $n++) {
    usleep(500_000);
}
$parts = fn (): int => Part::query()->whereIn('family_id', Family::query()->where('server_id', $main->id)->select('id'))->count();

@unlink(Splitter\Zrzur::FILE);
$told = fn (): array => is_file(Splitter\Zrzur::FILE) ? file(Splitter\Zrzur::FILE, FILE_IGNORE_NEW_LINES) : [];
$both = twice(__FILE__, [$main->id, $run]);
is('the owner is told of the one part, once', ["$admin->id part_made"], $told());
sort($both);
$no = (string) trans('ext-splitter::ui.no.most', ['count' => 1]);
// The other one comes while the first is being made, or right after: told that the server is being changed, or the number.
$busy = (string) trans('ext-splitter::ui.no.busy');
is('two at once: one part is made, the other request is refused', ['201', true], [substr($both[0], 0, 3), in_array($both[1], ["400 $no", "400 $busy", '400 Somebody is changing this server right now. Try again in a moment.'], true)]);
is('two at once: one part', 1, $parts());
installed(true);
Plans::$limits = ['parts' => 1];
[$status, $said] = ask($admin, 'POST', $url($main), $wanted("$run third", $game->id));
is('limit reached: refused with the number', [400, $no], [$status, $said['errors'][0]['detail'] ?? null]);
is('limit reached: still one', 1, $parts());
is('a refusal is said on the page, not through Zrzur', 1, count($told()));
// Who makes a backup before the old one goes asks with the limit raised by one (Tools for Rust does). Splitter must not take that back.
$seen = new class implements Pterodactyl\Contracts\Backups\InitiatesBackups
{
    public ?int $limit = null;

    public function setIsLocked(bool $isLocked): self
    {
        return $this;
    }

    public function setIgnoredFiles(?array $ignored): self
    {
        return $this;
    }

    public function initiate(Server $server, ?string $name = null, bool $override = false): Pterodactyl\Models\Backup
    {
        $this->limit = (int) $server->backup_limit;

        return new Pterodactyl\Models\Backup;
    }
};
$raised = clone $main->refresh();
$raised->backup_limit += 1;
(new Splitter\Wrap\Backups($seen))->initiate($raised);
is('a backup asked for with a raised limit: the panel sees it raised', (int) $main->backup_limit + 1, $seen->limit);
(new Splitter\Wrap\Backups($seen))->initiate(clone $main);
is('and the limit in the table when nobody raised it', (int) $main->backup_limit, $seen->limit);
@unlink(Splitter\Zrzur::FILE);
done();
