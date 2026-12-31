package main

import (
	"encoding/xml"
	"errors"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Registro de quem apaga, altera ou renomeia arquivos nas pastas escolhidas.
// A fonte é a auditoria do próprio Windows; o conteúdo dos arquivos nunca é lido.

type ConfArquivos struct {
	Pastas []string `json:"pastas"`
}

type EstadoArquivos struct {
	OK     bool   `json:"ok"`
	Erro   string `json:"erro,omitempty"`
	Pastas int    `json:"pastas"`
}

type ItemArquivo struct {
	Em       int64  `json:"em"`
	Acao     string `json:"acao"` // apagado, alterado ou movido
	Caminho  string `json:"caminho"`
	Usuario  string `json:"usuario"`
	IP       string `json:"ip,omitempty"`
	Programa string `json:"programa,omitempty"`
}

type registroWin struct {
	ID     int    `xml:"System>EventID"`
	Numero uint64 `xml:"System>EventRecordID"`
	Quando struct {
		T string `xml:"SystemTime,attr"`
	} `xml:"System>TimeCreated"`
	Dados []struct {
		Nome  string `xml:"Name,attr"`
		Valor string `xml:",chardata"`
	} `xml:"EventData>Data"`
}

func (r registroWin) dado(n string) string {
	for _, d := range r.Dados {
		if d.Nome == n {
			return strings.TrimSpace(d.Valor)
		}
	}
	return ""
}

// O wevtutil devolve vários <Event> seguidos, sem raiz.
func lerRegistros(r io.Reader) ([]registroWin, error) {
	d := xml.NewDecoder(io.MultiReader(strings.NewReader("<l>"), r, strings.NewReader("</l>")))
	d.Strict = false
	var l []registroWin
	for {
		t, err := d.Token()
		if errors.Is(err, io.EOF) {
			return l, nil
		}
		if err != nil {
			return l, err
		}
		if s, ok := t.(xml.StartElement); ok && s.Name.Local == "Event" {
			var x registroWin
			if err := d.DecodeElement(&x, &s); err != nil {
				return l, err
			}
			l = append(l, x)
		}
	}
}

type acessoArquivo struct {
	numero                   uint64
	em                       time.Time
	caminho, usuario, sessao string
	alca, processo, programa string
	apagou, escreveu, sumiu  bool
}

type auditorArquivos struct {
	mu       sync.Mutex
	pastas   []string
	ultimo   uint64
	sessoes  map[string]string // sessão do Windows => IP de quem conectou
	pendente []acessoArquivo
	recentes map[string]time.Time
	fila     []ItemArquivo
	erro     string
	ligado   bool
	mexendo  bool
	conferiu time.Time
	// Situação atual do caminho: 0 não existe, 1 arquivo, 2 pasta.
	existe   func(string) int
	rodando  bool
	comecou  bool
	gravado  uint64
	marcador string
}

func novoAuditor() *auditorArquivos {
	return &auditorArquivos{sessoes: map[string]string{}, recentes: map[string]time.Time{}, marcador: filepath.Join(pastaDados(), "arquivos", "ultimo"), existe: func(p string) int {
		i, err := os.Lstat(p)
		switch {
		case errors.Is(err, os.ErrNotExist):
			return 0
		case err == nil && i.IsDir():
			return 2
		}
		return 1
	}}
}

const (
	acessoApagar   = 0x10000
	acessoEscrever = 0x2 | 0x4
	maxFila        = 20000
	// Programas como o Word apagam e recriam o arquivo ao salvar: espera assentar antes de concluir.
	assentar = 15 * time.Second
)

func arquivoTemporario(p string) bool {
	b := strings.ToLower(p[strings.LastIndexAny(p, `\/`)+1:])
	e := filepath.Ext(b)
	return b == "" || strings.HasPrefix(b, "~") || b == "thumbs.db" || b == "desktop.ini" || slices.Contains(nomesIscas, b) ||
		slices.Contains([]string{".tmp", ".temp", ".lock", ".laccdb", ".ldb", ".crdownload", ".partial", ".swp"}, e) ||
		// O Office cria nomes de 8 letras e números, sem extensão, ao salvar pela rede.
		e == "" && len(b) == 8 && strings.Trim(b, "0123456789abcdef") == ""
}

func (a *auditorArquivos) dentro(p string) bool {
	x := strings.ToLower(p)
	for _, d := range a.pastas {
		if strings.HasPrefix(x, strings.ToLower(strings.TrimRight(d, `\`))+`\`) {
			return true
		}
	}
	return false
}

// receber interpreta os registros na ordem em que aconteceram.
func (a *auditorArquivos) receber(l []registroWin) {
	a.mu.Lock()
	defer a.mu.Unlock()
	for _, r := range l {
		switch r.ID {
		case 4624:
			if ip := r.dado("IpAddress"); ip != "" && ip != "-" && ip != "::1" && !strings.HasPrefix(ip, "127.") {
				if len(a.sessoes) > 20000 {
					clear(a.sessoes)
				}
				a.sessoes[r.dado("TargetLogonId")] = strings.TrimPrefix(ip, "::ffff:")
			}
		case 4663:
			u, p := r.dado("SubjectUserName"), r.dado("ObjectName")
			m, _ := strconv.ParseUint(strings.TrimPrefix(r.dado("AccessMask"), "0x"), 16, 64)
			// Conta terminada em $ é do próprio Windows: antivírus, backup, indexação.
			if m&(acessoApagar|acessoEscrever) == 0 || strings.HasSuffix(u, "$") || !a.dentro(p) || arquivoTemporario(p) {
				continue
			}
			em, err := time.Parse(time.RFC3339Nano, r.Quando.T)
			if err != nil {
				em = time.Now()
			}
			prog := r.dado("ProcessName")
			a.pendente = append(a.pendente, acessoArquivo{numero: r.Numero, em: em, caminho: p, usuario: nomeUsuario(r.dado("SubjectDomainName"), u), sessao: r.dado("SubjectLogonId"),
				alca: r.dado("HandleId"), processo: r.dado("ProcessId"), programa: prog[strings.LastIndexByte(prog, '\\')+1:], apagou: m&acessoApagar != 0, escreveu: m&acessoEscrever != 0})
		case 4660:
			// "Objeto excluído" só traz o identificador: casa com o acesso anterior.
			for i := len(a.pendente) - 1; i >= 0; i-- {
				x := &a.pendente[i]
				if x.alca == r.dado("HandleId") && x.processo == r.dado("ProcessId") && x.sessao == r.dado("SubjectLogonId") && x.apagou {
					x.sumiu = true
					break
				}
			}
		}
	}
	if len(a.pendente) > 50000 {
		a.pendente = a.pendente[len(a.pendente)-50000:]
	}
}

func nomeUsuario(dominio, u string) string {
	if dominio == "" || dominio == "-" {
		return cortar(u, 120)
	}
	return cortar(dominio+`\`+u, 120)
}

// concluir decide o que cada acesso foi, depois de o arquivo assentar.
func (a *auditorArquivos) concluir(agora time.Time) {
	a.mu.Lock()
	defer a.mu.Unlock()
	resto := a.pendente[:0]
	for k, t := range a.recentes {
		if agora.Sub(t) > 10*time.Minute {
			delete(a.recentes, k)
		}
	}
	for _, x := range a.pendente {
		if agora.Sub(x.em) < assentar {
			resto = append(resto, x)
			continue
		}
		acao := ""
		tem := a.existe(x.caminho)
		switch {
		case x.sumiu && tem == 0:
			acao = "apagado"
		case x.sumiu && tem == 1, x.escreveu && tem == 1:
			// Apagado e já de volta é o jeito de alguns programas salvarem.
			acao = "alterado"
		case x.apagou && tem == 0:
			acao = "movido"
		}
		if acao == "" {
			continue
		}
		// Salvar várias vezes seguidas vira uma linha a cada 10 minutos.
		k := acao + "|" + x.usuario + "|" + strings.ToLower(x.caminho)
		if _, ok := a.recentes[k]; ok {
			continue
		}
		a.recentes[k] = agora
		if len(a.fila) < maxFila {
			a.fila = append(a.fila, ItemArquivo{x.em.Unix(), acao, cortar(x.caminho, 500), x.usuario, a.sessoes[x.sessao], cortar(x.programa, 80)})
		}
	}
	a.pendente = resto
}

func (a *auditorArquivos) enviar(c *Config) {
	for range 10 {
		a.mu.Lock()
		n := min(len(a.fila), 1000)
		l := slices.Clone(a.fila[:n])
		a.mu.Unlock()
		if n == 0 {
			return
		}
		if err := enviar(c.Servidor, c.Token, "arquivos", map[string]any{"itens": l}, nil); err != nil {
			registrar("Registro de arquivos não enviado: %v", err)
			return
		}
		a.mu.Lock()
		a.fila = a.fila[n:]
		a.mu.Unlock()
	}
}

func (a *auditorArquivos) situacao() *EstadoArquivos {
	a.mu.Lock()
	defer a.mu.Unlock()
	if !a.ligado {
		return nil
	}
	return &EstadoArquivos{a.erro == "", cortar(a.erro, 240), len(a.pastas)}
}

// ajustar liga, muda ou desliga. Marcar as pastas pode demorar em servidor grande: roda em segundo plano.
func (a *auditorArquivos) ajustar(c *ConfArquivos) {
	var quer []string
	if c != nil {
		quer = c.Pastas
	}
	a.mu.Lock()
	// Uma vez por hora confere de novo: uma política do domínio pode desligar a auditoria.
	if a.mexendo || a.comecou && a.ligado == (c != nil) && slices.Equal(quer, a.pastas) && (c == nil || time.Since(a.conferiu) < time.Hour) {
		a.mu.Unlock()
		return
	}
	a.mexendo = true
	primeira := !a.ligado
	a.mu.Unlock()
	go func() {
		err := configurarAuditoria(quer)
		a.mu.Lock()
		defer a.mu.Unlock()
		a.comecou, a.mexendo, a.ligado, a.pastas, a.conferiu, a.erro = true, false, c != nil, slices.Clone(quer), time.Now(), ""
		if err != nil {
			a.erro = err.Error()
			registrar("Registro de arquivos: %v", err)
		}
		if primeira && c != nil {
			// Continua de onde parou, mesmo depois de reiniciar ou atualizar.
			b, _ := os.ReadFile(a.marcador)
			a.ultimo, _ = strconv.ParseUint(strings.TrimSpace(string(b)), 10, 64)
			a.gravado = a.ultimo
		}
	}()
}

// rodada roda à parte: um servidor movimentado pode demorar para responder à consulta.
func (a *auditorArquivos) rodada(c *Config) {
	a.mu.Lock()
	defer a.mu.Unlock()
	if !a.ligado || a.mexendo || a.rodando {
		return
	}
	a.rodando = true
	ultimo, aprender := a.ultimo, len(a.sessoes) == 0
	go func() {
		l, novo, err := consultarAuditoria(ultimo, aprender)
		a.receber(l)
		a.mu.Lock()
		if novo != ultimo {
			a.ultimo = novo
		}
		if err != nil && a.erro == "" {
			a.erro = "Leitura da auditoria: " + err.Error()
		} else if err == nil && strings.HasPrefix(a.erro, "Leitura da auditoria") {
			a.erro = ""
		}
		a.mu.Unlock()
		a.concluir(time.Now())
		a.enviar(c)
		a.mu.Lock()
		a.guardar()
		a.rodando = false
		a.mu.Unlock()
	}()
}

// guardar anota até onde já foi entregue. O que ainda espera é relido depois; o painel ignora repetido.
func (a *auditorArquivos) guardar() {
	n := a.ultimo
	if len(a.pendente) > 0 {
		n = min(n, a.pendente[0].numero-1)
	}
	if !a.ligado || len(a.fila) > 0 || n == a.gravado {
		return
	}
	if os.WriteFile(a.marcador, []byte(strconv.FormatUint(n, 10)), 0o600) == nil {
		a.gravado = n
	}
}
