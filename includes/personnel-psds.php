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

// Uploaded names often end with " - <employee ID>". Lists show the ID on its own line, so drop that copy.
function personnelListName(array $person): string {
    $name=trim((string)($person['full_name']??''));$id=trim((string)($person['employee_id']??''));
    if($id===''){return properCaseName($name);}
    $short=rtrim((string)preg_replace('/\s+-\s*'.preg_quote($id,'/').'$/u','',$name));
    return properCaseName($short!==''?$short:$name);
}

/** Same clean-up for free-text names that have no separate ID, such as an accountable person. */
function personDisplayName(?string $name): string {
    $name=trim((string)$name);
    $short=trim((string)preg_replace('/\s+-\s*\d{4,}$/','',$name));
    return properCaseName($short!==''?$short:$name);
}
