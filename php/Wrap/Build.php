<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Servers\UpdatesServerBuild;
use Pterodactyl\Models\Server;
use Splitter\Book;
use Splitter\Inside;
use Splitter\Lock;
use Splitter\Part;
use Splitter\Resize;

/** A new size for a split server, from the administration, a billing program or another extension. */
final readonly class Build implements UpdatesServerBuild
{
    public function __construct(private UpdatesServerBuild $inner, private Inside $inside, private Lock $lock, private Resize $resize) {}

    public function update(Server $server, array $input): Server
    {
        if ($this->inside->active()) {
            return $this->inner->update($server, $input);
        }

        return $this->lock->hold(Book::root($server), function () use ($server, $input): Server {
            $server->setRawAttributes(Server::query()->findOrFail($server->id)->getAttributes(), true);
            if ($part = Part::query()->where('server_id', $server->id)->first()) {
                return $this->resize->part($part, $server, $input, $this->inner->update(...));
            }
            $family = Book::family($server->id);

            return $family ? $this->resize->main($family, $server, $input, $this->means(), $this->inner->update(...)) : $this->inner->update($server, $input);
        });
    }

    private function means(): string
    {
        return match (true) {
            request()->is('api/admin/servers/*') => Resize::SERVER,
            request()->is('api/application/servers/*') => Resize::WHOLE,
            default => Resize::UNKNOWN,
        };
    }
}
