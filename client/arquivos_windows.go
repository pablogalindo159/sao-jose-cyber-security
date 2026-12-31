package main

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"syscall"
	"time"
	"unicode/utf16"

	"golang.org/x/sys/windows"
)

const (
	guidArquivos = "{0CCE921D-69AE-11D9-BED3-505054503030}" // auditoria "Sistema de arquivos", igual em qualquer idioma
)

func pastaAuditoria() string { return filepath.Join(pastaDados(), "arquivos") }

func rodarWin(nome string, a ...string) ([]byte, error) {
	ctx, fim := context.WithTimeout(context.Background(), 3*time.Minute)
	defer fim()
	c := exec.CommandContext(ctx, sistema32(nome), a...)
	c.SysProcAttr = &syscall.SysProcAttr{HideWindow: true}
	var e bytes.Buffer
	c.Stderr = &e
	b, err := c.Output()
	if err != nil {
		return b, fmt.Errorf("%s: %w %s", nome, err, cortar(strings.Join(strings.Fields(e.String()), " "), 120))
	}
	return b, nil
}

func ligarPrivilegio(n string) error {
	var t windows.Token
	if err := windows.OpenProcessToken(windows.CurrentProcess(), windows.TOKEN_ADJUST_PRIVILEGES|windows.TOKEN_QUERY, &t); err != nil {
		return err
	}
	defer t.Close()
	p := windows.Tokenprivileges{PrivilegeCount: 1}
	p.Privileges[0].Attributes = windows.SE_PRIVILEGE_ENABLED
	u, _ := windows.UTF16PtrFromString(n)
	if err := windows.LookupPrivilegeValue(nil, u, &p.Privileges[0].Luid); err != nil {
		return err
	}
	return windows.AdjustTokenPrivileges(t, false, &p, 0, nil, nil)
}

// O que havia antes, para desligar sem deixar rastro.
type antesAuditoria struct {
	Politica bool              `json:"politica"`
	Pastas   map[string]string `json:"pastas"`
}

func politicaLigada() bool {
	arq := filepath.Join(pastaAuditoria(), "politica.csv")
	_ = os.Remove(arq)
	defer os.Remove(arq)
	if _, err := rodarWin("auditpol.exe", "/backup", "/file:"+arq); err != nil {
		return false
	}
	b, _ := os.ReadFile(arq)
	if bytes.HasPrefix(b, []byte{0xff, 0xfe}) {
		b = deUTF16(b)
	}
	for _, l := range strings.Split(string(b), "\n") {
		c := strings.Split(strings.TrimSpace(l), ",")
		if len(c) > 6 && strings.EqualFold(c[3], guidArquivos) {
			v := c[len(c)-1]
			return v == "1" || v == "3"
		}
	}
	return false
}

func configurarAuditoria(quer []string) error {
	if err := prepararPasta(pastaAuditoria()); err != nil {
		return err
	}
	arq := filepath.Join(pastaAuditoria(), "antes.json")
	a := antesAuditoria{Pastas: map[string]string{}}
	b, err := os.ReadFile(arq)
	if err == nil {
		_ = json.Unmarshal(b, &a)
	} else if len(quer) == 0 {
		return nil
	} else {
		a.Politica = politicaLigada()
	}
	if err := ligarPrivilegio("SeSecurityPrivilege"); err != nil {
		return err
	}
	var falhas []string
	for p, sddl := range a.Pastas {
		if !contemPasta(quer, p) {
			if err := voltarMarca(p, sddl); err != nil && !errors.Is(err, os.ErrNotExist) {
				falhas = append(falhas, p)
				continue
			}
			delete(a.Pastas, p)
		}
	}
	gravar := func() {
		b, _ := json.Marshal(a)
		_ = os.WriteFile(arq, b, 0o600)
	}
	if len(quer) == 0 {
		if !a.Politica {
			_, _ = rodarWin("auditpol.exe", "/set", "/subcategory:"+guidArquivos, "/success:disable")
		}
		if len(falhas) == 0 {
			return os.RemoveAll(pastaAuditoria())
		}
		gravar()
		return errors.New("não foi possível desmarcar: " + strings.Join(falhas, ", "))
	}
	if _, err := rodarWin("auditpol.exe", "/set", "/subcategory:"+guidArquivos, "/success:enable"); err != nil {
		return fmt.Errorf("a auditoria do Windows não ligou: %w", err)
	}
	if !politicaLigada() {
		return errors.New("a auditoria do Windows foi desligada por uma política do domínio")
	}
	// O padrão de 20 MB se perde em minutos num servidor movimentado. Só aumenta.
	if b, err := rodarWin("wevtutil.exe", "gl", "Security"); err == nil && !logGrande(string(b)) {
		_, _ = rodarWin("wevtutil.exe", "sl", "Security", "/ms:268435456")
	}
	for _, p := range quer {
		if _, ok := a.Pastas[p]; ok {
			continue
		}
		if i, err := os.Stat(p); err != nil || !i.IsDir() {
			falhas = append(falhas, p)
			continue
		}
		antes, err := marcarPasta(p)
		if err != nil {
			registrar("Registro de arquivos: %s: %v", p, err)
			falhas = append(falhas, p)
			continue
		}
		a.Pastas[p] = antes
		gravar()
	}
	gravar()
	if len(falhas) > 0 {
		return errors.New("pasta não encontrada ou sem permissão: " + strings.Join(falhas, ", "))
	}
	return nil
}

func contemPasta(l []string, p string) bool {
	for _, x := range l {
		if strings.EqualFold(x, p) {
			return true
		}
	}
	return false
}

func logGrande(t string) bool {
	for _, l := range strings.Split(t, "\n") {
		if v, ok := strings.CutPrefix(strings.TrimSpace(l), "maxSize:"); ok {
			return num(strings.TrimSpace(v)) >= 268435456
		}
	}
	return true
}

// Soma a marca de auditoria às que a pasta já tiver e devolve as anteriores.
func marcarPasta(p string) (string, error) {
	sd, err := windows.GetNamedSecurityInfo(p, windows.SE_FILE_OBJECT, windows.SACL_SECURITY_INFORMATION)
	if err != nil {
		return "", err
	}
	velha, _, err := sd.SACL()
	if err != nil && !errors.Is(err, windows.ERROR_OBJECT_NOT_FOUND) {
		return "", err
	}
	todos, err := windows.CreateWellKnownSid(windows.WinWorldSid)
	if err != nil {
		return "", err
	}
	nova, err := windows.ACLFromEntries([]windows.EXPLICIT_ACCESS{{
		AccessPermissions: acessoApagar | acessoEscrever, AccessMode: windows.SET_AUDIT_SUCCESS, Inheritance: windows.SUB_CONTAINERS_AND_OBJECTS_INHERIT,
		Trustee: windows.TRUSTEE{TrusteeForm: windows.TRUSTEE_IS_SID, TrusteeType: windows.TRUSTEE_IS_WELL_KNOWN_GROUP, TrusteeValue: windows.TrusteeValueFromSID(todos)},
	}}, velha)
	if err != nil {
		return "", err
	}
	return sd.String(), windows.SetNamedSecurityInfo(p, windows.SE_FILE_OBJECT, windows.SACL_SECURITY_INFORMATION, nil, nil, nil, nova)
}

func voltarMarca(p, sddl string) error {
	if _, err := os.Stat(p); err != nil {
		return err
	}
	if !strings.Contains(sddl, "S:") || !strings.Contains(sddl, "(") {
		sddl = "S:"
	}
	sd, err := windows.SecurityDescriptorFromString(sddl)
	if err != nil {
		return err
	}
	acl, _, err := sd.SACL()
	if err != nil {
		return err
	}
	return windows.SetNamedSecurityInfo(p, windows.SE_FILE_OBJECT, windows.SACL_SECURITY_INFORMATION, nil, nil, nil, acl)
}

func deUTF16(b []byte) []byte {
	b = bytes.TrimPrefix(b, []byte{0xff, 0xfe})
	if len(b) < 2 || b[1] != 0 {
		return b
	}
	u := make([]uint16, len(b)/2)
	for i := range u {
		u[i] = binary.LittleEndian.Uint16(b[i*2:])
	}
	return []byte(string(utf16.Decode(u)))
}

func consultarLog(q string, extra ...string) ([]registroWin, error) {
	b, err := rodarWin("wevtutil.exe", append([]string{"qe", "Security", "/q:" + q, "/f:xml", "/uni:true"}, extra...)...)
	if err != nil {
		return nil, err
	}
	return lerRegistros(bytes.NewReader(deUTF16(b)))
}

func consultarAuditoria(ultimo uint64, aprender bool) ([]registroWin, uint64, error) {
	var s []registroWin
	if aprender {
		// Quem já estava conectado antes: vem do mais novo para o mais velho.
		s, _ = consultarLog("*[System[(EventID=4624)]]", "/c:5000", "/rd:true")
		slices.Reverse(s)
	}
	fim, err := consultarLog("*", "/c:1", "/rd:true")
	if err != nil || len(fim) == 0 {
		return s, ultimo, err
	}
	// Primeira vez, ou log apagado e recomeçado: vale a partir de agora.
	if ultimo == 0 || fim[0].Numero < ultimo {
		return s, fim[0].Numero, nil
	}
	l, err := consultarLog(fmt.Sprintf("*[System[(EventID=4663 or EventID=4660 or EventID=4624) and EventRecordID>%d]]", ultimo), "/c:30000")
	if err != nil {
		return s, ultimo, err
	}
	if len(l) > 0 {
		ultimo = l[len(l)-1].Numero
	}
	return append(s, l...), ultimo, nil
}
