package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
	"syscall"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
	"golang.org/x/sys/windows/svc/mgr"
)

const plataforma = "windows"

var programaPing, argumentosPing = sistema32("ping.exe"), []string{"-n", "4", "-w", "1500"}

var saidaLog io.Writer = os.Stderr

var (
	kernel32         = windows.NewLazySystemDLL("kernel32.dll")
	procSystemTimes  = kernel32.NewProc("GetSystemTimes")
	procMemoryStatus = kernel32.NewProc("GlobalMemoryStatusEx")
)

// Fica ao lado do programa, em Arquivos de Programas, onde só administradores gravam.
func pastaDados() string {
	e, err := os.Executable()
	if err != nil {
		return "dados"
	}
	return filepath.Join(filepath.Dir(e), "dados")
}

func sistema32(p ...string) string {
	d, err := windows.GetSystemDirectory()
	if err != nil {
		d = `C:\Windows\System32`
	}
	return filepath.Join(append([]string{d}, p...)...)
}

func prepararPasta(p string) error {
	if err := os.MkdirAll(p, 0o700); err != nil {
		return err
	}
	// Só SYSTEM e Administradores leem o token.
	b, err := exec.Command(sistema32("icacls.exe"), p, "/inheritance:r", "/grant:r", "*S-1-5-18:(OI)(CI)F", "*S-1-5-32-544:(OI)(CI)F").CombinedOutput()
	if err != nil {
		return fmt.Errorf("não foi possível proteger a pasta de dados: %s", strings.TrimSpace(string(b)))
	}
	return nil
}

func reg(chave, nome string) string {
	k, err := registry.OpenKey(registry.LOCAL_MACHINE, chave, registry.QUERY_VALUE|registry.WOW64_64KEY)
	if err != nil {
		return ""
	}
	defer k.Close()
	v, _, _ := k.GetStringValue(nome)
	return strings.TrimSpace(v)
}

func identificador() string {
	id := reg(`SOFTWARE\Microsoft\Cryptography`, "MachineGuid")
	if id == "" {
		return ""
	}
	// Computadores clonados repetem o MachineGuid; o UUID da placa os diferencia.
	var p struct{ UUID string }
	powershell(`Get-CimInstance Win32_ComputerSystemProduct | Select-Object UUID | ConvertTo-Json -Compress`, &p)
	return id + ":" + p.UUID
}

func sistema() (string, string) {
	v := windows.RtlGetVersion()
	nome := reg(`SOFTWARE\Microsoft\Windows NT\CurrentVersion`, "ProductName")
	if v.BuildNumber >= 22000 && v.ProductType == 1 {
		// O registro do Windows 11 ainda diz "Windows 10".
		nome = strings.Replace(nome, "Windows 10", "Windows 11", 1)
	}
	so := strings.TrimSpace(nome + " " + reg(`SOFTWARE\Microsoft\Windows NT\CurrentVersion`, "DisplayVersion"))
	so = fmt.Sprintf("%s (%d)", so, v.BuildNumber)
	if v.ProductType != 1 {
		return "servidor", so
	}
	return "estacao", so
}

func temposCPU() cpuTempos {
	var o, k, u windows.Filetime
	if r, _, _ := procSystemTimes.Call(uintptr(unsafe.Pointer(&o)), uintptr(unsafe.Pointer(&k)), uintptr(unsafe.Pointer(&u))); r == 0 {
		return cpuTempos{}
	}
	n := func(f windows.Filetime) uint64 { return uint64(f.HighDateTime)<<32 | uint64(f.LowDateTime) }
	// O tempo de kernel já inclui o ocioso.
	return cpuTempos{n(o), n(k) + n(u)}
}

type memoryStatusEx struct {
	tamanho, carga                                                               uint32
	total, livre, totalPag, livrePag, totalVirtual, livreVirtual, livreEstendida uint64
}

func memoria() memoryStatusEx {
	var m memoryStatusEx
	m.tamanho = uint32(unsafe.Sizeof(m))
	_, _, _ = procMemoryStatus.Call(uintptr(unsafe.Pointer(&m)))
	return m
}

func usoMemoria() float64 {
	m := memoria()
	return pct(float64(m.total)-float64(m.livre), float64(m.total))
}

func ligadaHa() uint64 { return uint64(windows.DurationSinceBoot().Seconds()) }

func discos() []Disco {
	r := []Disco{}
	mapa, err := windows.GetLogicalDrives()
	if err != nil {
		return r
	}
	for i := 0; i < 26; i++ {
		if mapa&(1<<i) == 0 {
			continue
		}
		raiz := string(rune('A'+i)) + `:\`
		p, _ := windows.UTF16PtrFromString(raiz)
		if windows.GetDriveType(p) != windows.DRIVE_FIXED {
			continue
		}
		var livre, total, livreTotal uint64
		if windows.GetDiskFreeSpaceEx(p, &livre, &total, &livreTotal) != nil || total == 0 {
			continue
		}
		r = append(r, Disco{raiz[:2], total, pct(float64(total-livreTotal), float64(total))})
	}
	return r
}

func powershell(script string, saida any) bool {
	return powershellTempo(script, saida, 60*time.Second)
}

func powershellTempo(script string, saida any, limite time.Duration) bool {
	ctx, f := context.WithTimeout(context.Background(), limite)
	defer f()
	c := exec.CommandContext(ctx, sistema32("WindowsPowerShell", "v1.0", "powershell.exe"), "-NoLogo", "-NoProfile", "-NonInteractive", "-Command",
		"$ErrorActionPreference='SilentlyContinue'; [Console]::OutputEncoding=[Text.Encoding]::UTF8; "+script)
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	b, err := c.Output()
	if err != nil {
		return false
	}
	return json.Unmarshal([]byte(strings.TrimPrefix(strings.TrimSpace(string(b)), "\ufeff")), saida) == nil
}

const scriptSeguranca = `
$av = $null; $nome = '';
$p = @(Get-CimInstance -Namespace root/SecurityCenter2 -ClassName AntiVirusProduct);
if ($p.Count -gt 0) {
  $on = @($p | Where-Object { (($_.productState -shr 12) -band 15) -eq 1 });
  $av = $on.Count -gt 0;
  $nome = (@($(if ($av) { $on } else { $p }) | ForEach-Object { $_.displayName }) | Select-Object -Unique) -join ', '
} else {
  $d = Get-MpComputerStatus;
  if ($d) { $av = [bool]$d.RealTimeProtectionEnabled; $nome = 'Microsoft Defender' }
}
$fw = $null;
$perfis = @(Get-NetFirewallProfile -PolicyStore ActiveStore);
if ($perfis.Count -gt 0) {
  $usos = @(Get-NetConnectionProfile | ForEach-Object { if ([string]$_.NetworkCategory -eq 'DomainAuthenticated') { 'Domain' } else { [string]$_.NetworkCategory } });
  if ($usos.Count -gt 0) { $perfis = @($perfis | Where-Object { $usos -contains $_.Name }) }
  if ($perfis.Count -gt 0) { $fw = @($perfis | Where-Object { [string]$_.Enabled -ne 'True' }).Count -eq 0 }
}`

const scriptResto = `
$t = $null;
$z = @(Get-CimInstance -Namespace root/wmi -ClassName MSAcpi_ThermalZoneTemperature | ForEach-Object { $_.CurrentTemperature / 10 - 273.15 } | Where-Object { $_ -gt 0 -and $_ -lt 150 });
if ($z.Count -gt 0) { $t = [math]::Round(($z | Measure-Object -Maximum).Maximum, 1) }
$vms = @();
if (Get-Command Get-VM) { $vms = @(Get-VM | Select-Object -First 200 | ForEach-Object { @{ nome = [string]$_.Name; estado = [string]$_.State; cpu = [int]$_.CPUUsage; memoria = [int64]$_.MemoryAssigned } }) }
$ev = New-Object System.Collections.ArrayList;
function Add-Ev($tipo, $u, $ip, $d) { if ($ip -eq '-' -or $ip -eq '::1' -or $ip -eq '127.0.0.1') { $ip = '' }; [void]$ev.Add(@{ tipo = $tipo; usuario = [string]$u; ip = [string]$ip; detalhe = [string]$d; quantidade = 1 }) }
Get-WinEvent -MaxEvents 1000 -FilterHashtable @{ LogName = 'Security'; Id = 4625, 4720, 4732, 1102; StartTime = $desde } | ForEach-Object {
  $p = $_.Properties;
  switch ($_.Id) {
    4625 { Add-Ev 'login_falha' $p[5].Value $p[19].Value $(if ($p[10].Value -eq 10) { 'Área de Trabalho Remota' } else { 'Windows' }) }
    4720 { Add-Ev 'usuario_criado' $p[0].Value '' ('por ' + $p[4].Value) }
    4732 { if ([string]$p[4].Value -eq 'S-1-5-32-544') { Add-Ev 'admin_adicionado' $p[1].Value '' ('por ' + $p[6].Value) } }
    1102 { Add-Ev 'log_apagado' $p[1].Value '' '' }
  }
}
Get-WinEvent -MaxEvents 200 -FilterHashtable @{ LogName = 'Security'; Id = 4624; StartTime = $desde } | Where-Object { $_.Properties[8].Value -eq 10 } | ForEach-Object { Add-Ev 'login_ok' $_.Properties[5].Value $_.Properties[18].Value 'Área de Trabalho Remota' }
Get-WinEvent -MaxEvents 50 -FilterHashtable @{ LogName = 'System'; Id = 7045; StartTime = $desde } | ForEach-Object { Add-Ev 'servico_instalado' '' '' $_.Properties[0].Value }
Get-WinEvent -MaxEvents 50 -FilterHashtable @{ LogName = 'Microsoft-Windows-Windows Defender/Operational'; Id = 1116; StartTime = $desde } | ForEach-Object { Add-Ev 'ameaca' '' '' $_.Properties[7].Value }
@{ antivirus = $av; antivirus_nome = $nome; firewall = $fw; temperatura = $t; vms = $vms; eventos = @($ev) } | ConvertTo-Json -Compress -Depth 4`

func coletaLenta(desde time.Time) Lenta {
	var r struct {
		Seguranca
		Temperatura *float64 `json:"temperatura"`
		VMs         []VM     `json:"vms"`
		Eventos     []Evento `json:"eventos"`
	}
	inicio := fmt.Sprintf("$desde = [DateTimeOffset]::FromUnixTimeSeconds(%d).LocalDateTime;", desde.Unix())
	if !powershell(inicio+scriptSeguranca+scriptResto, &r) {
		return Lenta{}
	}
	r.AntivirusNome = cortar(r.AntivirusNome, 120)
	for i := range r.Eventos {
		e := &r.Eventos[i]
		e.Usuario, e.IP, e.Detalhe = cortar(e.Usuario, 100), cortar(e.IP, 45), cortar(e.Detalhe, 200)
	}
	return Lenta{&r.Seguranca, r.Temperatura, r.VMs, juntarEventos(r.Eventos)}
}

func tabelaARP() string {
	b, _ := exec.Command(sistema32("arp.exe"), "-a").Output()
	return string(b)
}

func reiniciarServico(n string) error {
	m, err := mgr.Connect()
	if err != nil {
		return err
	}
	defer m.Disconnect()
	s, err := m.OpenService(n)
	if err != nil {
		return err
	}
	defer s.Close()
	pararServico(s)
	return s.Start()
}

// A consulta ao Windows Update pode levar minutos; roda junto com o inventário.
func atualizacoesPendentes() *Atualizacoes {
	var a Atualizacoes
	if !powershellTempo(`$ErrorActionPreference='Stop'; $r = (New-Object -ComObject Microsoft.Update.Session).CreateUpdateSearcher().Search('IsInstalled=0 and IsHidden=0').Updates;
$s = @($r | Where-Object { @($_.Categories | Where-Object { $_.CategoryID -eq '0fa1201d-4330-4fa8-8ae9-b877473b6441' }).Count -gt 0 }).Count;
@{ pendentes = [int]$r.Count; seguranca = [int]$s; reiniciar = (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired') } | ConvertTo-Json -Compress`, &a, 5*time.Minute) {
		return nil
	}
	return &a
}

func servicoAtivo(n string) bool {
	h, err := windows.OpenSCManager(nil, nil, windows.SC_MANAGER_CONNECT)
	if err != nil {
		return false
	}
	defer windows.CloseServiceHandle(h)
	p, err := windows.UTF16PtrFromString(n)
	if err != nil {
		return false
	}
	s, err := windows.OpenService(h, p, windows.SERVICE_QUERY_STATUS)
	if err != nil {
		return false
	}
	defer windows.CloseServiceHandle(s)
	var st windows.SERVICE_STATUS
	return windows.QueryServiceStatus(s, &st) == nil && st.CurrentState == windows.SERVICE_RUNNING
}

func caminhoRustDesk() string {
	d, err := windows.KnownFolderPath(windows.FOLDERID_ProgramFiles, 0)
	if err != nil {
		d = `C:\Program Files`
	}
	return filepath.Join(d, "RustDesk", "rustdesk.exe")
}

func inventario() Inventario {
	_, so := sistema()
	const bios = `HARDWARE\DESCRIPTION\System\BIOS`
	i := Inventario{
		Fabricante: reg(bios, "SystemManufacturer"), Modelo: reg(bios, "SystemProductName"),
		Processador: reg(`HARDWARE\DESCRIPTION\System\CentralProcessor\0`, "ProcessorNameString"),
		Nucleos:     runtime.NumCPU(), MemoriaTotal: memoria().total, Arquitetura: runtime.GOARCH, SistemaVersao: so,
	}
	var b struct{ SerialNumber string }
	if powershell(`Get-CimInstance Win32_BIOS | Select-Object SerialNumber | ConvertTo-Json -Compress`, &b) {
		i.Serie = b.SerialNumber
	}
	i.Programas = programas()
	return i
}

func programas() []Programa {
	vistos := map[Programa]bool{}
	r := []Programa{}
	const raiz = `SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall`
	for _, vista := range []uint32{registry.WOW64_64KEY, registry.WOW64_32KEY} {
		k, err := registry.OpenKey(registry.LOCAL_MACHINE, raiz, registry.ENUMERATE_SUB_KEYS|vista)
		if err != nil {
			continue
		}
		nomes, _ := k.ReadSubKeyNames(-1)
		k.Close()
		for _, n := range nomes {
			s, err := registry.OpenKey(registry.LOCAL_MACHINE, raiz+`\`+n, registry.QUERY_VALUE|vista)
			if err != nil {
				continue
			}
			nome, _, _ := s.GetStringValue("DisplayName")
			ver, _, _ := s.GetStringValue("DisplayVersion")
			oculto, _, _ := s.GetIntegerValue("SystemComponent")
			s.Close()
			p := Programa{strings.TrimSpace(nome), strings.TrimSpace(ver)}
			if p.Nome == "" || oculto == 1 || vistos[p] {
				continue
			}
			vistos[p] = true
			r = append(r, p)
		}
	}
	sort.Slice(r, func(a, b int) bool { return strings.ToLower(r[a].Nome) < strings.ToLower(r[b].Nome) })
	return r
}

var pastaDNS = func() string { return filepath.Join(pastaDados(), "dns") }

const regraDNS = "Sao Jose Cyber Security DNS"

// Libera a porta 53 no firewall do Windows só para redes internas.
func liberarDNS(ligar bool) {
	netsh := func(a ...string) error {
		c := exec.Command(sistema32("netsh.exe"), append([]string{"advfirewall", "firewall"}, a...)...)
		c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
		return c.Run()
	}
	_ = netsh("delete", "rule", "name="+regraDNS)
	if !ligar {
		return
	}
	for _, p := range []string{"UDP", "TCP"} {
		if err := netsh("add", "rule", "name="+regraDNS, "dir=in", "action=allow", "protocol="+p, "localport=53", "remoteip=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16"); err != nil {
			registrar("DNS: firewall do Windows não liberado: %v", err)
		}
	}
}

// 10013 aparece quando a porta foi reservada com exclusividade.
func portaOcupada(err error) bool {
	return errors.Is(err, windows.WSAEADDRINUSE) || errors.Is(err, windows.WSAEACCES)
}
