<?php

/**
 * Doctors and departments (FR-13 to FR-17)
 * Owner: Ronel. Planned: Wed, Dec 2.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/departments                        List departments  [All]
 *   GET    /api/v1/doctors?department_id=             List doctors, filter by department and duty  [All]
 *   POST   /api/v1/doctors                            Add a doctor  [Admin]
 *   PATCH  /api/v1/doctors/{id}                       Edit a doctor, assign department  [Admin]
 *   PUT    /api/v1/doctors/{id}/schedule              Set weekly schedule  [Admin]
 *   PATCH  /api/v1/doctors/{id}/duty-status           Set duty status  [Admin, Doctor (self)]
 *   GET    /api/v1/reports/doctor-workload?from=&to=  Patients per doctor (FR-17, after Thursday)  [Admin]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */


$router->patch('/doctors/{id}/duty-status', function (Request $req) {
    $id = $req->id();
    if ($req->role() === 'doctor' && $req->user['doctor_id'] !== $id) {
        throw ApiError::forbidden();
    }
    if (!DB::one('SELECT id FROM doctors WHERE id = ?', [$id])) {
        throw ApiError::notFound('Doctor not found.');
    }
    $status = workspaceChoice($req, 'status', ['on_duty', 'on_leave', 'off']);
    DB::run('UPDATE doctors SET duty_status = ? WHERE id = ?', [$status, $id]);
    return ['id' => $id];
}, roles: ['admin', 'doctor']);

$router->put('/doctors/{id}/schedule', function (Request $req) {
    $id = $req->id();
    $day = workspaceInt($req, 'day', 0, 6);
    $duration = workspaceInt($req, 'duration', 5, 240);
    $start = workspaceText($req, 'start', 5);
    $end = workspaceText($req, 'end', 5);
    $timePattern = '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D';
    if (!preg_match($timePattern, $start) || !preg_match($timePattern, $end)
        || strtotime($end) - strtotime($start) < $duration * 60) {
        throw ApiError::validation(['end' => 'Choose hours that fit at least one appointment slot.']);
    }
    return DB::transaction(function () use ($id, $day, $duration, $start, $end) {
        if (!DB::one('SELECT id FROM doctors WHERE id = ? FOR UPDATE', [$id])) {
            throw ApiError::notFound('Doctor not found.');
        }
        DB::run('DELETE FROM doctor_schedules WHERE doctor_id = ? AND day_of_week = ?', [$id, $day]);
        DB::insert('INSERT INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes)
            VALUES (?, ?, ?, ?, ?)', [$id, $day, $start, $end, $duration]);
        return ['id' => $id];
    });
}, roles: ['admin']);

$router->post('/doctors', function (Request $req) {
    $name = workspaceText($req, 'name', 100);
    $email = workspaceText($req, 'email', 120);
    $password = $req->body['password'] ?? '';
    $license = workspaceText($req, 'licenseNo', 30);
    $specialty = workspaceText($req, 'specialty', 80);
    $fee = workspaceText($req, 'fee', 11);
    $department = $req->input('departmentId') === '' || $req->input('departmentId') === null
        ? null : workspaceInt($req, 'departmentId', 1, PHP_INT_MAX);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiError::validation(['email' => 'Enter a valid email address.']);
    }
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, chr(0))) {
        throw ApiError::validation(['password' => 'Enter a password between 12 and 72 bytes.']);
    }
    if (!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,2})?$/D', $fee)) {
        throw ApiError::validation(['fee' => 'Enter a valid consultation fee.']);
    }
    $id = DB::transaction(function () use ($name, $email, $password, $license, $specialty, $fee, $department) {
        if ($department !== null && !DB::one('SELECT id FROM departments WHERE id = ?', [$department])) {
            throw ApiError::notFound('Department not found.');
        }
        $user = DB::insert("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'doctor')",
            [$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        return DB::insert('INSERT INTO doctors (user_id, department_id, license_no, specialty, consultation_fee)
            VALUES (?, ?, ?, ?, ?)', [$user, $department, $license, $specialty, $fee]);
    });
    Response::created(['id' => $id]);
}, roles: ['admin']);
