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


$router->post('/visits', function (Request $req) {
    $result = checkInAppointment(workspaceInt($req, 'appointment_id', 1, 4294967295));
    Response::created(['id' => $result['visit_id']] + $result);
}, roles: ['front_desk']);

function openDoctorVisit(Request $req)
{
    $visit = DB::one('SELECT * FROM visits WHERE id = ? AND doctor_id = ? FOR UPDATE',
        [$req->id(), $req->user['doctor_id'] ?? 0]);
    if (!$visit) {
        throw ApiError::notFound('Visit not found.');
    }
    if ($visit['status'] !== 'open') {
        throw ApiError::conflict('This visit is already closed.');
    }
    return $visit;
}

$router->post('/visits/{id}/prescriptions', function (Request $req) {
    $items = $req->input('items');
    if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100) {
        throw ApiError::validation(['items' => 'Enter between 1 and 100 prescription items.']);
    }
    $id = DB::transaction(function () use ($req, $items) {
        $visit = openDoctorVisit($req);
        $id = DB::insert('INSERT INTO prescriptions (visit_id, doctor_id) VALUES (?, ?)',
            [$visit['id'], $visit['doctor_id']]);
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                throw ApiError::validation(["items.$index" => 'Enter a medicine and quantity.']);
            }
            $itemRequest = new Request('GET', '');
            $itemRequest->body = $item;
            $medicine = workspaceInt($itemRequest, 'medicine_id', 1, 4294967295);
            $quantity = workspaceInt($itemRequest, 'quantity', 1, 100000);
            if (!DB::one('SELECT id FROM medicines WHERE id = ? AND is_active = 1', [$medicine])) {
                throw ApiError::notFound('Medicine not found.');
            }
            DB::insert('INSERT INTO prescription_items (prescription_id, medicine_id, quantity, instructions)
                VALUES (?, ?, ?, ?)', [$id, $medicine, $quantity, workspaceText($itemRequest, 'instructions', 255, false)]);
        }
        return $id;
    });
    Response::created(['id' => $id]);
}, roles: ['doctor']);

$router->patch('/visits/{id}', function (Request $req) {
    return DB::transaction(function () use ($req) {
        $visit = openDoctorVisit($req);
        $req->body += ['diagnosis' => $visit['diagnosis'], 'notes' => $visit['notes']];
        $status = workspaceChoice($req, 'status', ['open', 'closed']);
        $diagnosis = workspaceText($req, 'diagnosis', 2000, $status === 'closed');
        $notes = workspaceText($req, 'notes', 2000, false);
        DB::run("UPDATE visits SET diagnosis = ?, notes = ?, status = ?,
            closed_at = IF(? = 'closed', NOW(), NULL) WHERE id = ?",
            [$diagnosis, $notes, $status, $status, $visit['id']]);
        if ($status === 'closed') {
            DB::run("UPDATE appointments SET status = 'completed' WHERE id = ? AND status = 'checked_in'",
                [$visit['appointment_id']]);
        }
        return ['id' => $visit['id'], 'status' => $status];
    });
}, roles: ['doctor']);
