<?php

// With Plans and without: docker cp . <panel>:/tmp/wire-splitter && docker exec <panel> php /tmp/wire-splitter/tests/plans.php
// On the first server of the panel, as its owner. No server is made: only refusals are asked for. The extension has to be installed (its tables).
declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Plans\Plans;
use Pterodactyl\Models\Server;
use Splitter\Allowed;
use Splitter\Family;
use Splitter\Rules;

require __DIR__.'/stand.php';

$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$at = "/api/client/servers/$server->uuid/extensions/splitter";
$make = fn () => ask($user, 'POST', "$at/parts", ['key' => (string) Str::uuid(), 'name' => 'wire test', 'egg' => $server->egg_id, 'shares' => ['memory' => 512, 'cpu' => 25, 'disk' => 1024, 'databases' => 0, 'backups' => 0, 'ports' => 1]]);

DB::beginTransaction();
try {
    $set = (int) Rules::get('most');
    $families = Family::query()->count();
    Plans::$open = false;
    Plans::$limits = ['parts' => 0];
    installed(false);
    is('without Plans: open', true, Allowed::open($server));
    is('without Plans: the number of the rules', $set, Rules::most($server));

    installed(true);
    Plans::$open = true;
    Plans::$limits = [];
    is('plan defaults change nothing', $set, Rules::most($server));
    Plans::$limits = ['parts' => 50];
    is('a plan cannot raise the rules', $set, Rules::most($server));
    Plans::$limits = ['parts' => 1];
    is('the lower number counts', 1, Rules::most($server));
    [$status, $page] = ask($user, 'GET', $at);
    is('the page knows', [200, 1], [$status, $page['most'] ?? null]);

    Plans::$limits = ['parts' => 0];
    is('none allowed: the page offers nothing', false, ask($user, 'GET', $at)[1]['allowed'] ?? null);
    [$status, $said] = $make();
    is('none allowed: refused with the number', true, $status >= 400 && str_contains(json_encode($said), 'most'));

    Plans::$limits = [];
    Plans::$open = false;
    // Splitter leaves the closing to the door of Plans itself: without the extension Plans there is none to try.
    if (is_dir('/app/extensions/plans')) {
        [$status] = $make();
        is('closed: refused', true, $status === 403 || $status === 409 || $status === 422);
    } else {
        echo "closed for this server: was not tried, Plans is not installed on this panel\n";
    }
    is('nothing was made', $families, Family::query()->count());
} finally {
    DB::rollBack();
}
done();
