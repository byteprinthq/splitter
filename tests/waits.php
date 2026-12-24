<?php

// What the scheduler asks before it starts splitter:tick: nothing to do costs one query and no process. Everything is rolled back.
// docker cp . <panel>:/tmp/wire-splitter && docker exec <panel> php /tmp/wire-splitter/tests/waits.php   (the extension has to be installed)
declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Splitter\Family;
use Splitter\Part;
use Splitter\TickCommand;

require __DIR__.'/stand.php';

$queries = 0;
DB::listen(function () use (&$queries): void {
    $queries++;
});

// The index first: a change of the tables cannot be rolled back, so it is taken away again at the end where it was not there.
$index = require __DIR__.'/../database/migrations/2026_12_23_200000_index_what_splitter_still_has_to_do.php';
$there = DB::select("show index from splitter_families where Column_name = 'unsettled_at'") !== [];
$there || $index->up();
DB::beginTransaction();
try {
    Part::query()->delete();
    Family::query()->delete();
    $queries = 0;
    is('nothing to do: one query, false', [false, 1], [TickCommand::waits(), $queries]);
    DB::table('splitter_families')->insert(['server_id' => 999999, 'name' => 'wire', 'memory' => 0, 'cpu' => 0, 'disk' => 0, 'swap' => 0, 'backups' => 0, 'unsettled_at' => now()]);
    is('a change that was cut off', true, TickCommand::waits());
    // Its main server does not exist, and it has no part: the command forgets it.
    Illuminate\Support\Facades\Artisan::call('splitter:tick');
    is('a family without any server is forgotten', [0, false], [Family::query()->count(), TickCommand::waits()]);
    $left = DB::table('splitter_families')->insertGetId(['server_id' => 999999, 'name' => 'wire', 'memory' => 0, 'cpu' => 0, 'disk' => 0, 'swap' => 0, 'backups' => 0, 'unsettled_at' => now()]);
    $alive = Pterodactyl\Models\Server::query()->firstOrFail();
    DB::table('splitter_parts')->insert(['made_with' => (string) Illuminate\Support\Str::uuid(), 'port_on_top' => false, 'family_id' => $left, 'server_id' => $alive->id, 'name' => 'wire part', 'memory' => 0, 'cpu' => 0, 'disk' => 0, 'databases' => 0, 'backups' => 0, 'ports' => 0]);
    Illuminate\Support\Facades\Artisan::call('splitter:tick');
    is('one whose part lives stays for the owner, and nobody asks every minute', [1, 1, false], [Family::query()->count(), Part::query()->count(), TickCommand::waits()]);
} finally {
    DB::rollBack();
    $there || $index->down();
}
done();
