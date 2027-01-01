package main

import (
	"context"
	"encoding/json"
	"errors"
	"math/rand/v2"
	"os"
	"strings"
	"time"
)

type Disco struct {
	Nome  string  `json:"nome"`
	Total uint64  `json:"total"`
	Uso   float64 `json:"uso"`
}

// Ponteiro nulo quer dizer "não foi possível ler", diferente de desligado.
type Seguranca struct {
	Antivirus     *bool  `json:"antivirus"`
	AntivirusNome string `json:"antivirus_nome,omitempty"`
	Firewall      *bool  `json:"firewall"`
}

type Status struct {
	VersaoApp   string          `json:"versao_app"`
	Nome        string          `json:"nome"`
	CPU         float64         `json:"cpu"`
	Memoria     float64         `json:"memoria"`
	LigadaHa    uint64          `json:"ligada_ha"`
	Discos      []Disco         `json:"discos"`
	Seguranca   *Seguranca      `json:"seguranca,omitempty"`
	Testes      []Verificacao   `json:"verificacoes,omitempty"`
	Detalhes    []Detalhe       `json:"detalhes,omitempty"`
	Eventos     []Evento        `json:"eventos,omitempty"`
	Vizinhos    []Vizinho       `json:"vizinhos,omitempty"`
	Servicos    []Servico       `json:"servicos,omitempty"`
	VMs         []VM            `json:"vms,omitempty"`
	Temperatura *float64        `json:"temperatura,omitempty"`
	RustDesk    string          `json:"rustdesk_id,omitempty"`
	DNS         *EstadoDNS      `json:"dns,omitempty"`
	Protecao    *EstadoProtecao `json:"protecao,omitempty"`
	Arquivos    *EstadoArquivos `json:"arquivos,omitempty"`
	Trafego     *Trafego        `json:"trafego,omitempty"`
	Copia       *EstadoCopia    `json:"copia,omitempty"`
	WinUpdate   *EstadoWU       `json:"win_update,omitempty"`
	Queda       *Queda          `json:"queda,omitempty"`
	Nobreak     *Nobreak        `json:"nobreak,omitempty"`
	Recusada    string          `json:"recusada,omitempty"` // versão do app que não funcionou aqui
}

type Rede struct {
	Nome string   `json:"nome"`
	MAC  string   `json:"mac"`
	IPs  []string `json:"ips"`
}

type Programa struct {
	Nome   string `json:"nome"`
	Versao string `json:"versao"`
}

type Inventario struct {
	Fabricante    string        `json:"fabricante"`
	Modelo        string        `json:"modelo"`
	Serie         string        `json:"serie"`
	Processador   string        `json:"processador"`
	Nucleos       int           `json:"nucleos"`
	MemoriaTotal  uint64        `json:"memoria_total"`
	Arquitetura   string        `json:"arquitetura"`
	SistemaVersao string        `json:"sistema_versao"`
	Atualizacoes  *Atualizacoes `json:"atualizacoes,omitempty"`
	Rede          []Rede        `json:"rede"`
	Programas     []Programa    `json:"programas"`
	Fisicos       []DiscoFisico `json:"discos_fisicos,omitempty"`
}

// Atualizações do sistema ainda não instaladas.
type Atualizacoes struct {
	Pendentes int  `json:"pendentes"`
	Seguranca int  `json:"seguranca"`
	Reiniciar bool `json:"reiniciar"`
}

type cpuTempos struct{ ocioso, total uint64 }

func usoCPU(a, b cpuTempos) float64 {
	if b.total <= a.total || b.ocioso < a.ocioso {
		return 0
	}
	return pct(float64(b.total-a.total)-float64(b.ocioso-a.ocioso), float64(b.total-a.total))
}

func pct(parte, todo float64) float64 {
	if todo <= 0 {
		return 0
	}
	return float64(int(min(100, max(0, parte/todo*100))*10+0.5)) / 10
}

func coletarStatus(cpu float64) Status {
	d := discos()
	if len(d) > 32 {
		d = d[:32]
	}
	return Status{VersaoApp: versao, Nome: nomeMaquina(), CPU: cpu, Memoria: usoMemoria(), LigadaHa: ligadaHa(), Discos: d}
}

func espera(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-t.C:
		return true
	}
}

// Igual a espera, mas um alerta urgente interrompe a pausa.
func esperaOu(ctx context.Context, d time.Duration, acorda <-chan struct{}) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-acorda:
	case <-t.C:
	}
	return true
}

func rodar(ctx context.Context) error {
	c, err := lerConfig()
	if err != nil {
		return err
	}
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	if err := conferirVersao(exe); err != nil {
		return err
	}
	registrar("Iniciado, versão %s, painel %s", versao, c.Servidor)
	sdns := novoDNS(c.Servidor)
	defer sdns.parar()
	sdns.carregar()
	prot := novaProtecao(c.Servidor)
	defer prot.encerrar()
	go senhaDoSuporte.rodar(ctx)
	prot.carregar()
	arqs := novoAuditor()
	var fraquezas []Fraqueza
	protegida := false
	aj := Ajustes{IntervaloStatus: 60, IntervaloInventario: 21600}
	tipo, _ := sistema()
	// As leituras de segurança custam mais: 5 min em servidor, 15 em estação.
	intLento := 15 * time.Minute
	if tipo == "servidor" {
		intLento = 5 * time.Minute
	}
	var ultInv, ultLento, ultViz, ultReg, ultFraco time.Time
	var pendentes []Evento
	var confRD ConfRustDesk
	var acesso string
	desde := time.Now()
	antes := temposCPU()
	var rede medidorRede
	rede.medir(contadoresRede(), time.Now())
	if !espera(ctx, 3*time.Second) {
		return nil
	}
	falhas := 0
	aprovada := false
	inicio := time.Now()
	var copia guardaCopia
	wu := novoAtualizadorWU(exe)
	quedas := novoVigiaQuedas(exe)
	energia := novoVigiaNobreak()
	go energia.rodar(ctx)
	var alvos []Alvo
	var servicos []string
	for {
		agora := temposCPU()
		s := coletarStatus(usoCPU(antes, agora))
		antes = agora
		s.Trafego = rede.medir(contadoresRede(), time.Now())
		lento := intLento
		if protegida {
			// Com a resposta automática ligada, os registros de ataque são lidos mais vezes.
			lento = min(intLento, 2*time.Minute)
		}
		if time.Since(ultLento) >= lento {
			ini := time.Now()
			l := coletaLenta(desde)
			desde, ultLento = ini, ini
			s.Seguranca, s.Temperatura, s.VMs = l.Seguranca, l.Temperatura, l.VMs
			s.RustDesk = idRustDesk()
			if s.RustDesk != "" {
				acesso = s.RustDesk
			}
			pendentes = append(pendentes, l.Eventos...)
		}
		pendentes = append(pendentes, senhaDoSuporte.tirarEventos()...)
		pendentes = append(pendentes, energia.tirarEventos()...)
		s.Nobreak = energia.situacao()
		s.Servicos = estadoServicos(servicos)
		s.Testes = verificar(alvos)
		var ev []Evento
		s.Detalhes, ev = detalhar(alvos)
		pendentes = append(pendentes, ev...)
		comViz := len(alvos) > 0 && time.Since(ultViz) >= 10*time.Minute
		if comViz {
			s.Vizinhos = lerVizinhos(tabelaARP())
		}
		pendentes = juntarEventos(append(pendentes, prot.tirarEventos()...))
		s.Eventos = pendentes
		s.DNS = sdns.situacao()
		if protegida && (fraquezas == nil || time.Since(ultFraco) >= time.Hour) {
			fraquezas, ultFraco = lerFraquezas(), time.Now()
		}
		s.Protecao = prot.situacao(fraquezas)
		s.Arquivos = arqs.situacao()
		s.Copia = copia.situacao()
		s.WinUpdate = wu.situacao()
		s.Queda = quedas.conferir()
		s.Recusada = lerMarca(exe).Recusada
		aj = Ajustes{IntervaloStatus: aj.IntervaloStatus, IntervaloInventario: aj.IntervaloInventario}
		err := enviar(c.Servidor, c.Token, "status", s, &aj)
		pausa := time.Duration(min(3600, max(30, aj.IntervaloStatus))) * time.Second
		if err != nil && s.Protecao != nil && s.Protecao.Local {
			// Acabou de se isolar: o painel precisa saber logo.
			pausa = 5 * time.Second
		}
		switch {
		case errors.Is(err, errNaoAutorizado):
			registrar("Máquina não autorizada; nova tentativa em 15 min")
			sdns.repassar.Store(true)
			pausa = 15 * time.Minute
		case err != nil:
			if falhas%30 == 0 {
				registrar("Falha no envio: %v", err)
			}
			falhas++
			// O painel está no ar e recusa os dados desta versão: ela não serve.
			var ep *erroPainel
			if !aprovada && errors.As(err, &ep) && ep.codigo == 422 && time.Since(inicio) > 15*time.Minute && lerMarca(exe).Para == versao {
				if err := voltarVersao(exe, "não conseguiu falar com o painel"); err != nil {
					return err
				}
			}
		default:
			// Sem conexão, segue com as últimas listas recebidas.
			energia.entregue(pendentes)
			energia.ajustar(aj.Nobreak)
			alvos, servicos, pendentes = aj.Alvos, aj.Servicos, nil
			if comViz {
				ultViz = time.Now()
			}
			if falhas > 0 {
				registrar("Conexão restabelecida")
			}
			falhas = 0
			if !aprovada {
				aprovarVersao(exe)
				aprovada = true
			}
			copia.ajustar(c, aj.Copia)
			wu.ajustar(aj.WinUpdate)
			if s.Queda != nil {
				quedas.entregue()
			}
			if wu.tirarTerminou() {
				ultInv = time.Time{} // mostra logo o que ainda falta
			}
			gravarEstado(c.Cliente, acesso)
			sdns.repassar.Store(false)
			sdns.ajustar(c, aj.DNS)
			prot.ajustar(aj.Protecao, s.Protecao)
			protegida = aj.Protecao != nil
			arqs.ajustar(aj.Arquivos)
			arqs.rodada(c)
			if time.Since(ultReg) >= 5*time.Minute {
				sdns.enviarRegistros(c)
				ultReg = time.Now()
			}
			if aj.RustDesk != nil && *aj.RustDesk != confRD && configurarRustDesk(*aj.RustDesk) {
				confRD = *aj.RustDesk
			}
			for _, cmd := range aj.Comandos {
				if strings.HasPrefix(cmd.Tipo, "fraqueza_") {
					fraquezas = nil
				}
				if err := enviar(c.Servidor, c.Token, "resultado", executarComando(cmd, servicos), nil); err != nil {
					registrar("Resultado do comando não enviado: %v", err)
				}
			}
			if time.Since(ultInv) >= time.Duration(max(3600, aj.IntervaloInventario))*time.Second {
				if err := enviar(c.Servidor, c.Token, "inventario", coletarInventario(), nil); err != nil {
					registrar("Falha no inventário: %v", err)
				} else {
					ultInv = time.Now()
				}
			}
			// Trocar o app no meio cortaria a instalação do Windows.
			if aj.Atualizacao != nil && !wu.ocupado() {
				if err := atualizar(c.Servidor, *aj.Atualizacao); errors.Is(err, errReiniciar) {
					return err
				} else if err != nil {
					registrar("Atualização: %v", err)
				}
			}
		}
		// Pequena variação evita que todas as máquinas enviem no mesmo segundo.
		if !esperaOu(ctx, pausa+time.Duration(rand.IntN(5000))*time.Millisecond, prot.acorda) {
			registrar("Encerrado")
			return nil
		}
	}
}

type Lenta struct {
	Seguranca   *Seguranca
	Temperatura *float64
	VMs         []VM
	Eventos     []Evento
}

func coletarInventario() Inventario {
	i := inventario()
	for _, p := range []*string{&i.Fabricante, &i.Modelo, &i.Serie, &i.SistemaVersao} {
		*p = cortar(*p, 150)
	}
	i.Processador = cortar(strings.Join(strings.Fields(i.Processador), " "), 200)
	if len(i.Programas) > 5000 {
		i.Programas = i.Programas[:5000]
	}
	for k := range i.Programas {
		i.Programas[k] = Programa{cortar(i.Programas[k].Nome, 250), cortar(i.Programas[k].Versao, 120)}
	}
	i.Rede = redes()
	i.Atualizacoes = atualizacoesPendentes()
	i.Fisicos = discosFisicos()
	return i
}

func mostrarColeta() error {
	a := temposCPU()
	time.Sleep(time.Second)
	s := coletarStatus(usoCPU(a, temposCPU()))
	l := coletaLenta(time.Now().Add(-time.Hour))
	s.Seguranca, s.Temperatura, s.VMs, s.Eventos = l.Seguranca, l.Temperatura, l.VMs, l.Eventos
	s.RustDesk = idRustDesk()
	e := json.NewEncoder(os.Stdout)
	e.SetIndent("", "  ")
	return e.Encode(map[string]any{"status": s, "inventario": coletarInventario()})
}
