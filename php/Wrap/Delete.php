<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Models\Server;
use Splitter\Book;
use Splitter\Inside;
use Splitter\Lock;
use Splitter\Part;

/** With a main server its parts go too. A part that goes gives back what it had. */
final class Delete implements DeletesServers
{
    private bool $force = false;

    public function __construct(private readonly DeletesServers $inner, private readonly Inside $inside, private readonly Lock $lock, private readonly Book $book) {}

    public function withForce(bool $bool = true): self
    {
        $this->force = $bool;
        $this->inner->withForce($bool);

        return $this;
    }

    public function delete(Server $server): void
    {
        if ($this->inside->active()) {
            $this->gone($server);

            return;
        }
        $this->lock->hold(Book::root($server), function () use ($server): void {
            $part = Part::query()->with('family')->where('server_id', $server->id)->first();
            $family = $part->family ?? Book::family($server->id);
            if (! $family) {
                $this->gone($server);

                return;
            }
            if (! $part) {
                $this->book->endAll($family, $server, $this->force);

                return;
            }
            $this->book->open($family);
            try {
                $this->inside->run(fn () => $this->gone($server));
            } finally {
                // A part gives back what it had.
                $this->book->tidy($family);
            }
        });
    }

    /**
     * The book forgets the server here and not only in the listener for deleted servers: a listener before ours that
     * answers false (which any code of the panel may do by accident) stops all that follow it.
     */
    private function gone(Server $server): void
    {
        $this->inner->delete($server);
        if (Server::query()->whereKey($server->id)->doesntExist()) {
            Book::forget($server->id);
        }
    }
}
