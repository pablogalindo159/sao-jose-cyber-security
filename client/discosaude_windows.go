package main

import "time"

const scriptDiscos = `$ErrorActionPreference='SilentlyContinue'
$prev = @{}
Get-CimInstance -Namespace root\wmi -ClassName MSStorageDriver_FailurePredictStatus | Where-Object { $_.PredictFailure } | ForEach-Object { $prev[($_.InstanceName -replace '_\d+$','').ToLower()] = $true }
$pnp = @{}
Get-CimInstance Win32_DiskDrive | ForEach-Object { $pnp[[string]$_.Index] = ([string]$_.PNPDeviceID).ToLower() }
$l = @(Get-PhysicalDisk | ForEach-Object {
  $c = $_ | Get-StorageReliabilityCounter
  $s = switch ([string]$_.HealthStatus) { 'Healthy' {'ok'} 'Warning' {'atencao'} 'Unhealthy' {'falha'} default {''} }
  if ($prev[$pnp[[string]$_.DeviceId]]) { $s = 'falha' }
  $r = @{ nome = ([string]$_.FriendlyName).Trim(); serie = ([string]$_.SerialNumber).Trim(); tipo = [string]$_.MediaType; tamanho = [uint64]$_.Size; situacao = $s }
  if ($c) {
    if ($null -ne $c.Wear) { $r.desgaste = [int]$c.Wear }
    if ($null -ne $c.Temperature) { $r.temperatura = [int]$c.Temperature }
    if ($null -ne $c.PowerOnHours) { $r.horas = [int]$c.PowerOnHours }
    if ($null -ne $c.ReadErrorsUncorrected) { $r.erros = [int][math]::Min([double]$c.ReadErrorsUncorrected, 2000000000) }
  }
  $r
})
@{ discos = $l } | ConvertTo-Json -Compress -Depth 4`

func discosFisicos() []DiscoFisico {
	var r struct {
		Discos []DiscoFisico `json:"discos"`
	}
	if !powershellTempo(scriptDiscos, &r, 2*time.Minute) {
		return nil
	}
	return arrumarDiscos(r.Discos)
}
