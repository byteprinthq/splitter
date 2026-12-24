<?php

declare(strict_types=1);

namespace Splitter;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Throwable;

/** Finishes what was cut off in the middle, and what a part could not follow yet. */
final class TickCommand extends Command
{
    protected $signature = 'splitter:tick';

    protected $description = 'Finish changes of split servers that were interrupted';

    /** Asked by the scheduler before it starts anything: one query, no node. */
    public static function waits(): bool
    {
        try {
            return (bool) DB::selectOne('select exists(select 1 from splitter_parts where ending_at is not null) or exists(select 1 from splitter_families where unsettled_at is not null) as yes')->yes;
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    public function handle(Book $book, Lock $lock): int
    {
        foreach (Part::query()->whereNotNull('ending_at')->pluck('id') as $id) {
            try {
                $book->remove($id);
            } catch (Refused|DaemonConnectionException) {
            } catch (Throwable $trouble) {
                report($trouble);
            }
        }
        Family::query()->whereNotNull('unsettled_at')->orderBy('id')->each(function (Family $family) use ($book, $lock): void {
            try {
                // Somebody is at it right now: next time.
                $lock->hold($family->server_id, function () use ($family, $book): void {
                    if ($now = Family::query()->whereNotNull('unsettled_at')->find($family->id)) {
                        $book->settle($now);
                    }
                }, 0);
            } catch (Refused|DaemonConnectionException) {
                // A node that is away is asked again in a minute, without a line in the log each time.
            } catch (Throwable $trouble) {
                report($trouble);
            }
        });

        return self::SUCCESS;
    }
}
