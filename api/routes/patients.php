<?php

/**
 * Patients (FR-03 to FR-07)
 * Owner: Ronel. Planned: Tue, Dec 1.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/patients?search=       Search patients  [Front Desk, Doctor, Cashier]
 *   POST   /api/v1/patients               Register a patient  [Front Desk]
 *   GET    /api/v1/patients/{id}          View one patient  [Front Desk, Doctor, Cashier]
 *   PATCH  /api/v1/patients/{id}          Update or archive a patient  [Front Desk]
 *   GET    /api/v1/patients/{id}/history  Visits, prescriptions, payments  [Front Desk, Doctor]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

