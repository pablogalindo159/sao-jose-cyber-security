package main

import "testing"

func TestValidarServidor(t *testing.T) {
	ok := map[string]string{"painel.com.br/": "https://painel.com.br", "https://a.com": "https://a.com", "http://192.168.0.5:8000": "http://192.168.0.5:8000", "http://localhost:8000": "http://localhost:8000"}
	for e, q := range ok {
		if r, err := validarServidor(e); err != nil || r != q {
			t.Errorf("%s => %q %v", e, r, err)
		}
	}
	for _, e := range []string{"", "http://painel.com.br", "http://8.8.8.8", "ftp://a.com", "https://u:s@a.com", "https://a.com?x=1"} {
		if _, err := validarServidor(e); err == nil {
			t.Errorf("deveria recusar %q", e)
		}
	}
}

func TestLerPing(t *testing.T) {
	for s, q := range map[string]int{
		"Resposta de 192.168.0.1: bytes=32 tempo=12ms TTL=64": 12, "Reply from 10.0.0.1: bytes=32 time<1ms TTL=64": 1,
		"a tempo=10ms TTL=64\nb tempo=20ms TTL=64\n Mínimo = 10ms, Máximo = 20ms, Média = 15ms":                              15,
		"64 bytes from 1.1.1.1: icmp_seq=1 ttl=55 time=4.83 ms\n1 packets transmitted, 1 received, 0% packet loss, time 0ms": 4,
	} {
		if v, n := lerPing(s); n == 0 || v != q {
			t.Errorf("%q => %d %d", s, v, n)
		}
	}
	for _, s := range []string{"", "Resposta de 192.168.0.9: Host de destino inacessível.", "1 packets transmitted, 0 received, 100% packet loss, time 0ms"} {
		if _, n := lerPing(s); n > 0 {
			t.Errorf("não deveria aceitar %q", s)
		}
	}
	if testar(Alvo{IP: "-c 1.1.1.1; ls"}).OK {
		t.Error("IP inválido")
	}
}

func TestPercentuais(t *testing.T) {
	if v := usoCPU(cpuTempos{100, 200}, cpuTempos{150, 300}); v != 50 {
		t.Error(v)
	}
	if v := usoCPU(cpuTempos{100, 200}, cpuTempos{100, 200}); v != 0 {
		t.Error(v)
	}
	if pct(5, 0) != 0 || pct(20, 10) != 100 || pct(-1, 10) != 0 {
		t.Error("limites")
	}
}
