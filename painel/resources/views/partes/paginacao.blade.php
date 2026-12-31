@if($paginator->hasPages())<nav class="pag" aria-label="Páginas">
@if(!$paginator->onFirstPage())<a href="{{ $paginator->previousPageUrl() }}">Anterior</a>@endif
<span class="sec">Página {{ $paginator->currentPage() }}@if(method_exists($paginator,'lastPage')) de {{ $paginator->lastPage() }}@endif</span>
@if($paginator->hasMorePages())<a href="{{ $paginator->nextPageUrl() }}">Próxima</a>@endif</nav>@endif
