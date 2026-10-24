<?php

namespace App\Audit;

/** What happened to a document (spec §4.5). */
enum Activity: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Submitted = 'submitted';
    case Cancelled = 'cancelled';
    case Amended = 'amended';     // on the new draft: "amended from INV-0001"
    case Deleted = 'deleted';
    case Printed = 'printed';
    case Emailed = 'emailed';
    case Attached = 'attached';
    case SentWhatsApp = 'sent_whatsapp';
    case AttachmentRemoved = 'attachment_removed';
}
