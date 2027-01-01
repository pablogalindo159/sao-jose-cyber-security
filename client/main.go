// SJ Cyber Client: app de monitoramento da São José Cyber Security.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"os"
	"os/signal"
	"syscall"
	"time"
	"unicode/utf16"
)

var (
	versao   = "1.12.0"
	modo     = ""
	servidor = "" // endereço padrão, definido na compilação
)

const nomeProduto = "São José Cyber Security"

func main() {
	if modo == "bandeja" {
		_ = bandeja()
		return
	}
	if len(os.Args) < 2 {
		ajuda()
		return
	}
	var err error
	switch os.Args[1] {
	case "ativar":
		f := flag.NewFlagSet("ativar", flag.ExitOnError)
		s := f.String("servidor", servidor, "endereço do painel")
		c := f.String("codigo", "", "código de ativação")
		m := f.String("erro-em", "", "grava a mensagem de erro neste arquivo (uso do instalador)")
		_ = f.Parse(os.Args[2:])
		if err = ativar(*s, *c); err != nil && *m != "" {
			gravarUTF16(*m, err.Error())
		}
	case "instalar-servico":
		err = instalarServico()
	case "liberar":
		err = liberarLocal()
	case "remover":
		// Avisa o painel, mas remove mesmo que ele esteja fora do ar.
		if e := desativar(); e != nil {
			fmt.Fprintln(os.Stderr, "Aviso: o painel não foi avisado:", e)
		}
		err = removerServico()
		_ = desviarSites(nil, false)
		senhaDoSuporte.carregar() // senha temporária não pode ficar para trás
		limparProtecao()
		_ = configurarAuditoria(nil)
	case "servico":
		err = executarServico()
	case "executar":
		ctx, para := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
		defer para()
		err = rodar(ctx)
	case "situacao":
		err = situacao()
	case "coletar":
		err = mostrarColeta()
	case "versao":
		fmt.Println(nomeProduto, versao)
	default:
		ajuda()
		os.Exit(2)
	}
	if errors.Is(err, errReiniciar) {
		os.Exit(3)
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, "Erro:", err)
		os.Exit(1)
	}
}

// O instalador do Windows lê UTF-16; assim os acentos aparecem certos.
func gravarUTF16(arq, texto string) {
	b := []byte{0xff, 0xfe}
	for _, u := range utf16.Encode([]rune(texto)) {
		b = append(b, byte(u), byte(u>>8))
	}
	_ = os.WriteFile(arq, b, 0o600)
}

func ajuda() {
	fmt.Printf(`%s %s

  ativar --servidor URL --codigo SJ-XXXX-XXXX-XXXX   vincula este computador
  situacao   mostra se está vinculado e a que cliente
  coletar    mostra na tela o que é enviado ao painel
  liberar    tira o isolamento de rede desta máquina
  remover    desvincula e retira o serviço
  versao
`, nomeProduto, versao)
}

func situacao() error {
	c, err := lerConfig()
	if err != nil {
		return err
	}
	fmt.Printf("Vinculado a: %s\nPainel: %s\nAtivado em: %s\n", c.Cliente, c.Servidor, c.AtivadoEm.Format("02/01/2006 15:04"))
	return nil
}

func registrar(f string, a ...any) {
	fmt.Fprintf(saidaLog, time.Now().Format("2006-01-02 15:04:05 ")+f+"\n", a...)
}
