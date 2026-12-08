<?php

/**
 * GET /api/v1/workspace -- extra, not in SRS 7.3. Code by Jed
 * The frontend (public/app.js) loads everything for the logged in role in 1 call instead of 10.
 * Each block below only runs for roles that are allowed to see it, so its the same access as the
 * normal SRS GETs. QA tests the SRS GETs, this one is just for the UI
 */

$router->get('/workspace', function (Request $req) {
    $user = $req->user;
    $role = $user['role'];
    $admin = $role === 'admin';
    $doctor = $role === 'doctor';
    $frontDesk = $role === 'front_desk';
    $pharmacy = $role === 'pharmacist';
    $cashier = $role === 'cashier';
    $doctorId = $user['doctor_id'] ?? 0;
    $workspace = array_fill_keys([
        'patients', 'appointments', 'doctors', 'staff', 'pharmacy', 'billing',
        'reports', 'visits', 'medicines', 'prescriptions', 'departments',
    ], []);

    if ($frontDesk || $doctor) {
        $workspace['patients'] = DB::all(
            "SELECT p.id, p.patient_no AS number, CONCAT(p.first_name, ' ', p.last_name) AS name,
                    p.first_name AS firstName, p.last_name AS lastName, p.birthdate AS birth,
                    p.email AS contact, p.contact_no AS phone, p.sex, p.address, p.allergies,
                    IF(p.is_archived = 1, 'Archived', 'Active') AS status
             FROM patients p" . ($doctor ? '
             WHERE EXISTS (SELECT 1 FROM appointments a WHERE a.patient_id = p.id AND a.doctor_id = ?)
                OR EXISTS (SELECT 1 FROM visits v WHERE v.patient_id = p.id AND v.doctor_id = ?)' : '') .
            ' ORDER BY p.last_name, p.first_name, p.id',
            $doctor ? [$doctorId, $doctorId] : []
        );
    }

    if ($admin || $frontDesk || $doctor) {
        $workspace['appointments'] = DB::all(
            "SELECT a.id, a.appointment_no AS number, a.patient_id AS patientId, a.doctor_id AS doctorId,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient, u.full_name AS doctor,
                    dep.name AS department, DATE(a.start_at) AS date,
                    TIME_FORMAT(a.start_at, '%H:%i') AS time, a.end_at AS endAt,
                    CASE a.status WHEN 'booked' THEN 'Scheduled' WHEN 'checked_in' THEN 'Checked in'
                        WHEN 'completed' THEN 'Completed' WHEN 'cancelled' THEN 'Cancelled'
                        ELSE 'No show' END AS status,
                    CASE a.calendar_sync WHEN 'synced' THEN 'Synced' WHEN 'failed' THEN 'Calendar failed'
                        ELSE 'Calendar pending' END AS sync
             FROM appointments a
             JOIN patients p ON p.id = a.patient_id
             JOIN doctors d ON d.id = a.doctor_id
             JOIN users u ON u.id = d.user_id
             LEFT JOIN departments dep ON dep.id = d.department_id" .
            ($doctor ? ' WHERE a.doctor_id = ?' : '') . ' ORDER BY a.start_at DESC, a.id DESC',
            $doctor ? [$doctorId] : []
        );
        $workspace['doctors'] = DB::all(
            "SELECT d.id, u.full_name AS name, dep.name AS department, d.department_id AS departmentId,
                    d.specialty, d.license_no AS licenseNo, d.consultation_fee AS fee, d.google_calendar_id AS calendarId,
                    CASE d.duty_status WHEN 'on_duty' THEN 'On duty' WHEN 'on_leave' THEN 'On leave'
                        ELSE 'Off duty' END AS status,
                    (SELECT GROUP_CONCAT(CONCAT(ELT(ds.day_of_week + 1, 'Sun', 'Mon', 'Tue', 'Wed', 'Thu',
                                'Fri', 'Sat'), ' ', TIME_FORMAT(ds.start_time, '%H:%i'), '–',
                                TIME_FORMAT(ds.end_time, '%H:%i'))
                                ORDER BY ds.day_of_week, ds.start_time SEPARATOR ', ')
                     FROM doctor_schedules ds WHERE ds.doctor_id = d.id) AS schedule
             FROM doctors d JOIN users u ON u.id = d.user_id
             LEFT JOIN departments dep ON dep.id = d.department_id
             WHERE u.is_active = 1 AND u.role = 'doctor' ORDER BY u.full_name, d.id"
        );
    }

    if ($doctor || $frontDesk) {
        $workspace['visits'] = DB::all(
            "SELECT v.id, v.appointment_id AS appointmentId, v.patient_id AS patientId, v.doctor_id AS doctorId,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient, u.full_name AS doctor,
                    DATE(v.started_at) AS date, v.started_at AS startedAt, v.closed_at AS closedAt,
                    IF(v.status = 'closed', 'Closed', 'Open') AS status" .
                    ($doctor ? ', v.notes, v.diagnosis' : '') .
            ' FROM visits v JOIN patients p ON p.id = v.patient_id
              JOIN doctors d ON d.id = v.doctor_id JOIN users u ON u.id = d.user_id' .
            ($doctor ? ' WHERE v.doctor_id = ?' : '') . ' ORDER BY v.started_at DESC, v.id DESC',
            $doctor ? [$doctorId] : []
        );
    }

    if ($admin || $role === 'general_staff') {
        $workspace['staff'] = DB::all(
            "SELECT sp.id, u.full_name AS name, u.role, sp.position,
                    sp.department_id AS departmentId, dep.name AS department, sp.availability,
                    s.id AS shiftId, s.clock_in AS clockIn, s.clock_out AS clockOut,
                    CONCAT(DATE_FORMAT(s.clock_in, '%b %e %H:%i'),
                           IF(s.clock_out IS NULL, '', CONCAT('–', TIME_FORMAT(s.clock_out, '%H:%i')))) AS shift,
                    IF(s.id IS NOT NULL AND s.clock_out IS NULL, 'Clocked in', 'Clocked out') AS status,
                    t.id AS taskId, t.title AS task,
                    CASE t.status WHEN 'done' THEN 'Completed' WHEN 'in_progress' THEN 'In progress'
                        WHEN 'pending' THEN 'Pending' END AS taskStatus
             FROM staff_profiles sp JOIN users u ON u.id = sp.user_id
             LEFT JOIN departments dep ON dep.id = sp.department_id
             LEFT JOIN shifts s ON s.id = (SELECT id FROM shifts WHERE staff_profile_id = sp.id
                                           ORDER BY (clock_out IS NULL) DESC, clock_in DESC, id DESC LIMIT 1)
             LEFT JOIN tasks t ON t.id = (SELECT id FROM tasks WHERE assigned_to = sp.id
                                          ORDER BY (status = 'done'), id DESC LIMIT 1)
             WHERE u.is_active = 1 AND u.role = 'general_staff'" . ($admin ? '' : ' AND sp.user_id = ?') . ' ORDER BY u.full_name, sp.id',
            $admin ? [] : [$user['id']]
        );
        $roleLabels = [
            'admin' => 'Admin', 'front_desk' => 'Front Desk Clerk', 'doctor' => 'Doctor',
            'general_staff' => 'General Staff', 'pharmacist' => 'Pharmacist', 'cashier' => 'Cashier',
        ];
        foreach ($workspace['staff'] as &$staff) {
            $staff['role'] = $roleLabels[$staff['role']];
        }
        unset($staff);
    }

    if ($doctor || $pharmacy) {
        $workspace['medicines'] = DB::all(
            'SELECT id, name, dosage_form AS dosageForm, strength, unit_price AS unitPrice,
                    reorder_level AS reorderLevel FROM medicines WHERE is_active = 1 ORDER BY name, id'
        );
    }

    if ($pharmacy) {
        $workspace['pharmacy'] = DB::all(
            "SELECT b.id, b.medicine_id AS medicineId, m.name, m.dosage_form AS dosageForm, m.strength,
                    m.unit_price AS unitPrice, m.reorder_level AS reorderLevel, b.batch_no AS batch,
                    b.qty_on_hand AS stock, b.expiry_date AS expiry, b.received_at AS receivedAt,
                    CASE WHEN b.expiry_date < CURRENT_DATE THEN 'Expired'
                        WHEN b.qty_on_hand = 0 THEN 'Out of stock'
                        WHEN (SELECT SUM(x.qty_on_hand) FROM medicine_batches x WHERE x.medicine_id = m.id
                              AND x.expiry_date >= CURRENT_DATE) < m.reorder_level THEN 'Low stock' ELSE 'In stock' END AS status
             FROM medicine_batches b JOIN medicines m ON m.id = b.medicine_id
             WHERE m.is_active = 1 ORDER BY b.expiry_date, m.name, b.id"
        );
        $prescriptions = DB::all(
            "SELECT r.id, r.visit_id AS visitId, CONCAT(p.first_name, ' ', p.last_name) AS patient, r.status
             FROM prescriptions r JOIN visits v ON v.id = r.visit_id
             JOIN patients p ON p.id = v.patient_id
             WHERE r.status IN ('pending', 'dispensed') ORDER BY r.created_at DESC, r.id DESC"
        );
        if ($prescriptions) {
            $items = [];
            foreach (DB::all(
                "SELECT i.prescription_id, i.medicine_id AS medicineId, m.name AS medicine, i.quantity
                 FROM prescription_items i JOIN medicines m ON m.id = i.medicine_id
                 JOIN prescriptions r ON r.id = i.prescription_id
                 WHERE r.status IN ('pending', 'dispensed') ORDER BY i.id"
            ) as $item) {
                $id = $item['prescription_id'];
                unset($item['prescription_id']);
                $item['medicineId'] = (string) $item['medicineId'];
                $items[$id][] = $item;
            }
            foreach ($prescriptions as &$prescription) {
                $prescription['items'] = $items[$prescription['id']] ?? [];
                $prescription['dispensed'] = $prescription['status'] === 'dispensed';
                $prescription['status'] = ucfirst($prescription['status']);
            }
            unset($prescription);
        }
        $workspace['prescriptions'] = $prescriptions;
    }

    if ($cashier) {
        $workspace['billing'] = DB::all(
            "SELECT i.id, i.invoice_no AS number, i.visit_id AS visitId, i.patient_id AS patientId,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient, i.total_amount AS amount, i.paid_at AS paidAt,
                    CONCAT(UPPER(LEFT(i.status, 1)), SUBSTRING(i.status, 2)) AS status,
                    CASE pay.method WHEN 'paypal' THEN 'PayPal' WHEN 'cash' THEN 'Cash' END AS method
             FROM invoices i JOIN patients p ON p.id = i.patient_id
             LEFT JOIN payments pay ON pay.id = (SELECT id FROM payments WHERE invoice_id = i.id
                                                  AND status = 'completed' ORDER BY id DESC LIMIT 1)
             ORDER BY i.created_at DESC, i.id DESC"
        );
    }

    $workspace['reports'] = DB::all(
        "SELECT a.id, COALESCE(NULLIF(a.message, ''), NULLIF(a.code, ''),
                              CONCAT(UPPER(LEFT(a.alert_type, 1)), SUBSTRING(a.alert_type, 2))) AS title,
                a.room AS location, CONCAT(UPPER(LEFT(a.alert_type, 1)), SUBSTRING(a.alert_type, 2)) AS priority,
                CASE WHEN a.status = 'resolved' THEN 'Resolved' WHEN ack.id IS NULL THEN 'Pending'
                    ELSE 'Acknowledged' END AS status
         FROM alerts a LEFT JOIN alert_acknowledgements ack ON ack.alert_id = a.id AND ack.user_id = ?" .
        ($admin ? '' : ' WHERE ' . workspaceAlertAccess()) . ' ORDER BY a.created_at DESC, a.id DESC',
        $admin ? [$user['id']] : array_fill(0, 4, $user['id'])
    );

    if ($admin || $frontDesk || $pharmacy) {
        $workspace['departments'] = DB::all('SELECT id, name FROM departments ORDER BY name');
    }

    foreach ($workspace as &$rows) {
        foreach ($rows as &$row) {
            foreach ($row as $key => $value) {
                if ($value !== null && ($key === 'id' || str_ends_with($key, 'Id'))) {
                    $row[$key] = (string) $value;
                }
            }
        }
        unset($row);
    }
    unset($rows);

    return $workspace;
});
