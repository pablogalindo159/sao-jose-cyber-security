@extends('base')@section('titulo','Auditoria')@section('corpo')
<div class="topo"><h1>Auditoria</h1></div><section class="cx"><div class="rola"><table><thead><tr><th>Quando</th><th>Quem</th><th>Ação</th><th>Alvo</th><th>IP</th></tr></thead><tbody>
@foreach($registros as $x)<tr><td>{{ $x->criado_em->format('d/m/Y H:i') }}</td><td>{{ $x->autor }}</td><td>{{ $x->acao }}</td><td>{{ $x->alvo }}</td><td>{{ $x->ip }}</td></tr>@endforeach</tbody></table></div></section>{{ $registros->links() }}@endsection
