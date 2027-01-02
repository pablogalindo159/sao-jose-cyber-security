<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Link só de leitura do painel de TV. A chave aparece uma vez; aqui fica só o resumo dela. */
class Tv extends Model
{
    // Sem letras e números que se confundem: dá para digitar no controle da TV.
    private const LETRAS = 'abcdefghjkmnpqrstuvwxyz23456789';

    protected $guarded = ['id'];

    protected $hidden = ['chave_hash'];

    protected $casts = ['visto_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public static function resumo(string $chave): string
    {
        return hash_hmac('sha256', $chave, (string) config('app.key'));
    }

    public static function novaChave(): string
    {
        $s = '';
        for ($i = 0; $i < 12; $i++) {
            $s .= self::LETRAS[random_int(0, strlen(self::LETRAS) - 1)];
        }

        return $s;
    }

    public function mostra(): string
    {
        return $this->unidade ? $this->cliente->nome.' / '.$this->unidade->nome : ($this->cliente?->nome ?? 'Todos os clientes');
    }
}
