<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public const PAPEIS = ['admin' => 'Administrador', 'tecnico' => 'Técnico', 'visualizador' => 'Somente leitura'];

    protected $fillable = ['name', 'email', 'password', 'papel', 'ativo', 'trocar_senha', 'whatsapp'];

    protected $hidden = ['password', 'remember_token', 'totp_segredo', 'codigos_recuperacao'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'ativo' => 'boolean',
            'trocar_senha' => 'boolean',
            'totp_segredo' => 'encrypted',
            'totp_confirmado_em' => 'datetime',
            'codigos_recuperacao' => 'array',
        ];
    }
}
