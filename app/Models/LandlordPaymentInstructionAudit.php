<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LandlordPaymentInstructionAudit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'property_id', 'method', 'action', 'changed_by', 'snapshot',
    ];

    protected $casts = [
        'snapshot' => 'array',
    ];
}
