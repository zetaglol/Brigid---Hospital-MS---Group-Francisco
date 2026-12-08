<?php

/**
 * Doctors and departments (FR-13 to FR-17)
 * Owner: Ronel. Code by Jed
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 8
 *   GET    /api/v1/departments                        List departments  [All]
 *   GET    /api/v1/doctors?department_id=             List doctors, filter by department and duty  [All]
 *   POST   /api/v1/doctors                            Add a doctor  [Admin]
 *   PATCH  /api/v1/doctors/{id}                       Edit a doctor, assign department  [Admin]
 *   PUT    /api/v1/doctors/{id}/schedule              Set weekly schedule  [Admin]
 *   PATCH  /api/v1/doctors/{id}/duty-status           Set duty status  [Admin, Doctor (self)]
 *   GET    /api/v1/reports/doctor-workload?from=&to=  Patients per doctor (FR-17)  [Admin]
 *
 * Schedule days: 0 = Sunday ... 6 = Saturday (same as PHP date('w')). A doctor can only change their own
 * duty status, admin can change anyone's. Adding a doctor also makes their login (users row)
 */


$router->patch('/doctors/{id}/duty-status', function (Request $req) {
    $id = $req->id();
    if ($req->role() === 'doctor' && $req->user['doctor_id'] !== $id) {
        throw ApiError::forbidden();
    }
    if (!DB::one('SELECT id FROM doctors WHERE id = ?', [$id])) {
        throw ApiError::notFound('Doctor not found.');
    }
    $req->body += ['status' => $req->input('duty_status')];
    $status = workspaceChoice($req, 'status', ['on_duty', 'on_leave', 'off']);
    DB::run('UPDATE doctors SET duty_status = ? WHERE id = ?', [$status, $id]);
    return ['id' => $id];
}, roles: ['admin', 'doctor']);

$router->put('/doctors/{id}/schedule', function (Request $req) {
    $id = $req->id();
    $req->body += ['day' => $req->input('day_of_week'), 'duration' => $req->input('slot_minutes', 30),
        'start' => $req->input('start_time'), 'end' => $req->input('end_time')];
    foreach (['start', 'end'] as $key) {
        if (is_string($req->input($key)) && preg_match('/^\d\d:\d\d:00$/D', $req->input($key))) {
            $req->body[$key] = substr($req->input($key), 0, 5);
        }
    }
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
    $req->body += ['name' => $req->input('full_name'), 'licenseNo' => $req->input('license_no'),
        'fee' => $req->input('consultation_fee'), 'departmentId' => $req->input('department_id')];
    $name = workspaceText($req, 'name', 100);
    $calendar = workspaceText($req, 'google_calendar_id', 255, false);
    $email = workspaceText($req, 'email', 120);
    $password = $req->body['password'] ?? '';
    $license = workspaceText($req, 'licenseNo', 30);
    $specialty = workspaceText($req, 'specialty', 80);
    $fee = workspacePrice($req, 'fee');
    $department = $req->input('departmentId') === '' || $req->input('departmentId') === null
        ? null : workspaceInt($req, 'departmentId', 1, PHP_INT_MAX);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiError::validation(['email' => 'Enter a valid email address.']);
    }
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, chr(0))) {
        throw ApiError::validation(['password' => 'Enter a password between 12 and 72 bytes.']);
    }
    $id = DB::transaction(function () use ($name, $email, $password, $license, $specialty, $fee, $department, $calendar) {
        if ($department !== null && !DB::one('SELECT id FROM departments WHERE id = ?', [$department])) {
            throw ApiError::notFound('Department not found.');
        }
        $user = DB::insert("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'doctor')",
            [$name, $email, password_hash($password, PASSWORD_BCRYPT)]);
        return DB::insert('INSERT INTO doctors (user_id, department_id, license_no, specialty, consultation_fee, google_calendar_id)
            VALUES (?, ?, ?, ?, ?, ?)', [$user, $department, $license, $specialty, $fee, $calendar]);
    });
    Response::created(['id' => $id]);
}, roles: ['admin']);

$router->get('/departments', function (Request $req) {
    return DB::all('SELECT id, name FROM departments ORDER BY name');
});

$router->get('/doctors', function (Request $req) {
    $department = workspaceQueryInt($req, 'department_id');
    $duty = workspaceQueryChoice($req, 'duty_status', ['on_duty', 'on_leave', 'off']);
    return DB::all("SELECT d.id, u.full_name, d.department_id, dep.name AS department, d.license_no,
        d.specialty, d.consultation_fee, d.duty_status FROM doctors d
        JOIN users u ON u.id = d.user_id LEFT JOIN departments dep ON dep.id = d.department_id
        WHERE u.is_active = 1 AND u.role = 'doctor' AND (? IS NULL OR d.department_id = ?) AND (? IS NULL OR d.duty_status = ?)
        ORDER BY u.full_name, d.id", [$department, $department, $duty, $duty]);
});

$router->patch('/doctors/{id}', function (Request $req) {
    $id = $req->id();
    return DB::transaction(function () use ($req, $id) {
        $doctor = DB::one('SELECT d.*, u.full_name FROM doctors d JOIN users u ON u.id = d.user_id
            WHERE d.id = ? FOR UPDATE', [$id]);
        if (!$doctor) {
            throw ApiError::notFound('Doctor not found.');
        }
        $req->body += $doctor;
        $req->body['departmentId'] = $req->input('department_id');
        DB::run('UPDATE doctors SET department_id = ?, license_no = ?, specialty = ?, consultation_fee = ?,
            google_calendar_id = ? WHERE id = ?', [workspaceStaffDepartment($req),
            workspaceText($req, 'license_no', 30), workspaceText($req, 'specialty', 80),
            workspacePrice($req, 'consultation_fee'), workspaceText($req, 'google_calendar_id', 255, false), $id]);
        DB::run('UPDATE users SET full_name = ? WHERE id = ?', [workspaceText($req, 'full_name', 100), $doctor['user_id']]);
        return ['id' => $id];
    });
}, roles: ['admin']);

$router->get('/reports/doctor-workload', function (Request $req) {
    $from = workspaceQueryDate($req, 'from', date('Y-m-d', strtotime('monday this week')));
    $to = workspaceQueryDate($req, 'to', date('Y-m-d', strtotime('sunday this week')));
    if ($to < $from) {
        throw ApiError::validation(['to' => 'Choose a date on or after the start date.']);
    }
    return DB::all("SELECT d.id AS doctor_id, u.full_name,
        COUNT(DISTINCT CASE WHEN DATE(a.start_at) = CURRENT_DATE THEN a.patient_id END) AS patients_today,
        COUNT(DISTINCT CASE WHEN DATE(a.start_at) BETWEEN ? AND ? THEN a.patient_id END) AS patients_in_range
        FROM doctors d JOIN users u ON u.id = d.user_id
        LEFT JOIN appointments a ON a.doctor_id = d.id AND a.status IN ('booked','checked_in','completed')
        WHERE u.is_active = 1 AND u.role = 'doctor' GROUP BY d.id, u.full_name ORDER BY u.full_name", [$from, $to]);
}, roles: ['admin']);
