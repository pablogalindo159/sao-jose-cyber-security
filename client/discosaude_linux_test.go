package main

import (
	"encoding/json"
	"testing"
)

func TestLeituraDoSmartctl(t *testing.T) {
	var x smartJSON
	if err := json.Unmarshal([]byte(`{"model_name":"HD X","serial_number":"1","rotation_rate":7200,"user_capacity":{"bytes":500},"smart_status":{"passed":false},"temperature":{"current":41},"power_on_time":{"hours":9000},"ata_smart_attributes":{"table":[{"id":5,"raw":{"value":9}},{"id":197,"raw":{"value":3}},{"id":198,"raw":{"value":1}}]}}`), &x); err != nil {
		t.Fatal(err)
	}
	if d := x.disco(); d.Situacao != "falha" || d.Tipo != "HDD" || *d.Erros != 3 || *d.Horas != 9000 {
		t.Fatalf("%+v", d)
	}
}
