@php($b=(float)$b)@php($k=0)@while($b>=1024 && $k<5)@php($b/=1024)@php($k++)@endwhile{{ number_format($b, $k>2?1:0, ',', '.') }} {{ ['B','KB','MB','GB','TB','PB'][$k] }}
