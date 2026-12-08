<?php

/**
 * Appointments and Google Calendar (FR-08 to FR-12)
 * Owner: Ezekiel. Code by Jed, Google part in api/lib/gcal.php
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 9
 *   GET    /api/v1/doctors/{id}/slots?date=          Free slots for a date  [Front Desk]
 *   GET    /api/v1/appointments?date=&doctor_id=     List appointments  [Front Desk, Doctor, Admin]
 *   POST   /api/v1/appointments                      Book; Google creates the event  [Front Desk]
 *   PATCH  /api/v1/appointments/{id}                 Reschedule; Google moves the event  [Front Desk]
 *   PATCH  /api/v1/appointments/{id}/status          Cancel, check in or mark no-show; Google deletes on cancel  [Front Desk]
 *   POST   /api/v1/appointments/{id}/calendar-syncs  Retry a pending sync  [Front Desk, Admin]
 *
 * The appointment is saved first, then Google gets called. If Google fails it stays "pending" and
 * the Retry button (calendar-syncs) or the next booking tries again (NFR-11)
 */

function appointmentDate($value)
{
    $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01') {
        throw ApiError::validation(['date' => 'Enter a date in YYYY-MM-DD format.']);
    }
    return $date;
}

// Cuts the doctor's working hours that day into slots, ex. 08:00-12:00 every 30 min = 8 slots.
// Uses date('w') so 0 = Sunday ... 6 = Saturday, same as doctor_schedules.day_of_week. Past times are skipped
// Returns [start => end]
function appointmentScheduleSlots($doctorId, DateTimeImmutable $date)
{
    $dateText = $date->format('Y-m-d');
    $schedules = DB::all('SELECT start_time, end_time, slot_minutes FROM doctor_schedules
        WHERE doctor_id = ? AND day_of_week = ? AND slot_minutes > 0 ORDER BY start_time',
        [$doctorId, $date->format('w')]);
    $slots = [];
    $now = new DateTimeImmutable();
    foreach ($schedules as $schedule) {
        $start = new DateTimeImmutable($dateText . ' ' . $schedule['start_time']);
        $closing = new DateTimeImmutable($dateText . ' ' . $schedule['end_time']);
        $step = new DateInterval('PT' . (int) $schedule['slot_minutes'] . 'M');
        for ($end = $start->add($step); $end <= $closing; $start = $end, $end = $start->add($step)) {
            if ($start < $now) {
                continue;
            }
            $slots[$start->format('Y-m-d H:i:s')] ??= $end->format('Y-m-d H:i:s');
        }
    }
    ksort($slots);
    return $slots;
}

// FR-10 two times overlap when one starts before the other ends. Checks the doctor AND the patient,
// so a patient cant be booked with 2 doctors at once. Cancelled/no-show ones dont count
function appointmentOverlaps($doctorId, $patientId, $start, $end, $skipAppointmentId = 0)
{
    return DB::all("SELECT start_at, end_at FROM appointments
        WHERE id <> ? AND status IN ('booked', 'checked_in')
        AND start_at < ? AND end_at > ?
        AND (doctor_id = ? OR patient_id = ?)",
        [$skipAppointmentId, $end, $start, $doctorId, $patientId]);
}

// Check-in = start the visit + open its invoice with the consultation fee (FR-29), all in 1 transaction.
// Safe to click twice: if the visit already exists it just returns the same visit and invoice
function checkInAppointment($id)
{
    return DB::transaction(function () use ($id) {
        $appointment = DB::one('SELECT * FROM appointments WHERE id = ? FOR UPDATE', [$id]);
        if (!$appointment) {
            throw ApiError::notFound('Appointment not found.');
        }

        $existing = DB::one('SELECT v.id AS visit_id, i.id AS invoice_id FROM visits v
            JOIN invoices i ON i.visit_id = v.id WHERE v.appointment_id = ?', [$id]);
        if ($existing) {
            return ['id' => $id] + $existing;
        }
        if ($appointment['status'] !== 'booked') {
            throw ApiError::conflict('This appointment is no longer scheduled.');
        }

        $doctor = DB::one('SELECT consultation_fee FROM doctors WHERE id = ?', [$appointment['doctor_id']]);
        $visit = DB::insert('INSERT INTO visits (appointment_id, patient_id, doctor_id, started_at)
            VALUES (?, ?, ?, NOW())', [$id, $appointment['patient_id'], $appointment['doctor_id']]);
        $invoice = DB::insert('INSERT INTO invoices (invoice_no, visit_id, patient_id, total_amount)
            VALUES (?, ?, ?, ?)', [workspaceNumber('INV'), $visit, $appointment['patient_id'],
            $doctor['consultation_fee']]);
        DB::insert("INSERT INTO invoice_items (invoice_id, item_type, description, unit_price, line_total)
            VALUES (?, 'consultation', 'Consultation fee', ?, ?)",
            [$invoice, $doctor['consultation_fee'], $doctor['consultation_fee']]);
        DB::run("UPDATE appointments SET status = 'checked_in' WHERE id = ?", [$id]);
        return ['id' => $id, 'visit_id' => $visit, 'invoice_id' => $invoice];
    });
}

$router->get('/doctors/{id}/slots', function (Request $req) {
    $date = appointmentDate($req->query('date'));
    $doctor = DB::one('SELECT d.id, d.duty_status FROM doctors d JOIN users u ON u.id = d.user_id
        WHERE d.id = ? AND u.is_active = 1 AND u.role = \'doctor\'', [$req->id()]);
    if (!$doctor) {
        throw ApiError::notFound('Doctor not found.');
    }
    $slots = [];
    if ($doctor['duty_status'] === 'on_duty') {
        $booked = appointmentOverlaps($doctor['id'], null, $date->format('Y-m-d H:i:s'),
            $date->modify('+1 day')->format('Y-m-d H:i:s'));
        foreach (appointmentScheduleSlots($doctor['id'], $date) as $start => $end) {
            foreach ($booked as $booking) {
                if ($booking['start_at'] < $end && $booking['end_at'] > $start) {
                    continue 2;
                }
            }
            $slots[] = ['start_at' => $start, 'end_at' => $end];
        }
    }
    return $slots;
}, roles: ['front_desk']);

$router->get('/appointments', function (Request $req) {
    $sql = 'SELECT a.id, a.appointment_no, a.patient_id, a.doctor_id, a.start_at, a.end_at,
        a.status, a.cancel_reason, a.calendar_sync,
        CONCAT(p.first_name, " ", p.last_name) AS patient_name, u.full_name AS doctor_name
        FROM appointments a
        JOIN patients p ON p.id = a.patient_id
        JOIN doctors d ON d.id = a.doctor_id JOIN users u ON u.id = d.user_id WHERE 1=1';
    $params = [];
    if (($date = $req->query('date')) !== null) {
        $day = appointmentDate($date);
        $sql .= ' AND a.start_at >= ? AND a.start_at < ?';
        $params[] = $day->format('Y-m-d H:i:s');
        $params[] = $day->modify('+1 day')->format('Y-m-d H:i:s');
    }
    if (($doctor = $req->query('doctor_id')) !== null) {
        if (!ctype_digit($doctor) || (int) $doctor < 1 || (int) $doctor > 4294967295) {
            throw ApiError::validation(['doctor_id' => 'Enter a valid doctor ID.']);
        }
        $sql .= ' AND a.doctor_id = ?';
        $params[] = (int) $doctor;
    }
    if ($req->role() === 'doctor') {
        $sql .= ' AND a.doctor_id = ?';
        $params[] = $req->user['doctor_id'];
    }
    return DB::all($sql . ' ORDER BY a.start_at, a.id', $params);
}, roles: ['front_desk', 'doctor', 'admin']);

// Book ($id = null) and reschedule ($id = the appointment) share this.
// Order of checks: valid date/time -> doctor exists and is on duty (FR-09) -> patient not archived ->
// time is one of the doctor's slots (FR-10) -> no overlap (409) -> save -> then call Google
function saveWorkspaceAppointment(Request $req, $id = null)
{
    $req->body += ['doctor_id' => $req->input('doctorId'), 'patient_id' => $req->input('patientId')];
    if (array_key_exists('start_at', $req->body)) {
        $startAt = workspaceText($req, 'start_at', 25);
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T]([0-2]\d:[0-5]\d)(?::00)?(?:\+08:00)?$/D', $startAt, $parts)) {
            throw ApiError::validation(['start_at' => 'Enter a date and time in Asia/Manila.']);
        }
        $req->body['date'] = $parts[1];
        $req->body['time'] = $parts[2];
    }
    $date = appointmentDate($req->input('date'));
    $time = workspaceText($req, 'time', 5);
    if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
        throw ApiError::validation(['time' => 'Enter a valid time.']);
    }
    $startAt = $date->format('Y-m-d') . " $time:00";
    if (new DateTimeImmutable($startAt) < new DateTimeImmutable()) {
        throw ApiError::validation(['date' => 'Choose a future appointment time.']);
    }
    $department = $req->input('department_id') === null
        ? null : workspaceInt($req, 'department_id', 1, 4294967295);
    $existing = $id === null ? null : DB::one('SELECT doctor_id, patient_id FROM appointments WHERE id = ?', [$id]);
    if ($id !== null && !$existing) {
        throw ApiError::notFound('Appointment not found.');
    }
    $req->body['doctor_id'] ??= $existing['doctor_id'] ?? null;
    $req->body['patient_id'] ??= $existing['patient_id'] ?? null;
    $doctor = workspaceInt($req, 'doctor_id', 1, 4294967295);
    $patient = workspaceInt($req, 'patient_id', 1, 4294967295);

    $saved = DB::transaction(function () use ($req, $id, $date, $startAt, $doctor, $patient, $department) {
        if ($id !== null) {
            $current = DB::one('SELECT * FROM appointments WHERE id = ? FOR UPDATE', [$id]);
            if (!$current) {
                throw ApiError::notFound('Appointment not found.');
            }
            if ($current['status'] !== 'booked') {
                throw ApiError::conflict('Only scheduled appointments can be rescheduled.');
            }
            if ($doctor !== (int) $current['doctor_id'] || $patient !== (int) $current['patient_id']) {
                throw ApiError::validation(['doctor_id' => 'Reschedule this appointment with its existing doctor and patient.']);
            }
        }
        // FOR UPDATE on the doctor row makes bookings for the same doctor wait in line,
        // so 2 clerks cant grab the same slot at the same time
        $doctorRow = DB::one('SELECT d.id, d.department_id, d.duty_status
            FROM doctors d JOIN users u ON u.id = d.user_id WHERE d.id = ? AND u.is_active = 1 AND u.role = \'doctor\' FOR UPDATE',
            [$doctor]);
        if (!$doctorRow) {
            throw ApiError::notFound('Doctor not found.');
        }
        if ($doctorRow['duty_status'] !== 'on_duty' || ($department !== null && $department !== (int) $doctorRow['department_id'])) {
            throw ApiError::validation(['doctor_id' => 'Choose an on-duty doctor in the selected department.']);
        }
        if (!DB::one('SELECT id FROM patients WHERE id = ? AND is_archived = 0 FOR UPDATE', [$patient])) {
            throw ApiError::notFound('Active patient not found.');
        }
        $slots = appointmentScheduleSlots($doctor, $date);
        if (!isset($slots[$startAt])) {
            throw ApiError::validation(['time' => 'Doctor is not available at that time.']);
        }
        $endAt = $slots[$startAt];
        if (appointmentOverlaps($doctor, $patient, $startAt, $endAt, $id ?? 0)) {
            throw ApiError::conflict('The doctor or patient already has an appointment at that time.');
        }

        if ($id === null) {
            $number = workspaceNumber('A');
            $id = DB::insert('INSERT INTO appointments
                (appointment_no, patient_id, doctor_id, booked_by, start_at, end_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$number, $patient, $doctor, $req->user['id'], $startAt, $endAt]);
        } else {
            $number = $current['appointment_no'];
            DB::run("UPDATE appointments SET start_at = ?, end_at = ?, calendar_sync = 'pending' WHERE id = ?",
                [$startAt, $endAt, $id]);
        }
        return ['id' => $id, 'appointment_no' => $number];
    });

    // Google gets 10 seconds max (NFR-02). The booking is already saved above, so if Google is slow
    // or down the clerk still gets the appointment, just with calendar_sync = pending
    $deadline = microtime(true) + 10;
    $result = $saved + syncAppointmentCalendar($saved['id'], $deadline);
    if ($id === null && microtime(true) < $deadline) {
        // Retry one queued change per new booking without extending its network call budget.
        $pending = DB::one("SELECT a.id FROM appointments a JOIN doctors d ON d.id = a.doctor_id
            WHERE a.id <> ? AND d.google_calendar_id IS NOT NULL
            AND a.calendar_sync = 'pending' AND (a.status = 'cancelled' OR a.start_at > NOW())
            ORDER BY a.id LIMIT 1", [$saved['id']]);
        if ($pending) {
            syncAppointmentCalendar($pending['id'], $deadline);
        }
    }
    return $result;
}

$router->post('/appointments', function (Request $req) {
    Response::created(saveWorkspaceAppointment($req));
}, roles: ['front_desk']);

$router->patch('/appointments/{id}', function (Request $req) {
    return saveWorkspaceAppointment($req, $req->id());
}, roles: ['front_desk']);

$router->patch('/appointments/{id}/status', function (Request $req) {
    $id = $req->id();
    $status = workspaceChoice($req, 'status', ['cancelled', 'checked_in', 'no_show']);
    if ($status === 'checked_in') {
        return checkInAppointment($id);
    }
    // FR-11 cancel needs a reason. SRS field is cancel_reason, the UI still sends reason so take both
    $reason = null;
    if ($status === 'cancelled') {
        $reason = $req->input('cancel_reason', $req->input('reason'));
        if (!is_string($reason) || $reason === '') {
            throw ApiError::validation(['cancel_reason' => 'is required when cancelling']);
        }
        if (mb_strlen($reason) > 255) {
            throw ApiError::validation(['cancel_reason' => 'Use up to 255 characters.']);
        }
    }
    $result = DB::transaction(function () use ($id, $status, $reason) {
        $appointment = DB::one('SELECT status FROM appointments WHERE id = ? FOR UPDATE', [$id]);
        if (!$appointment) {
            throw ApiError::notFound('Appointment not found.');
        }
        if ($appointment['status'] !== 'booked') {
            throw ApiError::conflict('This appointment is no longer scheduled.');
        }
        DB::run("UPDATE appointments SET status = ?, cancel_reason = ?,
            calendar_sync = IF(? = 'cancelled', 'pending', calendar_sync) WHERE id = ?",
            [$status, $reason, $status, $id]);
        return ['id' => $id, 'status' => $status];
    });
    return $status === 'cancelled' ? $result + syncAppointmentCalendar($id, microtime(true) + 10) : $result;
}, roles: ['front_desk']);

$router->post('/appointments/{id}/calendar-syncs', function (Request $req) {
    return ['id' => $req->id()] + syncAppointmentCalendar($req->id(), microtime(true) + 10);
}, roles: ['front_desk', 'admin']);
