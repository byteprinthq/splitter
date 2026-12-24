<?php

declare(strict_types=1);

namespace Splitter;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;

/**
 * @property int $id
 * @property int $family_id
 * @property int|null $server_id empty while it is being made
 * @property string $made_with
 * @property string $name
 * @property int $memory
 * @property int $cpu
 * @property int $disk
 * @property int $databases
 * @property int $backups
 * @property int $ports
 * @property bool $port_on_top
 * @property array<int, list<string>>|null $people who got in because he may use the main server, with the rights he got
 * @property CarbonImmutable|null $ending_at somebody confirmed that it goes
 * @property bool $held suspended because the main server is
 * @property CarbonImmutable|null $changed_at
 * @property-read Server|null $server
 * @property-read Family $family
 */
final class Part extends Model
{
    protected $table = 'splitter_parts';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['family_id' => 'integer', 'server_id' => 'integer', 'port_on_top' => 'boolean', 'held' => 'boolean', 'people' => 'array', 'ending_at' => 'immutable_datetime', 'changed_at' => 'immutable_datetime', ...array_fill_keys(Shares::ALL, 'integer')];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Family, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /** @return array<string, int> */
    public function shares(): array
    {
        return array_map(fn (string $what): int => (int) $this->getAttribute($what), array_combine(Shares::ALL, Shares::ALL));
    }
}
