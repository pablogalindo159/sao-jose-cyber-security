@if(request()->filled('cliente') && ctype_digit((string) request()->query('cliente')))<input type="hidden" name="cliente" value="{{ request()->query('cliente') }}">@endif
