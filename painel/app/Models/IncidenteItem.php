<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidenteItem extends Model
{
    protected $table = 'incidente_itens';

    protected $guarded = ['id'];

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function incidente(): BelongsTo
    {
        return $this->belongsTo(Incidente::class);
    }
}
