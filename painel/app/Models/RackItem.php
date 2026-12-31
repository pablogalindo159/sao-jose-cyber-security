<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RackItem extends Model
{
    public const TIPOS = ['switch' => 'Switch', 'patch' => 'Patch panel', 'roteador' => 'Roteador', 'firewall' => 'Firewall', 'servidor' => 'Servidor', 'dvr' => 'DVR / NVR', 'nobreak' => 'Nobreak', 'outro' => 'Outro'];

    protected $table = 'rack_itens';

    protected $guarded = ['id'];

    public function rack(): BelongsTo
    {
        return $this->belongsTo(Rack::class);
    }

    public function lista(): HasMany
    {
        return $this->hasMany(RackPorta::class, 'item_id')->orderBy('numero');
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function url(): string
    {
        return rtrim(config('app.url'), '/').'/q/'.$this->codigo;
    }
}
