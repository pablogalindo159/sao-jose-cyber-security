<?php

use App\Models\Acesso;
use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Comando;
use App\Models\Contrato;
use App\Models\Dispositivo;
use App\Models\Incidente;
use App\Models\IncidenteItem;
use App\Models\Metrica;
use App\Models\User;
use App\Services\Avaliador;
use App\Services\Conectores;
use App\Services\Ia;
use App\Services\Notificador;
use App\Services\Relatorio;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('sj:verificar', function (Avaliador $a) {
    rescue(fn () => app(App\Services\LeituraDireta::class)->vigiar());
    $this->info($a->verificarOffline().' incidente(s) aberto(s) por falta de contato.');
})->purpose('Abre incidente das máquinas que pararam de responder');

Artisan::command('sj:avisar', function (Notificador $n) {
    $n->escalar();
    $this->info($n->enviarFila().' aviso(s) enviado(s).');
    $this->info($n->enviarExternos().' evento(s) enviado(s) ao infosjp-novo.');
    // Vigia externo: se este sinal parar, alguém de fora avisa que o painel caiu.
    if ($p = Ajuste::ler('pulso_url')) {
        rescue(fn () => Http::timeout(10)->get($p));
    }
})->purpose('Envia os avisos de WhatsApp e e-mail da fila');

Artisan::command('sj:conectores', function (Conectores $c) {
    foreach (['zabbix', 'wazuh'] as $q) {
        try {
            $this->info("$q: ".$c->$q());
        } catch (Throwable $e) {
            Log::warning("Conector $q: ".$e->getMessage());
            $this->error("$q: ".$e->getMessage());
        }
    }
})->purpose('Importa problemas do Zabbix e alertas do Wazuh');

Artisan::command('sj:manutencao', function () {
    // Acesso esquecido aberto: encerra e troca a senha.
    Acesso::whereNull('fim')->where('inicio', '<', now()->subHours(4))->get()->each(function ($a) {
        $a->encerrar();
        Auditoria::registrar('Acesso remoto encerrado por tempo', $a->maquina->titulo(), [], 'Sistema');
    });
    app(Avaliador::class)->encerrarQuedas();
    // Imagens de câmera ficam no máximo uma hora.
    Dispositivo::where('foto_em', '<', now()->subHour())->get()->each(function ($d) {
        Storage::disk('local')->delete("fotos/{$d->id}.jpg");
        $d->update(['foto_em' => null]);
    });
    Comando::whereIn('estado', ['pendente', 'enviado'])->where('created_at', '<', now()->subMinutes(15))->update(['estado' => 'erro', 'resultado' => 'Sem resposta da máquina.', 'parametros' => null]);
})->purpose('Encerra acessos esquecidos e apaga imagens antigas');

Artisan::command('sj:zabbix-iniciar {url=http://zabbix-web:8080} {--senha=zabbix}', function (App\Services\Zabbix $z) {
    // Logo depois de ligar, o Zabbix ainda está criando o banco dele.
    for ($i = 0; ; $i++) {
        try {
            $z->chamar('apiinfo.version', [], '', $this->argument('url'));
            break;
        } catch (Throwable $e) {
            if ($i >= 60) {
                $this->error('O Zabbix não respondeu: '.$e->getMessage());

                return 1;
            }
            sleep(5);
        }
    }
    try {
        $s = $z->iniciar($this->argument('url'), $this->option('senha'));
    } catch (Throwable $e) {
        $this->error($e->getMessage().' Se a senha do Admin já foi trocada, use --senha=SENHA.');

        return 1;
    }
    Auditoria::registrar('Motor de análise ligado', 'Zabbix', [], 'Console');
    $this->info("Pronto. O painel cuida do resto sozinho.\nGuarde a senha nova do usuário Admin do Zabbix, ela não aparece de novo: $s");
})->purpose('Liga o painel ao Zabbix recém-instalado');

Artisan::command('sj:zabbix', function (App\Services\Zabbix $z) {
    if (! App\Services\Zabbix::ligado()) {
        return;
    }
    try {
        [$c, $a, $r] = $z->sincronizar();
        $this->info("$c criado(s), $a alterado(s), $r removido(s).");
        // O Zabbix leva alguns segundos para conhecer o que acabou de ser criado.
        if ($c) {
            sleep(app()->runningUnitTests() ? 0 : 20);
        }
        $this->info($z->enviar().' leitura(s) entregue(s).');
        Ajuste::gravar(['zbx_estado' => '']);
    } catch (Throwable $e) {
        Ajuste::gravar(['zbx_estado' => mb_substr($e->getMessage(), 0, 250)]);
        Log::warning('Zabbix: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Cadastra os equipamentos no Zabbix e entrega as leituras');

Artisan::command('sj:protecao', function (App\Services\Resposta $r, Ia $ia) {
    $r->rotina();
    $r->analisarNovos($ia);
})->purpose('Vence bloqueios sem decisão e pede à IA a avaliação dos ataques novos');

Artisan::command('sj:vulnerabilidades', function (App\Services\Vulnerabilidades $v) {
    foreach (Dispositivo::emUso()->with('cliente')->whereIn('integracao', Dispositivo::COPIA)->get() as $d) {
        if ($a = rescue(fn () => $v->analisar($d))) {
            $this->line("{$d->nome}: nota {$a->nota}");
        }
    }
})->purpose('Confere as falhas de configuração dos firewalls');

Artisan::command('sj:backups', function (App\Services\BackupNuvem $b) {
    if (! App\Services\BackupNuvem::ligado()) {
        return;
    }
    try {
        $this->info($b->sincronizar().' computador(es) lido(s).');
    } catch (Throwable $e) {
        Log::warning('Backup em nuvem: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Confere a situação dos backups em nuvem');

Artisan::command('sj:atualizacoes', fn (App\Services\WinUpdate $w) => $w->conferir())->purpose('Acompanha as atualizações do Windows agendadas');

Artisan::command('sj:copia-painel', fn (App\Services\CopiaPainel $c, Avaliador $a) => $c->conferir($a))->purpose('Confere o backup do próprio painel e a cópia fora da VPS');

Artisan::command('sj:sites', fn (App\Services\Externo $x) => $this->info($x->sites().' site(s) conferido(s).'))->purpose('Abre os sites dos clientes');

Artisan::command('sj:externo', function (App\Services\Externo $x, App\Services\Sonda $s) {
    if (! $s->temInternet()) {
        $this->error('O painel está sem internet.');

        return 1;
    }
    foreach (App\Services\Externo::ativos(App\Models\Endereco::with('cliente', 'maquina'))->get() as $e) {
        rescue(fn () => $x->portas($e));
    }
    foreach (App\Services\Externo::ativos(App\Models\Dominio::with('cliente'))->get() as $d) {
        rescue(fn () => $x->dominio($d));
        // Os registros limitam a quantidade de consultas.
        sleep(app()->runningUnitTests() ? 0 : 2);
    }
})->purpose('Testa as portas por fora e confere domínios, certificados e e-mail');

Artisan::command('sj:paises {--faltando}', function (App\Services\Paises $p) {
    if ($this->option('faltando') && is_file(App\Services\Paises::arquivo())) {
        return;
    }
    try {
        $this->info($p->baixar().' faixas de IP.');
    } catch (Throwable $e) {
        Log::warning('Lista de países: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Baixa a lista de países dos IPs');

Artisan::command('sj:mensalidades', function () {
    $ref = now()->format('Y-m');
    $n = 0;
    foreach (Contrato::where('ativo', true)->where('gerar_mensalidade', true)->whereDate('inicio', '<=', now())->where(fn ($q) => $q->whereNull('fim')->orWhereDate('fim', '>=', now()->startOfMonth()))->get() as $c) {
        $n += (int) $c->mensalidades()->firstOrCreate(['referencia' => $ref], ['valor' => $c->valor, 'vence_em' => now()->setDay($c->dia_vencimento)])->wasRecentlyCreated;
    }
    $this->info("$n mensalidade(s) criada(s).");
})->purpose('Gera as mensalidades do mês dos contratos marcados');

Artisan::command('sj:copias', function () {
    $n = 0;
    foreach (Dispositivo::where('fazer_backup', true)->where(fn ($q) => $q->whereNotNull('maquina_id')->orWhereNotNull('direto_hash'))->whereIn('integracao', Dispositivo::COPIA)->get() as $d) {
        // Sem cópia há três dias: avisa, para ninguém confiar em backup que parou.
        $a = app(Avaliador::class);
        $d->created_at->lt(now()->subDays(3)) && (! $d->backup_em || $d->backup_em->lt(now()->subDays(3))) ? $a->abrir($d, 'semcopia', 'media', 'Configuração sem cópia há mais de 3 dias') : $a->resolver($d, 'semcopia');
        // Com o envio direto em dia, a cópia já vem dele.
        if ($d->maquina?->online() && ! ($d->direto_em?->gt(now()->subMinutes(10)) && $d->backup_em?->gt(now()->subHours(30)))) {
            Comando::create(['maquina_id' => $d->maquina_id, 'dispositivo_id' => $d->id, 'tipo' => 'backup', 'parametros' => []]);
            $n++;
        }
    }
    $this->info("$n cópia(s) pedida(s).");
})->purpose('Pede a cópia da configuração dos roteadores');

Artisan::command('sj:relatorios {mes?}', function (Relatorio $r, Notificador $n, ?string $mes = null) {
    $de = $mes ? Illuminate\Support\Carbon::createFromFormat('Y-m-d', "$mes-01")->startOfDay() : now()->subMonthNoOverflow()->startOfMonth();
    if (Ajuste::ler('mail_ativo') !== '1') {
        $this->warn('E-mail desligado nas configurações.');

        return;
    }
    foreach (Cliente::where('ativo', true)->whereNotNull('relatorio_email')->get() as $c) {
        try {
            $pdf = $r->pdf($r->dados($c, null, $de, $de->copy()->endOfMonth()->min(now())));
            $n->email($c->relatorio_email, 'Relatório de serviços '.$de->format('m/Y'), "Olá!\n\nSegue o relatório dos serviços prestados em ".$de->format('m/Y').".\n\nQualquer dúvida, fale com a gente: ".config('sj.telefone').".\n\n".config('sj.empresa'), $pdf, 'relatorio-'.$de->format('Y-m').'.pdf');
            Auditoria::registrar('Relatório enviado', $c->nome, ['mes' => $de->format('Y-m')], 'Sistema');
            $this->info($c->nome.': enviado');
        } catch (Throwable $e) {
            Log::error("Relatório de {$c->id}: ".$e->getMessage());
            Auditoria::registrar('Relatório não enviado', $c->nome, ['erro' => mb_substr($e->getMessage(), 0, 200)], 'Sistema');
        }
    }
})->purpose('Envia o relatório do mês anterior por e-mail aos clientes');

Artisan::command('sj:ia', function (Ia $ia) {
    if (! $ia->ligada() || Ajuste::ler('ia_auto') !== '1') {
        return;
    }
    // Teto diário evita conta alta em dia de queda geral.
    $hoje = IncidenteItem::where('tipo', 'ia')->whereNull('user_id')->where('created_at', '>=', now()->startOfDay())->count();
    $l = Incidente::where('severidade', 'critica')->whereNull('resolvido_em')->where('aberto_em', '>=', now()->subDay())->where('aberto_em', '<=', now()->subMinutes(2))
        ->whereDoesntHave('itens', fn ($q) => $q->where('tipo', 'ia'))->orderBy('id')->limit(max(0, min(3, (int) Ajuste::ler('ia_limite') - $hoje)))->get();
    foreach ($l as $i) {
        $t = rescue(fn () => $ia->incidente($i));
        // O registro vazio impede repetir a cobrança em caso de erro.
        $i->itens()->create(['tipo' => 'ia', 'texto' => $t ?: 'A análise automática não funcionou. Tente pelo botão.']);
    }
})->purpose('Analisa sozinho os incidentes críticos novos');

Artisan::command('sj:links {--semana}', function (App\Services\UsoLink $u) {
    $this->option('semana') ? $u->recomendar() : $u->agora();
})->purpose('Avisa link cheio por muito tempo e falta de velocidade');

Artisan::command('sj:listas {--faltando}', function (App\Services\BloqueioSites $b) {
    foreach ($b->atualizarListas((bool) $this->option('faltando')) as $k => $r) {
        $this->line("$k: $r");
    }
})->purpose('Baixa as listas públicas do bloqueio de sites');

Artisan::command('sj:limpar', function () {
    $m = Metrica::where('registrado_em', '<', now()->subDays(config('sj.dias_metricas')))->delete();
    $a = Auditoria::where('criado_em', '<', now()->subDays(config('sj.dias_auditoria')))->delete();
    Illuminate\Support\Facades\DB::table('disponibilidade')->where('inicio', '<', now()->subDays(config('sj.dias_disponibilidade')))->delete();
    foreach (['trafego' => ['inicio', 'dias_metricas'], 'trafego_links' => ['inicio', 'dias_metricas'], 'eventos' => ['ocorrido_em', 'dias_eventos'], 'avisos' => ['created_at', 'dias_metricas'], 'comandos' => ['created_at', 'dias_eventos'], 'envios_externos' => ['created_at', 'dias_metricas']] as $t => [$col, $dias]) {
        Illuminate\Support\Facades\DB::table($t)->where($col, '<', now()->subDays(config("sj.$dias")))->delete();
    }
    Illuminate\Support\Facades\DB::table('dns_acessos')->where('hora', '<', now()->subDays(config('dns.dias_registro')))->delete();
    Illuminate\Support\Facades\DB::table('arquivos_acoes')->where('em', '<', now()->subDays(config('sj.dias_arquivos')))->delete();
    Illuminate\Support\Facades\DB::table('backup_execucoes')->where('em', '<', now()->subDays(config('sj.dias_disponibilidade')))->delete();
    Illuminate\Support\Facades\DB::table('vpn_sessoes')->where('visto_em', '<', now()->subDays(config('sj.dias_vpn')))->delete();
    App\Models\AtualizacaoWindows::whereNotIn('estado', App\Models\AtualizacaoWindows::VIVAS)->where('updated_at', '<', now()->subDays(config('sj.dias_eventos')))->delete();
    Illuminate\Support\Facades\DB::table('manutencoes')->where('ate', '<', now()->subDays(config('sj.dias_eventos')))->delete();
    $this->info("$m leituras e $a registros antigos removidos.");
})->purpose('Remove histórico além do prazo configurado');

Artisan::command('sj:admin', function () {
    $d = ['name' => $this->ask('Nome'), 'email' => $this->ask('E-mail'), 'password' => $this->secret('Senha (mínimo 10, com letras e números)')];
    $v = Validator::make($d, ['name' => 'required|max:100', 'email' => 'required|email|unique:users', 'password' => ['required', Password::defaults()]]);
    if ($v->fails()) {
        foreach ($v->errors()->all() as $e) {
            $this->error($e);
        }

        return 1;
    }
    User::create($d + ['papel' => 'admin']);
    Auditoria::registrar('Administrador criado', $d['email'], [], 'Console');
    $this->info('Pronto. Entre no painel; o 2FA é configurado no primeiro acesso.');
})->purpose('Cria um administrador');

Artisan::command('sj:redefinir-2fa {email}', function (string $email) {
    $u = User::where('email', $email)->firstOrFail();
    $u->forceFill(['totp_segredo' => null, 'totp_confirmado_em' => null, 'totp_ultimo_passo' => null, 'codigos_recuperacao' => null])->save();
    Auditoria::registrar('2FA redefinido', $email, [], 'Console');
    $this->info('2FA redefinido. Ele será configurado de novo no próximo acesso.');
})->purpose('Zera o 2FA de quem perdeu o celular e os códigos');

Schedule::command('sj:verificar')->everyMinute()->withoutOverlapping();
Schedule::command('sj:avisar')->everyMinute()->withoutOverlapping(10);
Schedule::command('sj:conectores')->everyTwoMinutes()->withoutOverlapping(10);
Schedule::command('sj:manutencao')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sj:links')->everyTenMinutes()->withoutOverlapping();
Schedule::command('sj:links --semana')->dailyAt('08:30');
Schedule::command('sj:listas')->dailyAt('04:20')->withoutOverlapping(60)->runInBackground();
Schedule::command('sj:listas --faltando')->everyMinute()->withoutOverlapping(60)->runInBackground();
Schedule::command('sj:zabbix')->everyTenMinutes()->withoutOverlapping(60)->runInBackground();
Schedule::command('sj:protecao')->everyMinute()->withoutOverlapping(10);
Schedule::command('sj:vulnerabilidades')->dailyAt('05:10');
Schedule::command('sj:backups')->hourlyAt(7)->withoutOverlapping(30)->runInBackground();
Schedule::command('sj:atualizacoes')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sj:sites')->everyFiveMinutes()->withoutOverlapping(15)->runInBackground();
Schedule::command('sj:externo')->dailyAt('05:40')->withoutOverlapping(180)->runInBackground();
Schedule::command('sj:paises')->weeklyOn(1, '04:50')->runInBackground();
Schedule::command('sj:paises --faltando')->everyThirtyMinutes()->withoutOverlapping(30)->runInBackground();
Schedule::command('sj:copia-painel')->hourlyAt(40);
Schedule::command('sj:copias')->dailyAt('02:30');
Schedule::command('sj:relatorios')->monthlyOn(1, '08:00');
Schedule::command('sj:ia')->everyMinute()->withoutOverlapping(10);
Schedule::command('sj:mensalidades')->dailyAt('04:00');
Schedule::command('sj:limpar')->dailyAt('03:15');
