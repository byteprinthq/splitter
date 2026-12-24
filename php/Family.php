<?php

declare(strict_types=1);

namespace Splitter;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Pterodactyl\Models\Server;

/**
 * A server that was split, with what the whole was given.
 *
 * @property int $id
 * @property int $server_id
 * @property string $name
 * @property int $memory
 * @property int $cpu
 * @property int $disk
 * @property int $swap
 * @property int|null $databases
 * @property int $backups
 * @property int|null $ports
 * @property int $version
 * @property CarbonImmutable|null $ending_at the main server is being deleted, with every part that is marked as well
 * @property bool $ending_force
 * @property CarbonImmutable|null $unsettled_at
 * @property CarbonImmutable|null $changed_at
 * @property-read Collection<int, Part> $parts
 * @property-read Server|null $server
 */
final class Family extends Model
{
    protected $table = 'splitter_families';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['server_id' => 'integer', 'memory' => 'integer', 'cpu' => 'integer', 'disk' => 'integer', 'swap' => 'integer', 'databases' => 'integer', 'backups' => 'integer',
            'ports' => 'integer', 'version' => 'integer', 'ending_at' => 'immutable_datetime', 'ending_force' => 'boolean', 'unsettled_at' => 'immutable_datetime', 'changed_at' => 'immutable_datetime'];
    }

    /** @return HasMany<Part, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(Part::class)->orderBy('id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** What a server has now, as the whole it would be. */
    public static function of(Server $server): self
    {
        return new self(['server_id' => $server->id, 'name' => $server->name, 'memory' => $server->memory, 'cpu' => $server->cpu, 'disk' => $server->disk, 'swap' => $server->swap,
            'databases' => $server->database_limit, 'backups' => $server->backup_limit, 'ports' => $server->allocation_limit, 'version' => 0]);
    }

    /**
     * What there is to share. First ports the owner gives on top count as well.
     * A number of databases or ports the owner left empty is not 0: there is none to share, but the parts keep what they have.
     *
     * @return array<string, int>
     */
    public function whole(): array
    {
        return ['memory' => $this->memory, 'cpu' => $this->cpu, 'disk' => $this->disk, 'databases' => $this->databases ?? (int) $this->parts->sum('databases'), 'backups' => $this->backups,
            'ports' => $this->ports === null ? (int) $this->parts->sum('ports') : $this->ports + $this->parts->where('port_on_top', true)->count()];
    }

    /** @return list<array<string, int>> */
    public function shares(): array
    {
        return $this->parts->map(fn (Part $part): array => $part->shares())->values()->all();
    }
}
