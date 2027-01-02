<?php

namespace App\Http\Controllers\Next;

use App\Selling\QuotationList;

/** The quotation list in its own design (Aga, 2027-01-02). */
final class QuotationListController extends DesignedListController
{
    protected const DOC_TYPE = 'quotation';

    protected const PAGE = 'Documents/Quotations';

    protected const LIST = QuotationList::class;
}
