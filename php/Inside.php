<?php

declare(strict_types=1);

namespace Splitter;

/** Remembers that the panel's actions are called by ourselves, so that our own wrappers let them through. */
final class Inside
{
    private int $depth = 0;

    /** The part whose server is being made at this moment. */
    public ?Part $making = null;

    public function active(): bool
    {
        return $this->depth > 0;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(callable $work, ?Part $making = null): mixed
    {
        $this->depth++;
        $before = $this->making;
        $this->making = $making;
        try {
            return $work();
        } finally {
            $this->depth--;
            $this->making = $before;
        }
    }
}
