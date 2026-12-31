<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Auditoria extends Model
{
    public $timestamps = false;

    protected $table = 'auditoria';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['detalhes' => 'array', 'criado_em' => 'datetime'];
    }

    public static function registrar(string $acao, ?string $alvo = null, array $detalhes = [], ?string $autor = null): void
    {
        $u = auth()->user();
        self::create([
            'user_id' => $u?->id,
            'autor' => mb_substr($autor ?? $u?->name ?? 'Sistema', 0, 150),
            'acao' => $acao,
            'alvo' => $alvo === null ? null : mb_substr($alvo, 0, 200),
            'detalhes' => $detalhes ?: null,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
            'criado_em' => now(),
        ]);
    }
}
