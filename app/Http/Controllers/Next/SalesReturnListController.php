<?php

namespace App\Http\Controllers\Next;

use App\Selling\SalesReturnList;

/** The sales return list in its own design (Aga, 2027-01-02). */
final class SalesReturnListController extends DesignedListController
{
    protected const DOC_TYPE = 'sales_return';

    protected const PAGE = 'Documents/SalesReturns';

    protected const LIST = SalesReturnList::class;
}
