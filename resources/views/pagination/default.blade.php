{{-- Custom pagination matching app.css (.pagination-wrap / .page-btn).
     The Laravel default view relies on Tailwind classes this app does not
     load, which made its chevron SVGs render at full size. --}}
@if ($paginator->hasPages())
    <nav class="pagination-wrap" role="navigation" aria-label="Navigasi halaman">
        <div class="pagination-info">
            Menampilkan <strong>{{ $paginator->firstItem() ?? 0 }}</strong>
            sampai <strong>{{ $paginator->lastItem() ?? 0 }}</strong>
            dari <strong>{{ $paginator->total() }}</strong> data
        </div>

        <div class="pagination">
            @if ($paginator->onFirstPage())
                <span class="page-btn disabled" aria-disabled="true">&lsaquo;</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" class="page-btn" rel="prev" aria-label="Halaman sebelumnya">&lsaquo;</a>
            @endif

            @foreach ($elements as $element)
                @if (is_string($element))
                    <span class="page-number disabled" aria-disabled="true">{{ $element }}</span>
                @endif

                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span class="page-number active" aria-current="page">{{ $page }}</span>
                        @else
                            <a href="{{ $url }}" class="page-number">{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" class="page-btn" rel="next" aria-label="Halaman berikutnya">&rsaquo;</a>
            @else
                <span class="page-btn disabled" aria-disabled="true">&rsaquo;</span>
            @endif
        </div>
    </nav>
@endif
