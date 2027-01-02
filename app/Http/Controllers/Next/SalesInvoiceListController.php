<?php

namespace App\Http\Controllers\Next;

use App\Selling\SalesInvoiceList;

/** The sales invoice list in its own design (Aga, 2027-01-02). */
final class SalesInvoiceListController extends DesignedListController
{
    protected const DOC_TYPE = 'sales_invoice';

    protected const PAGE = 'Documents/SalesInvoices';

    protected const LIST = SalesInvoiceList::class;
}
