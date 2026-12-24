<?php

declare(strict_types=1);

namespace Splitter;

use Illuminate\Support\Facades\DB;

/**
 * One change at a time for a main server and everything that belongs to it.
 * The lock lives in the database connection: when the process dies in the middle, it is free again at once.
 */
final class Lock
{
    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function hold(int $server, callable $work, int $seconds = 10): mixed
    {
        // Names are shared by all databases of a database server, and are at most 64 characters long.
        $name = 'splitter-'.substr(sha1((string) DB::connection()->getDatabaseName()), 0, 12).'-'.$server;
        $got = DB::selectOne('select get_lock(?, ?) as got', [$name, $seconds], false);
        if ((int) ($got->got ?? 0) !== 1) {
            throw new Refused('busy');
        }
        try {
            return $work();
        } finally {
            DB::selectOne('select release_lock(?) as done', [$name], false);
        }
    }
}
