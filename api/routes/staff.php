<?php

/**
 * Staff (FR-19 to FR-23)
 * Owner: Ezekiel (general staff screens). Code by Jed
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 13
 *   GET    /api/v1/staff?date=              Duty roster  [Admin]
 *   PATCH  /api/v1/staff/{id}/availability  Set availability  [General Staff (self), Admin]
 *   POST   /api/v1/shifts                   Clock in  [General Staff]
 *   PATCH  /api/v1/shifts/{id}              Clock out  [General Staff]
 *   GET    /api/v1/tasks?assigned_to=me     List tasks  [General Staff, Admin]
 *   POST   /api/v1/tasks                    Assign a task  [Admin]
 *   PATCH  /api/v1/tasks/{id}/status        Update task status  [General Staff]
 *
 * General staff = nurses, janitors, clerks. Each has a staff_profiles row (made with the user in users.php).
 * They can only touch their own shifts, tasks and availability, ownStaffProfile() gives their profile id
 */

function workspaceStaffDepartment(Request $req): ?int
{
    $value = $req->input('departmentId');
    if ($value === null || $value === '') {
        return null;
    }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id || !DB::one('SELECT id FROM departments WHERE id = ?', [$id])) {
        throw ApiError::validation(['departmentId' => 'Choose an existing department.']);
    }
    return $id;
}

function workspaceStaffPosition(Request $req): string
{
    $position = $req->input('position');
    if (!in_array($position, ['nurse', 'janitor', 'clerk'], true)) {
        throw ApiError::validation(['position' => 'Choose a staff position.']);
    }
    return $position;
}

function ownStaffProfile(Request $req)
{
    $profile = (int) ($req->user['staff_profile_id'] ?? 0);
    if (!$profile) {
        throw ApiError::forbidden('This account has no staff profile.');
    }
    return $profile;
}

// FR-23 roster for a date, grouped by position. Shows anyone whose shift touches that day
$router->get('/staff', function (Request $req) {
    $date = workspaceQueryDate($req, 'date', date('Y-m-d'));
    $rows = DB::all("SELECT sp.id, u.full_name, sp.position, sp.availability, dep.name AS department,
        s.id AS shift_id, s.clock_in, s.clock_out FROM staff_profiles sp
        JOIN users u ON u.id = sp.user_id LEFT JOIN departments dep ON dep.id = sp.department_id
        LEFT JOIN shifts s ON s.staff_profile_id = sp.id AND s.clock_in < DATE_ADD(?, INTERVAL 1 DAY)
            AND (s.clock_out IS NULL OR s.clock_out >= ?)
        WHERE u.is_active = 1 AND u.role = 'general_staff' ORDER BY u.full_name, s.clock_in", [$date, $date]);
    $roster = ['nurse' => [], 'janitor' => [], 'clerk' => []];
    foreach ($rows as $row) {
        $roster[$row['position']][] = $row;
    }
    return $roster;
}, roles: ['admin']);

$router->patch('/staff/{id}/availability', function (Request $req) {
    $id = $req->id();
    if ($req->role() !== 'admin' && $id !== ownStaffProfile($req)) {
        throw ApiError::forbidden();
    }
    $availability = workspaceChoice($req, 'availability', ['on_duty', 'on_break', 'on_leave', 'off']);
    if (!DB::one('SELECT id FROM staff_profiles WHERE id = ?', [$id])) {
        throw ApiError::notFound('Staff member not found.');
    }
    DB::run('UPDATE staff_profiles SET availability = ? WHERE id = ?', [$availability, $id]);
    return ['id' => $id, 'availability' => $availability];
}, roles: ['admin', 'general_staff']);

// FR-19 clock in. Only 1 open shift at a time, clocking in also sets availability to on_duty
// (clock out sets it back to off)
$router->post('/shifts', function (Request $req) {
    $profile = ownStaffProfile($req);
    if ($req->input('staff_profile_id') !== null &&
        workspaceInt($req, 'staff_profile_id', 1, 4294967295) !== $profile) {
        throw ApiError::forbidden();
    }
    $id = DB::transaction(function () use ($profile) {
        DB::one('SELECT id FROM staff_profiles WHERE id = ? FOR UPDATE', [$profile]);
        $shift = DB::one('SELECT id FROM shifts WHERE staff_profile_id = ? AND clock_out IS NULL', [$profile]);
        if ($shift) {
            throw ApiError::conflict('You are already clocked in.');
        }
        $id = DB::insert('INSERT INTO shifts (staff_profile_id, clock_in) VALUES (?, NOW())', [$profile]);
        DB::run("UPDATE staff_profiles SET availability = 'on_duty' WHERE id = ?", [$profile]);
        return $id;
    });
    Response::created(['id' => $id]);
}, roles: ['general_staff']);

$router->patch('/shifts/{id}', function (Request $req) {
    $profile = ownStaffProfile($req);
    $id = $req->id();
    return DB::transaction(function () use ($profile, $id) {
        DB::one('SELECT id FROM staff_profiles WHERE id = ? FOR UPDATE', [$profile]);
        $shift = DB::one('SELECT clock_out FROM shifts WHERE id = ? AND staff_profile_id = ? FOR UPDATE', [$id, $profile]);
        if (!$shift) {
            throw ApiError::notFound('Shift not found.');
        }
        if ($shift['clock_out'] !== null) {
            throw ApiError::conflict('This shift already ended.');
        }
        DB::run('UPDATE shifts SET clock_out = NOW() WHERE id = ?', [$id]);
        DB::run("UPDATE staff_profiles SET availability = 'off' WHERE id = ?", [$profile]);
        return ['id' => $id];
    });
}, roles: ['general_staff']);

$router->get('/tasks', function (Request $req) {
    $assignee = $req->query('assigned_to');
    if ($req->role() === 'general_staff' || $assignee === 'me') {
        $profile = $req->role() === 'general_staff' ? ownStaffProfile($req) : ($req->user['staff_profile_id'] ?? 0);
    } else {
        $profile = workspaceQueryInt($req, 'assigned_to');
    }
    return DB::all('SELECT * FROM tasks WHERE (? IS NULL OR assigned_to = ?)
        ORDER BY due_at IS NULL, due_at, id', [$profile, $profile]);
}, roles: ['admin', 'general_staff']);

$router->post('/tasks', function (Request $req) {
    $profile = workspaceInt($req, 'assigned_to', 1, 4294967295);
    $title = workspaceText($req, 'title', 120);
    $location = workspaceText($req, 'location', 80);
    $due = str_replace('T', ' ', workspaceText($req, 'due_at', 19));
    if (strlen($due) === 16) {
        $due .= ':00';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $due);
    if (!$date || $date->format('Y-m-d H:i:s') !== $due) {
        throw ApiError::validation(['due_at' => 'Enter a date and time.']);
    }
    if (!DB::one("SELECT sp.id FROM staff_profiles sp JOIN users u ON u.id = sp.user_id
        WHERE sp.id = ? AND u.is_active = 1 AND u.role = 'general_staff'", [$profile])) {
        throw ApiError::notFound('Staff member not found.');
    }
    Response::created(['id' => DB::insert('INSERT INTO tasks (assigned_to, assigned_by, title, location, due_at)
        VALUES (?, ?, ?, ?, ?)', [$profile, $req->user['id'], $title, $location, $due])]);
}, roles: ['admin']);

// FR-21 pending -> in_progress -> done. completed_at is saved when its done (the shift report uses it)
$router->patch('/tasks/{id}/status', function (Request $req) {
    $id = $req->id();
    $profile = ownStaffProfile($req);
    $status = workspaceChoice($req, 'status', ['pending', 'in_progress', 'done']);
    if (!DB::one('SELECT id FROM tasks WHERE id = ? AND assigned_to = ?', [$id, $profile])) {
        throw ApiError::notFound('Task not found.');
    }
    DB::run("UPDATE tasks SET completed_at = IF(? = 'done', COALESCE(completed_at, NOW()), NULL), status = ?
        WHERE id = ? AND assigned_to = ?", [$status, $status, $id, $profile]);
    return ['id' => $id, 'status' => $status];
}, roles: ['general_staff']);
