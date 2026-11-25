<?php

declare(strict_types=1);

namespace Tests\Support;

use craft\elements\Entry;

/** An entry under its own reference handle, standing in for a third-party element type. */
final class LinkTestEntry extends Entry
{
    public static function refHandle(): ?string
    {
        return 'tablemakerLinkTest';
    }
}
