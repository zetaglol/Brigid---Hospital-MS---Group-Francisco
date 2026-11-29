CREATE DATABASE brigid_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE brigid_db;

CREATE TABLE IF NOT EXISTS record_sequences (
  prefix VARCHAR(3) NOT NULL,
  sequence_year SMALLINT UNSIGNED NOT NULL,
  last_number INT UNSIGNED NOT NULL,
  PRIMARY KEY (prefix, sequence_year)
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 0;

-- 01. users  (Accounts)
CREATE TABLE users (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','front_desk','doctor','general_staff','pharmacist','cashier') NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

-- 02. departments  (Doctors, Staff)
CREATE TABLE departments (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_departments_name (name)
) ENGINE=InnoDB;

-- 03. patients  (Patients)
CREATE TABLE patients (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  patient_no VARCHAR(15) NOT NULL,
  first_name VARCHAR(60) NOT NULL,
  last_name VARCHAR(60) NOT NULL,
  birthdate DATE NOT NULL,
  sex ENUM('female','male','other') NOT NULL,
  contact_no VARCHAR(20) NULL DEFAULT NULL,
  email VARCHAR(120) NULL DEFAULT NULL,
  address VARCHAR(255) NULL DEFAULT NULL,
  allergies TEXT NULL DEFAULT NULL,
  is_archived TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_patients_patient_no (patient_no),
  KEY ix_patients_last_name_first_name (last_name, first_name),
  CONSTRAINT fk_patients_created_by 
  FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 04. doctors  (Doctors)
CREATE TABLE doctors (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NULL DEFAULT NULL,
  license_no VARCHAR(30) NOT NULL,
  specialty VARCHAR(80) NOT NULL,
  consultation_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  duty_status ENUM('on_duty','on_leave','off') NOT NULL DEFAULT 'off',
  google_calendar_id VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_doctors_user_id (user_id),
  UNIQUE KEY uq_doctors_license_no (license_no),
  CONSTRAINT fk_doctors_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_doctors_department_id FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 05. doctor_schedules  (Doctors)
CREATE TABLE doctor_schedules (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  doctor_id INT UNSIGNED NOT NULL,
  day_of_week TINYINT UNSIGNED NOT NULL COMMENT '0 = Sunday, 6 = Saturday',
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  slot_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_doctor_schedules_doctor_id_day_of_week_start_time (doctor_id, day_of_week, start_time),
  CONSTRAINT fk_doctor_schedules_doctor_id FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 06. appointments  (Appointments)
CREATE TABLE appointments (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  appointment_no VARCHAR(20) NOT NULL,
  patient_id INT UNSIGNED NOT NULL,
  doctor_id INT UNSIGNED NOT NULL,
  booked_by INT UNSIGNED NOT NULL,
  start_at DATETIME NOT NULL,
  end_at DATETIME NOT NULL,
  status ENUM('booked','checked_in','completed','cancelled','no_show') NOT NULL DEFAULT 'booked',
  cancel_reason VARCHAR(255) NULL DEFAULT NULL,
  google_event_id VARCHAR(255) NULL DEFAULT NULL,
  calendar_sync ENUM('synced','pending','failed') NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_appointments_appointment_no (appointment_no),
  KEY ix_appointments_doctor_id_start_at (doctor_id, start_at),
  CONSTRAINT fk_appointments_patient_id FOREIGN KEY (patient_id) REFERENCES patients (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_appointments_doctor_id FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_appointments_booked_by FOREIGN KEY (booked_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 07. visits  (Doctors, Patients)
CREATE TABLE visits (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  appointment_id INT UNSIGNED NOT NULL,
  patient_id INT UNSIGNED NOT NULL,
  doctor_id INT UNSIGNED NOT NULL,
  started_at DATETIME NOT NULL,
  closed_at DATETIME NULL DEFAULT NULL,
  diagnosis TEXT NULL DEFAULT NULL,
  notes TEXT NULL DEFAULT NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_visits_appointment_id (appointment_id),
  CONSTRAINT fk_visits_appointment_id FOREIGN KEY (appointment_id) REFERENCES appointments (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_visits_patient_id FOREIGN KEY (patient_id) REFERENCES patients (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_visits_doctor_id FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 08. prescriptions  (Doctors, Pharmacy)
CREATE TABLE prescriptions (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  visit_id INT UNSIGNED NOT NULL,
  doctor_id INT UNSIGNED NOT NULL,
  status ENUM('pending','dispensed','cancelled') NOT NULL DEFAULT 'pending',
  dispensed_by INT UNSIGNED NULL DEFAULT NULL,
  dispensed_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_prescriptions_visit_id FOREIGN KEY (visit_id) REFERENCES visits (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_prescriptions_doctor_id FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_prescriptions_dispensed_by FOREIGN KEY (dispensed_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 09. medicines  (Pharmacy)
CREATE TABLE medicines (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  dosage_form VARCHAR(40) NOT NULL,
  strength VARCHAR(40) NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  reorder_level INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_medicines_name_dosage_form_strength (name, dosage_form, strength)
) ENGINE=InnoDB;

-- 10. prescription_items  (Pharmacy)
CREATE TABLE prescription_items (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  prescription_id INT UNSIGNED NOT NULL,
  medicine_id INT UNSIGNED NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  instructions VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_prescription_items_prescription_id FOREIGN KEY (prescription_id) REFERENCES prescriptions (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_prescription_items_medicine_id FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 11. medicine_batches  (Pharmacy)
CREATE TABLE medicine_batches (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  medicine_id INT UNSIGNED NOT NULL,
  batch_no VARCHAR(40) NOT NULL,
  qty_on_hand INT UNSIGNED NOT NULL DEFAULT 0,
  expiry_date DATE NOT NULL,
  received_at DATE NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_medicine_batches_medicine_id_batch_no (medicine_id, batch_no),
  KEY ix_medicine_batches_medicine_id_expiry_date (medicine_id, expiry_date),
  CONSTRAINT fk_medicine_batches_medicine_id FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 12. stock_movements  (Pharmacy)
CREATE TABLE stock_movements (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  batch_id INT UNSIGNED NOT NULL,
  prescription_id INT UNSIGNED NULL DEFAULT NULL,
  user_id INT UNSIGNED NOT NULL,
  change_qty INT NOT NULL,
  reason ENUM('delivery','dispense','correction','expired') NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_stock_movements_batch_id FOREIGN KEY (batch_id) REFERENCES medicine_batches (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_stock_movements_prescription_id FOREIGN KEY (prescription_id) REFERENCES prescriptions (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_stock_movements_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 13. invoices  (Billing)
CREATE TABLE invoices (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  invoice_no VARCHAR(20) NOT NULL,
  visit_id INT UNSIGNED NOT NULL,
  patient_id INT UNSIGNED NOT NULL,
  total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  status ENUM('unpaid','paid','void') NOT NULL DEFAULT 'unpaid',
  paid_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invoices_invoice_no (invoice_no),
  UNIQUE KEY uq_invoices_visit_id (visit_id),
  CONSTRAINT fk_invoices_visit_id FOREIGN KEY (visit_id) REFERENCES visits (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_invoices_patient_id FOREIGN KEY (patient_id) REFERENCES patients (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 14. invoice_items  (Billing)
CREATE TABLE invoice_items (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  invoice_id INT UNSIGNED NOT NULL,
  prescription_item_id INT UNSIGNED NULL DEFAULT NULL,
  item_type VARCHAR(30) NOT NULL,
  description VARCHAR(255) NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 1,
  unit_price DECIMAL(10,2) NOT NULL,
  line_total DECIMAL(10,2) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invoice_items_prescription_item_id (prescription_item_id),
  CONSTRAINT fk_invoice_items_invoice_id FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_invoice_items_prescription_item_id FOREIGN KEY (prescription_item_id) REFERENCES prescription_items (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 15. payments  (Billing)
CREATE TABLE payments (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  invoice_id INT UNSIGNED NOT NULL,
  received_by INT UNSIGNED NOT NULL,
  method ENUM('cash','paypal') NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  status ENUM('created','completed','failed','refunded') NOT NULL DEFAULT 'created',
  paypal_order_id VARCHAR(64) NULL DEFAULT NULL,
  capture_attempted_at DATETIME NULL DEFAULT NULL,
  paypal_capture_id VARCHAR(64) NULL DEFAULT NULL,
  payer_masked VARCHAR(60) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payments_paypal_order_id (paypal_order_id),
  CONSTRAINT fk_payments_invoice_id FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_payments_received_by FOREIGN KEY (received_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 16. staff_profiles  (Staff)
CREATE TABLE staff_profiles (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NULL DEFAULT NULL,
  position ENUM('nurse','janitor','clerk') NOT NULL,
  availability ENUM('on_duty','on_break','on_leave','off') NOT NULL DEFAULT 'off',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_staff_profiles_user_id (user_id),
  CONSTRAINT fk_staff_profiles_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_staff_profiles_department_id FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 17. shifts  (Staff)
CREATE TABLE shifts (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  staff_profile_id INT UNSIGNED NOT NULL,
  clock_in DATETIME NOT NULL,
  clock_out DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_shifts_staff_profile_id FOREIGN KEY (staff_profile_id) REFERENCES staff_profiles (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 18. tasks  (Staff)
CREATE TABLE tasks (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  assigned_to INT UNSIGNED NOT NULL,
  assigned_by INT UNSIGNED NOT NULL,
  title VARCHAR(120) NOT NULL,
  location VARCHAR(80) NULL DEFAULT NULL,
  due_at DATETIME NULL DEFAULT NULL,
  status ENUM('pending','in_progress','done') NOT NULL DEFAULT 'pending',
  completed_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_tasks_assigned_to FOREIGN KEY (assigned_to) REFERENCES staff_profiles (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_tasks_assigned_by FOREIGN KEY (assigned_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 19. alerts  (Reports & Alerts)
CREATE TABLE alerts (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  sent_by INT UNSIGNED NOT NULL,
  patient_id INT UNSIGNED NULL DEFAULT NULL,
  alert_type ENUM('emergency','delivery','notice') NOT NULL,
  code VARCHAR(30) NULL DEFAULT NULL,
  room VARCHAR(40) NULL DEFAULT NULL,
  message VARCHAR(255) NULL DEFAULT NULL,
  status ENUM('active','resolved') NOT NULL DEFAULT 'active',
  resolved_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_alerts_status_created_at (status, created_at),
  CONSTRAINT fk_alerts_sent_by FOREIGN KEY (sent_by) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_alerts_patient_id FOREIGN KEY (patient_id) REFERENCES patients (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 20. alert_targets  (Reports & Alerts)
CREATE TABLE alert_targets (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  alert_id INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_alert_targets_alert_id_department_id (alert_id, department_id),
  CONSTRAINT fk_alert_targets_alert_id FOREIGN KEY (alert_id) REFERENCES alerts (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_alert_targets_department_id FOREIGN KEY (department_id) REFERENCES departments (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 21. alert_acknowledgements  (Reports & Alerts)
CREATE TABLE alert_acknowledgements (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  alert_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  acknowledged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_alert_acknowledgements_alert_id_user_id (alert_id, user_id),
  CONSTRAINT fk_alert_acknowledgements_alert_id FOREIGN KEY (alert_id) REFERENCES alerts (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_alert_acknowledgements_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 22. api_logs  (Integrations)
CREATE TABLE api_logs (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  provider ENUM('google_calendar','paypal') NOT NULL,
  action VARCHAR(60) NOT NULL,
  reference_id VARCHAR(64) NULL DEFAULT NULL,
  http_status SMALLINT UNSIGNED NULL DEFAULT NULL,
  success TINYINT(1) NOT NULL,
  error_message VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_api_logs_provider_created_at (provider, created_at)
) ENGINE=InnoDB;

-- 23. rate_limits  (Security)
CREATE TABLE rate_limits (
  id INT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  bucket ENUM('general','payment') NOT NULL DEFAULT 'general',
  window_start DATETIME NOT NULL,
  request_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rate_limits_user_id_bucket_window_start (user_id, bucket, window_start),
  CONSTRAINT fk_rate_limits_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;

-- SAMPLE DATA (fake, for testing only)
-- password_hash is a placeholder
-- echo password_hash('your-test-password', PASSWORD_BCRYPT);

INSERT INTO departments (name) VALUES
  ('General Medicine'), 
  ('Pediatrics'), 
  ('Pharmacy'), 
  ('Nursing');

INSERT INTO users (full_name, email, password_hash, role) VALUES
  ('Jed Sanchez', 'jed@gmail.com', 'REPLACE_WITH_PASSWORD_HASH', 'admin'),
  ('Shanley Lim', 'shanley@gmail.com','REPLACE_WITH_PASSWORD_HASH', 'front_desk'),
  ('Ronel Reyes', 'reyes@gmail.com', 'REPLACE_WITH_PASSWORD_HASH', 'doctor'),
  ('Ezekiel Francisco', 'ezekiel@gmail.com', 'REPLACE_WITH_PASSWORD_HASH', 'general_staff'),
  ('Vincent David', 'vincent@gmail.com', 'REPLACE_WITH_PASSWORD_HASH', 'pharmacist'),
  ('Sebastian Jiro', 'jiro@gmail.com', 'REPLACE_WITH_PASSWORD_HASH', 'cashier');

INSERT INTO doctors (user_id, department_id, license_no, specialty, consultation_fee, duty_status, google_calendar_id) VALUES
  (3, 1, 'PRC-0001234', 'General Medicine', 500.00, 'on_duty', NULL);

INSERT INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes) VALUES
  (1, 1, '08:00:00', '12:00:00', 30),
  (1, 3, '08:00:00', '12:00:00', 30),
  (1, 5, '13:00:00', '17:00:00', 30);

INSERT INTO staff_profiles (user_id, department_id, position, availability) VALUES
  (4, 4, 'nurse', 'on_duty');

INSERT INTO shifts (staff_profile_id, clock_in) VALUES (1, '2026-11-25 07:00:00');

INSERT INTO tasks (assigned_to, assigned_by, title, location, due_at, status) VALUES
  (1, 1, 'Restock gloves', 'Ward 2', '2026-11-25 10:00:00', 'pending');

INSERT INTO patients (patient_no, first_name, last_name, birthdate, sex, contact_no, email, address, allergies, created_by) VALUES
  ('P-2026-00001', 'Abby',  'Almadin', '1990-04-12', 'female', '09170000001', 'abby@example.test', 'Biñan, Laguna', 'Penicillin', 2),
  ('P-2026-00002', 'Lourd',   'Cruz',   '1985-09-30', 'male',   '09170000002', NULL, 'Santa Rosa, Laguna', NULL, 2);

INSERT INTO appointments (appointment_no, patient_id, doctor_id, booked_by, start_at, end_at, status, google_event_id, calendar_sync) VALUES
  ('A-2026-00001', 1, 1, 2, '2026-11-25 09:00:00', '2026-11-25 09:30:00', 'checked_in', 'sample_event_id', 'synced'),
  ('A-2026-00002', 2, 1, 2, '2026-11-27 13:00:00', '2026-11-27 13:30:00', 'booked', NULL, 'pending');

INSERT INTO visits (appointment_id, patient_id, doctor_id, started_at, status) VALUES
  (1, 1, 1, '2026-11-25 09:05:00', 'open');

INSERT INTO medicines (name, dosage_form, strength, unit_price, reorder_level) VALUES
  ('Paracetamol', 'Tablet', '500 mg', 3.00, 100),
  ('Amoxicillin', 'Capsule', '500 mg', 8.50, 50);

INSERT INTO medicine_batches (medicine_id, batch_no, qty_on_hand, expiry_date, received_at) VALUES
  (1, 'PCM-2026-A', 200, '2027-06-30', '2026-10-15'),
  (1, 'PCM-2026-B', 300, '2028-01-31', '2026-11-10'),
  (2, 'AMX-2026-A',  40, '2027-03-31', '2026-10-15');

INSERT INTO stock_movements (batch_id, user_id, change_qty, reason) VALUES
  (1, 5, 200, 'delivery'), 
  (2, 5, 300, 'delivery'), 
  (3, 5, 40, 'delivery');

INSERT INTO prescriptions (visit_id, doctor_id, status) VALUES 
  (1, 1, 'pending');

INSERT INTO prescription_items (prescription_id, medicine_id, quantity, instructions) VALUES
  (1, 1, 10, 'One tablet every 6 hours as needed for fever');

INSERT INTO invoices (invoice_no, visit_id, patient_id, total_amount, status) VALUES
  ('INV-2026-00001', 1, 1, 500.00, 'unpaid');
  
INSERT INTO invoice_items (invoice_id, item_type, description, quantity, unit_price, line_total) VALUES
  (1, 'consultation', 'Consultation fee - Dr. Reyes', 1, 500.00, 500.00);

INSERT INTO alerts (sent_by, alert_type, code, room, message, status) VALUES
  (4, 'emergency', 'Code Blue', 'Room 204', 'Test alert', 'active');
  
INSERT INTO alert_targets (alert_id, department_id) VALUES 
  (1, 1), 
  (1, 4);
  
INSERT INTO alert_acknowledgements (alert_id, user_id) VALUES 
  (1, 3);

INSERT INTO api_logs (provider, action, reference_id, http_status, success, error_message) VALUES
  ('google_calendar', 'create_event', 'A-2026-00001', 200, 1, NULL),
  ('paypal', 'create_order', 'INV-2026-00001', 503, 0, 'PayPal unavailable');

INSERT INTO rate_limits (user_id, bucket, window_start, request_count) VALUES
  (6, 'general', '2026-11-25 09:00:00', 14);

INSERT INTO record_sequences (prefix, sequence_year, last_number) VALUES ('P', 2026, 2), ('A', 2026, 2), ('INV', 2026, 1);
