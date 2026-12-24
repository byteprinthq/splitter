<?php

declare(strict_types=1);

namespace Splitter;

use DomainException;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

/** Looks at the servers as they really are, beside what the book says. */
final readonly class Check
{
    public function __construct(private Book $book) {}

    /**
     * What is wrong with a family: a word, and for sums which thing.
     *
     * @return list<array{word: string, what?: string, name?: string}>
     */
    public function problems(Family $family): array
    {
        $main = $family->server;
        if (! $main) {
            return [['word' => 'main_gone']];
        }
        $problems = $family->ending_at === null ? [] : [['word' => 'ending']];
        $servers = [$main];
        foreach ($family->parts as $part) {
            if ($part->server) {
                $servers[] = $part->server;
            } else {
                $problems[] = ['word' => 'part_gone', 'name' => $part->name];
            }
        }
        $whole = $family->whole();
        foreach (Shares::ALL as $what) {
            $has = array_map(fn (Server $one): int => self::has($one, $what), $servers);
            $size = in_array($what, Shares::SIZES, true);
            if ($size && in_array(0, $whole[$what] === 0 ? array_slice($has, 1) : $has, true)) {
                $problems[] = ['word' => 'unlimited', 'what' => $what];
            } elseif (! ($size && $whole[$what] === 0) && array_sum($has) > $whole[$what]) {
                $problems[] = ['word' => 'over', 'what' => $what];
            }
        }
        try {
            $target = $this->book->targets($family, $main);
        } catch (DomainException $problem) {
            return [...$problems, ['word' => 'book', 'what' => $problem->getMessage()]];
        }
        $lines = [[$main, $target['main']], ...$family->parts->filter(fn (Part $part): bool => $part->server !== null)->map(fn (Part $part): array => [$part->server, $target['parts'][$part->id]])->all()];
        foreach ($lines as [$server, $wanted]) {
            if (array_filter($wanted, fn (mixed $value, string $key): bool => $server->getAttribute($key) !== $value, ARRAY_FILTER_USE_BOTH) !== []) {
                $problems[] = ['word' => 'differs', 'name' => $server->name];
            }
            if ($server->owner_id !== $main->owner_id) {
                $problems[] = ['word' => 'owner', 'name' => $server->name];
            }
            if ($main->isSuspended() && ! $server->isSuspended()) {
                $problems[] = ['word' => 'free', 'name' => $server->name];
            }
        }
        if ($family->unsettled_at?->lt(now()->subMinutes(5))) {
            $problems[] = ['word' => 'unsettled'];
        }

        return $problems;
    }

    public static function has(Server $server, string $what): int
    {
        return (int) match ($what) {
            'databases' => $server->database_limit,
            'backups' => $server->backup_limit,
            'ports' => $server->allocation_limit,
            default => $server->getAttribute($what),
        };
    }

    /** The servers get what the book says. */
    public function restore(Family $family): void
    {
        $family = $this->book->reload($family);
        try {
            Shares::main($family->whole(), $family->shares());
        } catch (DomainException) {
            throw new Refused('book');
        }
        $this->stay($family);
        $this->book->open($family);
        $this->book->settle($family);
    }

    /** The book gets what the servers have; that is the whole from now on. */
    public function adopt(Family $family): void
    {
        $family = $this->book->reload($family);
        $shares = $this->adopted($family);
        DB::transaction(function () use ($family, $shares): void {
            $family->parts()->whereNotIn('id', array_keys($shares))->delete();
            $family->setRelation('parts', $family->parts->filter(fn (Part $part): bool => isset($shares[$part->id]))->values());
            $this->stay($family);
            $this->book->write($family, $shares);
        });
        $this->book->settle($family);
    }

    /** A main server that could not be deleted stays after all, with the parts it still has. */
    private function stay(Family $family): void
    {
        if ($family->ending_at !== null) {
            $family->parts()->update(['ending_at' => null]);
            $family->ending_at = null;
        }
        $family->save();
    }

    /**
     * What each way to repair would change, before anybody decides. "seen" is sent back with the decision, so that what was read is what is done.
     *
     * @return array{seen: string, ways: array<string, array{rows?: list<array{name: string|null, what: string, before: int, after: int}>, error?: string}>}
     */
    public function plan(Family $family): array
    {
        $family = $this->book->reload($family);
        $servers = array_values(array_filter([$family->server, ...$family->parts->pluck('server')->all()]));
        $has = [];
        foreach (Shares::ALL as $what) {
            $each = array_map(fn (Server $one): int => self::has($one, $what), $servers);
            $has[$what] = in_array($what, Shares::SIZES, true) && in_array(0, $each, true) ? 0 : array_sum($each);
        }
        $given = $family->whole();
        $whole = fn (array $after): array => array_values(array_map(fn (string $what): array => ['name' => null, 'what' => $what, 'before' => $given[$what], 'after' => $after[$what]],
            array_filter(Shares::ALL, fn (string $what): bool => in_array($what, Shares::SIZES, true) || $given[$what] + $after[$what] > 0)));
        $ways = ['forget' => ['rows' => $whole($has)]];
        if ($family->server) {
            $ways['book'] = $this->tried(fn (): array => $this->differences($family, $family->server));
            $ways['servers'] = $this->tried(function () use ($family, $whole): array {
                $next = $this->book->reload($family);
                $shares = $this->adopted($next);
                $next->setRelation('parts', $next->parts->filter(fn (Part $part): bool => isset($shares[$part->id]))->each(fn (Part $part) => $part->fill($shares[$part->id]))->values());

                return $whole($next->whole());
            });
        }

        return ['seen' => sha1((string) json_encode([$ways, $family->version, array_map(fn (Server $one): int => $one->id, $servers)])), 'ways' => $ways];
    }

    /**
     * @param  callable(): list<array{name: string|null, what: string, before: int, after: int}>  $rows
     * @return array{rows?: list<array{name: string|null, what: string, before: int, after: int}>, error?: string}
     */
    private function tried(callable $rows): array
    {
        try {
            return ['rows' => $rows()];
        } catch (Refused $no) {
            return ['error' => $no->getMessage()];
        }
    }

    /** @return list<array{name: string|null, what: string, before: int, after: int}> */
    private function differences(Family $family, Server $main): array
    {
        try {
            $left = Shares::main($family->whole(), $family->shares());
        } catch (DomainException) {
            throw new Refused('book');
        }
        $rows = [];
        foreach ([[$main, $left], ...$family->parts->map(fn (Part $part): array => [$part->server, $part->shares()])->all()] as [$server, $wanted]) {
            foreach ($server ? Shares::ALL : [] as $what) {
                if (self::has($server, $what) !== $wanted[$what]) {
                    $rows[] = ['name' => $server->name, 'what' => $what, 'before' => self::has($server, $what), 'after' => $wanted[$what]];
                }
            }
        }

        return $rows;
    }

    /**
     * Fills in the whole as the servers have it now, and says what each part has. Nothing is saved.
     *
     * @return array<int, array<string, int>>
     */
    private function adopted(Family $family): array
    {
        $main = $family->server ?? throw new Refused('main_gone');
        $shares = [];
        foreach ($family->parts as $part) {
            if (! $part->server) {
                continue;
            }
            foreach (Shares::ALL as $what) {
                $shares[$part->id][$what] = max(self::has($part->server, $what), in_array($what, ['databases', 'backups'], true) ? 0 : 1);
            }
            foreach (Shares::SIZES as $what) {
                if (self::has($part->server, $what) === 0) {
                    throw new Refused('unlimited', ['what' => Refused::thing($what)]);
                }
            }
        }
        $sum = fn (string $what): int => array_sum(array_column($shares, $what));
        $top = $family->parts->filter(fn (Part $part): bool => $part->server !== null && $part->port_on_top)->count();
        foreach (Shares::SIZES as $what) {
            $family->setAttribute($what, self::has($main, $what) === 0 ? 0 : self::has($main, $what) + $sum($what));
        }
        $family->fill([
            'databases' => $main->database_limit === null ? null : self::has($main, 'databases') + $sum('databases'),
            'backups' => self::has($main, 'backups') + $sum('backups'),
            'ports' => $main->allocation_limit === null ? null : self::has($main, 'ports') + $sum('ports') - $top,
            'swap' => $main->swap <= 0 ? $main->swap : $main->swap + (int) $family->parts->sum(fn (Part $part): int => max(0, (int) $part->server?->swap)),
        ]);

        return $shares;
    }
}
