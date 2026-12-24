<?php

declare(strict_types=1);

namespace Splitter;

use Pterodactyl\Exceptions\DisplayException;

/** A "no" with a reason, in the language of whoever asked. */
final class Refused extends DisplayException
{
    /** @param array<string, string|int> $names */
    public function __construct(public readonly string $word, array $names = [])
    {
        parent::__construct((string) trans("ext-splitter::ui.no.$word", $names, request()->user()?->language));
    }

    /** The name of memory, disk and so on in a sentence. */
    public static function thing(string $what): string
    {
        return (string) trans("ext-splitter::ui.$what", [], request()->user()?->language);
    }
}
