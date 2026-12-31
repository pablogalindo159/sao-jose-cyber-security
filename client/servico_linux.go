package main

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"os/signal"
	"syscall"
)

const unidade = "/etc/systemd/system/sj-cyber.service"

const textoUnidade = `[Unit]
Description=São José Cyber Security
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=/opt/sj-cyber/sjcyber servico
Restart=always
RestartSec=15
NoNewPrivileges=true
ProtectSystem=strict
ReadWritePaths=/opt/sj-cyber -/srv -/root/.config -/etc/systemd/system
ProtectHome=read-only
PrivateTmp=true

[Install]
WantedBy=multi-user.target
`

func instalarServico() error {
	if os.Geteuid() != 0 {
		return errors.New("execute como root")
	}
	if err := os.WriteFile(unidade, []byte(textoUnidade), 0o644); err != nil {
		return err
	}
	for _, a := range [][]string{{"daemon-reload"}, {"enable", "sj-cyber"}, {"restart", "sj-cyber"}} {
		if b, err := exec.Command("systemctl", a...).CombinedOutput(); err != nil {
			return errors.New("systemctl: " + string(b))
		}
	}
	return nil
}

func removerServico() error {
	if os.Geteuid() != 0 {
		return errors.New("execute como root")
	}
	_ = exec.Command("systemctl", "disable", "--now", "sj-cyber").Run()
	_ = os.Remove(unidade)
	_ = exec.Command("systemctl", "daemon-reload").Run()
	_ = os.Remove("/etc/sj-cyber")
	return nil
}

func executarServico() error {
	ctx, para := signal.NotifyContext(context.Background(), syscall.SIGTERM, os.Interrupt)
	defer para()
	return rodar(ctx)
}
