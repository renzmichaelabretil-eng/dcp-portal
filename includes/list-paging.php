<?php
/**
 * Sorts and pages a list on the server, so long lists send one page of rows instead of all of them.
 * Sorting covers the whole list, not only the rows on screen.
 *
 * $columns maps each heading to a row field, a function that returns the sort value, or null (not sortable).
 * Returns ['rows' => rows of this page, 'head' => heading cells, 'foot' => page links].
 */
function pagedList(array $rows, array $columns, string $noun, string $anchor, int $defaultPerPage = 20): array {
    $labels = array_keys($columns);
    $sortIndex = filter_input(INPUT_GET, 'sort', FILTER_VALIDATE_INT);
    $descending = ($_GET['dir'] ?? '') === 'desc';
    $sortBy = is_int($sortIndex) && isset($labels[$sortIndex]) ? $columns[$labels[$sortIndex]] : null;
    if ($sortBy !== null) {
        $valueOf = is_string($sortBy) ? static fn(array $row): mixed => $row[$sortBy] ?? '' : $sortBy;
        $keyed = array_map(static fn(array $row): array => [$valueOf($row), $row], $rows);
        usort($keyed, static function (array $a, array $b) use ($descending): int {
            $blankA = trim((string)$a[0]) === ''; $blankB = trim((string)$b[0]) === '';
            if ($blankA || $blankB) { return $blankA <=> $blankB; } // blanks always go last
            $order = is_numeric($a[0]) && is_numeric($b[0]) ? (float)$a[0] <=> (float)$b[0] : strnatcasecmp((string)$a[0], (string)$b[0]);
            return $descending ? -$order : $order;
        });
        $rows = array_column($keyed, 1);
    }
    $total = count($rows);
    [$pageNo, $perPage, $offset, $pages] = serverPagination($total, $defaultPerPage);
    $head = '';
    foreach ($labels as $index => $label) {
        if ($columns[$label] === null) { $head .= '<th data-no-sort>' . e((string)$label) . '</th>'; continue; }
        $active = $sortBy !== null && $sortIndex === $index;
        $url = '?' . http_build_query(array_merge($_GET, ['sort' => $index, 'dir' => $active && !$descending ? 'desc' : 'asc', 'p' => 1])) . '#' . $anchor;
        $icon = $active ? ($descending ? 'arrow_downward' : 'arrow_upward') : 'unfold_more';
        $head .= '<th data-no-sort aria-sort="' . ($active ? ($descending ? 'descending' : 'ascending') : 'none') . '"><a class="table-sort-link' . ($active ? ' active' : '') . '" href="' . e($url) . '">' . e((string)$label) . '<span class="button-icon-symbol" aria-hidden="true">' . $icon . '</span></a></th>';
    }
    return ['rows' => array_slice($rows, $offset, $perPage), 'head' => $head, 'foot' => renderServerPagination($pageNo, $perPage, $pages, $total, $noun, $anchor)];
}
