<?php

// A stand-in for Splitter\Zrzur that writes down who was told what; also in the second process of a test.
declare(strict_types=1);

namespace Splitter;

final class Zrzur
{
    public const string FILE = '/tmp/wire-splitter-told';

    public static function person(mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
    {
        file_put_contents(self::FILE, "$user->id $kind\n", FILE_APPEND);

        return true;
    }
}
