<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A place plan money can go to (platform-wide, managed by the super admin). */
class PaymentPlace extends Model
{
    protected $fillable = ['name', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BillingPayment::class, 'place_id')->withoutGlobalScope('company');
    }
}
