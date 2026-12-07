<?php
// includes/pagination.php
// Shared paging for long tables: 20 rows per page, with "Showing 21–40 of 85"
// and the page buttons placed underneath the table.
//
// Usage:
//   $pg = paginate($totalRows);                 // reads ?page= from the URL
//   ... SQL "LIMIT ? OFFSET ?" with $pg['per_page'], $pg['offset']
//       or array_slice($rows, $pg['offset'], $pg['per_page']) ...
//   pagination_bar($pg, 'anchor-id');           // after the </table>

const ROWS_PER_PAGE = 20;

// Works out the current page from the URL and keeps it between 1 and the last page.
// $param lets one page have more than one paged table (e.g. 'page', 'fpage').
function paginate(int $total, string $param = 'page', int $perPage = ROWS_PER_PAGE): array {
    $pages  = max(1, (int)ceil($total / $perPage));
    $page   = min($pages, max(1, (int)($_GET[$param] ?? 1)));
    $offset = ($page - 1) * $perPage;
    return [
        'total'    => $total,
        'page'     => $page,
        'pages'    => $pages,
        'per_page' => $perPage,
        'offset'   => $offset,
        'param'    => $param,
        'first'    => $total ? $offset + 1 : 0,           // number of the first row shown
        'last'     => min($offset + $perPage, $total),     // number of the last row shown
    ];
}

// The current page's URL with only the page number changed, so filters in the URL are kept.
// $anchor scrolls the browser back to the table after the click.
function page_url(array $pg, int $page, string $anchor = ''): string {
    $query = $_GET;
    unset($query['export']);                  // never turn a page link into a CSV download
    if ($page > 1) {
        $query[$pg['param']] = $page;
    } else {
        unset($query[$pg['param']]);          // page 1 is the default, keep the URL short
    }
    return '?' . http_build_query($query) . ($anchor !== '' ? '#' . $anchor : '');
}

// Page numbers to show: first, last, and two either side of the current page.
// Gaps become null and are shown as "…", e.g. 1 … 4 5 [6] 7 8 … 33
function page_numbers(int $page, int $pages): array {
    $show = [];
    for ($p = 1; $p <= $pages; $p++) {
        if ($p === 1 || $p === $pages || abs($p - $page) <= 2) {
            if ($show && end($show) !== $p - 1) {
                $show[] = null;
            }
            $show[] = $p;
        }
    }
    return $show;
}

// "Showing 21–40 of 85 · page 2 of 5" and the Previous / numbers / Next buttons.
// Call it straight after the table.
function pagination_bar(array $pg, string $anchor = ''): void {
    if ($pg['total'] === 0) {
        return;
    }
    $h = function (string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); };

    echo '<div class="pagination-bar">';
    echo '<p class="muted">Showing ' . $pg['first'] . '–' . $pg['last'] . ' of ' . $pg['total']
       . ($pg['pages'] > 1 ? ' · page ' . $pg['page'] . ' of ' . $pg['pages'] : '') . '</p>';

    if ($pg['pages'] > 1) {
        echo '<nav class="pagination no-print" aria-label="Pages">';
        echo $pg['page'] > 1
            ? '<a href="' . $h(page_url($pg, $pg['page'] - 1, $anchor)) . '" rel="prev">&larr; Previous</a>'
            : '<span class="disabled">&larr; Previous</span>';

        foreach (page_numbers($pg['page'], $pg['pages']) as $p) {
            if ($p === null) {
                echo '<span class="gap">…</span>';
            } elseif ($p === $pg['page']) {
                echo '<span class="current" aria-current="page">' . $p . '</span>';
            } else {
                echo '<a href="' . $h(page_url($pg, $p, $anchor)) . '">' . $p . '</a>';
            }
        }

        echo $pg['page'] < $pg['pages']
            ? '<a href="' . $h(page_url($pg, $pg['page'] + 1, $anchor)) . '" rel="next">Next &rarr;</a>'
            : '<span class="disabled">Next &rarr;</span>';
        echo '</nav>';
    }
    echo '</div>';
}
