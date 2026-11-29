<?php

/**
 * Pharmacy (FR-24 to FR-28)
 * Owner: after Thursday. Planned: second half.
 *
 * Endpoints to build (SRS Section 7.3):
 *   GET    /api/v1/medicines?low_stock=1                List medicines, low-stock filter  [Pharmacist, Doctor]
 *   POST   /api/v1/medicines                            Add a medicine  [Pharmacist]
 *   PATCH  /api/v1/medicines/{id}                       Edit a medicine  [Pharmacist]
 *   POST   /api/v1/medicines/{id}/stock-movements       Record a delivery batch or correction  [Pharmacist]
 *   GET    /api/v1/medicine-batches?expiring_within=30  Batches expiring soon  [Pharmacist]
 *   GET    /api/v1/prescriptions?status=pending         Prescriptions to dispense  [Pharmacist]
 *   PATCH  /api/v1/prescriptions/{id}/status            Dispense; adds medicine lines to the invoice  [Pharmacist]
 *
 * How to add one: check README.md (Writing an endpoint)
 * Roles in code: admin, front_desk, doctor, general_staff, pharmacist, cashier.
 */

