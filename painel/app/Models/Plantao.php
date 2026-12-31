<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Plantao extends Model
{
    public $timestamps = false;

    protected $table = 'plantoes';

    protected $guarded = ['id'];

    protected $casts = ['inicio' => 'datetime', 'fim' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** WhatsApp de quem está de plantão agora. */
    public static function numeros(): array
    {
        return self::with('user')->where('inicio', '<=', now())->where('fim', '>', now())->get()
            ->filter(fn ($p) => $p->user?->ativo && $p->user->whatsapp)->pluck('user.whatsapp')->unique()->values()->all();
    }
}
