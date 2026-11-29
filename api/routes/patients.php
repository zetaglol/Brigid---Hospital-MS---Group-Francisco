<?php

/**
 * Patients (FR-03 to FR-07)
 * Owner: Ronel. Planned: Tue, Dec 1.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/patients?search=       Search patients  [Front Desk, Doctor, Cashier]
 *   POST   /api/v1/patients               Register a patient  [Front Desk]
 *   GET    /api/v1/patients/{id}          View one patient  [Front Desk, Doctor, Cashier]
 *   PATCH  /api/v1/patients/{id}          Update or archive a patient  [Front Desk]
 *   GET    /api/v1/patients/{id}/history  Visits, prescriptions, payments  [Front Desk, Doctor]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */


function patientFields(Request $req): array
{
    $birth = workspaceDate($req, 'birth');
    if ($birth > date('Y-m-d')) {
        throw ApiError::validation(['birth' => 'Enter a date on or before today.']);
    }
    $email = workspaceText($req, 'contact', 120, false);
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw ApiError::validation(['contact' => 'Enter a valid email address.']);
    }
    return [
        workspaceText($req, 'firstName', 60), workspaceText($req, 'lastName', 60),
        $birth, workspaceChoice($req, 'sex', ['female', 'male', 'other']),
        workspaceText($req, 'phone', 20, false), $email,
        workspaceText($req, 'address', 255, false), workspaceText($req, 'allergies', 2000, false),
        workspaceChoice($req, 'status', ['Active', 'Archived']) === 'Archived' ? 1 : 0,
    ];
}

$router->post('/patients', function (Request $req) {
    $id = DB::insert('INSERT INTO patients
        (first_name, last_name, birthdate, sex, contact_no, email, address, allergies, is_archived, created_by, patient_no)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [...patientFields($req), $req->user['id'], workspaceNumber('PT')]);
    Response::created(['id' => $id]);
}, roles: ['admin', 'front_desk']);

$router->patch('/patients/{id}', function (Request $req) {
    $id = $req->id();
    if (!DB::one('SELECT id FROM patients WHERE id = ?', [$id])) {
        throw ApiError::notFound('Patient not found.');
    }
    DB::run('UPDATE patients SET first_name = ?, last_name = ?, birthdate = ?, sex = ?, contact_no = ?,
        email = ?, address = ?, allergies = ?, is_archived = ? WHERE id = ?', [...patientFields($req), $id]);
    return ['id' => $id];
}, roles: ['admin', 'front_desk']);
