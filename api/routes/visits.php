<?php

/**
 * Visits and consultation (FR-18, FR-29)
 * Owner: Ronel (check-in, Thu); FR-18 after Thursday. Planned: Thu, Dec 3.
 *
 * Endpoints to build (SRS Section 7.3):
 *   POST   /api/v1/visits                     Start a visit at check-in; opens its invoice with the consultation fee  [Front Desk]
 *   PATCH  /api/v1/visits/{id}                Record diagnosis, close visit  [Doctor]
 *   POST   /api/v1/visits/{id}/prescriptions  Write a prescription  [Doctor]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */


$router->patch('/visits/{id}', function (Request $req) {
    $id = $req->id();
    $notes = workspaceText($req, 'notes', 500);
    $medicine = $req->input('medicineId') !== '' && $req->input('medicineId') !== null
        ? workspaceInt($req, 'medicineId', 1, PHP_INT_MAX) : null;
    $quantity = $medicine === null ? null : workspaceInt($req, 'quantity', 1, 100000);
    return DB::transaction(function () use ($req, $id, $notes, $medicine, $quantity) {
        $visit = DB::one('SELECT * FROM visits WHERE id = ? FOR UPDATE', [$id]);
        if (!$visit || ($req->role() === 'doctor' && (int) $visit['doctor_id'] !== $req->user['doctor_id'])) {
            throw ApiError::notFound('Visit not found.');
        }
        if ($visit['status'] !== 'open') {
            throw ApiError::conflict('This visit is already closed.');
        }
        if ($medicine !== null) {
            if (!DB::one('SELECT id FROM medicines WHERE id = ? AND is_active = 1', [$medicine])) {
                throw ApiError::notFound('Medicine not found.');
            }
            $prescription = DB::insert('INSERT INTO prescriptions (visit_id, doctor_id) VALUES (?, ?)',
                [$id, $visit['doctor_id']]);
            DB::insert('INSERT INTO prescription_items (prescription_id, medicine_id, quantity, instructions)
                VALUES (?, ?, ?, ?)', [$prescription, $medicine, $quantity,
                workspaceText($req, 'instructions', 255)]);
        }
        DB::run("UPDATE visits SET notes = ?, status = 'closed', closed_at = NOW() WHERE id = ?", [$notes, $id]);
        DB::run("UPDATE appointments SET status = 'completed' WHERE id = ? AND status = 'checked_in'", [$visit['appointment_id']]);
        return ['id' => $id];
    });
}, roles: ['admin', 'doctor']);
