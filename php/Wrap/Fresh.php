<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Models\Server;
use Splitter\Book;
use Splitter\Lock;

/**
 * The panel compares "how many are there" with the limit it read at the start of the request. Somebody could give a database away and make one
 * in the same moment. So making one waits for its turn, and looks at the limit then.
 */
trait Fresh
{
    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function fresh(Server $server, callable $work): mixed
    {
        return app(Lock::class)->hold(Book::root($server), function () use ($server, $work): mixed {
            // What the caller changed on purpose stays: somebody who makes a backup before the old one goes asks with a limit raised by one.
            $meant = $server->getDirty();
            $now = Server::query()->findOrFail($server->id)->getAttributes();
            $server->setRawAttributes($now, true);
            $server->setRawAttributes(array_merge($now, $meant));

            return $work();
        });
    }
}
