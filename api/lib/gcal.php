<?php

// Calendar calls share a ten-second deadline and never log request bodies or credentials.
function googleCalendarHttp($method, $url, $headers, $body, $deadline)
{
    $remaining = (int) (($deadline - microtime(true)) * 1000);
    if ($remaining < 1 || !function_exists('curl_init')) {
        return [0, null];
    }
    try {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $remaining,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        return [$status, json_decode((string) $response, true)];
    } catch (ErrorException $error) {
        return [0, null];
    }
}

function googleCalendarAccessToken($deadline, $reference)
{
    static $token = null;
    if ($token !== null) {
        return $token;
    }

    if (!Env::has('GOOGLE_CLIENT_ID') || !Env::has('GOOGLE_CLIENT_SECRET') || !Env::has('GOOGLE_REFRESH_TOKEN')) {
        return null;
    }
    [$status, $response] = googleCalendarHttp('POST', 'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'client_id' => Env::get('GOOGLE_CLIENT_ID'),
            'client_secret' => Env::get('GOOGLE_CLIENT_SECRET'),
            'refresh_token' => Env::get('GOOGLE_REFRESH_TOKEN'),
            'grant_type' => 'refresh_token',
        ]), $deadline);

    $success = $status === 200 && !empty($response['access_token']);
    logApiCall('google_calendar', 'get_token', $reference, $status, $success,
        $success ? null : 'Google OAuth request failed.');
    if ($success) {
        $token = $response['access_token'];
    }
    return $token;
}

function googleCalendarEventRequest($method, $path, $token, $event, $deadline, $reference)
{
    [$status, $response] = googleCalendarHttp($method,
        'https://www.googleapis.com/calendar/v3' . $path . '?sendUpdates=all',
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        $event === null ? null : json_encode($event, JSON_THROW_ON_ERROR), $deadline);
    $success = $method === 'DELETE'
        ? in_array($status, [204, 404, 410], true)
        : $status >= 200 && $status < 300 && !empty($response['id']);

    $actions = ['POST' => 'create_event', 'PATCH' => 'move_event', 'DELETE' => 'delete_event'];
    logApiCall('google_calendar', $actions[$method], $reference, $status, $success,
        $success ? null : 'Google Calendar request failed.');
    return [$status, $response, $success];
}

function syncAppointmentCalendar($id, $deadline)
{
    return DB::transaction(function () use ($id, $deadline) {
        // Read the latest saved state under the appointment lock so a retry cannot race a cancellation.
        $appointment = DB::one('SELECT * FROM appointments WHERE id = ? FOR UPDATE', [$id]);
        if (!$appointment) {
            throw ApiError::notFound('Appointment not found.');
        }
        if ($appointment['calendar_sync'] === 'synced') {
            return ['calendar_sync' => 'synced'];
        }
        if ($appointment['calendar_sync'] === 'failed') {
            DB::run("UPDATE appointments SET calendar_sync = 'pending' WHERE id = ?", [$id]);
        }

        $details = DB::one('SELECT d.google_calendar_id, u.full_name, p.email FROM doctors d
            JOIN users u ON u.id = d.user_id JOIN patients p ON p.id = ? WHERE d.id = ?',
            [$appointment['patient_id'], $appointment['doctor_id']]);
        $pending = ['calendar_sync' => 'pending'];
        $calendarId = $details['google_calendar_id'] ?? null;
        if (!$calendarId || microtime(true) >= $deadline) {
            return $pending;
        }

        $reference = $appointment['appointment_no'];
        $token = googleCalendarAccessToken($deadline, $reference);
        if ($token === null) {
            return $pending;
        }

        // A stable event ID lets a retry find a creation Google accepted before a timeout.
        $newEventId = hash('sha256', implode(':', [
            Env::get('DB_NAME', 'brigid_db'), $appointment['created_at'], $reference, $id,
        ]));
        $eventId = $appointment['google_event_id'] ?: $newEventId;
        $collection = '/calendars/' . rawurlencode($calendarId) . '/events';
        $eventPath = $collection . '/' . rawurlencode($eventId);

        if ($appointment['status'] === 'cancelled') {
            [, , $deleted] = googleCalendarEventRequest('DELETE', $eventPath, $token, null, $deadline, $reference);
            if (!$deleted) {
                return $pending;
            }
            DB::run("UPDATE appointments SET google_event_id = NULL, calendar_sync = 'synced' WHERE id = ?", [$id]);
            return ['calendar_sync' => 'synced'];
        }

        $zone = new DateTimeZone('Asia/Manila');
        $event = [
            'summary' => 'BRIGID ' . $reference . ', ' . $details['full_name'],
            'start' => ['dateTime' => (new DateTimeImmutable($appointment['start_at'], $zone))->format(DATE_RFC3339),
                'timeZone' => $zone->getName()],
            'end' => ['dateTime' => (new DateTimeImmutable($appointment['end_at'], $zone))->format(DATE_RFC3339),
                'timeZone' => $zone->getName()],
            'attendees' => [],
        ];
        if (filter_var($details['email'], FILTER_VALIDATE_EMAIL)) {
            $event['attendees'] = [['email' => $details['email']]];
        }

        $status = 404;
        $success = false;
        if ($appointment['google_event_id']) {
            [$status, $response, $success] = googleCalendarEventRequest('PATCH', $eventPath, $token,
                $event, $deadline, $reference);
        }
        if (!$success && in_array($status, [404, 410], true)) {
            [$status, $response, $success] = googleCalendarEventRequest('POST', $collection, $token,
                $event + ['id' => $newEventId], $deadline, $reference);
            if ($status === 409) {
                [, $response, $success] = googleCalendarEventRequest('PATCH',
                    $collection . '/' . $newEventId, $token, $event, $deadline, $reference);
            }
        }
        if (!$success) {
            return $pending;
        }

        DB::run("UPDATE appointments SET google_event_id = ?, calendar_sync = 'synced' WHERE id = ?",
            [$response['id'], $id]);
        return ['calendar_sync' => 'synced', 'calendar_link' => $response['htmlLink'] ?? null];
    });
}
