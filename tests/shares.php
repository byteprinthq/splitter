<?php

// The arithmetic alone, with thousands of made-up families. Needs nothing: php tests/shares.php
declare(strict_types=1);

require __DIR__.'/../php/Shares.php';

use Splitter\Shares;

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$no = function (callable $work): string {
    try {
        $work();
    } catch (DomainException $problem) {
        return $problem->getMessage();
    }

    return 'fits';
};
$of = fn (int $memory, int $cpu = 100, int $disk = 1000, int $databases = 0, int $backups = 0, int $ports = 1): array => array_combine(Shares::ALL, func_get_args() + [0, 100, 1000, 0, 0, 1]);

$is('the rest', $of(6144, 300, 6000, 2, 3, 3), Shares::main($of(8192, 400, 10000, 3, 3, 4), [$of(2048, 100, 4000, 1, 0, 1)]));
$is('all of the memory', 'memory', $no(fn () => Shares::main($of(8192, 400, 10000), [$of(8192)])));
$is('one too many', 'databases', $no(fn () => Shares::main($of(8192, 400, 10000, 1, 0, 2), [$of(1, databases: 2)])));
foreach (Shares::SIZES as $size) {
    $is("a part with 0 $size", $size, $no(fn () => Shares::main([...$of(0, 0, 0, 0, 0, 2)], [[...$of(1, 1, 1), $size => 0]])));
}
$is('no limit stays', 0, Shares::main($of(0, 400, 10000, 0, 0, 2), [$of(4096)])['memory']);
$is('every count can be 0', $of(1, 1, 1, 0, 0, 0), Shares::main($of(2, 101, 1001, 0, 0, 1), [$of(1)]));

$is('smaller: the main server gives first', [$of(2048)], Shares::fit($of(4096, 200, 2000, 0, 0, 2), [$of(2048)], $of(512, 25, 100), [$of(512, 25, 100)]));
$is('smaller: then the parts, in proportion', [2299, 1405], array_column(Shares::fit($of(4217, 400, 9000, 0, 0, 3), [$of(4096), $of(2304)], $of(512, 25, 100), [$of(512, 25, 100), $of(512, 25, 100)]), 'memory'));
$is('smaller than the least of all', 'fits', $no(fn () => Shares::fit($of(3, 3, 3, 0, 0, 3), [$of(4096), $of(2048)], $of(512, 25, 100), [$of(512, 25, 100), $of(512, 25, 100)])));
$is('smaller than there are servers', 'memory', $no(fn () => Shares::fit($of(2, 3, 3, 0, 0, 3), [$of(4096), $of(2048)], $of(512, 25, 100), [$of(512, 25, 100), $of(512, 25, 100)])));

$is('swap: none', ['main' => 0, 'parts' => [0]], Shares::swap(0, 8192, [2048]));
$is('swap: no limit', ['main' => -1, 'parts' => [0, 0]], Shares::swap(-1, 8192, [2048, 1]));
$is('swap: like memory', ['main' => 768, 'parts' => [256]], Shares::swap(1024, 8192, [2048]));
$is('swap: memory without a limit', ['main' => 342, 'parts' => [341, 341]], Shares::swap(1024, 0, [2048, 1]));

mt_srand((int) ($argv[1] ?? 1));
for ($n = 0; $n < 20000; $n++) {
    $count = mt_rand(1, 6);
    $size = fn (): int => mt_rand(0, 9) ? mt_rand(1, 10 ** mt_rand(1, 6)) : 0;
    $whole = $of($size(), $size(), $size(), mt_rand(0, 9), mt_rand(0, 9), mt_rand(0, 12));
    $parts = array_map(fn (): array => $of(mt_rand(1, 9000), mt_rand(1, 500), mt_rand(1, 90000), mt_rand(0, 5), mt_rand(0, 5), mt_rand(1, 4)), range(1, $count));
    $least = array_map(fn (): array => ['memory' => mt_rand(1, 1000), 'cpu' => mt_rand(1, 100), 'disk' => mt_rand(1, 1000)], range(0, $count));
    try {
        $after = Shares::fit($whole, $parts, $least[0], array_slice($least, 1));
    } catch (DomainException $problem) {
        $what = $problem->getMessage();
        $is("run $n: refused only when it cannot fit", true, $whole[$what] < $count + (in_array($what, Shares::SIZES, true) ? 1 : 0));

        continue;
    }
    // main() throws when a sum is too big or somebody would get "no limit".
    $is("run $n fits", 'fits', $no(fn () => Shares::main($whole, $after)));
    foreach ($parts as $i => $part) {
        foreach (Shares::ALL as $what) {
            $is("run $n: nobody gets more", true, $after[$i][$what] <= $part[$what]);
        }
    }
    $swap = Shares::swap($total = mt_rand(1, 5000), $whole['memory'], array_column($after, 'memory'));
    $is("run $n: swap", $total, $swap['main'] + array_sum($swap['parts']));
    $is("run $n: swap below 0", true, min($swap['main'], ...$swap['parts']) >= 0);
}
echo $wrong ? "$wrong of $asked wrong\n" : "$asked right\n";
exit($wrong ? 1 : 0);
