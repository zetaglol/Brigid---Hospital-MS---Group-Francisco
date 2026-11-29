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

