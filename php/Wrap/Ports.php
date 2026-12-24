<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Allocations\AssignsAllocations;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;

final readonly class Ports implements AssignsAllocations
{
    use Fresh;

    public function __construct(private AssignsAllocations $inner) {}

    public function assign(Server $server): Allocation
    {
        return $this->fresh($server, fn (): Allocation => $this->inner->assign($server));
    }
}
