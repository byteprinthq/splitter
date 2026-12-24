<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Databases\DeploysServerDatabases;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;

final readonly class Databases implements DeploysServerDatabases
{
    use Fresh;

    public function __construct(private DeploysServerDatabases $inner) {}

    public function deploy(Server $server, array $input): Database
    {
        return $this->fresh($server, fn (): Database => $this->inner->deploy($server, $input));
    }
}
