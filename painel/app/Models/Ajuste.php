<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Configurações feitas pelo painel. Tudo é gravado criptografado. */
class Ajuste extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'chave';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['valor' => 'encrypted'];

    public const PADRAO = [
        'wa_ativo' => '0', 'wa_url' => '', 'wa_instancia' => '', 'wa_chave' => '', 'wa_versao' => '2', 'wa_destinos' => '', 'wa_severidade' => 'alta',
        'mail_ativo' => '0', 'mail_host' => '', 'mail_porta' => '587', 'mail_usuario' => '', 'mail_senha' => '', 'mail_de' => '', 'mail_destinos' => '', 'mail_severidade' => 'media',
        'sla_critica' => '4', 'sla_alta' => '8', 'sla_media' => '24', 'sla_baixa' => '72',
        'esc_minutos' => '30', 'esc_destinos' => '', 'pulso_url' => '', 'ia_auto' => '0', 'ia_limite' => '20',
        'int_token' => '', 'int_url' => '', 'int_segredo' => '', 'int_ativo' => '0',
        'rd_host' => '', 'prot_nunca' => '', 'rd_key' => '',
        'idr_ativo' => '0', 'idr_chave' => '', 'idr_dias' => '2', 'idr_estado' => '', 'idr_em' => '', 'idr_desde' => '',
        'upd_versao' => '', 'upd_vista_em' => '', 'upd_liberada' => '', 'upd_pausada' => '', 'upd_forcar' => '',
        'copia_maquina' => '', 'copia_desde' => '', 'copia_em' => '', 'copia_arquivo' => '', 'copia_pasta' => '', 'copia_erro' => '',
        'ia_ativo' => '0', 'ia_chave' => '', 'ia_modelo' => 'claude-haiku-5-5',
        'zbx_ativo' => '0', 'zbx_url' => '', 'zbx_token' => '', 'zbx_motor' => '0', 'zbx_versao' => '', 'zbx_cursor' => '', 'zbx_enviado_em' => '', 'zbx_estado' => '', 'wzh_ativo' => '0', 'wzh_url' => '', 'wzh_usuario' => '', 'wzh_senha' => '', 'conectores_tls' => '1',
    ];

    public const SECRETOS = ['idr_chave', 'wa_chave', 'mail_senha', 'ia_chave', 'zbx_token', 'wzh_senha', 'int_token', 'int_segredo'];

    public static function ler(string $chave): string
    {
        // Uma leitura por requisição; não vai para o cache porque contém segredos.
        $todos = app()->bound('sj.ajustes') ? app('sj.ajustes') : tap(self::all()->pluck('valor', 'chave')->all(), fn ($t) => app()->scoped('sj.ajustes', fn () => $t));

        return (string) ($todos[$chave] ?? self::PADRAO[$chave] ?? '');
    }

    public static function gravar(array $valores): void
    {
        foreach ($valores as $k => $v) {
            self::updateOrCreate(['chave' => $k], ['valor' => (string) $v]);
        }
        app()->offsetUnset('sj.ajustes');
    }

    public static function lista(string $chave): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', self::ler($chave))))));
    }
}
