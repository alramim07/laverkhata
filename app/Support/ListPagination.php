<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Shared server-side list pagination parameters + response meta.
 *
 * List endpoints accept ?page=1&per_page=25 (per_page is clamped to
 * 1..100 so a client can never request an unbounded page) and return
 * { data: [...], meta: { current_page, per_page, total, last_page,
 * from, to } }. `total` is the filtered row count, so the frontend
 * "Showing X-Y of Z" line always matches the rows under it.
 */
final class ListPagination
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    public static function page(Request $request): int
    {
        return max(1, (int) $request->query('page', 1));
    }

    public static function perPage(Request $request): int
    {
        $perPage = (int) $request->query('per_page', self::DEFAULT_PER_PAGE);

        return max(1, min(self::MAX_PER_PAGE, $perPage));
    }

    /**
     * @return array{current_page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null}
     */
    public static function meta(int $total, int $page, int $perPage, int $countOnPage): array
    {
        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
            'from' => $countOnPage > 0 ? (($page - 1) * $perPage) + 1 : null,
            'to' => $countOnPage > 0 ? (($page - 1) * $perPage) + $countOnPage : null,
        ];
    }

    /**
     * LIKE pattern for a user search term. `%` is stripped so a search
     * can never widen itself into a match-everything wildcard; the term
     * itself is always bound as a parameter by the query builder.
     */
    public static function likePattern(string $term): string
    {
        return '%'.str_replace('%', '', trim($term)).'%';
    }

    public static function searchTerm(Request $request): string
    {
        return mb_substr(trim((string) $request->query('search', '')), 0, 255);
    }
}
