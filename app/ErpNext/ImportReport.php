<?php

namespace App\ErpNext;

/** What an import brought over, what it left out and why (shown at the end of the command and kept with the import). */
class ImportReport
{
    /** @var array<string, int> */
    public array $counts = [];

    /** @var array<string, list<string>> */
    public array $skipped = [];

    public function count(string $what, int $n = 1): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + $n;
    }

    /** Something left out, with the reason: grouped so a thousand of the same say so once with the number. */
    public function skip(string $reason, string $record): void
    {
        $this->skipped[$reason][] = $record;
    }
}
