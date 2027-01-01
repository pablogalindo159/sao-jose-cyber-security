# Sao Jose Cyber Security: leitura do roteador. So envia, nao recebe ordens.
:local o "SJ1\n"
:local L do={
  :local s [:pick [:tostr $1] 0 250]
  :foreach c in={"\n";"\r";"\t"} do={
    :local p [:find $s $c]
    :while ([:typeof $p] = "num") do={
      :set s ([:pick $s 0 $p] . " " . [:pick $s ($p + 1) [:len $s]])
      :set p [:find $s $c]
    }
  }
  :return ("\t" . $s)
}
:do {
  :local r [/system resource get]
  :set o ($o . "sys" . [$L ($r->"version")] . [$L ($r->"board-name")] . [$L ($r->"cpu-load")] . [$L ($r->"total-memory")] . [$L ($r->"free-memory")] . [$L ($r->"total-hdd-space")] . [$L ($r->"free-hdd-space")] . [$L ($r->"uptime")] . "\n")
} on-error={}
:local n 0
:foreach i in=[/interface find] do={
  :if ($n < 120) do={
    :do {
      :local x [/interface get $i]
      :set o ($o . "if" . [$L ($x->"name")] . [$L ($x->"type")] . [$L ($x->"running")] . [$L ($x->"disabled")] . [$L ($x->"rx-byte")] . [$L ($x->"tx-byte")] . [$L ($x->"comment")] . "\n")
    } on-error={}
  }
  :set n ($n + 1)
}
:foreach i in=[/ip route find where dst-address="0.0.0.0/0"] do={
  :do {
    :local x [/ip route get $i]
    :set o ($o . "rota" . [$L ($x->"gateway")] . [$L ($x->"immediate-gw")] . [$L ($x->"distance")] . [$L ($x->"active")] . [$L ($x->"disabled")] . [$L ($x->"inactive")] . [$L ($x->"routing-table")] . [$L ($x->"routing-mark")] . [$L ($x->"gateway-status")] . [$L ($x->"comment")] . "\n")
  } on-error={}
}
:foreach i in=[/ip dhcp-client find] do={
  :do {
    :local x [/ip dhcp-client get $i]
    :set o ($o . "dhcpc" . [$L ($x->"interface")] . [$L ($x->"disabled")] . [$L ($x->"add-default-route")] . [$L ($x->"default-route-distance")] . "\n")
  } on-error={}
}
:do {
  :foreach i in=[/interface pppoe-client find] do={
    :local x [/interface pppoe-client get $i]
    :set o ($o . "pppoe" . [$L ($x->"name")] . [$L ($x->"disabled")] . [$L ($x->"add-default-route")] . [$L ($x->"default-route-distance")] . "\n")
  }
} on-error={}
:do {
  :foreach i in=[/ppp active find] do={
    :local x [/ppp active get $i]
    :set o ($o . "ppp" . [$L ($x->"service")] . [$L ($x->"name")] . [$L ($x->"caller-id")] . [$L ($x->"address")] . [$L ($x->"uptime")] . "\n")
  }
  :set o ($o . "ppp_ok\n")
} on-error={}
:do {
  :foreach i in=[/interface ovpn-client find] do={
    :local x [/interface ovpn-client get $i]
    :set o ($o . "ovpnc" . [$L ($x->"name")] . [$L ($x->"running")] . [$L ($x->"disabled")] . [$L ($x->"connect-to")] . "\n")
  }
} on-error={}
#7#
:set n 0
:do {
  :local l [/log find]
  :local t [:len $l]
  :local p ($t - 40)
  :if ($p < 0) do={ :set p 0 }
  :while ($p < $t) do={
    :local x [/log get ($l->$p)]
    :local tp ""
    :foreach k in=($x->"topics") do={ :set tp ($tp . "," . $k) }
    :set o ($o . "log" . [$L ($l->$p)] . [$L ($x->"time")] . [$L $tp] . [$L ($x->"message")] . "\n")
    :set p ($p + 1)
  }
} on-error={}
:set n 0
:foreach i in=[/ip dhcp-server lease find] do={
  :if ($n < 400 and [:len $o] < 48000) do={
    :do {
      :local x [/ip dhcp-server lease get $i]
      :set o ($o . "lease" . [$L ($x->"address")] . [$L ($x->"mac-address")] . [$L ($x->"host-name")] . [$L ($x->"status")] . "\n")
    } on-error={}
  }
  :set n ($n + 1)
}
:set o ($o . "fim\n")
/tool fetch url="@URL@/api/v1/direto" http-method=post http-header-field="Authorization: Bearer @TOKEN@,Content-Type: text/plain" http-data=$o output=none@CERT@
