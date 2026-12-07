<?php

namespace App\Frontend;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** One page of a long list for a React screen, with what the pager needs. */
final class Paged
{
    /** @return array{rows: list<mixed>, page: int, lastPage: int, total: int, from: int, to: int} */
    public static function of(LengthAwarePaginator $page, Closure $row): array
    {
        return [
            'rows' => collect($page->items())->map($row)->values()->all(),
            'page' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'total' => $page->total(),
            'from' => (int) $page->firstItem(),
            'to' => (int) $page->lastItem(),
        ];
    }
}
