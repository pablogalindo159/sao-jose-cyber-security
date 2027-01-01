:set n 0
:foreach i in=[/interface wireguard peers find] do={
  :if ($n < 100) do={
    :do {
      :local x [/interface wireguard peers get $i]
      :set o ($o . "peer" . [$L ($x->"name")] . [$L ($x->"comment")] . [$L ($x->"allowed-address")] . [$L ($x->"public-key")] . [$L ($x->"interface")] . [$L ($x->"current-endpoint-address")] . [$L ($x->"rx")] . [$L ($x->"tx")] . [$L ($x->"last-handshake")] . "\n")
    } on-error={}
  }
  :set n ($n + 1)
}
