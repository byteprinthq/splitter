<?php

declare(strict_types=1);

namespace Splitter;

use Illuminate\Database\Eloquent\Model;

/**
 * What the owner said about one egg.
 *
 * @property int $egg_id
 * @property bool $chosen
 * @property int|null $memory
 * @property int|null $cpu
 * @property int|null $disk
 */
final class Egg extends Model
{
    protected $table = 'splitter_eggs';

    protected $primaryKey = 'egg_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['egg_id' => 'integer', 'chosen' => 'boolean', 'memory' => 'integer', 'cpu' => 'integer', 'disk' => 'integer'];
    }
}
