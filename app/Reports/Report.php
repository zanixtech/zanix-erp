<?php

namespace App\Reports;

use App\Forms\Input;
use App\Models\User;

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

    /** @return list<Input> filter fields, with state keys matching run()'s $filters */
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

    /** The sidebar module it is listed in (SidebarLayout::MODULES): Reports, unless it belongs with a module's documents. */
    public function module(): string
    {
        return 'reports';
    }

    /**
     * The filters to run with: what $given says (the address, or an API call),
     * otherwise the report's defaults. A filter emptied on purpose stays empty.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    public function values(array $given, User $user): array
    {
        $defaults = $this->defaults($user);
        $values = [];
        foreach ($this->filters($user) as $input) {
            $default = array_key_exists($input->name, $defaults) ? $defaults[$input->name]
                : ($input->default instanceof \Closure ? ($input->default)() : $input->default);
            $value = array_key_exists($input->name, $given) ? $given[$input->name] : $default;
            $values[$input->name] = match (true) {
                $input->type === Input::TOGGLE => filter_var($value, FILTER_VALIDATE_BOOL),
                $value === '' => null,
                default => $value,
            };
        }

        return $values;
    }

    /** PDF orientation: P or L. */
    public function orientation(): string
    {
        return 'L';
    }
}
