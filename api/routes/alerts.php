<?php

/**
 * Reports and Alerts (FR-34 to FR-38)
 * Owner: after Thursday. Planned: second half.
 *
 * Endpoints to build (SRS Section 7.3):
 *   POST   /api/v1/alerts                        Send an emergency alert or delivery notice  [All]
 *   GET    /api/v1/alerts?status=active          Active alerts (screens poll every 3 seconds)  [All]
 *   POST   /api/v1/alerts/{id}/acknowledgements  Acknowledge an alert  [All]
 *   PATCH  /api/v1/alerts/{id}                   Resolve an alert  [Sender, Admin]
 *   GET    /api/v1/reports/shift?date=&shift=    Shift report  [Admin]
 *   GET    /api/v1/dashboard                     Dashboard counts  [Admin]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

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
    $title = $req->input('title');
    $location = $req->input('location', '');
    $priority = $req->input('priority');
    if (!is_string($title) || $title === '' || mb_strlen($title) > 255) {
        throw ApiError::validation(['title' => 'Enter an alert of up to 255 characters.']);
    }
    if (!is_string($location) || mb_strlen($location) > 40) {
        throw ApiError::validation(['location' => 'Use up to 40 characters.']);
    }
    if (!is_string($priority) || !in_array(strtolower($priority), ['emergency', 'delivery', 'notice'], true)) {
        throw ApiError::validation(['priority' => 'Choose an alert type.']);
    }
    $id = DB::insert(
        'INSERT INTO alerts (sent_by, alert_type, room, message) VALUES (?, ?, ?, ?)',
        [$req->user['id'], strtolower($priority), $location === '' ? null : $location, $title]
    );
    Response::created(['id' => $id]);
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
        DB::run(
            'INSERT INTO alert_acknowledgements (alert_id, user_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE acknowledged_at = acknowledged_at',
            [$id, $userId]
        );
        return ['id' => $id];
    });
});

