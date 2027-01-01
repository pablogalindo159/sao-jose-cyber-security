<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Evento extends Model
{
    public const TIPOS = [
        'link' => 'Link de internet',
        'desligou' => 'Desligou sem aviso', 'energia_desligou' => 'Desligado pelo nobreak', 'energia_cancelou' => 'Energia voltou a tempo', 'tela_azul' => 'Tela azul',
        'login_falha' => 'Senha errada', 'login_ok' => 'Acesso remoto', 'usuario_criado' => 'Usuário criado', 'admin_adicionado' => 'Novo administrador',
        'log_apagado' => 'Registro de segurança apagado', 'servico_instalado' => 'Serviço instalado', 'ameaca' => 'Ameaça encontrada', 'ransomware' => 'Sinal de ransomware', 'acesso_local' => 'Senha temporária gerada', 'ransomware_desligou' => 'Desligado para parar a criptografia', 'wazuh' => 'Wazuh', 'varredura' => 'Varredura de portas', 'bloqueio' => 'Bloqueio do firewall', 'config_alterada' => 'Configuração alterada', 'programa_novo' => 'Programa instalado', 'programa_removido' => 'Programa removido', 'hardware' => 'Peça alterada', 'dispositivo_novo' => 'Dispositivo novo na rede',
    ];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['ocorrido_em' => 'datetime'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function maquina(): BelongsTo
    {
        return $this->belongsTo(Maquina::class);
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }
}
