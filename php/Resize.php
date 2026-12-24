<?php

declare(strict_types=1);

namespace Splitter;

use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Somebody else changes the size of a server that belongs to a family: an administrator, or a billing program.
 *
 * On the administrator's page the number stands beside the server, so it means this server: the main server gets it and the whole changes with it.
 * A billing program knows nothing of parts and sends what was bought, so its number means the whole. From anybody else a number that is what the
 * server has anyway changes nothing, and any other means the whole: that way the servers never get more than somebody gave.
 */
final class Resize
{
    public const string SERVER = 'server';

    public const string WHOLE = 'whole';

    public const string UNKNOWN = 'unknown';

    private const array FIELDS = ['memory' => 'memory', 'cpu' => 'cpu', 'disk' => 'disk', 'databases' => 'database_limit', 'backups' => 'backup_limit', 'ports' => 'allocation_limit'];

    public function __construct(private readonly Book $book, private readonly Inside $inside) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  Closure(Server, array<string, mixed>): Server  $inner
     */
    public function main(Family $family, Server $server, array $input, string $means, Closure $inner): Server
    {
        $input = $this->numbers($input) ?? throw new Refused('number');
        $this->alive($family);
        $before = $family->only(['memory', 'cpu', 'disk', 'swap', 'databases', 'backups', 'ports']);
        $sharesBefore = $family->parts->mapWithKeys(fn (Part $part): array => [$part->id => $part->shares()])->all();
        $parts = $family->shares();
        $on_top = $family->parts->where('port_on_top', true)->count();
        $had = $this->had($family);

        foreach (self::FIELDS as $what => $field) {
            $size = in_array($what, Shares::SIZES, true);
            if ($size && ! array_key_exists($field, $input)) {
                continue;
            }
            // The panel empties a limit that is left out.
            $value = $input[$field] ?? null;
            if ($means === self::UNKNOWN && $value === $server->getAttribute($field)) {
                continue;
            }
            $all = array_sum(array_column($parts, $what)) - ($what === 'ports' ? $on_top : 0);
            $family->setAttribute($what, match (true) {
                $means !== self::SERVER, $size && $value === 0, $value === null && $what !== 'backups' => $what === 'backups' ? (int) $value : $value,
                default => (int) $value + $all,
            });
        }
        if (array_key_exists('swap', $input) && ! ($means !== self::WHOLE && $input['swap'] === $server->swap)) {
            $has = $means === self::SERVER && $input['swap'] > 0 && $family->memory > 0 ? $family->memory - array_sum(array_column($parts, 'memory')) : 0;
            $family->swap = $has > 0 ? (int) ceil($input['swap'] * $family->memory / $has) : $input['swap'];
        }

        // The owner may give less than is in use: nothing is deleted for it. Who has something to spare gives first.
        $least = Rules::least([$server->egg_id, ...$family->parts->map(fn (Part $part): int => $part->server->egg_id ?? $server->egg_id)->all()]);
        $needs = fn (?Server $one): array => [...$least[$one->egg_id ?? $server->egg_id], ...($one ? Book::used($one) : [])];
        // What the main server did not have before is not taken from the parts for it.
        $keeps = $needs($server);
        foreach ($had as $what => $value) {
            $keeps[$what] = min($keeps[$what], $value);
        }
        // Nor is there anything to share where the owner gave no number: each part keeps what it has.
        foreach (['databases', 'ports'] as $what) {
            if ($family->getAttribute($what) === null) {
                $keeps[$what] = 0;
            }
        }
        try {
            $after = Shares::fit($family->whole(), $parts, $keeps, $family->parts->map(fn (Part $part): array => $needs($part->server))->values()->all());
        } catch (DomainException $problem) {
            throw new Refused('too_small', ['what' => Refused::thing($problem->getMessage()), 'count' => count($parts) + 1]);
        }
        DB::transaction(function () use ($family, $after): void {
            $family->save();
            $this->book->write($family, array_combine($family->parts->modelKeys(), $after));
        });

        try {
            // First what is taken away, then the rest of what was asked, then what is given.
            $family = $this->book->reload($family);
            $this->book->takeAway($family, $server);
            // IO, threads and the rest go through as they were asked for.
            $sizes = array_diff_key($this->book->targets($family, $server)['main'], ['io' => 0, 'threads' => 0, 'oom_disabled' => 0]);
            $done = $this->inside->run(fn (): Server => $inner($server, [...$input, ...$sizes]));
        } catch (Throwable $trouble) {
            // The panel refused it: everything as before.
            $family = $this->book->reload($family);
            DB::transaction(function () use ($family, $before, $sharesBefore): void {
                $family->fill($before)->save();
                $this->book->write($family, $sharesBefore);
            });
            $this->book->tidy($family);
            throw $trouble;
        }
        $this->book->tidy($family);

        return $done->refresh();
    }

    /**
     * A part changed by somebody else takes from the main server or gives to it; the whole stays.
     *
     * @param  array<string, mixed>  $input
     * @param  Closure(Server, array<string, mixed>): Server  $inner
     */
    public function part(Part $part, Server $server, array $input, Closure $inner): Server
    {
        $family = $this->book->reload($part->family);
        $this->alive($family);
        $input = $this->numbers($input) ?? throw new Refused('number');
        $shares = $part->shares();
        foreach (self::FIELDS as $what => $field) {
            $size = in_array($what, Shares::SIZES, true);
            if ($size && ! array_key_exists($field, $input)) {
                continue;
            }
            $shares[$what] = (int) ($input[$field] ?? 0);
            if ($size && $shares[$what] === 0) {
                throw new Refused('unlimited', ['what' => Refused::thing($what)]);
            }
        }
        $shares['ports'] = max(1, $shares['ports']);
        if ($shares !== $part->shares()) {
            $this->book->write($family, [$part->id => $shares]);
            $this->book->settle($family);
        }
        // What is left of the request: other ports, for example. Sizes come from the book, the rest from the main server.
        $family = $this->book->reload($family);
        $main = Server::query()->find($family->server_id);
        $target = $main ? $this->book->targets($family, $main)['parts'][$part->id] : [];

        return $this->inside->run(fn (): Server => $inner($server->refresh(), [...$input, ...$target]));
    }

    private function alive(Family $family): void
    {
        if ($family->ending_at !== null) {
            throw new Refused('ending');
        }
    }

    /**
     * What the main server has so far, without what has no limit.
     *
     * @return array<string, int>
     */
    private function had(Family $family): array
    {
        try {
            $main = Shares::main($family->whole(), $family->shares());
        } catch (DomainException) {
            return [];
        }

        return array_filter($main, fn (int $value, string $what): bool => $value > 0 || in_array($what, Shares::COUNTS, true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The numbers as numbers. Null when one is none, which the panel would refuse too.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    private function numbers(array $input): ?array
    {
        foreach ([...self::FIELDS, 'swap' => 'swap'] as $what => $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field] === '' ? null : $input[$field];
            if ($value === null) {
                if (in_array($what, [...Shares::SIZES, 'swap'], true)) {
                    return null;
                }
                $input[$field] = null;

                continue;
            }
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $what === 'swap' ? -1 : 0, 'max_range' => 2_000_000_000]]);
            if ($number === false || is_bool($value)) {
                return null;
            }
            $input[$field] = $number;
        }

        return $input;
    }
}
