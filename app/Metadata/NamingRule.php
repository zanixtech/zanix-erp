<?php

namespace App\Metadata;

/** How a document gets its name/number (ERPNext "autoname"). */
enum NamingRule: string
{
    /** No document number; records are identified by id and title field (e.g. Company). */
    case None = 'none';

    /** Number from the company's naming series, e.g. INV-2026-0001 (spec §4.2). */
    case Series = 'series';

    /** Typed by the user, or from a naming series when the company chooses one (e.g. item code, spec §6.2). */
    case ManualOrSeries = 'manual_or_series';
}
