<?php

namespace App\Http\Controllers\Next;

use App\Selling\SalesOrderList;

/** The sales order list in its own design (Aga, 2027-01-02). */
final class SalesOrderListController extends DesignedListController
{
    protected const DOC_TYPE = 'sales_order';

    protected const PAGE = 'Documents/SalesOrders';

    protected const LIST = SalesOrderList::class;
}
