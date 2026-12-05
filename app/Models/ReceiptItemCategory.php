<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Vlastná kategória položiek používateľa — navrhnutá modelom pri čítaní bločku. */
class ReceiptItemCategory extends Model
{
    protected $fillable = ['user_id', 'key', 'name'];
}
