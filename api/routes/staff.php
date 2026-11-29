<?php

/**
 * Staff (FR-19 to FR-23)
 * Owner: after Thursday. Planned: second half.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/staff?date=              Duty roster  [Admin]
 *   PATCH  /api/v1/staff/{id}/availability  Set availability  [General Staff (self), Admin]
 *   POST   /api/v1/shifts                   Clock in  [General Staff]
 *   PATCH  /api/v1/shifts/{id}              Clock out  [General Staff]
 *   GET    /api/v1/tasks?assigned_to=me     List tasks  [General Staff, Admin]
 *   POST   /api/v1/tasks                    Assign a task  [Admin]
 *   PATCH  /api/v1/tasks/{id}/status        Update task status  [General Staff]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

