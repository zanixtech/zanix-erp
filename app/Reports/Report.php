<?php

namespace App\Reports;

use App\Models\User;
use Filament\Schemas\Components\Component;

/**
 * A fixed report (spec §5: all needed fixed reports per module). It declares
 * its filters as form components and returns a ReportResult; the generic
 * report page shows it on screen and exports it to CSV and PDF.
 */
abstract class Report
{
    /** URL key, for example "general-ledger". */
    abstract public static function key(): string;

    abstract public function label(): string;

    /** One sentence under the title saying what the report answers. */
    abstract public function description(): string;

    /** The doc type the user must be able to read to open the report. */
    public function docType(): string
    {
        return 'account';
    }

    /** @return list<Component> filter fields, with state keys matching run()'s $filters */
    abstract public function filters(User $user): array;

    /** @return array<string, mixed> */
    abstract public function defaults(User $user): array;

    /** @param  array<string, mixed>  $filters */
    abstract public function run(array $filters, User $user): ReportResult;

    /**
     * Everything, for CSV and PDF (the screen may show fewer rows).
     *
     * @param  array<string, mixed>  $filters
     */
    public function export(array $filters, User $user): ReportResult
    {
        return $this->run($filters, $user);
    }

    /** PDF orientation: P or L. */
    public function orientation(): string
    {
        return 'L';
    }
}
