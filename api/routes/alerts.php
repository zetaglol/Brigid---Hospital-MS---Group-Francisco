<?php

/**
 * Reports and Alerts (FR-34 to FR-38)
 * Owner: Jed (alert banner + dashboard screens). Code by Jed
 *
 * Endpoints (SRS 7.3), all built. QA tests: docs/API-TESTS.md section 14
 *   POST   /api/v1/alerts                        Send an emergency alert or delivery notice  [All]
 *   GET    /api/v1/alerts?status=active          Active alerts (screens poll every 3 seconds)  [All]
 *   POST   /api/v1/alerts/{id}/acknowledgements  Acknowledge an alert  [All]
 *   PATCH  /api/v1/alerts/{id}                   Resolve an alert  [Sender, Admin]
 *   GET    /api/v1/reports/shift?date=&shift=    Shift report  [Admin]
 *   GET    /api/v1/dashboard                     Dashboard counts  [Admin]
 *
 * Alert routes have no roles: on purpose, every logged in user can send/see alerts (FR-34).
 * Every screen polls GET /alerts every 3 sec (app.js) so the banner shows within 5 sec (NFR-03).
 * Reports and dashboard have no tables of their own, theyre counted from the other tables (SRS 7.4)
 */

// Who can see an alert: the sender, everyone if it has no target departments (emergencies),
// or people in one of the target departments (delivery notices, FR-35). Admin sees all.
// Has 3 ? placeholders, all the user id
function workspaceAlertAccess(string $alias = 'a'): string
{
    return "($alias.sent_by = ?
        OR NOT EXISTS (SELECT 1 FROM alert_targets t WHERE t.alert_id = $alias.id)
        OR EXISTS (
            SELECT 1 FROM alert_targets t WHERE t.alert_id = $alias.id
            AND (t.department_id IN (SELECT department_id FROM doctors WHERE user_id = ?)
                 OR t.department_id IN (SELECT department_id FROM staff_profiles WHERE user_id = ?))
        ))";
}

$router->post('/alerts', function (Request $req) {
    $type = workspaceChoice($req, 'alert_type', ['emergency', 'delivery']);
    $room = workspaceText($req, 'room', 40, $type === 'emergency');
    $message = workspaceText($req, 'message', 255, $type === 'delivery');
    $code = $type === 'emergency' ? workspaceText($req, 'code', 30) : null;
    $patient = $type === 'emergency' && $req->input('patient_id') !== null && $req->input('patient_id') !== ''
        ? workspaceInt($req, 'patient_id', 1, 4294967295) : null;
    $departments = [];
    if ($type === 'delivery') {
        if (!in_array($req->role(), ['pharmacist', 'admin'], true)) {
            throw ApiError::forbidden('Only pharmacists and admins may send delivery notices.');
        }
        $departments = $req->input('department_ids');
        if (!is_array($departments) || !array_is_list($departments) || !$departments || count($departments) > 100) {
            throw ApiError::validation(['department_ids' => 'Choose one or more departments.']);
        }
        foreach ($departments as &$department) {
            $department = filter_var($department, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$department || !DB::one('SELECT id FROM departments WHERE id = ?', [$department])) {
                throw ApiError::validation(['department_ids' => 'Choose existing departments.']);
            }
        }
        unset($department);
    }
    if ($patient !== null && !DB::one('SELECT id FROM patients WHERE id = ?', [$patient])) {
        throw ApiError::notFound('Patient not found.');
    }
    $id = DB::transaction(function () use ($req, $patient, $type, $code, $room, $message, $departments) {
        $id = DB::insert('INSERT INTO alerts (sent_by, patient_id, alert_type, code, room, message)
            VALUES (?, ?, ?, ?, ?, ?)', [$req->user['id'], $patient, $type, $code, $room, $message]);
        foreach (array_unique($departments) as $department) {
            DB::insert('INSERT INTO alert_targets (alert_id, department_id) VALUES (?, ?)', [$id, $department]);
        }
        return $id;
    });
    Response::created(['id' => $id]);
});

$router->get('/alerts', function (Request $req) {
    $status = workspaceQueryChoice($req, 'status', ['active', 'resolved']);
    $userId = $req->user['id'];
    $admin = $req->role() === 'admin';
    $args = [$userId, $status, $status];
    if (!$admin) {
        $args = array_merge($args, [$userId, $userId, $userId]);
    }
    $alerts = DB::all('SELECT a.*, mine.acknowledged_at FROM alerts a
        LEFT JOIN alert_acknowledgements mine ON mine.alert_id = a.id AND mine.user_id = ?
        WHERE (? IS NULL OR a.status = ?)' . ($admin ? '' : ' AND ' . workspaceAlertAccess()) .
        ' ORDER BY a.created_at DESC, a.id DESC', $args);
    // FR-36 only the sender (and admin) gets the list of who acknowledged and when
    foreach ($alerts as &$alert) {
        if ((int) $alert['sent_by'] === (int) $userId || $admin) {
            $alert['acknowledgements'] = DB::all('SELECT ack.user_id, u.full_name, ack.acknowledged_at
                FROM alert_acknowledgements ack JOIN users u ON u.id = ack.user_id
                WHERE ack.alert_id = ? ORDER BY ack.acknowledged_at, ack.id', [$alert['id']]);
        }
    }
    return $alerts;
});

$router->patch('/alerts/{id}', function (Request $req) {
    $id = $req->id();
    workspaceChoice($req, 'status', ['resolved']);
    $alert = DB::one('SELECT sent_by FROM alerts WHERE id = ?', [$id]);
    if (!$alert) {
        throw ApiError::notFound('Alert not found.');
    }
    if ($req->role() !== 'admin' && (int) $alert['sent_by'] !== (int) $req->user['id']) {
        throw ApiError::forbidden();
    }
    DB::run("UPDATE alerts SET status = 'resolved', resolved_at = COALESCE(resolved_at, NOW()) WHERE id = ?", [$id]);
    return ['id' => $id, 'status' => 'resolved'];
});

$router->post('/alerts/{id}/acknowledgements', function (Request $req) {
    $id = $req->id();
    $userId = $req->user['id'];
    $admin = $req->role() === 'admin';
    return DB::transaction(function () use ($id, $userId, $admin) {
        $alert = DB::one(
            'SELECT a.status FROM alerts a WHERE a.id = ?' . ($admin ? '' : ' AND ' . workspaceAlertAccess()) . ' FOR UPDATE',
            $admin ? [$id] : [$id, $userId, $userId, $userId]
        );
        if (!$alert) {
            throw ApiError::notFound('Alert not found.');
        }
        if ($alert['status'] !== 'active') {
            throw ApiError::conflict('This alert is already resolved.');
        }
        // 1 ack per user per alert. Clicking again keeps the first time instead of erroring
        DB::run(
            'INSERT INTO alert_acknowledgements (alert_id, user_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE acknowledged_at = acknowledged_at',
            [$id, $userId]
        );
        return ['id' => $id];
    });
});

$router->get('/dashboard', function (Request $req) {
    return DB::one("SELECT
        (SELECT COUNT(*) FROM appointments WHERE DATE(start_at) = CURRENT_DATE
            AND status IN ('booked','checked_in','completed')) AS appointments_today,
        (SELECT COUNT(*) FROM invoices WHERE status = 'unpaid') AS unpaid_invoices,
        (SELECT COUNT(*) FROM (" . medicineStockQuery() . ") inventory
            WHERE is_active = 1 AND stock < reorder_level) AS low_stock_medicines,
        (SELECT COUNT(*) FROM alerts WHERE status = 'active') AS active_alerts");
}, roles: ['admin']);

// FR-37 shift windows in Manila time: day 06-14, evening 14-22, night 22-06 the next day.
// Staff on duty = anyone whose shift overlaps the window, even if they clocked in before it
$router->get('/reports/shift', function (Request $req) {
    $date = workspaceQueryDate($req, 'date', date('Y-m-d'));
    $shift = workspaceQueryChoice($req, 'shift', ['day', 'evening', 'night'], 'day');
    $hours = ['day' => ['06:00:00', '14:00:00'], 'evening' => ['14:00:00', '22:00:00'],
        'night' => ['22:00:00', '06:00:00']];
    $start = $date . ' ' . $hours[$shift][0];
    $endDate = $shift === 'night' ? date('Y-m-d', strtotime("$date +1 day")) : $date;
    $end = $endDate . ' ' . $hours[$shift][1];
    return [
        'date' => $date, 'shift' => $shift, 'start_at' => $start, 'end_at' => $end,
        'staff_on_duty' => DB::all('SELECT s.*, u.full_name, sp.position FROM shifts s
            JOIN staff_profiles sp ON sp.id = s.staff_profile_id JOIN users u ON u.id = sp.user_id
            WHERE s.clock_in < ? AND (s.clock_out IS NULL OR s.clock_out > ?) ORDER BY s.clock_in', [$end, $start]),
        'tasks_done' => DB::all("SELECT * FROM tasks WHERE status = 'done' AND completed_at >= ?
            AND completed_at < ? ORDER BY completed_at", [$start, $end]),
        'alerts' => DB::all('SELECT * FROM alerts WHERE created_at >= ? AND created_at < ? ORDER BY created_at', [$start, $end]),
    ];
}, roles: ['admin']);
