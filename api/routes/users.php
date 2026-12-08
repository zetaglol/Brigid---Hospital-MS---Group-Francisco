<?php

/**
 * Users (FR-02)
 * Owner: Ronel. Code by Jed
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 6
 *   GET    /api/v1/users       List users  [Admin]
 *   POST   /api/v1/users       Create a user  [Admin]
 *   PATCH  /api/v1/users/{id}  Edit, deactivate or reset a user  [Admin]
 *
 * Passwords are bcrypt hashed (NFR-04), never returned. Deactivate = is_active 0, they get kicked out on
 * their next request. Making a doctor or general_staff user also makes their doctors / staff_profiles row
 */

function accountEmail(Request $req)
{
    $email = workspaceText($req, 'email', 120);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiError::validation(['email' => 'Enter a valid email address.']);
    }
    return strtolower($email);
}

function accountPassword(Request $req)
{
    $password = $req->body['password'] ?? null;
    if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72 || str_contains($password, chr(0))) {
        throw ApiError::validation(['password' => 'Enter a password from 8 to 72 bytes.']);
    }
    return password_hash($password, PASSWORD_BCRYPT);
}

function provisionAccountProfile(Request $req, $id, $role)
{
    $req->body += ['departmentId' => $req->input('department_id')];
    if ($role === 'general_staff' && !DB::one('SELECT id FROM staff_profiles WHERE user_id = ?', [$id])) {
        DB::insert('INSERT INTO staff_profiles (user_id, position, department_id) VALUES (?, ?, ?)',
            [$id, workspaceStaffPosition($req), workspaceStaffDepartment($req)]);
    }
    if ($role === 'doctor' && !DB::one('SELECT id FROM doctors WHERE user_id = ?', [$id])) {
        DB::insert('INSERT INTO doctors (user_id, department_id, license_no, specialty, consultation_fee, google_calendar_id)
            VALUES (?, ?, ?, ?, ?, ?)', [$id, workspaceStaffDepartment($req), workspaceText($req, 'license_no', 30),
            workspaceText($req, 'specialty', 80), workspacePrice($req, 'consultation_fee'),
            workspaceText($req, 'google_calendar_id', 255, false)]);
    }
}

$router->get('/users', function (Request $req) {
    return DB::all('SELECT id, full_name, email, role, is_active, created_at FROM users ORDER BY full_name, id');
}, roles: ['admin']);

$router->post('/users', function (Request $req) {
    $name = workspaceText($req, 'full_name', 100);
    $email = accountEmail($req);
    $hash = accountPassword($req);
    $role = workspaceChoice($req, 'role', Auth::ROLES);
    $id = DB::transaction(function () use ($req, $name, $email, $hash, $role) {
        $id = DB::insert('INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, ?)',
            [$name, $email, $hash, $role]);
        provisionAccountProfile($req, $id, $role);
        return $id;
    });
    Response::created(['id' => $id]);
}, roles: ['admin']);

$router->patch('/users/{id}', function (Request $req) {
    $id = $req->id();
    return DB::transaction(function () use ($req, $id) {
        $row = DB::one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$id]);
        if (!$row) {
            throw ApiError::notFound('User not found.');
        }
        $req->body += ['full_name' => $row['full_name'], 'email' => $row['email'],
            'is_active' => $row['is_active'], 'role' => $row['role']];
        $active = $req->input('is_active');
        if (!in_array($active, [true, false, 0, 1, '0', '1'], true)) {
            throw ApiError::validation(['is_active' => 'Enter true or false.']);
        }
        $role = workspaceChoice($req, 'role', Auth::ROLES);
        if ($id === (int) $req->user['id'] && (!(int) $active || $role !== 'admin')) {
            throw ApiError::conflict('You cannot remove your own admin access.');
        }
        if ($role !== $row['role']) {
            if ($row['role'] === 'general_staff' && DB::one('SELECT s.id FROM shifts s
                JOIN staff_profiles sp ON sp.id = s.staff_profile_id WHERE sp.user_id = ? AND s.clock_out IS NULL',
                [$id])) {
                throw ApiError::conflict('Clock out this staff member before changing their role.');
            }
            if ($row['role'] === 'doctor' && DB::one("SELECT a.id FROM appointments a JOIN doctors d ON d.id = a.doctor_id
                WHERE d.user_id = ? AND a.status IN ('booked','checked_in')", [$id])) {
                throw ApiError::conflict('Resolve the doctor’s booked or checked-in appointments before changing their role.');
            }
            provisionAccountProfile($req, $id, $role);
        }
        DB::run('UPDATE users SET full_name = ?, email = ?, role = ?, is_active = ?, password_hash = ? WHERE id = ?',
            [workspaceText($req, 'full_name', 100), accountEmail($req), $role, (int) $active,
             array_key_exists('password', $req->body) ? accountPassword($req) : $row['password_hash'], $id]);
        return ['id' => $id];
    });
}, roles: ['admin']);
