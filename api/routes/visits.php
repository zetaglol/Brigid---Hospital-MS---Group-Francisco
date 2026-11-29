<?php

/**
 * Visits and consultation (FR-18, FR-29)
 * Owner: Ronel (check-in, Thu); FR-18 after Thursday. Planned: Thu, Dec 3.
 *
 * Endpoints to build (SRS Section 7.3):
 *   POST   /api/v1/visits                     Start a visit at check-in; opens its invoice with the consultation fee  [Front Desk]
 *   PATCH  /api/v1/visits/{id}                Record diagnosis, close visit  [Doctor]
 *   POST   /api/v1/visits/{id}/prescriptions  Write a prescription  [Doctor]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

