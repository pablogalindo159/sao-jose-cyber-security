package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"time"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/svc"
	"golang.org/x/sys/windows/svc/mgr"
)

const nomeServico = "SJCyberSecurity"

type servico struct{}

func (servico) Execute(_ []string, pedidos <-chan svc.ChangeRequest, st chan<- svc.Status) (bool, uint32) {
	st <- svc.Status{State: svc.StartPending}
	ctx, para := context.WithCancel(context.Background())
	defer para()
	fim := make(chan error, 1)
	go func() { fim <- rodar(ctx) }()
	st <- svc.Status{State: svc.Running, Accepts: svc.AcceptStop | svc.AcceptShutdown}
	for {
		select {
		case err := <-fim:
			if errors.Is(err, errReiniciar) {
				// Sair sem avisar o Windows conta como falha e aciona o reinício automático, já na versão nova.
				os.Exit(3)
			}
			if err != nil {
				registrar("Parado: %v", err)
				return true, 1
			}
			return false, 0
		case p := <-pedidos:
			switch p.Cmd {
			case svc.Interrogate:
				st <- p.CurrentStatus
			case svc.Stop, svc.Shutdown:
				st <- svc.Status{State: svc.StopPending, WaitHint: 5000}
				para()
				select {
				case <-fim:
				case <-time.After(4 * time.Second):
				}
				return false, 0
			}
		}
	}
}

func executarServico() error {
	log := filepath.Join(pastaDados(), "sjcyber.log")
	if i, err := os.Stat(log); err == nil && i.Size() > 1<<20 {
		_ = os.Remove(log + ".1")
		_ = os.Rename(log, log+".1")
	}
	if f, err := os.OpenFile(log, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600); err == nil {
		saidaLog = f
		defer f.Close()
	}
	return svc.Run(nomeServico, servico{})
}

func pararServico(s *mgr.Service) {
	_, _ = s.Control(svc.Stop)
	for i := 0; i < 40; i++ {
		if q, err := s.Query(); err != nil || q.State == svc.Stopped {
			return
		}
		time.Sleep(250 * time.Millisecond)
	}
}

func instalarServico() error {
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	m, err := mgr.Connect()
	if err != nil {
		return fmt.Errorf("execute como administrador: %w", err)
	}
	defer m.Disconnect()
	s, err := m.OpenService(nomeServico)
	if err != nil {
		s, err = m.CreateService(nomeServico, exe, mgr.Config{
			DisplayName: nomeProduto, Description: "Monitoramento contratado com a Informática São José. Suporte: (41) 3283-0558.",
			StartType: mgr.StartAutomatic, DelayedAutoStart: true,
		}, "servico")
		if err != nil {
			return err
		}
		_ = s.SetRecoveryActions([]mgr.RecoveryAction{{Type: mgr.ServiceRestart, Delay: 30 * time.Second}, {Type: mgr.ServiceRestart, Delay: 2 * time.Minute}, {Type: mgr.ServiceRestart, Delay: 10 * time.Minute}}, 86400)
	} else {
		pararServico(s)
	}
	defer s.Close()
	return s.Start()
}

func removerServico() error {
	m, err := mgr.Connect()
	if err != nil {
		return fmt.Errorf("execute como administrador: %w", err)
	}
	defer m.Disconnect()
	s, err := m.OpenService(nomeServico)
	if errors.Is(err, windows.ERROR_SERVICE_DOES_NOT_EXIST) {
		return nil
	}
	if err != nil {
		return err
	}
	defer s.Close()
	pararServico(s)
	return s.Delete()
}
