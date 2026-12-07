-- =====================================================================
--  UniPrint Services — database schema (MySQL 8 / MariaDB 10.4+)
--  One database: `uniprint`. Run this file first, then seed.sql.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS request_log, email_log, email_queue, qr_cache, notifications, feedback_tickets,
  sales_ledger, stock_movements, inventory_items, job_events, print_jobs, files,
  pricing_rules, settings, login_attempts, auth_sessions, idempotency_keys,
  audit_log, audit_chain_head, live_events, users, stations;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
--  Print stations (campus print shops / kiosks)
-- ---------------------------------------------------------------------
CREATE TABLE stations (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(20)  NOT NULL UNIQUE,
  name            VARCHAR(80)  NOT NULL,
  location        VARCHAR(120) NOT NULL,
  status          ENUM('open','closed','out_of_paper','maintenance') NOT NULL DEFAULT 'open',
  status_note     VARCHAR(160) NULL,
  color_capable   TINYINT(1)   NOT NULL DEFAULT 1,
  pages_per_minute SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  opens_at        TIME NOT NULL DEFAULT '07:30:00',
  closes_at       TIME NOT NULL DEFAULT '19:00:00',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Users: students, station staff, administrators
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role            ENUM('student','staff','admin') NOT NULL DEFAULT 'student',
  name            VARCHAR(100) NOT NULL,
  email           VARCHAR(160) NOT NULL UNIQUE,
  password_hash   VARCHAR(255) NULL,              -- NULL for Google-only accounts
  google_sub      VARCHAR(64)  NULL UNIQUE,
  student_no      VARCHAR(20)  NULL,
  department      VARCHAR(60)  NULL,
  station_id      INT UNSIGNED NULL,              -- staff only: the station they run
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at   DATETIME NULL,
  CONSTRAINT fk_users_station FOREIGN KEY (station_id) REFERENCES stations(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Failed sign-in attempts (5 failures in 10 minutes = temporary lockout)
CREATE TABLE login_attempts (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  identifier      VARCHAR(160) NOT NULL,
  ip              VARCHAR(45)  NOT NULL,
  attempted_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_attempts (identifier, ip, attempted_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Pricing & settings (editable by admin)
-- ---------------------------------------------------------------------
CREATE TABLE pricing_rules (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  paper_size      ENUM('A4','Letter','Legal') NOT NULL,
  color           ENUM('bw','color') NOT NULL,
  price_per_side  DECIMAL(8,2) NOT NULL,
  UNIQUE KEY uq_rule (paper_size, color)
) ENGINE=InnoDB;

CREATE TABLE settings (
  `key`           VARCHAR(60) PRIMARY KEY,
  `value`         VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Uploaded files (deleted automatically 24h after pickup)
-- ---------------------------------------------------------------------
CREATE TABLE files (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  original_name   VARCHAR(200) NOT NULL,
  stored_name     VARCHAR(80)  NOT NULL,
  mime            VARCHAR(60)  NOT NULL,
  size_bytes      INT UNSIGNED NOT NULL,
  page_count      SMALLINT UNSIGNED NOT NULL,
  page_count_source ENUM('server','client') NOT NULL DEFAULT 'server',
  sha256          CHAR(64) NOT NULL,
  uploaded_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at      DATETIME NULL,
  CONSTRAINT fk_files_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Print jobs — the heart of the system
--  Status flow:
--    cash : queued -> printing -> ready -> claimed (paid on claim)
--    gcash: pending_payment -> queued -> printing -> ready -> claimed
--    side exits: cancelled, unclaimed
-- ---------------------------------------------------------------------
CREATE TABLE print_jobs (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ref             VARCHAR(12)  NOT NULL UNIQUE,            -- e.g. UP-7F3K2Q
  user_id         INT UNSIGNED NOT NULL,
  station_id      INT UNSIGNED NOT NULL,
  file_id         INT UNSIGNED NOT NULL,
  title           VARCHAR(200) NOT NULL,
  page_range      VARCHAR(100) NULL,                      -- NULL = all pages
  pages_selected  SMALLINT UNSIGNED NOT NULL,
  color_pages     SMALLINT UNSIGNED NOT NULL DEFAULT 0,   -- after color mode applied
  bw_pages        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  detected_color_pages TEXT NULL,                         -- ColorSense result (JSON list)
  copies          SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  paper_size      ENUM('A4','Letter','Legal') NOT NULL DEFAULT 'A4',
  color_mode      ENUM('bw','color','auto') NOT NULL DEFAULT 'bw',
  duplex          TINYINT(1) NOT NULL DEFAULT 0,
  binding         ENUM('none','staple','spiral') NOT NULL DEFAULT 'none',
  rush            TINYINT(1) NOT NULL DEFAULT 0,
  total_sides     INT UNSIGNED NOT NULL,                  -- printed sides incl. copies
  total_sheets    INT UNSIGNED NOT NULL,                  -- physical sheets incl. copies
  amount          DECIMAL(10,2) NOT NULL,
  price_breakdown TEXT NOT NULL,                          -- JSON lines shown on receipt
  payment_method  ENUM('cash','gcash') NOT NULL DEFAULT 'cash',
  payment_status  ENUM('unpaid','paid','refund_due','refunded') NOT NULL DEFAULT 'unpaid',
  payment_ref     VARCHAR(80) NULL,                       -- simulated GCash checkout ref (SIM-...)
  payment_txn_id  VARCHAR(80) NULL,                       -- simulated GCash payment id (SIMPAY-...)
  status          ENUM('pending_payment','queued','printing','ready','claimed','cancelled','unclaimed') NOT NULL,
  notes           VARCHAR(300) NULL,
  cancel_reason   VARCHAR(200) NULL,
  pickup_pin      CHAR(4)  NOT NULL,
  pickup_token    CHAR(16) NOT NULL,                      -- secret inside the QR code
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  queued_at       DATETIME NULL,
  paid_at         DATETIME NULL,
  printing_at     DATETIME NULL,
  ready_at        DATETIME NULL,
  claimed_at      DATETIME NULL,
  cancelled_at    DATETIME NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_jobs_station_status (station_id, status, queued_at),
  INDEX idx_jobs_user (user_id, created_at),
  CONSTRAINT fk_jobs_user    FOREIGN KEY (user_id)    REFERENCES users(id),
  CONSTRAINT fk_jobs_station FOREIGN KEY (station_id) REFERENCES stations(id),
  CONSTRAINT fk_jobs_file    FOREIGN KEY (file_id)    REFERENCES files(id)
) ENGINE=InnoDB;

-- Timeline of every status change (shown on the tracker page)
CREATE TABLE job_events (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id          INT UNSIGNED NOT NULL,
  status          VARCHAR(30) NOT NULL,
  note            VARCHAR(200) NULL,
  actor_user_id   INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_events_job (job_id),
  CONSTRAINT fk_events_job FOREIGN KEY (job_id) REFERENCES print_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  ERP module: consumables inventory, stock movements, sales ledger
-- ---------------------------------------------------------------------
CREATE TABLE inventory_items (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  station_id      INT UNSIGNED NOT NULL,
  sku             VARCHAR(40) NOT NULL,
  name            VARCHAR(80) NOT NULL,
  kind            ENUM('paper','toner') NOT NULL,
  paper_size      ENUM('A4','Letter','Legal') NULL,       -- for paper
  toner_color     ENUM('bw','color') NULL,                -- for toner
  unit            VARCHAR(20) NOT NULL,                   -- 'sheets' or 'pages'
  quantity        INT NOT NULL DEFAULT 0,
  reorder_level   INT NOT NULL DEFAULT 0,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_station_sku (station_id, sku),
  CONSTRAINT fk_inv_station FOREIGN KEY (station_id) REFERENCES stations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE stock_movements (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  item_id         INT UNSIGNED NOT NULL,
  change_qty      INT NOT NULL,                           -- negative = used, positive = restock
  reason          ENUM('job','restock','adjustment','job_reversal') NOT NULL,
  job_id          INT UNSIGNED NULL,
  actor_user_id   INT UNSIGNED NULL,
  note            VARCHAR(160) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_moves_item (item_id, created_at),
  CONSTRAINT fk_moves_item FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE sales_ledger (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id          INT UNSIGNED NOT NULL,
  station_id      INT UNSIGNED NOT NULL,
  entry_type      ENUM('sale','refund') NOT NULL DEFAULT 'sale',
  amount          DECIMAL(10,2) NOT NULL,                 -- refunds are negative
  method          ENUM('cash','gcash') NOT NULL,
  color_mode      ENUM('bw','color','auto') NOT NULL,
  sides           INT UNSIGNED NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ledger_date (created_at),
  CONSTRAINT fk_ledger_job FOREIGN KEY (job_id) REFERENCES print_jobs(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  CRM module: feedback tickets (customers = student accounts)
-- ---------------------------------------------------------------------
CREATE TABLE feedback_tickets (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  job_id          INT UNSIGNED NULL,
  subject         VARCHAR(120) NOT NULL,
  message         TEXT NOT NULL,
  rating          TINYINT UNSIGNED NULL,                  -- 1..5
  status          ENUM('open','replied','closed') NOT NULL DEFAULT 'open',
  admin_reply     TEXT NULL,
  replied_by      INT UNSIGNED NULL,
  replied_at      DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_tickets_job  FOREIGN KEY (job_id)  REFERENCES print_jobs(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
--  Support tables
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  title           VARCHAR(120) NOT NULL,
  body            VARCHAR(300) NOT NULL,
  link            VARCHAR(200) NULL,
  read_at         DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notif_user (user_id, read_at),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE email_log (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email        VARCHAR(160) NOT NULL,
  subject         VARCHAR(200) NOT NULL,
  template        VARCHAR(40)  NOT NULL,
  status          ENUM('sent','failed','skipped') NOT NULL,
  provider_message_id VARCHAR(120) NULL,
  error           VARCHAR(300) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Outbox for emails: rows are written in the same transaction as the change that
-- caused them, then a worker sends them with retries (see Services/EmailQueue.php).
CREATE TABLE email_queue (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NULL,
  to_email        VARCHAR(160) NOT NULL,
  to_name         VARCHAR(100) NOT NULL,
  subject         VARCHAR(200) NOT NULL,
  html            MEDIUMTEXT NOT NULL,
  template        VARCHAR(40)  NOT NULL,
  status          ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
  attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts    TINYINT UNSIGNED NOT NULL DEFAULT 5,
  next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  claim_token     CHAR(16) NULL,                          -- set by the worker that is sending it
  claimed_at      DATETIME NULL,
  last_error      VARCHAR(300) NULL,
  sent_at         DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_queue_due (status, next_attempt_at),
  INDEX idx_queue_claim (claim_token)
) ENGINE=InnoDB;

-- Login sessions behind the httpOnly refresh cookie. Only a SHA-256 of the refresh
-- token is stored. prev_token_hash catches a stolen, already-rotated token being reused.
CREATE TABLE auth_sessions (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  token_hash      CHAR(64) NOT NULL,
  prev_token_hash CHAR(64) NULL,
  rotated_at      DATETIME NULL,
  user_agent      VARCHAR(200) NULL,
  ip              VARCHAR(45) NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at      DATETIME NOT NULL,
  revoked_at      DATETIME NULL,
  revoke_reason   VARCHAR(40) NULL,
  INDEX idx_sessions_token (token_hash),
  INDEX idx_sessions_prev (prev_token_hash),
  INDEX idx_sessions_user (user_id),
  CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Idempotency-Key header: the first response is saved and replayed for retries.
CREATE TABLE idempotency_keys (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  idem_key        VARCHAR(80) NOT NULL,
  method          VARCHAR(8)  NOT NULL,
  path            VARCHAR(200) NOT NULL,
  request_hash    CHAR(64) NOT NULL,
  state           ENUM('processing','done') NOT NULL DEFAULT 'processing',
  response_status SMALLINT UNSIGNED NULL,
  response_body   MEDIUMTEXT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_idem (user_id, idem_key),
  INDEX idx_idem_date (created_at)
) ENGINE=InnoDB;

-- Audit trail of staff/admin actions. Append-only (install.php adds triggers that block
-- UPDATE/DELETE) and hash-chained: each row's hash covers the previous row's hash,
-- so editing or deleting a row breaks the chain (see Services/Audit.php).
CREATE TABLE audit_log (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_user_id   INT UNSIGNED NULL,                      -- NULL = the system (scheduled cleanup)
  actor_role      VARCHAR(10) NOT NULL,
  action          VARCHAR(60) NOT NULL,                   -- e.g. pricing.updated, job.cancelled
  entity_type     VARCHAR(30) NOT NULL,
  entity_id       VARCHAR(40) NULL,
  summary         VARCHAR(255) NOT NULL,
  before_json     TEXT NULL,
  after_json      TEXT NULL,
  ip              VARCHAR(45) NULL,
  created_at      DATETIME NOT NULL,
  prev_hash       CHAR(64) NOT NULL,
  hash            CHAR(64) NOT NULL,
  INDEX idx_audit_action (action, created_at),
  INDEX idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB;

-- One row holding the newest audit hash. Locking it serializes audit writes.
CREATE TABLE audit_chain_head (
  id              TINYINT UNSIGNED PRIMARY KEY,
  last_hash       CHAR(64) NOT NULL
) ENGINE=InnoDB;

-- Small event log the live stream (/api/stream) reads from: job, station and user channels.
CREATE TABLE live_events (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel         VARCHAR(40) NOT NULL,                   -- job:UP-XXXXXX | station:2 | user:15
  type            VARCHAR(30) NOT NULL,
  payload         TEXT NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_live_channel (channel, id)
) ENGINE=InnoDB;

CREATE TABLE qr_cache (
  cache_key       CHAR(40) PRIMARY KEY,                   -- sha1 of the QR content
  png_base64      MEDIUMTEXT NOT NULL,
  source          ENUM('goqr','fallback') NOT NULL DEFAULT 'goqr',
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE request_log (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  method          VARCHAR(8)   NOT NULL,
  path            VARCHAR(200) NOT NULL,
  status_code     SMALLINT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NULL,
  duration_ms     INT UNSIGNED NOT NULL,
  ip              VARCHAR(45)  NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_reqlog_date (created_at)
) ENGINE=InnoDB;
