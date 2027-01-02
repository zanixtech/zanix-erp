<?php

namespace App\Http\Controllers\Next;

use App\Selling\DeliveryNoteList;

/** The delivery note list in its own design (Aga, 2027-01-02). */
final class DeliveryNoteListController extends DesignedListController
{
    protected const DOC_TYPE = 'delivery_note';

    protected const PAGE = 'Documents/DeliveryNotes';

    protected const LIST = DeliveryNoteList::class;
}
