<?php

declare(strict_types=1);

namespace Splitter\Wrap;

use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;

final class Backups implements InitiatesBackups
{
    use Fresh;

    public function __construct(private readonly InitiatesBackups $inner) {}

    public function setIsLocked(bool $isLocked): self
    {
        $this->inner->setIsLocked($isLocked);

        return $this;
    }

    public function setIgnoredFiles(?array $ignored): self
    {
        $this->inner->setIgnoredFiles($ignored);

        return $this;
    }

    public function initiate(Server $server, ?string $name = null, bool $override = false): Backup
    {
        return $this->fresh($server, fn (): Backup => $this->inner->initiate($server, $name, $override));
    }
}
