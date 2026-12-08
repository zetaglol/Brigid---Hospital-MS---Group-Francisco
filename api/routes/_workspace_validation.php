<?php

// Shared input checks for all route files. Loads first since the name starts with _
// Each one throws a 400 VALIDATION_ERROR with the field name in details, ex. {"first_name": "is required"}

function workspaceText(Request $req, string $key, int $max, bool $required = true): ?string
{
    $value = $req->input($key, '');
    if ($required && ($value === null || $value === '')) {
        throw ApiError::validation([$key => 'is required']);
    }
    if (!is_string($value) || mb_strlen($value) > $max) {
        throw ApiError::validation([$key => "Enter up to $max characters."]);
    }
    return $value === '' ? null : $value;
}

function workspaceChoice(Request $req, string $key, array $choices): string
{
    $value = $req->input($key);
    if (!in_array($value, $choices, true)) {
        throw ApiError::validation([$key => 'Choose a valid option.']);
    }
    return $value;
}

function workspaceInt(Request $req, string $key, int $min, int $max): int
{
    $value = filter_var($req->input($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($value === false) {
        throw ApiError::validation([$key => "Enter a whole number from $min to $max."]);
    }
    return $value;
}

function workspaceDate(Request $req, string $key): string
{
    $value = workspaceText($req, $key, 10);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01') {
        throw ApiError::validation([$key => 'Enter a valid date.']);
    }
    return $value;
}

// Makes the next yearly number, ex. P-2026-00003 / A-2026-00012 / INV-2026-00007 (FR-03).
// Counter lives in record_sequences. Call it inside the insert's transaction so a failed insert
// rolls the counter back too and no number gets skipped
function workspaceNumber($prefix)
{
    $year = (int) date('Y');
    DB::run('INSERT INTO record_sequences (prefix, sequence_year, last_number) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE last_number = last_number + 1', [$prefix, $year]);
    $row = DB::one('SELECT last_number FROM record_sequences WHERE prefix = ? AND sequence_year = ?', [$prefix, $year]);
    return sprintf('%s-%04d-%05d', $prefix, $year, $row['last_number']);
}

function workspaceQueryChoice(Request $req, $key, $choices, $default = null)
{
    $value = $req->query($key, $default);
    if ($value !== null && !in_array($value, $choices, true)) {
        throw ApiError::validation([$key => 'Choose a valid option.']);
    }
    return $value;
}

function workspaceQueryInt(Request $req, $key, $min = 1, $max = 4294967295)
{
    $value = $req->query($key);
    if ($value === null || $value === '') {
        return null;
    }
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($number === false) {
        throw ApiError::validation([$key => "Enter a whole number from $min to $max."]);
    }
    return $number;
}

function workspaceQueryDate(Request $req, $key, $default)
{
    $value = $req->query($key, $default);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01') {
        throw ApiError::validation([$key => 'Enter a valid date.']);
    }
    return $value;
}

function workspacePrice(Request $req, $key)
{
    $value = $req->input($key);
    if (!is_scalar($value) || is_bool($value) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string) $value)) {
        throw ApiError::validation([$key => 'Enter a valid amount with up to two decimal places.']);
    }
    return (string) $value;
}
