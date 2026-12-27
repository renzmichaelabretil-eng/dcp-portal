<?php
/**
 * PSDS belong to a district, not to one school. Their records stay in the database for the
 * district supervisor pages, but school personnel lists, counts and exports leave them out.
 */
function isPsdsPosition(?string $position): bool {
    $normalized = trim((string)preg_replace('/[^a-z0-9]+/', ' ', strtolower((string)$position)));
    return str_contains($normalized, 'district supervisor') || str_contains(str_replace(' ', '', $normalized), 'psds');
}

/** SQL condition for the same rule. $column must be a column name from the code, never user input. */
function notPsdsSql(string $column = 'position'): string {
    $value = 'LOWER(REPLACE(REPLACE(REPLACE(COALESCE('.$column.',""),"-"," "),"  "," "),"  "," "))';
    return '('.$value.' NOT LIKE "%district supervisor%" AND '.$value.' NOT LIKE "%psds%" AND '.$value.' NOT LIKE "%p.s.d.s%")';
}
