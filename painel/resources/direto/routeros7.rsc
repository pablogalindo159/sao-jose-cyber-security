:set n 0
:foreach i in=[/interface wireguard peers find] do={
  :if ($n < 100) do={
    :do {
      :local x [/interface wireguard peers get $i]
      :set o ($o . "peer" . [$L ($x->"name")] . [$L ($x->"comment")] . [$L ($x->"allowed-address")] . "\t" . ($x->"public-key") . [$L ($x->"interface")] . [$L ($x->"current-endpoint-address")] . "\t" . ($x->"rx") . "\t" . ($x->"tx") . "\t" . ($x->"last-handshake") . "\n")
    } on-error={}
  }
  :set n ($n + 1)
}
