<form method="post" action="/externo/dominios{{ $d ? '/'.$d->id : '' }}" style="margin-top:10px;max-width:520px">@csrf @if($d)@method('put')@else<input type="hidden" name="cliente_id" value="{{ $cliente->id }}">@endif
<label>Domínio<input name="dominio" value="{{ $d?->dominio ?? old('dominio') }}" maxlength="190" placeholder="empresa.com.br" required></label>
<label>Site para vigiar (opcional)<input name="site" value="{{ $d?->site ?? old('site') }}" maxlength="190" placeholder="www.empresa.com.br"></label>
<label class="lin"><input type="checkbox" name="email" value="1" @checked($d ? $d->email : true)> Conferir a proteção do e-mail</label>
<label>Seletor DKIM (opcional)<input name="seletor" value="{{ $d?->seletor ?? old('seletor') }}" maxlength="63"></label><button class="bt">Salvar e conferir</button></form>
