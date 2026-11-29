<?php

/**
 * Appointments and Google Calendar (FR-08 to FR-12)
 * Owner: Ezekiel. Planned: Wed, Dec 2.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/doctors/{id}/slots?date=          Free slots for a date  [Front Desk]
 *   GET    /api/v1/appointments?date=&doctor_id=     List appointments  [Front Desk, Doctor, Admin]
 *   POST   /api/v1/appointments                      Book; Google creates the event  [Front Desk]
 *   PATCH  /api/v1/appointments/{id}                 Reschedule; Google moves the event  [Front Desk]
 *   PATCH  /api/v1/appointments/{id}/status          Cancel, check in or mark no-show; Google deletes on cancel  [Front Desk]
 *   POST   /api/v1/appointments/{id}/calendar-syncs  Retry a pending sync  [Front Desk, Admin]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */


function saveWorkspaceAppointment(Request $req, ?int $id = null): array
{
    $date = workspaceDate($req, 'date');
    $time = workspaceText($req, 'time', 5);
    if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
        throw ApiError::validation(['time' => 'Enter a valid time.']);
    }
    $start = new DateTimeImmutable("$date $time");
    if ($start < new DateTimeImmutable()) {
        throw ApiError::validation(['date' => 'Choose a future appointment time.']);
    }
    $doctor = workspaceInt($req, 'doctorId', 1, PHP_INT_MAX);
    $patient = workspaceInt($req, 'patientId', 1, PHP_INT_MAX);

    return DB::transaction(function () use ($req, $id, $start, $doctor, $patient) {
        if (!DB::one("SELECT d.id FROM doctors d JOIN users u ON u.id = d.user_id
            WHERE d.id = ? AND u.is_active = 1 FOR UPDATE", [$doctor])) {
            throw ApiError::notFound('Doctor not found.');
        }
        if (!DB::one('SELECT id FROM patients WHERE id = ? AND is_archived = 0 FOR UPDATE', [$patient])) {
            throw ApiError::notFound('Active patient not found.');
        }
        if ($id !== null) {
            $current = DB::one('SELECT status FROM appointments WHERE id = ? FOR UPDATE', [$id]);
            if (!$current) {
                throw ApiError::notFound('Appointment not found.');
            }
            if ($current['status'] !== 'booked') {
                throw ApiError::conflict('Only scheduled appointments can be rescheduled.');
            }
        }
        $slot = DB::one('SELECT slot_minutes, end_time FROM doctor_schedules
            WHERE doctor_id = ? AND day_of_week = ? AND start_time <= ? AND end_time > ?
            ORDER BY start_time DESC LIMIT 1',
            [$doctor, $start->format('w'), $start->format('H:i:s'), $start->format('H:i:s')]);
        $end = $start->modify('+' . max(1, (int) ($slot['slot_minutes'] ?? 30)) . ' minutes');
        if ($end->format('Y-m-d') !== $start->format('Y-m-d') ||
            ($slot && $end->format('H:i:s') > $slot['end_time'])) {
            throw ApiError::validation(['time' => 'Choose an earlier appointment time.']);
        }
        $startAt = $start->format('Y-m-d H:i:s');
        $endAt = $end->format('Y-m-d H:i:s');
        if (DB::one("SELECT id FROM appointments WHERE id <> ? AND status IN ('booked','checked_in')
            AND start_at < ? AND end_at > ? AND (doctor_id = ? OR patient_id = ?) LIMIT 1",
            [$id ?? 0, $endAt, $startAt, $doctor, $patient])) {
            throw ApiError::conflict('The doctor or patient already has an appointment at that time.');
        }
        if ($id === null) {
            $id = DB::insert('INSERT INTO appointments
                (appointment_no, patient_id, doctor_id, booked_by, start_at, end_at) VALUES (?, ?, ?, ?, ?, ?)',
                [workspaceNumber('AP'), $patient, $doctor, $req->user['id'], $startAt, $endAt]);
        } else {
            DB::run("UPDATE appointments SET patient_id = ?, doctor_id = ?, start_at = ?, end_at = ?,
                calendar_sync = 'pending' WHERE id = ?", [$patient, $doctor, $startAt, $endAt, $id]);
        }
        return ['id' => $id];
    });
}

$router->post('/appointments', function (Request $req) {
    Response::created(saveWorkspaceAppointment($req));
}, roles: ['admin', 'front_desk']);

$router->patch('/appointments/{id}', function (Request $req) {
    return saveWorkspaceAppointment($req, $req->id());
}, roles: ['admin', 'front_desk']);

$router->patch('/appointments/{id}/status', function (Request $req) {
    $id = $req->id();
    $status = workspaceChoice($req, 'status', ['cancelled', 'checked_in']);
    return DB::transaction(function () use ($id, $status) {
        $row = DB::one('SELECT * FROM appointments WHERE id = ? FOR UPDATE', [$id]);
        if (!$row) {
            throw ApiError::notFound('Appointment not found.');
        }
        if ($row['status'] !== 'booked') {
            throw ApiError::conflict('This appointment is no longer scheduled.');
        }
        if ($status === 'checked_in') {
            $doctor = DB::one('SELECT consultation_fee FROM doctors WHERE id = ?', [$row['doctor_id']]);
            $visit = DB::insert('INSERT INTO visits (appointment_id, patient_id, doctor_id, started_at)
                VALUES (?, ?, ?, NOW())', [$id, $row['patient_id'], $row['doctor_id']]);
            $invoice = DB::insert('INSERT INTO invoices (invoice_no, visit_id, patient_id, total_amount)
                VALUES (?, ?, ?, ?)', [workspaceNumber('INV'), $visit, $row['patient_id'], $doctor['consultation_fee']]);
            DB::insert("INSERT INTO invoice_items (invoice_id, item_type, description, unit_price, line_total)
                VALUES (?, 'consultation', 'Consultation fee', ?, ?)",
                [$invoice, $doctor['consultation_fee'], $doctor['consultation_fee']]);
        }
        DB::run("UPDATE appointments SET status = ?, calendar_sync =
            IF(? = 'cancelled', 'pending', calendar_sync) WHERE id = ?", [$status, $status, $id]);
        return ['id' => $id];
    });
}, roles: ['admin', 'front_desk']);
