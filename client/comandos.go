package main

import (
	"errors"
	"slices"
)

type Comando struct {
	ID         int               `json:"id"`
	Tipo       string            `json:"tipo"`
	Parametros map[string]string `json:"parametros"`
	Alvo       *Alvo             `json:"alvo"`
}

type Resultado struct {
	ID      int    `json:"id"`
	OK      bool   `json:"ok"`
	Texto   string `json:"texto"`
	Foto    string `json:"foto,omitempty"`
	Arquivo string `json:"arquivo,omitempty"`
	Cert    string `json:"cert,omitempty"`
	// Como estava antes, para o botão de voltar.
	Anterior string `json:"anterior,omitempty"`
}

// Lista fechada: o painel não consegue pedir nada além disto.
func executarComando(c Comando, vigiados []string) Resultado {
	r := Resultado{ID: c.ID}
	var err error
	switch c.Tipo {
	case "mikrotik_reiniciar", "mikrotik_ligar_interface", "mikrotik_desligar_interface", "mikrotik_criar_peer", "mikrotik_remover_peer":
		if c.Alvo == nil {
			err = errors.New("dispositivo não informado")
		} else {
			err = acaoRouterOS(*c.Alvo, c.Tipo, c.Parametros)
		}
	case "mikrotik_bloquear_ip", "mikrotik_liberar_ip", "mikrotik_corrigir", "mikrotik_voltar":
		if c.Alvo == nil {
			err = errors.New("dispositivo não informado")
		} else {
			r.Anterior, err = protegerRouterOS(*c.Alvo, c.Tipo, c.Parametros)
		}
	case "mikrotik_usar_link", "mikrotik_balancear", "mikrotik_links_fim", "opnsense_usar_link", "pfsense_usar_link":
		if c.Alvo == nil {
			err = errors.New("dispositivo não informado")
		} else if c.Tipo == "opnsense_usar_link" {
			err = linksOPNsense(*c.Alvo, c.Parametros["interface"])
		} else if c.Tipo == "pfsense_usar_link" {
			err = linksPFSense(*c.Alvo, c.Parametros["interface"])
		} else {
			err = linksRouterOS(*c.Alvo, c.Tipo, c.Parametros)
		}
	case "fraqueza_corrigir":
		r.Anterior, err = corrigirFraqueza(c.Parametros["codigo"])
	case "fraqueza_voltar":
		err = voltarFraqueza(c.Parametros["codigo"], c.Parametros["anterior"])
	case "foto":
		if c.Alvo == nil {
			err = errors.New("dispositivo não informado")
		} else {
			canal := int(num(c.Parametros["canal"]))
			r.Foto, err = fotografar(*c.Alvo, canal)
		}
	case "backup":
		if c.Alvo == nil {
			err = errors.New("dispositivo não informado")
		} else {
			r.Arquivo, r.Cert, err = copiarConfiguracao(*c.Alvo)
		}
	case "opnsense_reiniciar_servico", "opnsense_reiniciar":
		if c.Alvo == nil {
			err = errors.New("dispositivo não informado")
		} else {
			err = acaoOPNsense(*c.Alvo, c.Tipo, c.Parametros["servico"])
		}
	case "servico_reiniciar":
		// Só o que está na lista de serviços vigiados desta máquina.
		if n := c.Parametros["servico"]; !slices.Contains(vigiados, n) || !reServico.MatchString(n) {
			err = errors.New("serviço fora da lista vigiada")
		} else {
			err = reiniciarServico(n)
		}
	case "rustdesk_senha":
		err = senhaDoSuporte.doPainel(c.Parametros["senha"])
	default:
		err = errors.New("comando não permitido por esta versão do app")
	}
	r.OK, r.Texto = err == nil, "Concluído"
	if err != nil {
		r.Texto = cortar(err.Error(), 250)
	}
	registrar("Comando %d %s: %s", c.ID, c.Tipo, r.Texto)
	return r
}
