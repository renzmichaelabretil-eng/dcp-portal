<?php
/**
 * Proper Case for personnel data. People type names and positions in capitals, small letters or a mix;
 * lists, forms, exports and new saves all go through these functions so they look the same.
 */
function properCaseWord(string $word, bool $isName, bool $isFirst, string $before = ''): string {
    static $acronyms = null;
    if ($acronyms === null) {
        $acronyms = array_fill_keys(explode(' ', 'ES NHS NCHS CNHS JHS SHS HS IS CS PS SNHS VNHS KNHS TNHS SCHI SPED MOOE SEF LGU ICT OIC TIC PSDS SDS ASDS OSDS SDO SGOD CID COS JO MT HT AO ADAS ADA HRMO PDO TLE TVL TVE EPP MAPEH GMRC EMIS LIS SBM SSLG SPG SPST SPET SST CESO SDRRM DRRM ADM DPDS CSU EVSU LNU NLAC LAC IRI PTA SPTA BAC DCP DS IT GAD ANHS BEIS SMEA CELL LNCAST'), '');
        foreach ($acronyms as $key => $_) { $acronyms[$key] = $key; }
        $acronyms += ['DEPED' => 'DepEd', 'EDD' => 'EdD', 'PHD' => 'PhD', 'ESP' => 'EsP', 'MACARTHUR' => 'MacArthur', "LGU'S" => "LGU's"];
    }
    $upper = mb_strtoupper($word, 'UTF-8');
    $lower = mb_strtolower($word, 'UTF-8');
    if (preg_match('/^(?:I{1,3}|IV|VI{0,3}|IX|X)$/', $upper)) {
        // "Vi" can be a given name; elsewhere these are numerals, as in Teacher III.
        return $isName && $upper === 'VI' ? 'Vi' : $upper;
    }
    if (!$isName && preg_match('/^(?=.*l)[lI]{2,3}$/', $word)) { return str_replace('l', 'I', $word); } // small L typed for I
    if ($before !== '' && ctype_digit($before) && in_array($lower, ['st', 'nd', 'rd', 'th'], true)) { return $lower; }
    if ($upper === 'PS' && ctype_digit($before)) { return 'Ps'; } // 4Ps
    if ($isName) {
        if (in_array($upper, ['TCH', 'TCHR', 'OSEC', 'DECSB'], true)) { return $upper; } // item-number codes
    } else {
        if (isset($acronyms[$upper])) { return $acronyms[$upper]; }
        if (preg_match('/^(?:MT|HT|T|AO|SP)(?:I{1,3}|IV|V)$/', $upper)) { return $upper; }
        // Capital letters with no vowel are initials (TMMNHS), except common short forms.
        if ($word === $upper && preg_match('/^[B-DF-HJ-NP-TV-XZ]{2,7}$/', $upper) && !in_array($upper, ['DR', 'DRS', 'MR', 'MRS', 'SR', 'JR', 'ST', 'BLDG', 'SCH'], true)) { return $upper; }
        if (!$isFirst && in_array($lower, ['of', 'the', 'and', 'in', 'for', 'to', 'at', 'by', 'or', 'on', 'from', 'with', 'as'], true)) { return $lower; }
    }
    if (preg_match('/^\p{Lu}\p{Ll}+\p{Lu}/u', $word)) { return $word; } // already styled: McPherson, DepEd
    if (preg_match("/^([DO])(['’])(\p{L}{2,})$/u", $upper, $m)) { return $m[1].$m[2].mb_convert_case($m[3], MB_CASE_TITLE, 'UTF-8'); }
    if ($isName && preg_match('/^MC(\p{L}{4,})$/u', $upper, $m)) { return 'Mc'.mb_convert_case($m[1], MB_CASE_TITLE, 'UTF-8'); }
    // Leyte place names keep a small letter after the hyphen: Matag-ob, Can-angay, Capili-an.
    if (!$isName && $before === '-' && preg_match('/^[aeiou]\p{L}{0,4}$/u', $lower)) { return $lower; }
    return mb_strtoupper(mb_substr($lower, 0, 1, 'UTF-8'), 'UTF-8').mb_substr($lower, 1, null, 'UTF-8');
}

function properCase(?string $value, bool $isName = false): string {
    $value = trim((string)$value);
    if ($value === '' || str_contains($value, '@')) { return $value; }
    $result = preg_replace_callback("/(?<before>[\d-]?)(?<word>\p{L}[\p{L}\p{M}]*(?:['’]\p{L}+)*)/u", static function (array $m) use ($isName): string {
        return $m['before'][0].properCaseWord($m['word'][0], $isName, $m[0][1] === 0, $m['before'][0]);
    }, $value, -1, $count, PREG_OFFSET_CAPTURE);
    if ($result !== null && !$isName) { $result = (string)preg_replace('/(?<!-)\bin-Charge/', 'In-Charge', $result); }
    return $result ?? $value; // unreadable text stays exactly as saved
}

function properCaseName(?string $name): string { return properCase($name, true); }

/** Applies the right rule to each personnel field that is present. IDs, numbers and dates are not touched. */
function properPersonnel(array $person): array {
    foreach (['last_name', 'first_name', 'middle_name', 'suffix', 'full_name', 'teacher_name', 'assigned_teacher_name'] as $field) {
        if (isset($person[$field])) { $person[$field] = properCaseName((string)$person[$field]); }
    }
    // Some records have the person's name typed in the Employee ID box.
    if (isset($person['employee_id']) && preg_match('/\p{L}{3,}[ ,]+\p{L}{2,}/u', (string)$person['employee_id'])) {
        $person['employee_id'] = properCaseName((string)$person['employee_id']);
    }
    foreach (['position', 'oic_office', 'fund_source', 'separation_cause', 'transferred_from', 'transferred_to'] as $field) {
        if (isset($person[$field])) { $person[$field] = properCase((string)$person[$field]); }
    }
    foreach (['deped_email', 'personal_email'] as $field) {
        if (isset($person[$field])) {
            $email = trim((string)$person[$field]);
            $person[$field] = str_contains($email, '@') ? mb_strtolower($email, 'UTF-8') : properCaseName($email);
        }
    }
    return $person;
}

/** Date hired for lists. Blank workbook cells were read as 1970-01-01, so that date means nothing was recorded. */
function hiredDate(?string $value): string {
    $value = trim((string)$value);
    if ($value === '' || $value === '1970-01-01' || $value === '0000-00-00') { return 'Not recorded'; }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $date->format('M j, Y') : $value;
}

/** Blank workbook dates were saved as 1970. Show them as missing, not as a real year or date. */
function packageYear(int|string|null $year): string {
    $year = trim((string)$year);
    return in_array($year, ['', '0', '1970'], true) ? 'Not recorded' : $year;
}
function packageDate(?string $date): string {
    $date = trim((string)$date);
    return in_array($date, ['', '1970-01-01', '0000-00-00'], true) ? 'Not recorded' : $date;
}
/** Drops a 1970 year from saved text such as "DCP 1970". Property numbers are not touched. */
function withoutMissingYear(?string $text): string {
    return trim((string)preg_replace('/(?: ·)? 1970(?= |$)/u', '', (string)$text));
}
