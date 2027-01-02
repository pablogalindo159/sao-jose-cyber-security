<?php

namespace App\Http\Controllers;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Comando;
use App\Models\Copia;
use App\Models\Dispositivo;
use App\Models\Maquina;
use App\Models\Unidade;
use App\Services\Avaliador;
use App\Services\UsoLink;
use App\Services\Zabbix;
use App\Services\Copiador;
use App\Services\LeituraDireta;
use App\Services\PfSense;
use App\Services\Vulnerabilidades;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use App\Services\Escopo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DispositivoController extends Controller
{
    /** Atalhos do menu => tipos listados */
    private const GRUPOS = [
        'redes' => ['Redes', ['mikrotik', 'opnsense', 'pfsense', 'link', 'switch', 'wifi', 'nobreak']],
        'mikrotik' => ['MikroTik', ['mikrotik']],
        'firewall' => ['OPNsense e pfSense', ['opnsense', 'pfsense']],
        'vpn' => ['VPN', ['vpn']],
        'cftv' => ['CFTV', ['cftv', 'camera']],
    ];

    public function index(Request $r, Escopo $e)
    {
        $f = $r->validate(['grupo' => ['nullable', Rule::in(array_keys(self::GRUPOS))], 'busca' => 'nullable|string|max:100', 'cliente' => 'nullable|integer']);
        [$titulo, $tipos] = self::GRUPOS[$f['grupo'] ?? ''] ?? ['Dispositivos', null];

        return view('dispositivos.index', [
            'peers' => ($f['grupo'] ?? '') === 'vpn' ? $this->peers($e) : null,
            'ovpn' => ($f['grupo'] ?? '') === 'vpn' ? $this->ovpn($e) : null,
            'f' => $f, 'titulo' => $titulo,
            'dispositivos' => $e->em(Dispositivo::with('cliente', 'unidade', 'maquina'))
                ->when($tipos, fn ($q) => $q->whereIn('tipo', $tipos))
                ->when($f['busca'] ?? null, fn ($q, $b) => $q->where(fn ($w) => $w->whereLike('nome', "%$b%")->orWhereLike('ip', "%$b%")))
                ->orderBy('nome')->paginate(40)->withQueryString(),
        ]);
    }

    /** Túneis e usuários conectados de todos os equipamentos lidos há pouco. */
    private function ovpn(Escopo $e): array
    {
        $l = $e->em(Dispositivo::emUso()->with('cliente'))->where('dados_em', '>', now()->subMinutes(10))->get();
        $tira = fn ($k) => $l->flatMap(fn ($d) => collect($d->dados[$k] ?? [])->map(fn ($x) => $x + ['equip' => $d]));

        return ['tuneis' => $tira('ovpn')->sortBy('ativo')->values(), 'usuarios' => $tira('ovpn_usuarios')->sortByDesc('desde')->values()];
    }

    private function peers(Escopo $e)
    {
        return $e->em(Dispositivo::emUso()->with('cliente'))->whereNotNull('dados_em')->get()
            ->flatMap(fn ($d) => collect($d->dados['peers'] ?? [])->map(fn ($p) => $p + ['equip' => $d, 'online' => isset($p['handshake_ha']) && $p['handshake_ha'] <= 300 && $d->situacao() === 'online']))->sortBy('online')->values();
    }

    public function show(Dispositivo $dispositivo)
    {
        $ini = intdiv(now()->timestamp, 600) * 600 - 143 * 600;
        $de = now()->setTimestamp($ini);
        $tr = DB::table('trafego')->where('dispositivo_id', $dispositivo->id)->where('inicio', '>=', $de)->get()->keyBy(fn ($x) => strtotime($x->inicio));
        $dp = DB::table('disponibilidade')->where('dispositivo_id', $dispositivo->id)->where('inicio', '>=', $de)->get()->keyBy(fn ($x) => strtotime($x->inicio));
        $s = ['hora' => [], 'rx' => [], 'tx' => [], 'disp' => [], 'ms' => [], 'perda' => []];
        for ($t = $ini; $t <= $ini + 143 * 600; $t += 600) {
            $s['hora'][] = date('H:i', $t);
            $s['rx'][] = isset($tr[$t]) && $tr[$t]->amostras ? round($tr[$t]->rx / $tr[$t]->amostras / 1e6, 2) : null;
            $s['tx'][] = isset($tr[$t]) && $tr[$t]->amostras ? round($tr[$t]->tx / $tr[$t]->amostras / 1e6, 2) : null;
            $s['ms'][] = isset($dp[$t]) && $dp[$t]->com_ms ? round($dp[$t]->soma_ms / $dp[$t]->com_ms, 1) : null;
            $s['perda'][] = isset($dp[$t]) && $dp[$t]->com_perda ? round($dp[$t]->soma_perda / $dp[$t]->com_perda, 1) : null;
            $s['disp'][] = isset($dp[$t]) && $dp[$t]->total ? round($dp[$t]->ok / $dp[$t]->total * 100, 1) : null;
        }

        return view('dispositivos.show', [
            'd' => $dispositivo->load('cliente', 'unidade', 'maquina'), 'serie' => $s,
            'incidentes' => $dispositivo->incidentes()->with('responsavel')->latest('aberto_em')->limit(10)->get(),
            'uso' => $dispositivo->link_down ? app(UsoLink::class)->analisar($dispositivo, today()->subDays(6), now()) : null,
            'copias' => $dispositivo->integracao && auth()->user()->can('administrar') ? Copia::where('dispositivo_id', $dispositivo->id)->latest('id')->limit(30)->get(['completa', 'sistema_em', 'sistema_tam', 'id', 'dispositivo_id', 'tamanho', 'created_at']) : collect(),
            'comandos' => Comando::with('autor')->where('dispositivo_id', $dispositivo->id)->latest('id')->limit(8)->get(),
        ]);
    }

    private const ACOES = [
        'mikrotik_reiniciar' => 'routeros', 'mikrotik_ligar_interface' => 'routeros', 'mikrotik_desligar_interface' => 'routeros', 'mikrotik_remover_peer' => 'routeros',
        'opnsense_reiniciar_servico' => 'opnsense', 'opnsense_reiniciar' => 'opnsense', 'backup' => null, 'foto' => null,
        'mikrotik_usar_link' => 'routeros', 'mikrotik_links_fim' => 'routeros', 'opnsense_usar_link' => 'opnsense', 'pfsense_usar_link' => 'pfsense',
    ];

    private function appServe(Dispositivo $d): bool
    {
        return version_compare((string) $d->maquina?->versao_app, config('links.versao_app'), '>=');
    }

    public function acao(Request $r, Dispositivo $dispositivo)
    {
        $d = $r->validate(['tipo' => ['required', Rule::in(array_keys(self::ACOES))], 'interface' => 'nullable|string|max:100', 'servico' => 'nullable|string|max:100', 'chave' => 'nullable|string|max:60', 'canal' => 'nullable|integer|between:1,256']);
        $t = $d['tipo'];
        $pode = match ($t) {
            'foto' => in_array($dispositivo->integracao, ['dahua', 'hikvision'], true),
            'backup' => in_array($dispositivo->integracao, Dispositivo::COPIA, true),
            default => $dispositivo->integracao === self::ACOES[$t] && $dispositivo->permite_acoes,
        };
        abort_unless($dispositivo->maquina_id && $pode && ($t === 'foto' || $r->user()->can('administrar')), 403);
        $x = $dispositivo->dados ?? [];
        // Só age sobre o que apareceu na última leitura.
        $existe = match ($t) {
            'mikrotik_ligar_interface', 'mikrotik_desligar_interface' => collect($x['interfaces'] ?? [])->contains('nome', $d['interface'] ?? ''),
            'mikrotik_remover_peer' => ! empty($d['chave']) && collect($x['peers'] ?? [])->contains('chave', $d['chave']),
            'opnsense_reiniciar_servico' => ! empty($d['servico']) && collect($x['servicos'] ?? [])->contains('id', $d['servico']),
            'mikrotik_usar_link', 'opnsense_usar_link', 'pfsense_usar_link' => $this->appServe($dispositivo) && collect($x['links'] ?? [])->contains(fn ($l) => $l['id'] === ($d['interface'] ?? '') && $l['ok']),
            'mikrotik_links_fim' => $this->appServe($dispositivo),
            default => true,
        };
        if (! $existe) {
            return back()->withErrors(['interface' => 'Item não encontrado na última leitura do equipamento.']);
        }
        $par = array_map('strval', array_filter(array_diff_key($d, ['tipo' => 1])));
        if ($t === 'mikrotik_usar_link' && ! empty(collect($x['links'])->firstWhere('id', $par['interface'])['principal'])) {
            $par['principal'] = '1';
        }
        if ($t === 'mikrotik_links_fim') {
            $dispositivo->update(['balanceamento' => null]);
        }
        $this->pedir($r, $dispositivo, $t, $par);

        return back()->with('ok', str_ends_with($t, '_link') ? 'Pedido enviado. O app testa a internet antes de confirmar: leva até dois minutos.' : 'Pedido enviado. O resultado aparece em até um minuto.');
    }

    /** Velocidade contratada de cada link: só para os gráficos, não muda nada no roteador. */
    public function velocidades(Request $r, Dispositivo $dispositivo)
    {
        $d = $r->validate(['vel' => 'required|array|max:8', 'vel.*.down' => 'nullable|integer|between:1,100000', 'vel.*.up' => 'nullable|integer|between:1,100000']);
        $v = [];
        foreach (array_values($dispositivo->dados['links'] ?? []) as $n => $l) {
            if (! empty($d['vel'][$n]['down'])) {
                $v[$l['id']] = ['down' => (int) $d['vel'][$n]['down'], 'up' => (int) ($d['vel'][$n]['up'] ?? 0) ?: null];
            }
        }
        $dispositivo->update(['link_vel' => $v ?: null]);
        Auditoria::registrar('Velocidade dos links', $dispositivo->cliente->nome.' / '.$dispositivo->nome, array_map(fn ($x) => $x['down'].'/'.($x['up'] ?? '-').' Mbps', $v));

        return redirect($dispositivo->link().'#links')->with('ok', 'Velocidades salvas.');
    }

    public function balancear(Request $r, Dispositivo $dispositivo)
    {
        abort_unless($dispositivo->maquina_id && $dispositivo->integracao === 'routeros' && $dispositivo->permite_acoes && $this->appServe($dispositivo), 403);
        $ids = collect($dispositivo->dados['links'] ?? [])->where('principal', false)->pluck('id')->all();
        $v = 'required|numeric|between:1,100000';
        $d = $r->validate(['reserva' => ['required', Rule::in($ids)], 'down' => $v, 'up' => $v, 'liga' => 'required|integer|between:50,99', 'volta' => 'required|integer|between:20,95|lt:liga',
            'pesados' => 'nullable|array', 'pesados.*' => Rule::in(array_keys(config('links.pesados'))), 'pcs' => 'nullable|string|max:3000', 'fixos' => 'nullable|string|max:5000'],
            ['volta.lt' => 'A volta precisa ser menor que o limite para desviar.']);
        $partes = fn ($t) => collect(preg_split('/[\s,;]+/', (string) $t, -1, PREG_SPLIT_NO_EMPTY));
        $pcs = $partes($d['pcs'] ?? '')->unique()->take(200)->values();
        foreach ($pcs as $p) {
            [$ip, $m] = array_pad(explode('/', $p, 2), 2, '32');
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! ctype_digit($m) || $m < 8 || $m > 32) {
                return back()->withInput()->withErrors(['pcs' => "Endereço inválido: $p"]);
            }
        }
        $fixos = collect();
        foreach ($partes($d['fixos'] ?? '') as $s) {
            if (! $x = \App\Services\BloqueioSites::dominio($s)) {
                return back()->withInput()->withErrors(['fixos' => "Site inválido: $s"]);
            }
            $fixos->push($x);
        }
        $pes = array_values($d['pesados'] ?? []);
        if (! $pes && $pcs->isEmpty()) {
            return back()->withInput()->withErrors(['pesados' => 'Escolha o que pode ir para o outro link.']);
        }
        $fx = $fixos->merge(config('links.fixos'))->unique();
        $sites = collect($pes)->flatMap(fn ($k) => config("links.pesados.$k.sites"))->unique()->diff($fx);
        $dispositivo->update(['balanceamento' => ['reserva' => $d['reserva'], 'down' => +$d['down'], 'up' => +$d['up'], 'liga' => (int) $d['liga'], 'volta' => (int) $d['volta'], 'pesados' => $pes, 'pcs' => $pcs->all(), 'fixos' => $fixos->unique()->values()->all()]]);
        $par = ['interface' => $d['reserva'], 'down' => (string) +$d['down'], 'up' => (string) +$d['up'], 'liga' => (string) $d['liga'], 'volta' => (string) $d['volta']];
        Comando::create(['maquina_id' => $dispositivo->maquina_id, 'dispositivo_id' => $dispositivo->id, 'user_id' => $r->user()->id, 'tipo' => 'mikrotik_balancear', 'parametros' => $par + ['pcs' => $pcs->join(','), 'pesados' => $sites->join(','), 'fixos' => $fx->join(',')]]);
        Auditoria::registrar(Comando::NOMES['mikrotik_balancear'], $dispositivo->cliente->nome.' / '.$dispositivo->nome, $par + ['pesados' => implode(', ', $pes), 'pcs' => $pcs->join(', ')]);

        return redirect($dispositivo->link().'#links')->with('ok', 'Pedido enviado. O app monta, testa o outro link e confirma em até dois minutos.');
    }

    private function pedir(Request $r, Dispositivo $d, string $tipo, array $par): void
    {
        Comando::create(['maquina_id' => $d->maquina_id, 'dispositivo_id' => $d->id, 'user_id' => $r->user()->id, 'tipo' => $tipo, 'parametros' => $par]);
        Auditoria::registrar(Comando::NOMES[$tipo], $d->cliente->nome.' / '.$d->nome, $par);
    }

    public function criarPeer(Request $r, Dispositivo $dispositivo)
    {
        abort_unless($dispositivo->maquina_id && $dispositivo->integracao === 'routeros' && $dispositivo->permite_acoes, 403);
        $d = $r->validate([
            'interface' => 'required|string|max:60', 'nome' => 'required|string|max:60', 'endereco' => 'required|ipv4', 'servidor' => ['required', 'regex:/^[a-zA-Z0-9.-]+$/', 'max:190'],
            'redes' => ['required', 'max:300', 'regex:#^[0-9./,\s]+$#'], 'dns' => 'nullable|ip',
        ]);
        $tun = collect($dispositivo->dados['tuneis'] ?? [])->firstWhere('nome', $d['interface']);
        if (! $tun || empty($tun['chave'])) {
            return back()->withInput()->withErrors(['interface' => 'Interface WireGuard não encontrada na última leitura.']);
        }
        // A chave privada existe só nesta resposta: não vai para o banco nem para o MikroTik.
        $priv = random_bytes(32);
        $pub = base64_encode(sodium_crypto_scalarmult_base($priv));
        $conf = "[Interface]\nPrivateKey = ".base64_encode($priv)."\nAddress = {$d['endereco']}/32\n".(! empty($d['dns']) ? "DNS = {$d['dns']}\n" : '')
            ."\n[Peer]\nPublicKey = {$tun['chave']}\nEndpoint = {$d['servidor']}:{$tun['porta']}\nAllowedIPs = ".preg_replace('/\s+/', '', $d['redes'])."\nPersistentKeepalive = 25\n";
        $this->pedir($r, $dispositivo, 'mikrotik_criar_peer', ['interface' => $d['interface'], 'chave' => $pub, 'endereco' => $d['endereco'].'/32', 'nome' => $d['nome']]);
        $qr = (new Writer(new ImageRenderer(new RendererStyle(260, 1), new SvgImageBackEnd)))->writeString($conf);

        return response()->view('dispositivos.peer', ['d' => $dispositivo, 'conf' => $conf, 'nome' => $d['nome'], 'qr' => 'data:image/svg+xml;base64,'.base64_encode($qr)]);
    }

    public function copia(Copia $copia)
    {
        $ant = Copia::where('dispositivo_id', $copia->dispositivo_id)->where('id', '<', $copia->id)->latest('id')->first();
        Auditoria::registrar('Configuração consultada', $copia->dispositivo->cliente->nome.' / '.$copia->dispositivo->nome);

        return view('dispositivos.copia', ['c' => $copia, 'ant' => $ant, 'texto' => Vulnerabilidades::mascarar($copia->conteudo),
            // Compara com os segredos e só depois esconde: senha trocada aparece como linha mudada.
            'dif' => $ant && $ant->completa === $copia->completa ? array_map(fn ($l) => array_map(fn ($x) => [$x[0], Vulnerabilidades::mascarar($x[1])], $l), Copiador::diferenca(Vulnerabilidades::juntar($ant->conteudo), Vulnerabilidades::juntar($copia->conteudo))) : null]);
    }

    public function baixarSistema(Copia $copia)
    {
        abort_unless($copia->sistema_em, 404);
        $d = $copia->dispositivo;
        Auditoria::registrar('Arquivo de restauração baixado', $d->cliente->nome.' / '.$d->nome);

        return response(base64_decode($copia->sistema), 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store', 'Content-Disposition' => 'attachment; filename="'.Str::slug($d->nome).'-'.$copia->sistema_em->format('Ymd-Hi').'.backup"']);
    }

    public function baixarCopia(Copia $copia)
    {
        $d = $copia->dispositivo;
        Auditoria::registrar('Configuração baixada', $d->cliente->nome.' / '.$d->nome);

        return response($copia->conteudo, 200, ['Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="'.Str::slug($d->nome).'-'.$copia->created_at->format('Ymd-Hi').($d->integracao === 'routeros' ? '.rsc' : '.xml').'"']);
    }

    public function foto(Dispositivo $dispositivo)
    {
        $f = "fotos/{$dispositivo->id}.jpg";
        abort_unless($dispositivo->foto_em?->gt(now()->subHour()) && Storage::disk('local')->exists($f), 404);
        Auditoria::registrar('Imagem de câmera vista', $dispositivo->cliente->nome.' / '.$dispositivo->nome);

        return response(Storage::disk('local')->get($f))->header('Content-Type', 'image/jpeg');
    }

    public function form(Request $r, ?Dispositivo $dispositivo = null)
    {
        $d = $dispositivo ?? new Dispositivo(['tipo' => $r->query('tipo', 'mikrotik')]);
        $cliente = $d->cliente ?? Cliente::where('ativo', true)->find((int) $r->query('cliente', $r->old('cliente_id', app(Escopo::class)->cliente?->id)));

        return view('dispositivos.form', [
            'd' => $d, 'cliente' => $cliente,
            'modelos' => $cliente && Zabbix::ligado() ? array_keys(rescue(fn () => app(Zabbix::class)->prontos(), [])) : [],
            'clientes' => $cliente ? collect() : Cliente::where('ativo', true)->orderBy('nome')->get(['id', 'nome']),
            'unidades' => $cliente?->unidades()->orderBy('nome')->get(),
            'maquinas' => $cliente?->maquinas()->whereNull('desvinculada_em')->orderByDesc('tipo')->orderBy('nome')->get(),
        ]);
    }

    public function salvar(Request $r, ?Dispositivo $dispositivo = null)
    {
        $dispositivo ??= new Dispositivo;
        $novo = ! $dispositivo->exists;
        $cid = $novo ? $r->validate(['cliente_id' => ['required', Rule::exists('clientes', 'id')->where('ativo', true)]])['cliente_id'] : $dispositivo->cliente_id;
        $d = $r->validate([
            'nome' => 'required|string|max:120', 'tipo' => ['required', Rule::in(array_keys(Dispositivo::TIPOS))],
            'ip' => ['required', $r->input('tipo') === 'site' ? 'regex:/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/i' : 'ip', 'max:190'], 'porta' => 'nullable|integer|between:1,65535',
            'unidade_id' => ['nullable', Rule::exists('unidades', 'id')->where('cliente_id', $cid)],
            'maquina_id' => [isset(LeituraDireta::INTEGRACAO[$r->input('tipo')]) ? 'nullable' : 'required', Rule::exists('maquinas', 'id')->where('cliente_id', $cid)->whereNull('desvinculada_em')],
        ]);
        $d['maquina_id'] ??= null;
        $direto = ! $d['maquina_id'];
        if ($direto) {
            // Sem computador na rede, o próprio roteador envia: a integração é sempre a da marca.
            $r->merge(['integracao' => LeituraDireta::INTEGRACAO[$d['tipo']], 'int_senha' => null, 'permite_acoes' => false]);
        }
        $i = $r->validate([
            'integracao' => ['nullable', Rule::in(array_keys(Dispositivo::INTEGRACOES))], 'int_porta' => 'nullable|integer|between:1,65535',
            'int_usuario' => 'nullable|string|max:200', 'int_senha' => 'nullable|string|max:300', 'interface_principal' => 'nullable|string|max:100',
            'vigiados' => 'nullable|string|max:5000', 'ssh_porta' => 'nullable|integer|between:1,65535',
            'direto_min' => 'sometimes|required|in:1,5',
            'link_down' => 'nullable|required_with:link_up|integer|between:1,100000', 'link_up' => 'nullable|required_with:link_down|integer|between:1,100000',
        ]);
        if (! empty($i['link_down']) && (empty($i['interface_principal']) || empty($i['integracao']))) {
            return back()->withInput($r->except('int_senha'))->withErrors(['interface_principal' => 'Para controlar o uso do link, escolha a integração e informe a interface da internet.']);
        }
        $i += ['link_down' => null, 'link_up' => null];
        if (Zabbix::ligado() && $r->has('zbx_modelo')) {
            $z = $r->validate(['zbx_modelo' => 'nullable|string|max:120', 'zbx_comunidade' => 'nullable|string|max:100']);
            if (! empty($z['zbx_modelo']) && ! isset(rescue(fn () => app(Zabbix::class)->prontos(), [])[$z['zbx_modelo']])) {
                return back()->withInput($r->except('int_senha', 'zbx_comunidade'))->withErrors(['zbx_modelo' => 'Escolha o modelo na lista.']);
            }
            if (! empty($z['zbx_modelo']) && ! filter_var($d['ip'], FILTER_VALIDATE_IP)) {
                return back()->withInput($r->except('int_senha', 'zbx_comunidade'))->withErrors(['zbx_modelo' => 'As leituras por SNMP precisam de um IP.']);
            }
            // Mesmo cuidado da senha: endereço novo não recebe a comunidade antiga.
            if (empty($z['zbx_comunidade']) && ! empty($z['zbx_modelo']) && ($novo || $dispositivo->ip === $d['ip'])) {
                unset($z['zbx_comunidade']);
            }
            $i += $z;
        }
        $i['vigiados'] = collect(preg_split('/\R/', (string) ($i['vigiados'] ?? '')))->map(fn ($s) => trim($s))->filter()->unique()->take(100)->values()->all();
        foreach (array_diff($dispositivo->vigiados ?? [], $i['vigiados']) as $fora) {
            app(Avaliador::class)->resolver($dispositivo, 'v:'.substr(sha1($fora), 0, 10));
        }
        if ($d['tipo'] === 'site') {
            $i['integracao'] = 'site';
        } elseif (! empty($i['integracao']) && ! in_array($d['tipo'], Dispositivo::INTEGRACOES[$i['integracao']][1], true)) {
            return back()->withInput($r->except('int_senha'))->withErrors(['integracao' => 'Esta integração não serve para o tipo escolhido.']);
        }
        // Endereço novo não recebe a senha antiga sem alguém digitar de novo.
        $mudou = ! $novo && ($dispositivo->ip !== $d['ip'] || ($i['integracao'] ?? null) !== $dispositivo->integracao);
        if (empty($i['int_senha'])) {
            unset($i['int_senha']);
            if ($mudou) {
                $i['int_senha'] = null;
            }
        }
        if (($i['integracao'] ?? null) === 'pfsense') {
            // Só a chave gerada aqui: senha de administrador do firewall não é guardada.
            unset($i['int_senha']);
            $nova = $mudou || ! str_starts_with((string) $dispositivo->int_senha, PfSense::PREFIXO);
            $i = ($nova ? ['int_senha' => PfSense::novaChave()] : []) + $i;
            if (! preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $i['int_usuario'] = ($i['int_usuario'] ?? null) ?: 'admin')) {
                return back()->withInput($r->except('int_senha'))->withErrors(['int_usuario' => 'Nome de usuário inválido para o pfSense.']);
            }
        }
        $dispositivo->fill($i + ['int_tls' => $r->boolean('int_tls'), 'fazer_backup' => $r->boolean('fazer_backup') && in_array($i['integracao'] ?? '', Dispositivo::COPIA, true)]);
        if ($r->user()->can('administrar')) {
            $dispositivo->permite_acoes = $r->boolean('permite_acoes');
            $dispositivo->copia_completa = $r->boolean('copia_completa') && $d['tipo'] === 'mikrotik' && $dispositivo->fazer_backup;
        }
        if ($mudou || $r->boolean('liberar_cert')) {
            $dispositivo->fill(['cert_fixado' => null, 'ssh_fixado' => null, 'dados' => null, 'dados_em' => null, 'erro_integracao' => null]);
        }
        if ($mudou || $dispositivo->isDirty('interface_principal')) {
            $dispositivo->link_desde = now();
        }
        if (! $novo && (! $i['link_down'] || $mudou || $dispositivo->isDirty('interface_principal'))) {
            foreach (['link_download', 'link_upload', 'link_contratar'] as $k) {
                app(Avaliador::class)->resolver($dispositivo, $k);
            }
        }
        $dispositivo->fill($d + ['cliente_id' => $cid]);
        if (! $novo && $dispositivo->isDirty('tipo')) {
            // A chave do envio direto é da marca antiga.
            $dispositivo->fill(['direto_hash' => null, 'direto_em' => null, 'direto_cont' => null]);
        }
        if ($dispositivo->isDirty('maquina_id')) {
            $dispositivo->dados_app_em = null;
        }
        if ($dispositivo->isDirty(['ip', 'porta', 'maquina_id'])) {
            $dispositivo->fill(['falhas' => 0, 'verificado_em' => null, 'resposta_ms' => null]);
        }
        $recolar = ! $novo && $dispositivo->direto_hash && $dispositivo->isDirty(['direto_min', 'copia_completa', 'fazer_backup']);
        $dispositivo->save();
        // Se quem verifica cair, ninguém vigia estes dispositivos: precisa avisar.
        $direto || Maquina::whereKey($d['maquina_id'])->update(['avisar_offline' => true]);
        Auditoria::registrar($novo ? 'Dispositivo criado' : 'Dispositivo alterado', $dispositivo->cliente->nome.' / '.$dispositivo->nome, ['ip' => $d['ip']]);

        if ($recolar && $r->user()->can('administrar')) {
            return redirect("/dispositivos/{$dispositivo->id}/direto")->with('aviso', 'Salvo. Para valer no roteador, gere o comando de novo e cole nele.');
        }
        if ($direto && ! $dispositivo->direto_hash && $r->user()->can('administrar')) {
            return redirect("/dispositivos/{$dispositivo->id}/direto")->with('ok', 'Dispositivo salvo. Falta ligar o envio direto.');
        }
        if (! $direto && ! empty($nova) && $r->user()->can('administrar')) {
            return redirect("/dispositivos/{$dispositivo->id}/chave")->with('ok', 'Dispositivo salvo. Falta colar a chave no pfSense.');
        }

        return redirect($dispositivo->link())->with('ok', 'Dispositivo salvo. A primeira verificação sai em até dois minutos.');
    }

    public function excluir(Dispositivo $dispositivo)
    {
        Auditoria::registrar('Dispositivo excluído', $dispositivo->cliente->nome.' / '.$dispositivo->nome, ['ip' => $dispositivo->ip]);
        Storage::disk('local')->delete("fotos/{$dispositivo->id}.jpg");
        $dispositivo->delete();

        return redirect('/dispositivos')->with('ok', 'Dispositivo excluído.');
    }

    public function unidades(Escopo $e)
    {
        return view('dispositivos.unidades', ['unidades' => Unidade::with('cliente')->when($e->cliente, fn ($q, $c) => $q->where('cliente_id', $c->id))->orderBy('cliente_id')->orderByDesc('central')->orderBy('nome')->paginate(50)]);
    }

    public function central(Unidade $unidade)
    {
        DB::transaction(function () use ($unidade) {
            Unidade::where('cliente_id', $unidade->cliente_id)->update(['central' => false]);
            $unidade->update(['central' => true]);
        });
        Auditoria::registrar('Unidade central definida', $unidade->cliente->nome.' / '.$unidade->nome);

        return back()->with('ok', $unidade->nome.' é a unidade central.');
    }

    public function buscar(Request $r)
    {
        $q = trim((string) ($r->validate(['q' => 'nullable|string|max:100'])['q'] ?? ''));
        $b = "%$q%";
        $res = [];
        if ($q !== '') {
            foreach (Cliente::whereLike('nome', $b)->limit(15)->get() as $x) {
                $res[] = ['Cliente', $x->nome, '', "/clientes/{$x->id}"];
            }
            foreach (Unidade::with('cliente')->whereLike('nome', $b)->limit(15)->get() as $x) {
                $res[] = ['Unidade', $x->nome, $x->cliente->nome, "/clientes/{$x->cliente_id}"];
            }
            foreach (Dispositivo::with('cliente')->where(fn ($w) => $w->whereLike('nome', $b)->orWhereLike('ip', $b))->limit(15)->get() as $x) {
                $res[] = [Dispositivo::TIPOS[$x->tipo][0], $x->nome, $x->cliente->nome.' · '.$x->ip, $x->link()];
            }
            foreach (Maquina::with('cliente')->whereNull('desvinculada_em')->where(fn ($w) => $w->whereLike('nome', $b)->orWhereLike('apelido', $b)->orWhereLike('ip_publico', $b))->limit(15)->get() as $x) {
                $res[] = [$x->tipo === 'servidor' ? 'Servidor' : 'Computador', $x->titulo(), $x->cliente->nome, $x->link()];
            }
        }

        return view('buscar', ['q' => $q, 'res' => $res]);
    }
}
