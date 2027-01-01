<?php

namespace App\Services;

use App\Models\Dispositivo;
use App\Models\DnsGrupo;
use App\Models\DnsServidor;
use App\Models\Maquina;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Configuração enviada ao DNS do app, listas públicas e registro de acessos. */
class BloqueioSites
{
    public static function nomes(): array
    {
        return array_map(fn ($c) => $c['nome'], config('dns.categorias')) + ['proprios' => 'Bloqueados por você'];
    }

    /** Aceita endereço colado do navegador; devolve só o domínio, ou null se não servir. */
    public static function dominio(string $t): ?string
    {
        $t = mb_strtolower(trim($t));
        $t = preg_replace('~^(https?://)?(www\.|\*\.)?~', '', $t);
        $t = rtrim(preg_split('~[/?#:]~', $t)[0], '.');
        $t = $t === '' ? false : idn_to_ascii($t, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return $t && strlen($t) <= 190 && preg_match('/^([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $t) ? $t : null;
    }

    /** No modo "em cada PC", o computador recebe só o grupo dele. */
    public function configuracao(DnsServidor $s, ?Maquina $m = null): array
    {
        if ($s->porPc()) {
            return $this->configuracaoPc($s, $s->grupos->firstWhere('id', $m->dns_grupo_id));
        }
        $avisou = $s->cliente->dns_aviso_em !== null;
        $listas = DB::table('dns_listas')->whereNotNull('hash')->pluck('hash', 'categoria');
        $usadas = $s->grupos->flatMap->categorias->unique()->intersect(array_keys(config('dns.categorias')))->sort()->values();
        $c = [
            'acima' => $s->acima ?: config('dns.acima'),
            'internos' => $s->internos ?? [],
            'grupos' => $s->grupos->map(fn ($g) => [
                'id' => $g->id, 'faixas' => $g->faixas, 'categorias' => $g->categorias, 'livre' => $g->livre, 'bloqueados' => $g->bloqueados, 'permitidos' => $g->permitidos,
                // Sem o aviso por escrito aos funcionários, nunca registra tudo.
                'registro' => $g->registro === 'tudo' && ! $avisou ? 'bloqueios' : $g->registro,
            ])->all(),
            'categorias' => (object) $usadas->mapWithKeys(fn ($k) => [$k => ['dominios' => config("dns.categorias.$k.dominios"), 'lista' => $listas[$k] ?? '']])->all(),
        ];

        return ['versao' => substr(hash('sha256', json_encode($c)), 0, 16)] + $c;
    }

    private function configuracaoPc(DnsServidor $s, DnsGrupo $g): array
    {
        $cats = array_values(array_intersect($g->categorias, array_keys(self::categorias('pc'))));
        $c = [
            'modo' => 'pc', 'sem_doh' => true, 'acima' => config('dns.acima'), 'internos' => [],
            'grupos' => [['id' => $g->id, 'faixas' => [], 'categorias' => $cats, 'livre' => $g->livre, 'bloqueados' => $g->bloqueados, 'permitidos' => $g->permitidos,
                // Só os sites bloqueados passam pelo app neste modo.
                'registro' => $g->registro === 'nenhum' ? 'nenhum' : 'bloqueios']],
            'categorias' => (object) collect($cats)->mapWithKeys(fn ($k) => [$k => ['dominios' => config("dns.categorias.$k.dominios"), 'lista' => '']])->all(),
        ];

        return ['versao' => substr(hash('sha256', json_encode($c)), 0, 16)] + $c;
    }

    /** Categorias que fazem sentido em cada modo. */
    public static function categorias(string $modo): array
    {
        return array_filter(config('dns.categorias'), fn ($c) => $modo !== 'pc' || $c['dominios']);
    }

    /** O "PC porteiro" vem antes: ele já atende a própria máquina. */
    public function deMaquina(Maquina $m): ?DnsServidor
    {
        return DnsServidor::with('grupos', 'cliente')->where('maquina_id', $m->id)->where('ativo', true)->first()
            ?? ($m->dns_grupo_id ? DnsServidor::with('grupos', 'cliente')->where('modo', 'pc')->where('ativo', true)->where('cliente_id', $m->cliente_id)->whereHas('grupos', fn ($q) => $q->where('id', $m->dns_grupo_id))->first() : null);
    }

    // ---- roteador

    /** No MikroTik, estas vêm do DNS da internet escolhido: a lista inteira não cabe na memória dele. */
    private const PELO_DNS = ['perigosos', 'adulto'];

    private static function dentro(string $d, array $mapa): bool
    {
        for ($x = $d; $x !== ''; $x = str_contains($x, '.') ? substr($x, strpos($x, '.') + 1) : '') {
            if (isset($mapa[$x])) {
                return true;
            }
        }

        return false;
    }

    /** Sites mantidos por nós e pelo técnico, sem as listas públicas. */
    public static function principais(DnsGrupo $g): array
    {
        $livres = array_flip($g->permitidos);
        $l = collect($g->categorias)->flatMap(fn ($k) => config("dns.categorias.$k.dominios") ?? [])->merge($g->bloqueados)->unique();

        return $l->reject(fn ($d) => self::dentro($d, $livres))->sort()->values()->all();
    }

    /** Escreve a lista no formato que cada roteador entende, sem carregar tudo na memória. */
    public function escreverLista(DnsServidor $s): void
    {
        echo '# '.config('sj.nome')."\n";
        $g = $s->grupos->first();
        if (! $s->ativo || ! $g) {
            return;
        }
        $linha = match ($s->modo) {
            'opnsense' => fn ($d) => "*.$d\n",
            'mikrotik' => fn ($d) => "0.0.0.0 $d\n0.0.0.0 www.$d\n",
            default => fn ($d) => "$d\n",
        };
        foreach ([...self::principais($g), 'use-application-dns.net', 'mask.icloud.com', 'mask-h2.icloud.com'] as $d) {
            echo $linha($d);
        }
        $cats = $s->modo === 'mikrotik' ? array_diff($g->categorias, self::PELO_DNS) : $g->categorias;
        $livres = array_flip($g->permitidos);
        foreach (DB::table('dns_listas')->whereIn('categoria', $cats)->whereNotNull('hash')->orderBy('categoria')->pluck('hash') as $h) {
            $z = @gzopen(Storage::disk('local')->path("listas/$h.gz"), 'rb');
            if (! $z) {
                continue;
            }
            while (($d = gzgets($z, 1024)) !== false) {
                $d = trim($d);
                if ($d !== '' && (! $livres || ! self::dentro($d, $livres))) {
                    echo $linha($d);
                }
            }
            gzclose($z);
        }
    }

    /** RouterOS 7.15 ou mais novo: o próprio roteador bloqueia. Sem IPs no grupo, vale para a rede toda. */
    public static function scriptNoRoteador(DnsServidor $s, string $router, string $rede): array
    {
        $g = $s->grupos->first();
        $acima = match (true) {
            in_array('adulto', $g->categorias, true) => '1.1.1.3,1.0.0.3',
            in_array('perigosos', $g->categorias, true) => '1.1.1.2,1.0.0.2',
            default => '1.1.1.1,9.9.9.9',
        };
        $c = 'comment="SJ-DNS"';
        $limpa = implode("\n", array_map(fn ($x) => "$x remove [find $c]", ['/ip firewall filter', '/ip firewall nat', '/ip firewall address-list', '/tool netwatch', '/ip dns static']))
            ."\n/ip dns adlist remove [find url~\"/bloqueio/\"]";
        $l = ['# 1. Tira uma instalação anterior', $limpa, '', '# 2. DNS do roteador',
            '/ip dhcp-client set [find] use-peer-dns=no', '/interface pppoe-client set [find] use-peer-dns=no',
            "/ip dns set servers=$acima allow-remote-requests=yes use-doh-server=\"\" cache-size=20480KiB", '', '# 3. Sites liberados e bloqueados, com tudo abaixo deles'];
        foreach ($s->internos ?? [] as $i) {
            $l[] = "/ip dns static add name={$i['dominio']} type=FWD forward-to={$i['servidor']} match-subdomain=yes $c";
        }
        // O balanceamento de links usa os mesmos nomes: o bloqueio vence.
        $l[] = ':foreach d in={'.implode(';', array_map(fn ($d) => "\"$d\"", self::principais($g) ?: ['nada'])).'} do={/ip dns static remove [find name=$d comment="SJ-LINK site"]}';
        foreach ($g->permitidos as $d) {
            $l[] = "/ip dns static add name=$d type=FWD forward-to=1.1.1.1 match-subdomain=yes $c";
        }
        foreach ([...self::principais($g), 'use-application-dns.net', 'mask.icloud.com', 'mask-h2.icloud.com'] as $d) {
            $l[] = "/ip dns static add name=$d type=NXDOMAIN match-subdomain=yes $c";
        }
        array_push($l, '', '# 4. Lista que se atualiza pelo painel', "/ip dns adlist add url=\"{$s->endereco()}\" ssl-verify=no", '', '# 5. Só a rede interna usa o DNS do roteador');
        foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'] as $r) {
            $l[] = "/ip firewall address-list add list=SJ-REDES address=$r $c";
        }
        $regra = fn ($onde, $x) => ":do { $onde add $x $c place-before=0 } on-error={ $onde add $x $c }";
        foreach (['udp', 'tcp'] as $p) {
            $l[] = $regra('/ip firewall filter', "chain=input action=drop protocol=$p dst-port=53 src-address-list=!SJ-REDES");
        }
        array_push($l, '', $g->faixas ? '# 6. Só estes computadores têm bloqueio; os demais usam DNS público' : '# 6. Ninguém escapa usando outro DNS');
        foreach ($g->faixas as $f) {
            $l[] = "/ip firewall address-list add list=SJ-BLOQUEADOS address=$f $c";
        }
        $quem = "src-address=$rede".($g->faixas ? ' src-address-list=SJ-BLOQUEADOS' : '');
        foreach (['udp', 'tcp'] as $p) {
            $l[] = $regra('/ip firewall nat', "chain=dstnat action=redirect to-ports=53 protocol=$p dst-port=53 $quem dst-address-list=!SJ-REDES");
            if ($g->faixas) {
                $l[] = $regra('/ip firewall nat', "chain=dstnat action=dst-nat to-addresses=9.9.9.9 to-ports=53 protocol=$p dst-port=53 src-address=$rede src-address-list=!SJ-BLOQUEADOS dst-address=$router");
            }
            $l[] = $regra('/ip firewall filter', "chain=forward action=drop protocol=$p dst-port=853 $quem");
        }
        if ($s->internos) {
            array_push($l, '', '# 7. Com servidor de domínio, o DNS entregue aos aparelhos não muda');
        } else {
            array_push($l, '', '# 7. Os aparelhos usam o roteador como DNS', "/ip dhcp-server network set [find where gateway=$router] dns-server=$router");
        }
        $l[] = '/ip dns cache flush';

        return [implode("\n", $l), $limpa."\n/ip dns set servers=9.9.9.9,1.1.1.1\n/ip dns cache flush"];
    }

    // ---- listas

    public function atualizarListas(bool $soFaltando = false): array
    {
        $emUso = DB::table('dns_grupos')->join('dns_servidores', 'dns_servidores.id', '=', 'dns_grupos.servidor_id')->where('ativo', true)->where('modo', '!=', 'pc')->pluck('categorias')->flatMap(fn ($x) => json_decode($x, true))->unique();
        $r = [];
        foreach (config('dns.categorias') as $k => $c) {
            $a = DB::table('dns_listas')->where('categoria', $k)->first();
            if (! $c['listas'] || ! $emUso->contains($k) || ($soFaltando && ($a?->hash || ($a?->tentada_em && now()->subMinutes(30)->lt($a->tentada_em))))) {
                continue;
            }
            DB::table('dns_listas')->updateOrInsert(['categoria' => $k], ['tentada_em' => now()]);
            try {
                [$hash, $total] = $this->montar($c['listas'], (int) ($a->total ?? 0));
                DB::table('dns_listas')->where('categoria', $k)->update(['hash' => $hash, 'total' => $total, 'atualizada_em' => now(), 'erro' => null]);
                $r[$k] = "$total sites";
            } catch (Throwable $e) {
                // Continua com a lista anterior.
                DB::table('dns_listas')->where('categoria', $k)->update(['erro' => mb_substr($e->getMessage(), 0, 250)]);
                $r[$k] = 'erro: '.$e->getMessage();
            }
        }
        // Quem ainda não trocou de versão pode estar baixando a antiga: espera uma semana.
        $d = Storage::disk('local');
        $atuais = DB::table('dns_listas')->pluck('hash')->filter()->all();
        foreach ($d->files('listas') as $f) {
            if (! in_array(basename($f, '.gz'), $atuais, true) && $d->lastModified($f) < now()->subWeek()->timestamp) {
                $d->delete($f);
            }
        }

        return $r;
    }

    private function montar(array $urls, int $antes): array
    {
        $d = Storage::disk('local');
        $d->makeDirectory('listas');
        $tmp = $d->path('listas/'.bin2hex(random_bytes(8)).'.tmp');
        $prot = array_flip(config('dns.protegidos'));
        $total = 0;
        try {
            // Nome do arquivo e data não entram no gz: mesma lista, mesmo hash.
            $z = gzopen($tmp, 'wb6');
            foreach ($urls as $u) {
                $baixado = $tmp.'.baixado';
                Http::timeout(300)->connectTimeout(20)->retry(2, 2000)->sink($baixado)->get($u)->throw();
                $f = fopen($baixado, 'rb');
                while (($l = fgets($f, 1024)) !== false) {
                    if (preg_match('/^(?:0\.0\.0\.0|127\.0\.0\.1)\s+(?:www\.)?((?:[a-z0-9_-]{1,63}\.)+[a-z0-9-]{2,63})\s*(?:#.*)?$/i', $l, $m) && ! isset($prot[$n = strtolower($m[1])]) && strlen($n) <= 190) {
                        gzwrite($z, $n."\n");
                        $total++;
                    }
                }
                fclose($f);
                unlink($baixado);
            }
            gzclose($z);
            if ($total < 100 || $total < $antes / 2) {
                throw new RuntimeException("A lista veio menor que o esperado ($total sites). Mantida a anterior.");
            }
            $hash = hash_file('sha256', $tmp);
            rename($tmp, $d->path("listas/$hash.gz"));
            chmod($d->path("listas/$hash.gz"), 0644);

            return [$hash, $total];
        } finally {
            foreach ([$tmp, $tmp.'.baixado'] as $x) {
                if (is_file($x)) {
                    unlink($x);
                }
            }
        }
    }

    // ---- registros

    public function registrar(DnsServidor $s, array $itens, ?Maquina $m = null): int
    {
        $tudo = $s->cliente->dns_aviso_em !== null;
        $cats = self::nomes();
        $soma = [];
        foreach ($itens as $i) {
            if ($s->porPc()) {
                $i['ip'] = 'pc-'.$m->id;
            }
            $c = (string) ($i['categoria'] ?? '');
            $h = (int) $i['hora'];
            if (($c === '' && ! $tudo) || ($c !== '' && ! isset($cats[$c])) || $h > now()->addHour()->timestamp || $h < now()->subDays(8)->timestamp) {
                continue;
            }
            $hora = now()->setTimestamp($h)->startOfHour()->format('Y-m-d H:i:s');
            $k = "$hora|{$i['ip']}|{$i['dominio']}|$c";
            $soma[$k] ??= ['servidor_id' => $s->id, 'hora' => $hora, 'ip' => $i['ip'], 'dominio' => $i['dominio'], 'categoria' => $c, 'total' => 0];
            $soma[$k]['total'] += (int) $i['n'];
        }
        foreach (array_chunk(array_values($soma), 500) as $l) {
            DB::table('dns_acessos')->upsert($l, ['servidor_id', 'hora', 'ip', 'dominio', 'categoria'], ['total' => DB::raw('dns_acessos.total + excluded.total')]);
        }

        return count($soma);
    }

    /** IP => nome, do mais confiável para o menos: digitado, app instalado, dispositivo cadastrado, DHCP. */
    public function aparelhos(DnsServidor $s): array
    {
        if ($s->porPc()) {
            return Maquina::where('cliente_id', $s->cliente_id)->get()->mapWithKeys(fn ($m) => ["pc-{$m->id}" => $m->titulo()])->all();
        }

        return DB::table('dns_aparelhos')->where('servidor_id', $s->id)->pluck('nome', 'ip')->all() + $this->nomesDaRede($s->cliente_id, $s->maquina?->unidade_id);
    }

    /** Nome de cada IP da rede do cliente. */
    public function nomesDaRede(int $cliente, ?int $u): array
    {
        $disp = Dispositivo::where('cliente_id', $cliente)->where('unidade_id', $u)->get();
        $n = [];
        foreach ($disp as $d) {
            foreach ($d->dados['dhcp'] ?? [] as $l) {
                if (! empty($l['ip']) && ! empty($l['nome'])) {
                    $n[$l['ip']] = $l['nome'];
                }
            }
        }
        foreach ($disp as $d) {
            $n[$d->ip] = $d->nome;
        }
        foreach (Maquina::where('cliente_id', $cliente)->where('unidade_id', $u)->whereNull('desvinculada_em')->get() as $m) {
            foreach ($m->inventario['rede'] ?? [] as $r) {
                foreach ($r['ips'] ?? [] as $ip) {
                    $n[$ip] = $m->titulo();
                }
            }
        }

        return $n;
    }

    public function relatorio(DnsServidor $s, CarbonInterface $de, CarbonInterface $ate, ?string $ip = null, int $limite = 30): array
    {
        $q = fn () => DB::table('dns_acessos')->where('servidor_id', $s->id)->whereBetween('hora', [$de, $ate])->when($ip, fn ($x) => $x->where('ip', $ip));
        $top = fn ($b) => $q()->where('categoria', $b ? '!=' : '=', '')->groupBy('dominio')->selectRaw('dominio, max(categoria) as categoria, sum(total) as total, count(distinct ip) as aparelhos, max(hora) as ultimo')->orderByDesc('total')->orderBy('dominio')->limit($limite)->get();
        $hora = array_fill(0, 24, ['a' => 0, 'b' => 0]);
        foreach ($q()->groupBy('hora')->selectRaw("hora, sum(case when categoria = '' then total else 0 end) as a, sum(case when categoria <> '' then total else 0 end) as b")->get() as $x) {
            $h = (int) substr($x->hora, 11, 2);
            $hora[$h]['a'] += (int) $x->a;
            $hora[$h]['b'] += (int) $x->b;
        }

        return [
            's' => $s, 'de' => $de, 'ate' => $ate, 'ip' => $ip, 'nomes' => $this->aparelhos($s), 'cats' => self::nomes(),
            'acessados' => $top(false), 'bloqueados' => $top(true), 'horas' => $hora,
            'porAparelho' => $q()->groupBy('ip')->selectRaw("ip, sum(case when categoria = '' then total else 0 end) as acessos, sum(case when categoria <> '' then total else 0 end) as bloqueios, sum(case when categoria = 'perigosos' then total else 0 end) as perigosos")->orderByDesc('acessos')->orderByDesc('bloqueios')->limit(100)->get(),
            'porCategoria' => $q()->where('categoria', '!=', '')->groupBy('categoria')->selectRaw('categoria, sum(total) as total')->orderByDesc('total')->pluck('total', 'categoria'),
        ];
    }

    /** Comandos para o RouterOS 7. Se o servidor parar, o roteador volta sozinho a usar um DNS público. */
    public static function scriptMikrotik(string $srv, string $router, string $rede): array
    {
        $up = "/ip dns set servers=$srv; /ip dns cache flush";
        $down = '/ip dns set servers=9.9.9.9,1.1.1.1; /ip dns cache flush';
        $limpa = "/ip firewall filter remove [find comment=\"SJ-DNS\"]\n/ip firewall address-list remove [find comment=\"SJ-DNS\"]\n/tool netwatch remove [find comment=\"SJ-DNS\"]";
        $regra = fn ($chain, $prot, $resto) => ":do { /ip firewall filter add chain=$chain action=drop protocol=$prot $resto comment=\"SJ-DNS\" place-before=0 } on-error={ /ip firewall filter add chain=$chain action=drop protocol=$prot $resto comment=\"SJ-DNS\" }";
        $l = ['# 1. Tira uma instalação anterior', $limpa, '', '# 2. O roteador usa o DNS com bloqueio e serve de reserva para a rede',
            '/ip dhcp-client set [find] use-peer-dns=no', '/interface pppoe-client set [find] use-peer-dns=no',
            "/ip dns set servers=$srv allow-remote-requests=yes use-doh-server=\"\"", '', '# 3. Só a rede interna pode usar o DNS do roteador, e ninguém usa DNS de fora',
            "/ip firewall address-list add list=SJ-DNS-LIVRE address=$srv comment=\"SJ-DNS\""];
        foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'] as $r) {
            $l[] = "/ip firewall address-list add list=SJ-REDES address=$r comment=\"SJ-DNS\"";
        }
        foreach (['udp', 'tcp'] as $p) {
            $l[] = $regra('input', $p, 'dst-port=53 src-address-list=!SJ-REDES');
            $l[] = $regra('forward', $p, "dst-port=53,853 src-address=$rede src-address-list=!SJ-DNS-LIVRE dst-address-list=!SJ-REDES");
        }
        array_push($l, '', '# 4. Se o servidor parar, usa DNS público até ele voltar',
            "/tool netwatch add host=$srv type=tcp-conn port=53 interval=30s timeout=3s up-script=\"$up\" down-script=\"$down\" comment=\"SJ-DNS\"", '',
            '# 5. Entrega o DNS novo aos aparelhos', "/ip dhcp-server network set [find where gateway=$router] dns-server=$srv,$router");

        return [implode("\n", $l), $limpa."\n/ip dns set servers=9.9.9.9,1.1.1.1\n/ip dhcp-server network set [find where gateway=$router] dns-server=$router"];
    }
}
