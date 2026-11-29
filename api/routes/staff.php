<?php

/**
 * Staff (FR-19 to FR-23)
 * Owner: after Thursday. Planned: second half.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/staff?date=              Duty roster  [Admin]
 *   PATCH  /api/v1/staff/{id}/availability  Set availability  [General Staff (self), Admin]
 *   POST   /api/v1/shifts                   Clock in  [General Staff]
 *   PATCH  /api/v1/shifts/{id}              Clock out  [General Staff]
 *   GET    /api/v1/tasks?assigned_to=me     List tasks  [General Staff, Admin]
 *   POST   /api/v1/tasks                    Assign a task  [Admin]
 *   PATCH  /api/v1/tasks/{id}/status        Update task status  [General Staff]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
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

$router->post('/staff', function (Request $req) {
    $name = $req->input('name');
    $email = $req->input('email');
    $password = $req->body['password'] ?? null;
    if (!is_string($name) || $name === '' || mb_strlen($name) > 100) {
        throw ApiError::validation(['name' => 'Enter a staff name of up to 100 characters.']);
    }
    if (!is_string($email) || strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiError::validation(['email' => 'Enter a valid email address.']);
    }
    if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw ApiError::validation(['password' => 'Enter a password from 8 to 72 bytes.']);
    }
    $position = workspaceStaffPosition($req);
    $departmentId = workspaceStaffDepartment($req);
    $task = $req->input('task', '');
    if (!is_string($task) || mb_strlen($task) > 120) {
        throw ApiError::validation(['task' => 'Use up to 120 characters.']);
    }
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $id = DB::transaction(function () use ($name, $email, $hash, $position, $departmentId, $task, $req) {
        $userId = DB::insert(
            "INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'general_staff')",
            [$name, $email, $hash]
        );
        $staffId = DB::insert(
            'INSERT INTO staff_profiles (user_id, position, department_id) VALUES (?, ?, ?)',
            [$userId, $position, $departmentId]
        );
        if ($task !== '') {
            DB::insert(
                'INSERT INTO tasks (assigned_to, assigned_by, title) VALUES (?, ?, ?)',
                [$staffId, $req->user['id'], $task]
            );
        }
        return $staffId;
    });
    Response::created(['id' => $id]);
}, roles: ['admin']);

$router->patch('/staff/{id}', function (Request $req) {
    $id = $req->id();
    $task = $req->input('task', '');
    if (!is_string($task) || mb_strlen($task) > 120) {
        throw ApiError::validation(['task' => 'Use up to 120 characters.']);
    }
    return DB::transaction(function () use ($id, $task, $req) {
        $staff = DB::one('SELECT id, position, department_id FROM staff_profiles WHERE id = ? FOR UPDATE', [$id]);
        if (!$staff) {
            throw ApiError::notFound('Staff member not found.');
        }
        $position = isset($req->body['position']) ? workspaceStaffPosition($req) : $staff['position'];
        $departmentId = array_key_exists('departmentId', $req->body) ? workspaceStaffDepartment($req) : $staff['department_id'];
        DB::run('UPDATE staff_profiles SET position = ?, department_id = ? WHERE id = ?', [$position, $departmentId, $id]);
        if ($task !== '') {
            $existing = DB::one(
                "SELECT id FROM tasks WHERE assigned_to = ? AND title = ? AND status <> 'done'",
                [$id, $task]
            );
            if (!$existing) {
                DB::insert(
                    'INSERT INTO tasks (assigned_to, assigned_by, title) VALUES (?, ?, ?)',
                    [$id, $req->user['id'], $task]
                );
            }
        }
        return ['id' => $id];
    });
}, roles: ['admin']);

$router->post('/staff/{id}/clock', function (Request $req) {
    $id = $req->id();
    if ($req->role() !== 'admin' && $id !== ($req->user['staff_profile_id'] ?? null)) {
        throw ApiError::forbidden();
    }
    $action = $req->input('action');
    if (!in_array($action, ['in', 'out'], true)) {
        throw ApiError::validation(['action' => 'Choose in or out.']);
    }
    return DB::transaction(function () use ($id, $action) {
        if (!DB::one('SELECT id FROM staff_profiles WHERE id = ? FOR UPDATE', [$id])) {
            throw ApiError::notFound('Staff member not found.');
        }
        $shift = DB::one('SELECT id FROM shifts WHERE staff_profile_id = ? AND clock_out IS NULL ORDER BY id DESC LIMIT 1', [$id]);
        if ($action === 'in' && !$shift) {
            DB::insert('INSERT INTO shifts (staff_profile_id, clock_in) VALUES (?, NOW())', [$id]);
            DB::run("UPDATE staff_profiles SET availability = 'on_duty' WHERE id = ?", [$id]);
        } elseif ($action === 'out' && $shift) {
            DB::run('UPDATE shifts SET clock_out = NOW() WHERE id = ?', [$shift['id']]);
            DB::run("UPDATE staff_profiles SET availability = 'off' WHERE id = ?", [$id]);
        }
        return ['id' => $id];
    });
}, roles: ['admin', 'general_staff']);

$router->post('/tasks/{id}/complete', function (Request $req) {
    $id = $req->id();
    $task = DB::one('SELECT assigned_to FROM tasks WHERE id = ?', [$id]);
    if (!$task) {
        throw ApiError::notFound('Task not found.');
    }
    if ($req->role() !== 'admin' && (int) $task['assigned_to'] !== ($req->user['staff_profile_id'] ?? null)) {
        throw ApiError::forbidden();
    }
    DB::run("UPDATE tasks SET status = 'done' WHERE id = ?", [$id]);
    return ['id' => $id];
}, roles: ['admin', 'general_staff']);

