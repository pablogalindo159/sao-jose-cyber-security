<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnaliseConfig extends Model
{
    protected $table = 'analises_config';

    protected $guarded = ['id'];

    protected $casts = ['achados' => 'array', 'ia_em' => 'datetime'];

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }
}
