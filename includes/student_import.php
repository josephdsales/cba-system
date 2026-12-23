<?php
// =============================================
// Bulk student import (Admin → Students → "Import students (CSV)").
//
// Parsing and normalisation ONLY: no database, no session, no HTML. The
// caller (admin_students.php) checks usernames against the database, keeps
// the pending rows in the session and performs the INSERTs only after the
// admin has seen the preview and confirmed.
//
// The column layout mirrors admin_students_download.php exactly, so a roster
// can be exported, edited in Excel and imported back:
//
//     Fullname,Gender,Section,Username
//     "CRUZ, JUAN D.",Male,10 AI,juancruz
//
// "Fullname" is LAST, FIRST [M.] — the same order the student list and the
// Add form use. Separate "Last name" / "First name" columns are accepted
// too. Names are uppercased and normalised with the very same helpers the
// Add form uses, so an imported student is indistinguishable from a typed one.
// =============================================

require_once __DIR__ . '/auth.php';   // to_upper_name()

const STUDENT_IMPORT_MAX_ROWS  = 1000;     // rows of data per file
const STUDENT_IMPORT_MAX_BYTES = 2097152;  // 2 MB of CSV text

// Parse a whole CSV document.
//   $sections: the section rows as the caller read them from the DB
//              ([['id'=>1,'name'=>'10 AI'], ...]); a plain name=>id map works too.
// Returns:
//   ['fatal' => ?string,   // whole-file problem: nothing can be imported
//    'rows'   => [...],    // one entry per data row, in file order
//    'ignored'=> int]      // blank lines skipped
// Each row:
//   ['row' => int,          // spreadsheet row number (header = row 1)
//    'fullname' => string,  // rebuilt as LAST, FIRST M. for display
//    'lastname'|'firstname'|'mi' => string,
//    'gender' => 'Male'|'Female'|'',
//    'section_id' => int|null, 'section_name' => string,
//    'username' => string,
//    'error' => ?string]    // null when the row is ready to import
function student_import_parse(string $csv, array $sections): array {
    $out = ['fatal' => null, 'rows' => [], 'ignored' => 0];

    if (substr($csv, 0, 3) === "\xEF\xBB\xBF") $csv = substr($csv, 3);   // Excel BOM
    if (trim($csv) === '') { $out['fatal'] = 'The file is empty.'; return $out; }
    if (strlen($csv) > STUDENT_IMPORT_MAX_BYTES) {
        $out['fatal'] = 'The file is larger than 2 MB. Split it and import in batches.';
        return $out;
    }

    $delim = student_import_delimiter($csv);

    $fh = fopen('php://memory', 'r+');
    if ($fh === false) { $out['fatal'] = 'Cannot read the file.'; return $out; }
    fwrite($fh, $csv);
    rewind($fh);

    $header = fgetcsv($fh, 0, $delim);
    if (!is_array($header)) { fclose($fh); $out['fatal'] = 'The file has no header row.'; return $out; }

    $cols = [];
    foreach ($header as $i => $h) {
        $key = student_import_norm_header((string)$h);
        if ($key !== '' && !isset($cols[$key])) $cols[$key] = (int)$i;
    }
    $hasFullName = isset($cols['fullname']);
    $hasParts    = isset($cols['lastname']) && isset($cols['firstname']);
    $missing = [];
    if (!$hasFullName && !$hasParts) $missing[] = 'Fullname (or Last name + First name)';
    if (!isset($cols['gender']))     $missing[] = 'Gender';
    if (!isset($cols['username']))   $missing[] = 'Username';
    if ($missing) {
        fclose($fh);
        $out['fatal'] = 'Missing required column(s): ' . implode(', ', $missing)
            . '. Expected headers: Fullname, Gender, Section, Username.';
        return $out;
    }

    $secMap = student_import_section_map($sections);

    $seen = [];      // lowercase username => row number (in-file duplicates)
    $idx  = 0;       // data rows read so far
    while (is_array($row = fgetcsv($fh, 0, $delim))) {
        // Blank line (PHP hands back [null] or an array of empty strings).
        $blank = true;
        foreach ($row as $c) if (trim((string)($c ?? '')) !== '') { $blank = false; break; }
        if ($blank) { $out['ignored']++; continue; }

        $idx++;
        if ($idx > STUDENT_IMPORT_MAX_ROWS) {
            fclose($fh);
            $out['fatal'] = 'Too many rows (limit ' . STUDENT_IMPORT_MAX_ROWS
                . ' per file). Split the file and import it in batches.';
            $out['rows'] = [];
            return $out;
        }
        $excelRow = $idx + 1;   // the header occupies row 1

        $errors = [];

        // ---- name -------------------------------------------------------
        if ($hasFullName) {
            list($last, $first, $mi, $nameErr) = student_import_split_name(student_import_cell($row, $cols, ['fullname']));
        } else {
            $last = student_import_cell($row, $cols, ['lastname']);
            $first = student_import_cell($row, $cols, ['firstname']);
            $mi = student_import_cell($row, $cols, ['mi', 'middle initial', 'middle']);
            $nameErr = ($last === '' || $first === '') ? 'Last name and first name are both required' : null;
        }
        if ($nameErr !== null) $errors[] = $nameErr;
        $last  = to_upper_name($last);
        $first = to_upper_name($first);
        $mi    = trim($mi) !== '' ? rtrim(to_upper_name(trim($mi)), '.') . '.' : '';
        if ($nameErr === null) {
            if (strlen($last) < 2)  $errors[] = 'Last name needs at least 2 characters';
            if (strlen($first) < 2) $errors[] = 'First name needs at least 2 characters';
        }

        // ---- gender -----------------------------------------------------
        $gRaw = student_import_cell($row, $cols, ['gender', 'sex']);
        $gender = student_import_gender($gRaw);
        if ($gender === null) {
            $errors[] = $gRaw === ''
                ? 'Gender is required (Male or Female)'
                : 'Gender must be Male or Female (got "' . $gRaw . '")';
        }

        // ---- section ----------------------------------------------------
        $sRaw = student_import_cell($row, $cols, ['section', 'section name']);
        $sectionId = null;
        if ($sRaw !== '') {
            $sectionId = $secMap[strtolower($sRaw)] ?? null;
            if ($sectionId === null) $errors[] = 'Unknown section "' . $sRaw . '" (create it first under Sections)';
        }

        // ---- username ---------------------------------------------------
        $username = student_import_cell($row, $cols, ['username', 'user name']);
        if ($username === '') $errors[] = 'Username is required';
        elseif (strlen($username) < 3) $errors[] = 'Username needs at least 3 characters';
        else {
            $lk = strtolower($username);
            if (isset($seen[$lk])) $errors[] = 'Username already used on row ' . $seen[$lk] . ' of this file';
            elseif (!$errors) $seen[$lk] = $excelRow;   // only clean rows claim a username
        }

        $out['rows'][] = [
            'row'          => $excelRow,
            'fullname'     => $first !== ''
                ? $last . ', ' . $first . ($mi !== '' ? ' ' . $mi : '')
                : $last,   // malformed name: show what we could read
            'lastname'     => $last,
            'firstname'    => $first,
            'mi'           => $mi !== '' ? $mi : null,
            'gender'       => $gender ?? '',
            'section_id'   => $sectionId,
            'section_name' => $sRaw,
            'username'     => $username,
            'error'        => $errors ? implode('; ', $errors) : null,
        ];
    }
    fclose($fh);

    if ($idx === 0) $out['fatal'] = 'The file has no data rows (only a header row).';
    return $out;
}

// First matching column's trimmed value from a parsed row.
function student_import_cell(array $row, array $cols, array $keys): string {
    foreach ($keys as $k) if (isset($cols[$k])) return trim((string)($row[$cols[$k]] ?? ''));
    return '';
}

// Which character separates the columns. Picked by counting candidates on
// the header line, so a semicolon- or tab-separated export works as well as
// the comma format this app writes (a comma inside a quoted name never
// confuses it, because the header cells are plain words).
function student_import_delimiter(string $csv): string {
    $first = strtok($csv, "\r\n");
    if ($first === false || $first === '') return ',';
    $best = ','; $bestN = substr_count($first, ',');
    foreach ([';', "\t"] as $d) {
        $n = substr_count($first, $d);
        if ($n > $bestN) { $bestN = $n; $best = $d; }
    }
    return $best;
}

// Header cell => internal column key ('' = not a column we understand).
// Matching is on the lowercased, whitespace-collapsed name, and accepts the
// variants Excel users tend to type.
function student_import_norm_header(string $h): string {
    $h = preg_replace('/\s+/', ' ', strtolower(trim($h)));
    $map = [
        'fullname' => 'fullname', 'full name' => 'fullname', 'name' => 'fullname',
        'lastname' => 'lastname', 'last name' => 'lastname', 'surname' => 'lastname',
        'firstname' => 'firstname', 'first name' => 'firstname',
        'mi' => 'mi', 'm.i.' => 'mi', 'middle' => 'mi', 'middle initial' => 'mi',
        'gender' => 'gender', 'sex' => 'gender',
        'section' => 'section', 'section name' => 'section',
        'username' => 'username', 'user name' => 'username',
    ];
    return $map[$h] ?? '';
}

// Split "LAST, FIRST [M.]" into its parts.
// Returns [lastname, firstname, middleInitial, error|null].
function student_import_split_name(string $full): array {
    $full = trim($full);
    if ($full === '') return ['', '', '', 'Fullname is required'];
    if (strpos($full, ',') === false) {
        return [$full, '', '', 'Fullname must be written as LAST, FIRST (e.g. "CRUZ, JUAN D.")'];
    }
    list($last, $rest) = explode(',', $full, 2);
    $last = trim($last);
    $rest = trim($rest);
    if ($rest === '') return [$last, '', '', 'First name is missing after the comma'];
    if ($last === '') return ['', $rest, '', 'Last name is missing before the comma'];

    // "CRUZ, JUAN, D." — a second comma separates the middle initial too
    $rest = str_replace(',', ' ', $rest);
    $parts = preg_split('/\s+/', trim($rest));
    $first = (string)array_shift($parts);
    $mi = '';
    if ($parts) {
        $cand = $parts[0];
        // Only a short token counts as a middle initial; suffixes (JR, III)
        // and second surnames (DELA CRUZ) do not.
        $isSuffix = (bool)preg_match('/^(jr\.?|sr\.?|ii|iii|iv)$/i', $cand);
        if (!$isSuffix && strlen($cand) <= 3) $mi = $cand;
    }
    return [$last, $first, $mi, null];
}

// Accepts Male/Female or M/F, any case or spacing; null = not a gender.
function student_import_gender(string $raw): ?string {
    $g = strtolower(trim($raw));
    if ($g === 'm' || $g === 'male') return 'Male';
    if ($g === 'f' || $g === 'female') return 'Female';
    return null;
}

// Lowercased section name => id, accepting the DB rows or a plain map.
function student_import_section_map(array $sections): array {
    $map = [];
    foreach ($sections as $k => $v) {
        if (is_array($v) && isset($v['id'])) {
            $map[strtolower(trim((string)$v['name']))] = (int)$v['id'];
        } else {
            $map[strtolower(trim((string)$k))] = (int)$v;
        }
    }
    return $map;
}
