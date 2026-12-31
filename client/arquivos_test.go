package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"
)

func evWin(n, id int, em time.Time, dados ...string) string {
	b := fmt.Sprintf(`<Event xmlns='http://schemas.microsoft.com/win/2004/08/events/event'><System><Provider Name='Microsoft-Windows-Security-Auditing'/><EventID>%d</EventID><TimeCreated SystemTime='%s'/><EventRecordID>%d</EventRecordID></System><EventData>`, id, em.UTC().Format("2006-01-02T15:04:05.0000000Z"), n)
	for i := 0; i+1 < len(dados); i += 2 {
		b += fmt.Sprintf("<Data Name='%s'>%s</Data>", dados[i], dados[i+1])
	}
	return b + "</EventData></Event>\r\n"
}

func TestQuemMexeuNoArquivo(t *testing.T) {
	a := novoAuditor()
	a.ligado, a.pastas = true, []string{`D:\Dados`}
	existem := map[string]int{`D:\Dados\alterado.xlsx`: 1, `D:\Dados\word.docx`: 1, `D:\Dados\Contratos`: 2}
	a.existe = func(p string) int { return existem[p] }
	ini := time.Now().Add(-time.Minute)
	n := 0
	x := ""
	ac := func(user, arq, mask, alca string) {
		n++
		x += evWin(n, 4663, ini, "SubjectUserName", user, "SubjectDomainName", "EMPRESA", "SubjectLogonId", "0x9a", "ObjectName", arq, "HandleId", alca, "ProcessId", "0x4", "ProcessName", "", "AccessMask", mask)
	}
	apaga := func(alca string) {
		n++
		x += evWin(n, 4660, ini, "SubjectLogonId", "0x9a", "HandleId", alca, "ProcessId", "0x4")
	}
	n++
	x += evWin(n, 4624, ini, "TargetLogonId", "0x9a", "IpAddress", "::ffff:192.168.0.31", "LogonType", "3")
	ac("ana", `D:\Dados\Contratos\João &amp; Cia.pdf`, "0x10000", "0x10")
	apaga("0x10")
	ac("ana", `D:\Dados\alterado.xlsx`, "0x2", "0x11")
	ac("ana", `D:\Dados\alterado.xlsx`, "0x6", "0x12")
	ac("ana", `D:\Dados\word.docx`, "0x10000", "0x13") // salvo pelo Word: apaga e recria
	apaga("0x13")
	ac("ana", `D:\Dados\velho.txt`, "0x10000", "0x14") // renomeado: não tem 4660
	ac("ana", `D:\Dados\~$word.docx`, "0x10000", "0x15")
	apaga("0x15")
	ac("ana", `D:\Dados\1A2B3C4D`, "0x10000", "0x16")
	ac("SRV$", `D:\Dados\antivirus.dat`, "0x10000", "0x17")
	apaga("0x17")
	ac("ana", `D:\DadosOutros\x.txt`, "0x10000", "0x18")
	apaga("0x18")
	ac("ana", `D:\Dados\Contratos`, "0x2", "0x20") // só criou algo dentro da pasta
	ac("ana", `D:\Dados\so-leitura.txt`, "0x1", "0x19")
	l, err := lerRegistros(strings.NewReader(x))
	if err != nil || len(l) != n {
		t.Fatalf("%v %d de %d", err, len(l), n)
	}
	a.receber(l)
	a.concluir(ini.Add(5 * time.Second))
	if len(a.fila) != 0 {
		t.Fatal("concluiu antes de assentar")
	}
	a.concluir(time.Now())
	r := []string{}
	for _, i := range a.fila {
		if i.Usuario != `EMPRESA\ana` || i.IP != "192.168.0.31" || i.Em != ini.Unix() {
			t.Errorf("%+v", i)
		}
		r = append(r, i.Acao+" "+strings.TrimPrefix(i.Caminho, `D:\Dados\`))
	}
	if g := strings.Join(r, "|"); g != `apagado Contratos\João & Cia.pdf|alterado alterado.xlsx|alterado word.docx|movido velho.txt` {
		t.Error(g)
	}
	// Painel fora: guarda e manda depois, uma vez só.
	fora, chegou := true, 0
	h := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, q *http.Request) {
		if fora {
			w.WriteHeader(500)
			return
		}
		var c struct{ Itens []ItemArquivo }
		_ = json.NewDecoder(q.Body).Decode(&c)
		chegou += len(c.Itens)
		_, _ = w.Write([]byte("{}"))
	}))
	defer h.Close()
	c := &Config{Servidor: h.URL, Token: "t"}
	a.enviar(c)
	fora = false
	a.enviar(c)
	a.enviar(c)
	if chegou != 4 || len(a.fila) != 0 {
		t.Errorf("%d chegaram, %d na fila", chegou, len(a.fila))
	}
	// Depois de reiniciar, continua do que ainda não foi entregue.
	a.marcador, a.ultimo = t.TempDir()+"/ultimo", 90
	a.pendente = []acessoArquivo{{numero: 71}}
	a.guardar()
	if b, _ := os.ReadFile(a.marcador); string(b) != "70" {
		t.Errorf("marcador %q", b)
	}
	a.fila, a.pendente = []ItemArquivo{{}}, nil
	a.guardar()
	if a.gravado != 70 {
		t.Error("avançou com itens na fila")
	}
}
