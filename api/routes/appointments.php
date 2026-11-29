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

