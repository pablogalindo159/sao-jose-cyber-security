package main

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"os/exec"
	"strconv"
	"strings"
	"syscall"
	"time"
)

// Uma por vez, pela interface oficial do Windows Update. Drivers, versões novas do Windows
// (categoria Upgrades) e as opcionais ficam de fora.
const scriptWU = `
function Diz($o) { [Console]::Out.WriteLine(($o | ConvertTo-Json -Compress)) }
function Cod($n) { '0x{0:X8}' -f ([int64]$n -band 4294967295) }
try {
  $ErrorActionPreference = 'Stop'
  $s = New-Object -ComObject Microsoft.Update.Session
  $s.ClientApplicationID = 'SJCyber'
  $l = @($s.CreateUpdateSearcher().Search("IsInstalled=0 and IsHidden=0 and BrowseOnly=0 and Type='Software'").Updates | Where-Object {
    $c = @($_.Categories | ForEach-Object { ([string]$_.CategoryID).ToLower() })
    $c -notcontains '3689bdc8-b205-4af4-8d4a-a63924c5e9d5' -and ($que -eq 'todas' -or $c -contains '0fa1201d-4330-4fa8-8ae9-b877473b6441' -or $c -contains 'e6cf1350-c01b-414d-a61f-263d14d133b4')
  })
  Diz @{ total = $l.Count }
  $falta = $false
  foreach ($u in $l) {
    if ($ver) { Diz @{ titulo = [string]$u.Title; ok = $true; codigo = '' }; continue }
    $r = @{ titulo = [string]$u.Title; ok = $false; codigo = '' }
    try {
      if (-not $u.EulaAccepted) { $u.AcceptEula() }
      $um = New-Object -ComObject Microsoft.Update.UpdateColl
      [void]$um.Add($u)
      if (-not $u.IsDownloaded) {
        $d = $s.CreateUpdateDownloader(); $d.Updates = $um; $x = $d.Download()
        if ($x.ResultCode -ne 2) { $r.codigo = Cod $x.GetUpdateResult(0).HResult }
      }
      if ($u.IsDownloaded) {
        $i = $s.CreateUpdateInstaller(); $i.Updates = $um
        if ($i.RebootRequiredBeforeInstallation) { $falta = $true; break }
        $x = $i.Install()
        $r.ok = $x.ResultCode -eq 2 -or $x.ResultCode -eq 3
        if (-not $r.ok) { $r.codigo = Cod $x.GetUpdateResult(0).HResult }
        if ($x.RebootRequired) { $falta = $true }
      }
    } catch { $r.codigo = Cod $_.Exception.GetBaseException().HResult }
    Diz $r
  }
  if (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired') { $falta = $true }
  Diz @{ fim = $true; falta = [bool]$falta }
} catch { Diz @{ erro = Cod $_.Exception.GetBaseException().HResult; texto = [string]$_.Exception.Message } }`

var errosWU = map[string]string{
	"0x80070422": "o serviço Windows Update está desativado neste computador",
	"0x8024402C": "o Windows não conseguiu falar com o servidor de atualizações",
	"0x80072EE7": "o Windows não conseguiu falar com o servidor de atualizações",
	"0x80072EE2": "o servidor de atualizações não respondeu a tempo",
	"0x80240438": "o servidor de atualizações da empresa não respondeu",
	"0x80070070": "sem espaço no disco",
	"0x80240016": "outra instalação já está em andamento no Windows",
}

func instalarWU(que string, diz func(int, int)) ([]ItemWU, bool, error) {
	return rodarWU(que, false, diz)
}

func rodarWU(que string, soVer bool, diz func(int, int)) ([]ItemWU, bool, error) {
	if que != "todas" {
		que = "seguranca"
	}
	ver := "$false"
	if soVer {
		ver = "$true"
	}
	ctx, f := context.WithTimeout(context.Background(), 5*time.Hour)
	defer f()
	c := exec.CommandContext(ctx, sistema32("WindowsPowerShell", "v1.0", "powershell.exe"), "-NoLogo", "-NoProfile", "-NonInteractive", "-Command",
		"[Console]::OutputEncoding=[Text.Encoding]::UTF8; $que='"+que+"'; $ver="+ver+";"+scriptWU)
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	p, err := c.StdoutPipe()
	if err != nil {
		return nil, false, err
	}
	if err := c.Start(); err != nil {
		return nil, false, err
	}
	itens := []ItemWU{}
	total, fim, falta := 0, false, false
	var falha error
	e := bufio.NewScanner(p)
	for e.Scan() {
		var x struct {
			ItemWU
			Total *int   `json:"total"`
			Fim   bool   `json:"fim"`
			Falta bool   `json:"falta"`
			Erro  string `json:"erro"`
			Texto string `json:"texto"`
		}
		if json.Unmarshal([]byte(strings.TrimPrefix(strings.TrimSpace(e.Text()), "\ufeff")), &x) != nil {
			continue
		}
		switch {
		case x.Erro != "":
			t := errosWU[x.Erro]
			if t == "" {
				t = strings.Join(strings.Fields(x.Texto), " ")
			}
			falha = errors.New(t + " (" + x.Erro + ")")
		case x.Total != nil:
			total = *x.Total
			diz(0, total)
		case x.Fim:
			fim, falta = true, x.Falta
		case x.Titulo != "":
			itens = append(itens, x.ItemWU)
			diz(len(itens), total)
		}
	}
	err = c.Wait()
	if falha == nil && !fim {
		falha = errors.New("a instalação parou antes do fim")
		if err != nil {
			falha = errors.New("a instalação parou antes do fim: " + err.Error())
		}
	}
	return itens, falta, falha
}

func reiniciarWU(cancelar bool) error {
	a := []string{"/r", "/t", strconv.Itoa(segundosReinicio), "/d", "p:2:17", "/c", "Informática São José: este computador vai reiniciar em 10 minutos para concluir as atualizações do Windows. Salve seus arquivos. Dúvidas: (41) 3283-0558."}
	if cancelar {
		a = []string{"/a"}
	}
	c := exec.Command(sistema32("shutdown.exe"), a...)
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	if b, err := c.CombinedOutput(); err != nil {
		return errors.New(cortar(strings.Join(strings.Fields(string(b)), " ")+" "+err.Error(), 180))
	}
	return nil
}
