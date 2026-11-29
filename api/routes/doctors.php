<?php

/**
 * Doctors and departments (FR-13 to FR-17)
 * Owner: Ronel. Planned: Wed, Dec 2.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/departments                        List departments  [All]
 *   GET    /api/v1/doctors?department_id=             List doctors, filter by department and duty  [All]
 *   POST   /api/v1/doctors                            Add a doctor  [Admin]
 *   PATCH  /api/v1/doctors/{id}                       Edit a doctor, assign department  [Admin]
 *   PUT    /api/v1/doctors/{id}/schedule              Set weekly schedule  [Admin]
 *   PATCH  /api/v1/doctors/{id}/duty-status           Set duty status  [Admin, Doctor (self)]
 *   GET    /api/v1/reports/doctor-workload?from=&to=  Patients per doctor (FR-17, after Thursday)  [Admin]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

