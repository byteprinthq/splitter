<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Servers\TogglesServerSuspension;
use Pterodactyl\Models\Server;
use Splitter\Book;
use Splitter\Inside;
use Splitter\Lock;
use Splitter\Part;
use Splitter\Refused;

/** Parts are suspended and freed together with their main server. */
final readonly class Suspend implements TogglesServerSuspension
{
    public function __construct(private TogglesServerSuspension $inner, private Inside $inside, private Lock $lock, private Book $book) {}

    public function toggle(Server $server, string $action = self::ACTION_SUSPEND): void
    {
        if ($this->inside->active()) {
            $this->inner->toggle($server, $action);

            return;
        }
        $this->lock->hold(Book::root($server), function () use ($server, $action): void {
            $server->setRawAttributes(Server::query()->findOrFail($server->id)->getAttributes(), true);
            if ($part = Part::query()->with('family.server')->where('server_id', $server->id)->first()) {
                if ($action === self::ACTION_UNSUSPEND && $part->family->server?->isSuspended()) {
                    throw new Refused('main_suspended', ['name' => $part->family->server->name]);
                }
                $this->inner->toggle($server, $action);
                // Suspended on its own from now on: it stays so when the main server is freed.
                $part->forceFill(['held' => false])->save();

                return;
            }
            $this->inner->toggle($server, $action);
            if ($family = Book::family($server->id)) {
                $this->book->open($family);
                $this->book->tidy($family);
            }
        });
    }
}
