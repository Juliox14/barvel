<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['membership_id', 'role'])]
class MembershipRole extends Model
{
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
