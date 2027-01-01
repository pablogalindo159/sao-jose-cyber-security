@extends('base')@section('titulo',$cliente->exists?'Editar cliente':'Novo cliente')@section('corpo')
<div class="topo"><h1>{{ $cliente->exists ? 'Editar cliente' : 'Novo cliente' }}</h1></div>
<form class="cx" method="post" action="{{ $cliente->exists ? '/clientes/'.$cliente->id : '/clientes' }}" style="max-width:640px">@csrf @if($cliente->exists)@method('put')@endif
<label>Nome<input name="nome" value="{{ old('nome',$cliente->nome) }}" maxlength="150" required></label>
<label>CNPJ ou CPF<input name="documento" value="{{ old('documento',$cliente->documento) }}" maxlength="20"></label>
<label>Telefone<input name="telefone" value="{{ old('telefone',$cliente->telefone) }}" maxlength="30"></label>
<label>E-mail<input type="email" name="email" value="{{ old('email',$cliente->email) }}" maxlength="150"></label>
<label>Enviar o relatório mensal para (e-mail, opcional)<input type="email" name="relatorio_email" value="{{ old('relatorio_email',$cliente->relatorio_email) }}" maxlength="200"></label><label>Código do cliente no infosjp-novo<input name="codigo_externo" value="{{ old('codigo_externo',$cliente->codigo_externo) }}" maxlength="50"></label>
<label>Data em que o cliente autorizou o monitoramento<input type="date" name="autorizado_em" value="{{ old('autorizado_em',$cliente->autorizado_em?->format('Y-m-d')) }}"></label>
<p class="sec peq">Sem essa data não é possível gerar códigos de ativação.</p>
<label>Observações<textarea name="observacoes" rows="3">{{ old('observacoes',$cliente->observacoes) }}</textarea></label>
<fieldset><legend>Acesso remoto fora do padrão</legend><label class="lin"><input type="checkbox" name="acesso_avisar" value="1" @checked($errors->any() ? old('acesso_avisar') : $cliente->acesso_avisar)> Avisar acesso de outro país ou fora do horário</label>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px"><label>Normal a partir de<input type="time" name="acesso_ini" value="{{ old('acesso_ini',$cliente->acesso_ini) }}" required></label><label>até<input type="time" name="acesso_fim" value="{{ old('acesso_fim',$cliente->acesso_fim) }}" required></label></div>
<label class="lin"><input type="checkbox" name="acesso_fds" value="1" @checked($errors->any() ? old('acesso_fds') : $cliente->acesso_fds)> Sábado e domingo também são normais</label>
<label>Não avisar destes usuários ou IPs, um por linha<textarea name="acesso_livres" rows="2">{{ old('acesso_livres',implode("\n",$cliente->acesso_livres ?? [])) }}</textarea></label><p class="sec peq">Vale para Área de Trabalho Remota, SSH e VPN. Os acessos pelo nosso suporte ficam no histórico de cada computador.</p></fieldset>
@if($cliente->exists)<label class="lin"><input type="checkbox" name="ativo" value="1" @checked($cliente->ativo)> Cliente ativo (desmarcar bloqueia os apps dele)</label>@endif
<button class="bt">Salvar</button> <a class="bt s" href="{{ $cliente->exists ? '/clientes/'.$cliente->id : '/clientes' }}">Cancelar</a></form>@endsection
