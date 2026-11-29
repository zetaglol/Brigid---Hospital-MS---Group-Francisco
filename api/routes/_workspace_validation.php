<?php

function workspaceText(Request $req, string $key, int $max, bool $required = true): ?string
{
    $value = $req->input($key, '');
    if (!is_string($value) || mb_strlen($value) > $max || ($required && $value === '')) {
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

function workspaceNumber(string $prefix): string
{
    return $prefix . '-' . strtoupper(bin2hex(random_bytes(6)));
}
