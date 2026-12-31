<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CodigoAtivacao extends Model
{
    // Sem 0/O e 1/I/L, para não confundir ao ditar por telefone.
    private const LETRAS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected $table = 'codigos_ativacao';

    protected $fillable = ['cliente_id', 'unidade_id', 'criado_por', 'hash', 'final', 'limite_usos', 'expira_em', 'revogado_em'];

    protected function casts(): array
    {
        return ['expira_em' => 'datetime', 'revogado_em' => 'datetime'];
    }

    public static function gerarTexto(): string
    {
        $s = '';
        for ($i = 0; $i < 12; $i++) {
            $s .= self::LETRAS[random_int(0, strlen(self::LETRAS) - 1)];
        }

        return 'SJ-'.implode('-', str_split($s, 4));
    }

    public static function hashDe(string $codigo): string
    {
        return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($codigo)));
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function situacao(): string
    {
        return match (true) {
            $this->revogado_em !== null => 'Revogado',
            $this->usos >= $this->limite_usos => 'Usado',
            $this->expira_em->isPast() => 'Vencido',
            default => 'Válido',
        };
    }
}
