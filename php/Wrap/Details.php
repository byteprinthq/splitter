<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Servers\UpdatesServerDetails;
use Pterodactyl\Models\Server;
use Splitter\Book;
use Splitter\Inside;
use Splitter\Lock;
use Splitter\Part;
use Splitter\Refused;

/** Parts belong to whom their main server belongs. */
final readonly class Details implements UpdatesServerDetails
{
    public function __construct(private UpdatesServerDetails $inner, private Inside $inside, private Lock $lock, private Book $book) {}

    public function update(Server $server, array $input): Server
    {
        if ($this->inside->active() || (int) ($input['owner_id'] ?? $server->owner_id) === $server->owner_id) {
            return $this->inner->update($server, $input);
        }

        return $this->lock->hold(Book::root($server), function () use ($server, $input): Server {
            if ($part = Part::query()->with('family')->where('server_id', $server->id)->first()) {
                throw new Refused('owner', ['name' => $part->family->name]);
            }
            $done = $this->inner->update($server, $input);
            if ($family = Book::family($server->id)) {
                $this->book->open($family);
                $this->book->tidy($family);
            }

            return $done;
        });
    }
}
