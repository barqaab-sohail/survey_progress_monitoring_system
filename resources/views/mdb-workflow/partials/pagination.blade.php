@if ($paginator->hasPages())
<nav class="mdb-pagination" aria-label="Survey batch pagination">
    <p class="mdb-pagination-summary">Showing {{ $paginator->firstItem() }} to {{ $paginator->lastItem() }} of {{ $paginator->total() }} results</p>
    <div class="mdb-pagination-links">
        @if ($paginator->onFirstPage())
            <span class="btn btn-light" aria-disabled="true">Previous</span>
        @else
            <a class="btn btn-light" href="{{ $paginator->previousPageUrl() }}" rel="prev">Previous</a>
        @endif
        @foreach ($elements as $element)
            @if (is_string($element))
                <span class="mdb-pagination-gap">{{ $element }}</span>
            @else
                @foreach ($element as $page => $url)
                    @if ($page == $paginator->currentPage())
                        <span class="btn btn-primary mdb-pagination-number" aria-current="page" aria-label="Page {{ $page }}">{{ $page }}</span>
                    @else
                        <a class="btn btn-light mdb-pagination-number" href="{{ $url }}" aria-label="Page {{ $page }}">{{ $page }}</a>
                    @endif
                @endforeach
            @endif
        @endforeach
        @if ($paginator->hasMorePages())
            <a class="btn btn-light" href="{{ $paginator->nextPageUrl() }}" rel="next">Next</a>
        @else
            <span class="btn btn-light" aria-disabled="true">Next</span>
        @endif
    </div>
</nav>
@endif
