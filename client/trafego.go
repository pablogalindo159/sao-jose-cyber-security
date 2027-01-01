package main

import "time"

// Quanto este computador usou da rede, somando as placas de verdade.
// VPN e placas virtuais ficam fora: o mesmo dado contaria duas vezes.
type Trafego struct {
	Rx float64 `json:"rx_bps"`
	Tx float64 `json:"tx_bps"`
}

type contagem struct{ rx, tx uint64 }

type medidorRede struct {
	antes  map[string]contagem
	quando time.Time
}

// medir devolve a média desde a leitura anterior; nulo na primeira.
func (m *medidorRede) medir(agora map[string]contagem, t time.Time) *Trafego {
	antes, seg := m.antes, t.Sub(m.quando).Seconds()
	if antes != nil && seg < 5 {
		return nil // alerta urgente fora de hora: espera a próxima para não distorcer
	}
	m.antes, m.quando = agora, t
	if antes == nil {
		return nil
	}
	var r Trafego
	placas := 0
	for n, a := range agora {
		b, tinha := antes[n]
		// Placa nova, ou contador que voltou a zero.
		if !tinha || a.rx < b.rx || a.tx < b.tx {
			continue
		}
		placas++
		r.Rx += float64(a.rx-b.rx) * 8 / seg
		r.Tx += float64(a.tx-b.tx) * 8 / seg
	}
	if placas == 0 {
		return nil
	}
	return &r
}
