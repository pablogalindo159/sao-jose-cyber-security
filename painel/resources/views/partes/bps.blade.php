@php($b=(float)$b){{ $b >= 1e6 ? number_format($b/1e6,1,',','.').' Mbps' : number_format($b/1e3,0,',','.').' kbps' }}
