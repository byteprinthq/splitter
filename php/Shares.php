<?php

declare(strict_types=1);

namespace Splitter;

use DomainException;

/**
 * The arithmetic, and nothing else. What the main server has is never stored: it is what the whole has left after its parts.
 *
 * Memory, processor and disk: 0 means "no limit" in the panel, so a part never gets it, and a main server with a limit never ends up at 0.
 * Databases, backups and ports: 0 means none.
 */
final class Shares
{
    public const array SIZES = ['memory', 'cpu', 'disk'];

    public const array COUNTS = ['databases', 'backups', 'ports'];

    public const array ALL = [...self::SIZES, ...self::COUNTS];

    /**
     * What is left for the main server.
     *
     * @param  array<string, int>  $whole
     * @param  list<array<string, int>>  $parts
     * @return array<string, int>
     */
    public static function main(array $whole, array $parts): array
    {
        $main = [];
        foreach (self::ALL as $what) {
            $size = in_array($what, self::SIZES, true);
            foreach ($parts as $part) {
                if ($part[$what] < ($size || $what === 'ports' ? 1 : 0)) {
                    throw new DomainException($what);
                }
            }
            if ($size && $whole[$what] === 0) {
                $main[$what] = 0;

                continue;
            }
            $main[$what] = $whole[$what] - array_sum(array_column($parts, $what));
            if ($main[$what] < ($size ? 1 : 0)) {
                throw new DomainException($what);
            }
        }

        return $main;
    }

    /**
     * The whole became smaller: the main server gives first, down to $least, then the parts in proportion to what they have above their least.
     * When not even the least fits, everybody can go down to 1.
     *
     * @param  array<string, int>  $whole
     * @param  list<array<string, int>>  $parts
     * @param  array<string, int>  $mainLeast
     * @param  list<array<string, int>>  $partsLeast
     * @return list<array<string, int>>
     */
    public static function fit(array $whole, array $parts, array $mainLeast, array $partsLeast): array
    {
        foreach (self::ALL as $what) {
            $size = in_array($what, self::SIZES, true);
            if ($parts === [] || ($size && $whole[$what] === 0)) {
                continue;
            }
            $floor = $size || $what === 'ports' ? 1 : 0;
            $has = array_column($parts, $what);
            $least = array_map(fn (int $have, array $wanted): int => max($floor, min($have, $wanted[$what] ?? $floor)), $has, $partsLeast);
            $keep = max($size ? 1 : 0, $mainLeast[$what] ?? 0);
            if ($whole[$what] - $keep < array_sum($least)) {
                $least = array_fill(0, count($parts), $floor);
                $keep = $size ? 1 : 0;
            }
            $room = $whole[$what] - $keep;
            if ($room < array_sum($least)) {
                throw new DomainException($what);
            }
            if (array_sum($has) <= $room) {
                continue;
            }
            $spare = $room - array_sum($least);
            $above = array_sum($has) - array_sum($least);
            foreach ($has as $n => $have) {
                $parts[$n][$what] = $least[$n] + intdiv($spare * ($have - $least[$n]), $above);
            }
        }

        return $parts;
    }

    /**
     * Swap follows memory. No limit (-1) stays with the main server: a part gets none rather than all of it.
     *
     * @param  list<int>  $memory  of the parts
     * @return array{main: int, parts: list<int>}
     */
    public static function swap(int $swap, int $wholeMemory, array $memory): array
    {
        if ($swap <= 0) {
            return ['main' => $swap, 'parts' => array_fill(0, count($memory), 0)];
        }
        $parts = array_map(fn (int $one): int => $wholeMemory === 0 ? intdiv($swap, count($memory) + 1) : intdiv($swap * $one, $wholeMemory), $memory);

        return ['main' => $swap - array_sum($parts), 'parts' => $parts];
    }
}
