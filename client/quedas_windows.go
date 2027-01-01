package main

import (
	"fmt"
	"time"
)

func lerQuedas(ligou time.Time) ([]string, bool) {
	var r struct {
		L []string `json:"l"`
	}
	ok := powershell(fmt.Sprintf(`$d = [DateTimeOffset]::FromUnixTimeSeconds(%d).LocalDateTime;
$l = @(
  Get-WinEvent -MaxEvents 5 -FilterHashtable @{ LogName = 'System'; ProviderName = 'Microsoft-Windows-Kernel-Power'; Id = 41; StartTime = $d }
  Get-WinEvent -MaxEvents 5 -FilterHashtable @{ LogName = 'System'; ProviderName = 'EventLog'; Id = 6008; StartTime = $d }
  Get-WinEvent -MaxEvents 5 -FilterHashtable @{ LogName = 'System'; ProviderName = 'Microsoft-Windows-WER-SystemErrorReporting'; Id = 1001; StartTime = $d }
) | ForEach-Object { $_.ToXml() };
@{ l = @($l) } | ConvertTo-Json -Compress`, ligou.Add(-2*time.Minute).Unix()), &r)
	return r.L, ok
}
