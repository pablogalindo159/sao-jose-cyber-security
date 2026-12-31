<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RackPorta extends Model
{
    public const SITUACOES = ['uso' => 'Em uso', 'livre' => 'Livre', 'defeito' => 'Defeito', 'uplink' => 'Uplink'];

    public $timestamps = false;

    protected $guarded = ['id'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(RackItem::class, 'item_id');
    }
}
