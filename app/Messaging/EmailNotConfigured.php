<?php

namespace App\Messaging;

use RuntimeException;

/** Email can't be sent because the company hasn't set it up (spec §4.7: no automatic fallback). */
class EmailNotConfigured extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('Email isn\'t set up for this company, so nothing was sent. An administrator can set it up under Settings → Email.'));
    }
}
