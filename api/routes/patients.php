<?php

/**
 * Patients (FR-03 to FR-07)
 * Owner: Ronel. Code by Jed
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 7
 *   GET    /api/v1/patients?search=       Search patients  [Front Desk, Doctor, Cashier]
 *   POST   /api/v1/patients               Register a patient  [Front Desk]
 *   GET    /api/v1/patients/{id}          View one patient  [Front Desk, Doctor, Cashier]
 *   PATCH  /api/v1/patients/{id}          Update or archive a patient  [Front Desk]
 *   GET    /api/v1/patients/{id}/history  Visits, prescriptions, payments  [Front Desk, Doctor]
 *
 * Patient no. is P-YYYY-NNNNN from workspaceNumber() (FR-03). Archive = is_archived 1, records are never
 * deleted (FR-07). Cashier only gets name, no. and birthdate, no contact/address/allergies (RA 10173)
 */


function patientValues(Request $req, array $current = [])
{
    $aliases = ['first_name' => 'firstName', 'last_name' => 'lastName', 'birthdate' => 'birth',
        'email' => 'contact', 'contact_no' => 'phone'];
    foreach ($aliases as $key => $alias) {
        if (!array_key_exists($key, $req->body) && array_key_exists($alias, $req->body)) {
            $req->body[$key] = $req->body[$alias];
        }
    }
    if (!array_key_exists('is_archived', $req->body) && isset($req->body['status'])) {
        $req->body['is_archived'] = workspaceChoice($req, 'status', ['Active', 'Archived']) === 'Archived';
    }
    $req->body += $current;
    $birth = workspaceDate($req, 'birthdate');
    if ($birth > date('Y-m-d')) {
        throw ApiError::validation(['birthdate' => 'Enter a date on or before today.']);
    }
    $email = workspaceText($req, 'email', 120, false);
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiError::validation(['email' => 'Enter a valid email address.']);
    }
    $archived = $req->input('is_archived', false);
    if (!in_array($archived, [true, false, 0, 1, '0', '1'], true)) {
        throw ApiError::validation(['is_archived' => 'Enter true or false.']);
    }
    return [
        workspaceText($req, 'first_name', 60), workspaceText($req, 'last_name', 60),
        $birth, workspaceChoice($req, 'sex', ['female', 'male', 'other']),
        workspaceText($req, 'contact_no', 20, false), $email,
        workspaceText($req, 'address', 255, false), workspaceText($req, 'allergies', 2000, false),
        (int) $archived,
    ];
}

function findPatient(Request $req)
{
    $row = DB::one('SELECT * FROM patients WHERE id = ?', [$req->id()]);
    if (!$row) {
        throw ApiError::notFound('Patient not found.');
    }
    if ($req->role() === 'cashier') {
        unset($row['allergies'], $row['address'], $row['contact_no'], $row['email']);
    }
    return $row;
}

$router->get('/patients', function (Request $req) {
    $search = '%' . $req->query('search', '') . '%';
    $fields = $req->role() === 'cashier' ? 'id, patient_no, first_name, last_name, birthdate, sex, is_archived' : '*';
    return DB::all("SELECT $fields FROM patients
        WHERE (patient_no LIKE ? OR CONCAT_WS(' ', first_name, last_name) LIKE ?
            OR CONCAT_WS(' ', last_name, first_name) LIKE ?)
        ORDER BY is_archived, last_name, first_name, id", [$search, $search, $search]);
}, roles: ['front_desk', 'doctor', 'cashier']);

$router->get('/patients/{id}', 'findPatient', roles: ['front_desk', 'doctor', 'cashier']);

$router->get('/patients/{id}/history', function (Request $req) {
    $patient = findPatient($req);
    $params = [$patient['id']];
    return [
        'visits' => DB::all('SELECT * FROM visits WHERE patient_id = ? ORDER BY started_at DESC, id DESC', $params),
        'prescriptions' => DB::all('SELECT r.*, i.medicine_id, m.name AS medicine, i.quantity, i.instructions
            FROM prescriptions r JOIN visits v ON v.id = r.visit_id
            JOIN prescription_items i ON i.prescription_id = r.id
            JOIN medicines m ON m.id = i.medicine_id WHERE v.patient_id = ? ORDER BY r.id DESC, i.id', $params),
        'payments' => DB::all("SELECT i.invoice_no, p.method, p.amount, p.created_at
            FROM payments p JOIN invoices i ON i.id = p.invoice_id
            WHERE i.patient_id = ? AND p.status = 'completed' ORDER BY p.id DESC", $params),
    ];
}, roles: ['front_desk', 'doctor']);

$router->post('/patients', function (Request $req) {
    $values = patientValues($req);
    $patient = DB::transaction(function () use ($values, $req) {
        $number = workspaceNumber('P');
        $id = DB::insert('INSERT INTO patients
            (first_name, last_name, birthdate, sex, contact_no, email, address, allergies, is_archived, created_by, patient_no)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', array_merge($values, [$req->user['id'], $number]));
        return ['id' => $id, 'patient_no' => $number];
    });
    Response::created($patient);
}, roles: ['front_desk']);

$router->patch('/patients/{id}', function (Request $req) {
    return DB::transaction(function () use ($req) {
        $id = $req->id();
        $current = DB::one('SELECT * FROM patients WHERE id = ? FOR UPDATE', [$id]);
        if (!$current) {
            throw ApiError::notFound('Patient not found.');
        }
        DB::run('UPDATE patients SET first_name = ?, last_name = ?, birthdate = ?, sex = ?, contact_no = ?,
            email = ?, address = ?, allergies = ?, is_archived = ? WHERE id = ?',
            array_merge(patientValues($req, $current), [$id]));
        return ['id' => $id];
    });
}, roles: ['front_desk']);
