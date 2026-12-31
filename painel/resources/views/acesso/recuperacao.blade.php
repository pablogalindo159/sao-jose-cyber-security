@extends('porta')@section('titulo','Códigos de recuperação')@section('corpo')
<p><b>Guarde estes códigos.</b> Cada um vale uma vez, se você perder o celular. Eles não aparecem de novo.</p>
<pre>{{ implode("\n", $codigos) }}</pre><a class="bt" href="/">Já guardei, continuar</a>@endsection
