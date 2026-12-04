<?php

namespace App\Services\Receipts;

use App\Models\Receipt;
use RuntimeException;

/** Ten istý doklad (UID z eKasy) je už priložený k inej transakcii. */
class DuplicateReceiptException extends RuntimeException
{
    public function __construct(public Receipt $existing)
    {
        parent::__construct('Tento bloček je už priložený k inej transakcii.');
    }
}
