-- Safeharbor — MySQL schema (MySQL 8 / MariaDB 10.4+, utf8mb4, InnoDB)
-- Create the database + user first (see deploy/README.md), then:
--   mysql -u safeharbor -p safeharbor < db/schema.sql

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- --------------------------------------------------------
-- Tenants (one MSP = one tenant; every record is tenant-scoped)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS tenants (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name       VARCHAR(128) NOT NULL,
  slug       VARCHAR(64)  NOT NULL,
  plan       ENUM('suite') NOT NULL DEFAULT 'suite',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenants_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Users (techs who log in; portal users of the MSP)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  email         VARCHAR(190) NOT NULL,
  -- 8 West ID's immutable subject. The suite identifies a person by this,
  -- never by email: an address changes, `sub` does not. NULL until the
  -- account first arrives through 8 West ID.
  suite_subject VARCHAR(64) NULL DEFAULT NULL,
  password_hash VARCHAR(255) NOT NULL,
  full_name     VARCHAR(128) NOT NULL,
  initials      VARCHAR(4)   NOT NULL DEFAULT '',
  color         CHAR(7)      NOT NULL DEFAULT '#2D8CFF',
  role          ENUM('owner','admin','tech') NOT NULL DEFAULT 'tech',
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  onboarded_at  DATETIME NULL,   -- NULL = Westy still owes them the welcome tour
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_suite_subject (suite_subject),
  UNIQUE KEY uq_users_tenant_email (tenant_id, email),
  UNIQUE KEY uq_users_tenant_id (tenant_id, id),
  KEY ix_users_tenant (tenant_id),
  CONSTRAINT fk_users_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Clients (the businesses the MSP supports)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS clients (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id   INT UNSIGNED NOT NULL,
  name        VARCHAR(128) NOT NULL,
  domain      VARCHAR(190) NOT NULL DEFAULT '',
  sla_tier    ENUM('standard','premium') NOT NULL DEFAULT 'standard',
  health      ENUM('good','watch') NOT NULL DEFAULT 'good',
  notes       TEXT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_clients_tenant_id (tenant_id, id),
  KEY ix_clients_tenant (tenant_id),
  CONSTRAINT fk_clients_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Milepost customer registry bindings + immutable receipts (migration 015)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS suite_customer_sync_bindings (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id           INT UNSIGNED NOT NULL,
  customer_id         CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id           INT UNSIGNED NOT NULL,
  source_version      BIGINT UNSIGNED NOT NULL,
  display_name        VARCHAR(128) NOT NULL,
  status              ENUM('active','inactive') NOT NULL,
  last_event_id       CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  last_occurred_at    DATETIME NOT NULL,
  last_request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Migration 033: trigger-owned carrier of the current version's schema-2 admission.
  last_admission      ENUM('created','restored') CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suite_customer_sync_customer (customer_id),
  UNIQUE KEY uq_suite_customer_sync_client (tenant_id, client_id),
  UNIQUE KEY uq_suite_customer_sync_binding_scope (tenant_id, id),
  KEY ix_suite_customer_sync_tenant_status (tenant_id, status, customer_id),
  CONSTRAINT fk_suite_customer_sync_binding_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_suite_customer_sync_binding_client
    FOREIGN KEY (tenant_id, client_id) REFERENCES clients (tenant_id, id),
  CONSTRAINT ck_suite_customer_sync_customer_uuid CHECK (
    REGEXP_LIKE(customer_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
  ),
  CONSTRAINT ck_suite_customer_sync_version CHECK (source_version >= 1),
  CONSTRAINT ck_suite_customer_sync_name CHECK (
    display_name = TRIM(display_name)
    AND CHAR_LENGTH(display_name) BETWEEN 1 AND 128
    AND NOT REGEXP_LIKE(display_name, _utf8mb4'[[:cntrl:]]')
  ),
  CONSTRAINT ck_suite_customer_sync_event_uuid CHECK (
    REGEXP_LIKE(last_event_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
  ),
  CONSTRAINT ck_suite_customer_sync_request_hash CHECK (
    REGEXP_LIKE(last_request_sha256, _ascii'^[0-9a-f]{64}$')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS suite_customer_sync_events (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id      INT UNSIGNED NOT NULL,
  event_id       CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  binding_id     BIGINT UNSIGNED NOT NULL,
  customer_id    CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_id      INT UNSIGNED NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  display_name   VARCHAR(128) NOT NULL,
  status         ENUM('active','inactive') NOT NULL,
  occurred_at    DATETIME NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  received_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Migration 033: immutable schema-2 admission of this exact version.
  admission      ENUM('created','restored') CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_suite_customer_sync_event (event_id),
  UNIQUE KEY uq_suite_customer_sync_source_version (tenant_id, customer_id, source_version),
  UNIQUE KEY uq_suite_customer_sync_event_scope (tenant_id, id),
  KEY ix_suite_customer_sync_event_binding (tenant_id, binding_id, id),
  KEY ix_suite_customer_sync_event_client (tenant_id, client_id, received_at),
  CONSTRAINT fk_suite_customer_sync_event_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_suite_customer_sync_event_binding
    FOREIGN KEY (tenant_id, binding_id)
    REFERENCES suite_customer_sync_bindings (tenant_id, id),
  CONSTRAINT fk_suite_customer_sync_event_client
    FOREIGN KEY (tenant_id, client_id) REFERENCES clients (tenant_id, id),
  CONSTRAINT ck_suite_customer_sync_receipt_event_uuid CHECK (
    REGEXP_LIKE(event_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
  ),
  CONSTRAINT ck_suite_customer_sync_receipt_customer_uuid CHECK (
    REGEXP_LIKE(customer_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
  ),
  CONSTRAINT ck_suite_customer_sync_receipt_version CHECK (source_version >= 1),
  CONSTRAINT ck_suite_customer_sync_receipt_name CHECK (
    display_name = TRIM(display_name)
    AND CHAR_LENGTH(display_name) BETWEEN 1 AND 128
    AND NOT REGEXP_LIKE(display_name, _utf8mb4'[[:cntrl:]]')
  ),
  CONSTRAINT ck_suite_customer_sync_receipt_hash CHECK (
    REGEXP_LIKE(request_sha256, _ascii'^[0-9a-f]{64}$')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A DML-only deployment identity must fail before existing guards are dropped.
DROP TRIGGER IF EXISTS trg_suite_customer_sync_privilege_preflight;
CREATE TRIGGER trg_suite_customer_sync_privilege_preflight
BEFORE INSERT ON suite_customer_sync_events
FOR EACH ROW
SET @suite_customer_sync_trigger_privilege_preflight = 1;
DROP TRIGGER trg_suite_customer_sync_privilege_preflight;

DROP TRIGGER IF EXISTS trg_suite_customer_sync_binding_before_insert;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_binding_after_insert;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_binding_before_update;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_binding_after_update;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_binding_no_delete;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_event_before_insert;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_events_no_update;
DROP TRIGGER IF EXISTS trg_suite_customer_sync_events_no_delete;

DELIMITER $$
-- Migration 033 guards: the schema-2 admission carrier is propagated and position-checked.
CREATE TRIGGER trg_suite_customer_sync_binding_before_insert
BEFORE INSERT ON suite_customer_sync_bindings
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-suite-customer-sync-admission-v1';
  IF NEW.source_version <> 1 OR NEW.status <> 'active' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync bindings must begin at active version 1';
  END IF;
  IF NEW.last_admission IS NOT NULL AND NEW.last_admission <> 'created' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync admission at version 1 must be created';
  END IF;
  IF NEW.last_occurred_at > DATE_ADD(UTC_TIMESTAMP(), INTERVAL 300 SECOND) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync event time is too far in the future';
  END IF;
  SET NEW.created_at = UTC_TIMESTAMP();
  SET NEW.updated_at = NEW.created_at;
END$$

CREATE TRIGGER trg_suite_customer_sync_binding_after_insert
AFTER INSERT ON suite_customer_sync_bindings
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-suite-customer-sync-admission-v1';
  INSERT INTO suite_customer_sync_events
    (tenant_id, event_id, binding_id, customer_id, client_id,
     source_version, display_name, status, occurred_at, request_sha256,
     received_at, admission)
  VALUES
    (NEW.tenant_id, NEW.last_event_id, NEW.id, NEW.customer_id, NEW.client_id,
     NEW.source_version, NEW.display_name, NEW.status, NEW.last_occurred_at,
     NEW.last_request_sha256, NEW.updated_at, NEW.last_admission);
END$$

CREATE TRIGGER trg_suite_customer_sync_binding_before_update
BEFORE UPDATE ON suite_customer_sync_bindings
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-suite-customer-sync-admission-v1';
  IF NOT (
       NEW.id <=> OLD.id
   AND NEW.tenant_id <=> OLD.tenant_id
   AND NEW.customer_id <=> OLD.customer_id
   AND NEW.client_id <=> OLD.client_id
   AND NEW.created_at <=> OLD.created_at
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync binding identity is immutable';
  END IF;
  IF NEW.source_version <> OLD.source_version + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync source versions must be sequential';
  END IF;
  IF NEW.last_event_id = OLD.last_event_id
     OR NEW.last_request_sha256 = OLD.last_request_sha256 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync advances require a new event and request digest';
  END IF;
  IF NEW.last_occurred_at < OLD.last_occurred_at
     OR NEW.last_occurred_at > DATE_ADD(UTC_TIMESTAMP(), INTERVAL 300 SECOND) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync event times must be monotonic and not future dated';
  END IF;
  IF NEW.last_admission <=> OLD.last_admission THEN
    SET NEW.last_admission = NULL;
  END IF;
  IF NEW.last_admission IS NOT NULL
     AND NOT (NEW.last_admission = 'restored' AND OLD.status = 'inactive'
              AND NEW.status = 'active' AND NEW.source_version >= 3) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync restored admission must directly follow an inactive version';
  END IF;
  SET NEW.updated_at = UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_suite_customer_sync_binding_after_update
AFTER UPDATE ON suite_customer_sync_bindings
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-suite-customer-sync-admission-v1';
  INSERT INTO suite_customer_sync_events
    (tenant_id, event_id, binding_id, customer_id, client_id,
     source_version, display_name, status, occurred_at, request_sha256,
     received_at, admission)
  VALUES
    (NEW.tenant_id, NEW.last_event_id, NEW.id, NEW.customer_id, NEW.client_id,
     NEW.source_version, NEW.display_name, NEW.status, NEW.last_occurred_at,
     NEW.last_request_sha256, NEW.updated_at, NEW.last_admission);
END$$

CREATE TRIGGER trg_suite_customer_sync_binding_no_delete
BEFORE DELETE ON suite_customer_sync_bindings
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync bindings cannot be deleted';
END$$

CREATE TRIGGER trg_suite_customer_sync_event_before_insert
BEFORE INSERT ON suite_customer_sync_events
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-suite-customer-sync-admission-v1';
  DECLARE exact_binding INT DEFAULT 0;
  DECLARE inactive_predecessor INT DEFAULT 0;
  SELECT COUNT(*) INTO exact_binding
    FROM suite_customer_sync_bindings sync_binding
    JOIN clients sync_client
      ON sync_client.tenant_id = sync_binding.tenant_id
     AND sync_client.id = sync_binding.client_id
   WHERE sync_binding.tenant_id = NEW.tenant_id
     AND sync_binding.id = NEW.binding_id
     AND BINARY sync_binding.customer_id = BINARY NEW.customer_id
     AND sync_binding.client_id = NEW.client_id
     AND sync_binding.source_version = NEW.source_version
     AND BINARY sync_binding.display_name = BINARY NEW.display_name
     AND (
       NEW.status = 'inactive'
       OR BINARY sync_client.name = BINARY NEW.display_name
     )
     AND sync_binding.status = NEW.status
     AND BINARY sync_binding.last_event_id = BINARY NEW.event_id
     AND sync_binding.last_occurred_at = NEW.occurred_at
     AND BINARY sync_binding.last_request_sha256 = BINARY NEW.request_sha256
     AND sync_binding.last_admission <=> NEW.admission;
  IF exact_binding <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync receipt must match the exact binding and client';
  END IF;
  IF NEW.admission = 'created' AND (NEW.source_version <> 1 OR NEW.status <> 'active') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync receipt admission is not at its exact position';
  END IF;
  IF NEW.admission = 'restored' THEN
    SELECT COUNT(*) INTO inactive_predecessor
      FROM suite_customer_sync_events previous_receipt
     WHERE previous_receipt.tenant_id = NEW.tenant_id
       AND previous_receipt.binding_id = NEW.binding_id
       AND previous_receipt.source_version = NEW.source_version - 1
       AND previous_receipt.status = 'inactive';
    IF NEW.status <> 'active' OR NEW.source_version < 3 OR inactive_predecessor <> 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync receipt admission is not at its exact position';
    END IF;
  END IF;
END$$

CREATE TRIGGER trg_suite_customer_sync_events_no_update
BEFORE UPDATE ON suite_customer_sync_events
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync event receipts are immutable';
END$$

CREATE TRIGGER trg_suite_customer_sync_events_no_delete
BEFORE DELETE ON suite_customer_sync_events
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer sync event receipts are immutable';
END$$
DELIMITER ;



-- --------------------------------------------------------
-- Explicit customer-portal mapping and immutable lifecycle audit (migration 012)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS customer_portal_bindings (
  id                       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  identity_tenant_slug     VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_id                INT UNSIGNED NOT NULL,
  client_id                INT UNSIGNED NOT NULL,
  status                   ENUM('disabled','active') NOT NULL DEFAULT 'disabled',
  prepared_by_user_id      INT UNSIGNED NOT NULL,
  prepared_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_changed_by_user_id  INT UNSIGNED NOT NULL,
  status_changed_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status_reason            VARCHAR(500) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_customer_portal_identity_slug (identity_tenant_slug),
  UNIQUE KEY uq_customer_portal_client (tenant_id, client_id),
  UNIQUE KEY uq_customer_portal_binding_scope (tenant_id, client_id, id),
  KEY ix_customer_portal_prepared_by (tenant_id, prepared_by_user_id),
  KEY ix_customer_portal_changed_by (tenant_id, last_changed_by_user_id),
  CONSTRAINT ck_customer_portal_slug CHECK (
    identity_tenant_slug REGEXP '^[a-z0-9][a-z0-9-]{0,63}$'
    AND identity_tenant_slug NOT IN ('8west','internal')
  ),
  CONSTRAINT fk_customer_portal_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT fk_customer_portal_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_customer_portal_prepared_by FOREIGN KEY (tenant_id, prepared_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT fk_customer_portal_changed_by FOREIGN KEY (tenant_id, last_changed_by_user_id)
    REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_portal_binding_events (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id      INT UNSIGNED NOT NULL,
  client_id      INT UNSIGNED NOT NULL,
  binding_id     INT UNSIGNED NOT NULL,
  actor_user_id  INT UNSIGNED NOT NULL,
  event_kind     ENUM('prepared','enabled','disabled') NOT NULL,
  from_status    ENUM('disabled','active') NULL,
  to_status      ENUM('disabled','active') NOT NULL,
  reason         VARCHAR(500) NOT NULL,
  snapshot_json  JSON NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_customer_portal_events_binding (tenant_id, client_id, binding_id, id),
  KEY ix_customer_portal_events_actor (tenant_id, actor_user_id, created_at),
  CONSTRAINT fk_customer_portal_event_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT fk_customer_portal_event_binding FOREIGN KEY (tenant_id, client_id, binding_id)
    REFERENCES customer_portal_bindings (tenant_id, client_id, id),
  CONSTRAINT fk_customer_portal_event_actor FOREIGN KEY (tenant_id, actor_user_id)
    REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Prove TRIGGER privilege before replacing any lifecycle/audit guard. A
-- replay by the DML-only web identity therefore fails before a guard drops.
DROP TRIGGER IF EXISTS trg_customer_portal_privilege_preflight;
CREATE TRIGGER trg_customer_portal_privilege_preflight
BEFORE INSERT ON customer_portal_binding_events
FOR EACH ROW
SET @customer_portal_trigger_privilege_preflight = 1;
DROP TRIGGER trg_customer_portal_privilege_preflight;

DROP TRIGGER IF EXISTS trg_customer_portal_binding_before_insert;
DROP TRIGGER IF EXISTS trg_customer_portal_binding_after_insert;
DROP TRIGGER IF EXISTS trg_customer_portal_binding_before_update;
DROP TRIGGER IF EXISTS trg_customer_portal_binding_after_update;
DROP TRIGGER IF EXISTS trg_customer_portal_binding_no_delete;
DROP TRIGGER IF EXISTS trg_customer_portal_events_no_update;
DROP TRIGGER IF EXISTS trg_customer_portal_events_no_delete;

DELIMITER $$
CREATE TRIGGER trg_customer_portal_binding_before_insert
BEFORE INSERT ON customer_portal_bindings
FOR EACH ROW
BEGIN
  DECLARE actor_is_authorized INT DEFAULT 0;

  IF NEW.identity_tenant_slug NOT REGEXP '^[a-z0-9][a-z0-9-]{0,63}$'
     OR NEW.identity_tenant_slug IN ('8west','internal') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal identity tenant slug is invalid or reserved';
  END IF;
  IF NEW.status <> 'disabled' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal bindings must be prepared disabled';
  END IF;
  IF NEW.prepared_by_user_id <> NEW.last_changed_by_user_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Prepared binding actor evidence is inconsistent';
  END IF;
  SET NEW.status_reason = TRIM(NEW.status_reason);
  IF NEW.status_reason = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Prepared binding requires a reason';
  END IF;

  SELECT COUNT(*) INTO actor_is_authorized
    FROM users u
    JOIN clients c ON c.tenant_id = u.tenant_id AND c.id = NEW.client_id
   WHERE u.tenant_id = NEW.tenant_id
     AND u.id = NEW.prepared_by_user_id
     AND u.is_active = 1
     AND u.role IN ('owner','admin');
  IF actor_is_authorized <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding actor must be an active owner or admin';
  END IF;

  SET NEW.prepared_at = UTC_TIMESTAMP();
  SET NEW.status_changed_at = NEW.prepared_at;
END$$

CREATE TRIGGER trg_customer_portal_binding_after_insert
AFTER INSERT ON customer_portal_bindings
FOR EACH ROW
BEGIN
  INSERT INTO customer_portal_binding_events
    (tenant_id, client_id, binding_id, actor_user_id, event_kind,
     from_status, to_status, reason, snapshot_json, created_at)
  VALUES
    (NEW.tenant_id, NEW.client_id, NEW.id, NEW.prepared_by_user_id, 'prepared',
     NULL, 'disabled', NEW.status_reason,
     JSON_OBJECT(
       'binding_id', NEW.id,
       'identity_tenant_slug', NEW.identity_tenant_slug,
       'tenant_id', NEW.tenant_id,
       'client_id', NEW.client_id,
       'status', NEW.status,
       'prepared_by_user_id', NEW.prepared_by_user_id,
       'prepared_at', NEW.prepared_at,
       'last_changed_by_user_id', NEW.last_changed_by_user_id,
       'status_changed_at', NEW.status_changed_at,
       'status_reason', NEW.status_reason
     ), NEW.status_changed_at);
END$$

CREATE TRIGGER trg_customer_portal_binding_before_update
BEFORE UPDATE ON customer_portal_bindings
FOR EACH ROW
BEGIN
  DECLARE actor_is_authorized INT DEFAULT 0;

  IF NOT (
       NEW.id <=> OLD.id
   AND NEW.identity_tenant_slug <=> OLD.identity_tenant_slug
   AND NEW.tenant_id <=> OLD.tenant_id
   AND NEW.client_id <=> OLD.client_id
   AND NEW.prepared_by_user_id <=> OLD.prepared_by_user_id
   AND NEW.prepared_at <=> OLD.prepared_at
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding facts are immutable';
  END IF;
  IF NEW.status = OLD.status OR NEW.status NOT IN ('disabled','active') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding status must make one explicit transition';
  END IF;
  SET NEW.status_reason = TRIM(NEW.status_reason);
  IF NEW.status_reason = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding transition requires a reason';
  END IF;

  SELECT COUNT(*) INTO actor_is_authorized
    FROM users u
    JOIN clients c ON c.tenant_id = u.tenant_id AND c.id = NEW.client_id
   WHERE u.tenant_id = NEW.tenant_id
     AND u.id = NEW.last_changed_by_user_id
     AND u.is_active = 1
     AND u.role IN ('owner','admin');
  IF actor_is_authorized <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding actor must be an active owner or admin';
  END IF;

  SET NEW.status_changed_at = UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_customer_portal_binding_after_update
AFTER UPDATE ON customer_portal_bindings
FOR EACH ROW
BEGIN
  INSERT INTO customer_portal_binding_events
    (tenant_id, client_id, binding_id, actor_user_id, event_kind,
     from_status, to_status, reason, snapshot_json, created_at)
  VALUES
    (NEW.tenant_id, NEW.client_id, NEW.id, NEW.last_changed_by_user_id,
     IF(NEW.status = 'active', 'enabled', 'disabled'),
     OLD.status, NEW.status, NEW.status_reason,
     JSON_OBJECT(
       'binding_id', NEW.id,
       'identity_tenant_slug', NEW.identity_tenant_slug,
       'tenant_id', NEW.tenant_id,
       'client_id', NEW.client_id,
       'status', NEW.status,
       'prepared_by_user_id', NEW.prepared_by_user_id,
       'prepared_at', NEW.prepared_at,
       'last_changed_by_user_id', NEW.last_changed_by_user_id,
       'status_changed_at', NEW.status_changed_at,
       'status_reason', NEW.status_reason
     ), NEW.status_changed_at);
END$$

CREATE TRIGGER trg_customer_portal_binding_no_delete
BEFORE DELETE ON customer_portal_bindings
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal bindings cannot be deleted';
END$$

CREATE TRIGGER trg_customer_portal_events_no_update
BEFORE UPDATE ON customer_portal_binding_events
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding events are immutable';
END$$

CREATE TRIGGER trg_customer_portal_events_no_delete
BEFORE DELETE ON customer_portal_binding_events
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer portal binding events are immutable';
END$$
DELIMITER ;

-- --------------------------------------------------------
-- Versioned, archived, delivery-tracked client business reports
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS business_report_definition_versions (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  definition_key     VARCHAR(64) NOT NULL,
  version_no         SMALLINT UNSIGNED NOT NULL,
  report_type        VARCHAR(64) NOT NULL,
  contract_json      LONGTEXT NOT NULL,
  contract_sha256    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  reason             VARCHAR(500) NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_business_report_definition_version (tenant_id, definition_key, version_no),
  UNIQUE KEY uq_business_report_definition_tenant_id (tenant_id, id),
  KEY ix_business_report_definition_actor (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_business_report_definition_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_definition_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_business_report_definition_version CHECK (version_no >= 1),
  CONSTRAINT ck_business_report_definition_json CHECK (JSON_VALID(contract_json)),
  CONSTRAINT ck_business_report_definition_hash CHECK (contract_sha256 REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_schedule_versions (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  schedule_key          VARCHAR(64) NOT NULL,
  version_no            INT UNSIGNED NOT NULL,
  definition_version_id INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  recipient_email       VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_timezone     VARCHAR(64) NOT NULL,
  delivery_weekday      TINYINT UNSIGNED NOT NULL,
  delivery_local_time   TIME NOT NULL,
  canary                TINYINT(1) NOT NULL DEFAULT 1,
  status                ENUM('disabled','active') NOT NULL DEFAULT 'disabled',
  created_by_user_id    INT UNSIGNED NOT NULL,
  reason                VARCHAR(500) NOT NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_business_report_schedule_version (tenant_id, schedule_key, version_no),
  UNIQUE KEY uq_business_report_schedule_tenant_id (tenant_id, id),
  KEY ix_business_report_schedule_latest (tenant_id, schedule_key, version_no),
  KEY ix_business_report_schedule_client (tenant_id, client_id, created_at),
  KEY ix_business_report_schedule_definition (tenant_id, definition_version_id),
  KEY ix_business_report_schedule_actor (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_business_report_schedule_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_schedule_definition FOREIGN KEY (tenant_id, definition_version_id)
    REFERENCES business_report_definition_versions (tenant_id, id),
  CONSTRAINT fk_business_report_schedule_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_business_report_schedule_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_business_report_schedule_version CHECK (version_no >= 1),
  CONSTRAINT ck_business_report_schedule_weekday CHECK (delivery_weekday BETWEEN 1 AND 7),
  CONSTRAINT ck_business_report_schedule_canary CHECK (canary IN (0, 1)),
  CONSTRAINT ck_business_report_schedule_recipient CHECK (recipient_email = LOWER(TRIM(recipient_email)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_contact_scope_bindings (
  tenant_id          INT UNSIGNED NOT NULL,
  schedule_key       VARCHAR(64) NOT NULL,
  contact_scope      ENUM('MANUAL','TENANT','CLIENT') NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  reason             VARCHAR(500) NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, schedule_key),
  KEY ix_business_report_contact_scope_actor
    (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_business_report_contact_scope_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_contact_scope_actor
    FOREIGN KEY (tenant_id, created_by_user_id) REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_id_tenant_bindings (
  tenant_id          INT UNSIGNED NOT NULL,
  id_tenant_key      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_tenant_slug     VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  reason             VARCHAR(500) NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id),
  UNIQUE KEY uq_business_report_id_binding_key (id_tenant_key),
  UNIQUE KEY uq_business_report_id_binding_tenant_key (tenant_id, id_tenant_key),
  KEY ix_business_report_id_binding_actor (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_business_report_id_binding_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_id_binding_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_business_report_id_binding_key
    CHECK (id_tenant_key REGEXP '^ewid-t[1-9][0-9]{0,9}$'
           AND CAST(SUBSTRING(id_tenant_key, 7) AS UNSIGNED) BETWEEN 1 AND 4294967295),
  CONSTRAINT ck_business_report_id_binding_slug
    CHECK (id_tenant_slug REGEXP '^[a-z0-9][a-z0-9-]{0,63}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_id_contact_snapshots (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  schedule_version_id   INT UNSIGNED NOT NULL,
  id_tenant_key         VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_version       BIGINT UNSIGNED NOT NULL,
  recipient_email       VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_generated_at DATETIME NOT NULL,
  request_nonce_sha256  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_sha256       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_by_user_id    INT UNSIGNED NOT NULL,
  reason                VARCHAR(500) NOT NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_business_report_id_snapshot_tenant_id (tenant_id, id),
  UNIQUE KEY uq_business_report_id_snapshot_schedule (tenant_id, schedule_version_id),
  KEY ix_business_report_id_snapshot_version (tenant_id, id_tenant_key, contact_version, id),
  KEY ix_business_report_id_snapshot_actor (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_business_report_id_snapshot_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_id_snapshot_schedule FOREIGN KEY (tenant_id, schedule_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_business_report_id_snapshot_binding FOREIGN KEY (tenant_id, id_tenant_key)
    REFERENCES business_report_id_tenant_bindings (tenant_id, id_tenant_key),
  CONSTRAINT fk_business_report_id_snapshot_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_business_report_id_snapshot_version CHECK (contact_version >= 1),
  CONSTRAINT ck_business_report_id_snapshot_recipient
    CHECK (recipient_email = LOWER(TRIM(recipient_email))),
  CONSTRAINT ck_business_report_id_snapshot_nonce_hash
    CHECK (request_nonce_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_business_report_id_snapshot_response_hash
    CHECK (response_sha256 REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_id_client_bindings (
  tenant_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  id_tenant_key      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_tenant_slug     VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_by_user_id INT UNSIGNED NOT NULL,
  reason             VARCHAR(500) NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, client_id),
  UNIQUE KEY uq_br_id_client_binding_key (id_tenant_key),
  UNIQUE KEY uq_br_id_client_binding_scope (tenant_id, client_id, id_tenant_key),
  KEY ix_br_id_client_binding_actor (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_br_id_client_binding_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_br_id_client_binding_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_br_id_client_binding_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_br_id_client_binding_key
    CHECK (id_tenant_key REGEXP '^ewid-t[1-9][0-9]{0,9}$'
           AND CAST(SUBSTRING(id_tenant_key, 7) AS UNSIGNED) BETWEEN 1 AND 4294967295),
  CONSTRAINT ck_br_id_client_binding_slug
    CHECK (id_tenant_slug REGEXP '^[a-z0-9][a-z0-9-]{0,63}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_id_client_contact_snapshots (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  schedule_version_id   INT UNSIGNED NOT NULL,
  id_tenant_key         VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_version       BIGINT UNSIGNED NOT NULL,
  recipient_email       VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_generated_at DATETIME NOT NULL,
  request_nonce_sha256  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_sha256       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_by_user_id    INT UNSIGNED NOT NULL,
  reason                VARCHAR(500) NOT NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_br_id_client_snapshot_tenant_id (tenant_id, id),
  UNIQUE KEY uq_br_id_client_snapshot_schedule (tenant_id, schedule_version_id),
  KEY ix_br_id_client_snapshot_version
    (tenant_id, client_id, id_tenant_key, contact_version, id),
  KEY ix_br_id_client_snapshot_actor (tenant_id, created_by_user_id, created_at),
  CONSTRAINT fk_br_id_client_snapshot_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_br_id_client_snapshot_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_br_id_client_snapshot_schedule FOREIGN KEY (tenant_id, schedule_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_br_id_client_snapshot_binding FOREIGN KEY (tenant_id, client_id, id_tenant_key)
    REFERENCES business_report_id_client_bindings (tenant_id, client_id, id_tenant_key),
  CONSTRAINT fk_br_id_client_snapshot_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_br_id_client_snapshot_version CHECK (contact_version >= 1),
  CONSTRAINT ck_br_id_client_snapshot_recipient
    CHECK (recipient_email = LOWER(TRIM(recipient_email))),
  CONSTRAINT ck_br_id_client_snapshot_nonce_hash
    CHECK (request_nonce_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_br_id_client_snapshot_response_hash
    CHECK (response_sha256 REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_archives (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  schedule_key          VARCHAR(64) NOT NULL,
  schedule_version_id   INT UNSIGNED NOT NULL,
  definition_version_id INT UNSIGNED NOT NULL,
  period_start          DATETIME NOT NULL,
  period_end            DATETIME NOT NULL,
  generated_at          DATETIME NOT NULL,
  metrics_json          LONGTEXT NOT NULL,
  report_text           MEDIUMTEXT NOT NULL,
  content_sha256        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_business_report_archive_tenant_id (tenant_id, id),
  UNIQUE KEY uq_business_report_archive_period (tenant_id, schedule_key, period_start, period_end),
  KEY ix_business_report_archive_client_period (tenant_id, client_id, period_start, period_end),
  KEY ix_business_report_archive_schedule (tenant_id, schedule_version_id),
  KEY ix_business_report_archive_definition (tenant_id, definition_version_id),
  CONSTRAINT fk_business_report_archive_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_archive_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_business_report_archive_schedule FOREIGN KEY (tenant_id, schedule_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_business_report_archive_definition FOREIGN KEY (tenant_id, definition_version_id)
    REFERENCES business_report_definition_versions (tenant_id, id),
  CONSTRAINT ck_business_report_archive_window CHECK (period_start < period_end),
  CONSTRAINT ck_business_report_archive_generated CHECK (period_end <= generated_at),
  CONSTRAINT ck_business_report_archive_json CHECK (JSON_VALID(metrics_json)),
  CONSTRAINT ck_business_report_archive_hash CHECK (content_sha256 REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_deliveries (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id           INT UNSIGNED NOT NULL,
  archive_id          BIGINT UNSIGNED NOT NULL,
  schedule_version_id INT UNSIGNED NOT NULL,
  recipient_email     VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status              ENUM('pending','sending','submitted','uncertain') NOT NULL DEFAULT 'pending',
  lease_token_hash    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  lease_expires_at    DATETIME NULL,
  last_attempt_at     DATETIME NULL,
  submitted_at        DATETIME NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_business_report_delivery_tenant_id (tenant_id, id),
  UNIQUE KEY uq_business_report_delivery_archive (tenant_id, archive_id),
  KEY ix_business_report_delivery_status (status, lease_expires_at, id),
  KEY ix_business_report_delivery_schedule (tenant_id, schedule_version_id),
  CONSTRAINT fk_business_report_delivery_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_delivery_archive FOREIGN KEY (tenant_id, archive_id)
    REFERENCES business_report_archives (tenant_id, id),
  CONSTRAINT fk_business_report_delivery_schedule FOREIGN KEY (tenant_id, schedule_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT ck_business_report_delivery_recipient CHECK (recipient_email = LOWER(TRIM(recipient_email))),
  CONSTRAINT ck_business_report_delivery_lease_hash
    CHECK (lease_token_hash IS NULL OR lease_token_hash REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS business_report_delivery_attempts (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  delivery_id   BIGINT UNSIGNED NOT NULL,
  attempt_key   CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  provider      ENUM('microsoft_graph') NOT NULL,
  status        ENUM('started','submitted','uncertain') NOT NULL,
  started_at    DATETIME NOT NULL,
  completed_at  DATETIME NULL,
  provider_http SMALLINT UNSIGNED NULL,
  outcome_code  VARCHAR(64) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_business_report_attempt_tenant_id (tenant_id, id),
  UNIQUE KEY uq_business_report_attempt_key (tenant_id, attempt_key),
  UNIQUE KEY uq_business_report_attempt_delivery (tenant_id, delivery_id),
  KEY ix_business_report_attempt_started (status, started_at, id),
  CONSTRAINT fk_business_report_attempt_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_business_report_attempt_delivery FOREIGN KEY (tenant_id, delivery_id)
    REFERENCES business_report_deliveries (tenant_id, id),
  CONSTRAINT ck_business_report_attempt_key CHECK (attempt_key REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_business_report_attempt_http CHECK (provider_http IS NULL OR provider_http BETWEEN 100 AND 599)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Fresh installs get the same trigger privilege preflight as migration 013.
DROP TRIGGER IF EXISTS trg_business_report_privilege_preflight;
CREATE TRIGGER trg_business_report_privilege_preflight
BEFORE INSERT ON business_report_definition_versions
FOR EACH ROW
SET @business_report_trigger_privilege_preflight = 1;
DROP TRIGGER trg_business_report_privilege_preflight;

DROP TRIGGER IF EXISTS trg_business_report_definitions_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_definitions_no_update;
DROP TRIGGER IF EXISTS trg_business_report_definitions_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_contact_scope_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_contact_scope_no_update;
DROP TRIGGER IF EXISTS trg_business_report_contact_scope_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_schedules_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_schedules_no_update;
DROP TRIGGER IF EXISTS trg_business_report_schedules_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_id_binding_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_id_binding_no_update;
DROP TRIGGER IF EXISTS trg_business_report_id_binding_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_id_snapshot_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_id_snapshot_no_update;
DROP TRIGGER IF EXISTS trg_business_report_id_snapshot_no_delete;
DROP TRIGGER IF EXISTS trg_br_id_client_binding_before_insert;
DROP TRIGGER IF EXISTS trg_br_id_client_binding_no_update;
DROP TRIGGER IF EXISTS trg_br_id_client_binding_no_delete;
DROP TRIGGER IF EXISTS trg_br_id_client_snapshot_before_insert;
DROP TRIGGER IF EXISTS trg_br_id_client_snapshot_no_update;
DROP TRIGGER IF EXISTS trg_br_id_client_snapshot_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_archives_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_archives_no_update;
DROP TRIGGER IF EXISTS trg_business_report_archives_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_deliveries_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_deliveries_before_update;
DROP TRIGGER IF EXISTS trg_business_report_deliveries_no_delete;
DROP TRIGGER IF EXISTS trg_business_report_attempts_before_insert;
DROP TRIGGER IF EXISTS trg_business_report_attempts_before_update;
DROP TRIGGER IF EXISTS trg_business_report_attempts_no_delete;

DELIMITER $$
CREATE TRIGGER trg_business_report_definitions_before_insert
BEFORE INSERT ON business_report_definition_versions
FOR EACH ROW
BEGIN
  DECLARE actor_is_authorized INT DEFAULT 0;
  DECLARE latest_version INT DEFAULT 0;
  SELECT COUNT(*) INTO actor_is_authorized FROM users
   WHERE tenant_id = NEW.tenant_id AND id = NEW.created_by_user_id
     AND is_active = 1 AND role IN ('owner','admin');
  IF actor_is_authorized <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report definition actor must be an active owner or admin';
  END IF;
  IF SHA2(NEW.contract_json, 256) <> NEW.contract_sha256 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report definition hash must match exact contract bytes';
  END IF;
  SELECT COALESCE(MAX(version_no), 0) INTO latest_version
    FROM business_report_definition_versions
   WHERE tenant_id = NEW.tenant_id AND definition_key = NEW.definition_key;
  IF NEW.version_no <> latest_version + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report definition versions must be sequential';
  END IF;
END$$

CREATE TRIGGER trg_business_report_definitions_no_update
BEFORE UPDATE ON business_report_definition_versions
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report definitions are immutable'$$

CREATE TRIGGER trg_business_report_definitions_no_delete
BEFORE DELETE ON business_report_definition_versions
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report definitions are immutable'$$

CREATE TRIGGER trg_business_report_contact_scope_before_insert
BEFORE INSERT ON business_report_contact_scope_bindings
FOR EACH ROW
BEGIN
  DECLARE actor_is_authorized INT DEFAULT 0;
  DECLARE schedule_history INT DEFAULT 0;
  SELECT COUNT(*) INTO actor_is_authorized
    FROM users
   WHERE tenant_id = NEW.tenant_id AND id = NEW.created_by_user_id
     AND is_active = 1 AND role IN ('owner','admin');
  IF actor_is_authorized <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Business report contact scope actor must be an active owner or admin';
  END IF;
  SELECT COUNT(*) INTO schedule_history
    FROM business_report_schedule_versions
   WHERE tenant_id = NEW.tenant_id AND schedule_key = NEW.schedule_key;
  IF schedule_history <> 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Business report contact scope must be pinned before its first schedule version';
  END IF;
END$$

CREATE TRIGGER trg_business_report_contact_scope_no_update
BEFORE UPDATE ON business_report_contact_scope_bindings
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report contact scopes are immutable'$$

CREATE TRIGGER trg_business_report_contact_scope_no_delete
BEFORE DELETE ON business_report_contact_scope_bindings
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report contact scopes are immutable'$$

CREATE TRIGGER trg_business_report_schedules_before_insert
BEFORE INSERT ON business_report_schedule_versions
FOR EACH ROW
BEGIN
  DECLARE actor_is_authorized INT DEFAULT 0;
  DECLARE locked_contact_scope VARCHAR(16) DEFAULT NULL;
  DECLARE active_contact_matches INT DEFAULT 0;
  DECLARE latest_version INT DEFAULT 0;
  DECLARE latest_status VARCHAR(16) DEFAULT NULL;
  DECLARE latest_client_id INT UNSIGNED DEFAULT NULL;
  DECLARE latest_definition_id INT UNSIGNED DEFAULT NULL;
  DECLARE latest_timezone VARCHAR(64) DEFAULT NULL;
  SELECT COUNT(*) INTO actor_is_authorized FROM users
   WHERE tenant_id = NEW.tenant_id AND id = NEW.created_by_user_id
     AND is_active = 1 AND role IN ('owner','admin');
  IF actor_is_authorized <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report schedule actor must be an active owner or admin';
  END IF;
  SELECT contact_scope INTO locked_contact_scope
    FROM business_report_contact_scope_bindings
   WHERE tenant_id = NEW.tenant_id
     AND BINARY schedule_key = BINARY NEW.schedule_key
   FOR UPDATE;
  IF locked_contact_scope IS NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Business report schedule requires its immutable contact scope';
  END IF;
  SELECT COALESCE(MAX(version_no), 0) INTO latest_version
    FROM business_report_schedule_versions
   WHERE tenant_id = NEW.tenant_id AND schedule_key = NEW.schedule_key;
  IF latest_version > 0 THEN
    SELECT status, client_id, definition_version_id, schedule_timezone
      INTO latest_status, latest_client_id, latest_definition_id, latest_timezone
      FROM business_report_schedule_versions
     WHERE tenant_id = NEW.tenant_id AND schedule_key = NEW.schedule_key
       AND version_no = latest_version;
  END IF;
  IF NEW.version_no <> latest_version + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report schedule versions must be sequential';
  END IF;
  IF latest_version = 0 AND NEW.status <> 'disabled' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report schedules must start disabled';
  END IF;
  IF latest_version > 0
     AND (NEW.client_id <> latest_client_id OR NEW.definition_version_id <> latest_definition_id
          OR BINARY NEW.schedule_timezone <> BINARY latest_timezone) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report schedule keys cannot change client, definition, or timezone';
  END IF;
  IF latest_status = 'active' AND NEW.status <> 'disabled' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An active business report schedule must be explicitly disabled';
  END IF;
  IF NEW.status = 'active' AND BINARY locked_contact_scope = BINARY 'TENANT' THEN
    SELECT COUNT(*) INTO active_contact_matches
      FROM business_report_id_contact_snapshots evidence
      JOIN business_report_schedule_versions evidence_schedule
        ON evidence_schedule.tenant_id = evidence.tenant_id
       AND evidence_schedule.id = evidence.schedule_version_id
     WHERE evidence_schedule.tenant_id = NEW.tenant_id
       AND BINARY evidence_schedule.schedule_key = BINARY NEW.schedule_key
       AND evidence_schedule.version_no = (
         SELECT MAX(latest_schedule.version_no)
           FROM business_report_id_contact_snapshots latest_evidence
           JOIN business_report_schedule_versions latest_schedule
             ON latest_schedule.tenant_id = latest_evidence.tenant_id
            AND latest_schedule.id = latest_evidence.schedule_version_id
          WHERE latest_schedule.tenant_id = NEW.tenant_id
            AND BINARY latest_schedule.schedule_key = BINARY NEW.schedule_key
       )
       AND BINARY evidence.recipient_email = BINARY NEW.recipient_email;
    IF active_contact_matches <> 1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Active tenant-ID report recipient must match latest immutable evidence';
    END IF;
  ELSEIF NEW.status = 'active' AND BINARY locked_contact_scope = BINARY 'CLIENT' THEN
    SELECT COUNT(*) INTO active_contact_matches
      FROM business_report_id_client_contact_snapshots evidence
      JOIN business_report_schedule_versions evidence_schedule
        ON evidence_schedule.tenant_id = evidence.tenant_id
       AND evidence_schedule.id = evidence.schedule_version_id
     WHERE evidence_schedule.tenant_id = NEW.tenant_id
       AND BINARY evidence_schedule.schedule_key = BINARY NEW.schedule_key
       AND evidence_schedule.version_no = (
         SELECT MAX(latest_schedule.version_no)
           FROM business_report_id_client_contact_snapshots latest_evidence
           JOIN business_report_schedule_versions latest_schedule
             ON latest_schedule.tenant_id = latest_evidence.tenant_id
            AND latest_schedule.id = latest_evidence.schedule_version_id
          WHERE latest_schedule.tenant_id = NEW.tenant_id
            AND BINARY latest_schedule.schedule_key = BINARY NEW.schedule_key
       )
       AND evidence.client_id = NEW.client_id
       AND evidence_schedule.client_id = NEW.client_id
       AND BINARY evidence.recipient_email = BINARY NEW.recipient_email;
    IF active_contact_matches <> 1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Active client-ID report recipient and client must match latest immutable evidence';
    END IF;
  END IF;
END$$

CREATE TRIGGER trg_business_report_schedules_no_update
BEFORE UPDATE ON business_report_schedule_versions
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report schedules are immutable'$$

CREATE TRIGGER trg_business_report_schedules_no_delete
BEFORE DELETE ON business_report_schedule_versions
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report schedules are immutable'$$

CREATE TRIGGER trg_business_report_id_binding_before_insert
BEFORE INSERT ON business_report_id_tenant_bindings
FOR EACH ROW
BEGIN
  DECLARE binding_matches INT DEFAULT 0;
  DECLARE client_scope_key VARCHAR(32) DEFAULT NULL;
  SELECT COUNT(*) INTO binding_matches
    FROM tenants t
    JOIN users u ON u.tenant_id = t.id
   WHERE t.id = NEW.tenant_id
     AND BINARY t.slug = BINARY NEW.id_tenant_slug
     AND u.id = NEW.created_by_user_id
     AND u.is_active = 1
     AND u.role IN ('owner','admin');
  IF binding_matches <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID report binding must match its tenant and active actor';
  END IF;
  SELECT id_tenant_key INTO client_scope_key
    FROM business_report_id_client_bindings
         FORCE INDEX (uq_br_id_client_binding_key)
   WHERE id_tenant_key = NEW.id_tenant_key
   LIMIT 1 FOR UPDATE;
  IF client_scope_key IS NOT NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID report tenant is already bound at client scope';
  END IF;
END$$

CREATE TRIGGER trg_business_report_id_binding_no_update
BEFORE UPDATE ON business_report_id_tenant_bindings
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '8 West ID report bindings are immutable'$$

CREATE TRIGGER trg_business_report_id_binding_no_delete
BEFORE DELETE ON business_report_id_tenant_bindings
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '8 West ID report bindings are immutable'$$

CREATE TRIGGER trg_business_report_id_snapshot_before_insert
BEFORE INSERT ON business_report_id_contact_snapshots
FOR EACH ROW
BEGIN
  DECLARE locked_binding_tenant INT UNSIGNED DEFAULT NULL;
  DECLARE snapshot_matches INT DEFAULT 0;
  DECLARE logical_schedule_key VARCHAR(64) DEFAULT NULL;
  DECLARE logical_schedule_version INT UNSIGNED DEFAULT 0;
  DECLARE logical_history_versions INT DEFAULT 0;
  DECLARE locked_contact_scope VARCHAR(16) DEFAULT NULL;
  DECLARE tenant_scope_evidence INT DEFAULT 0;
  DECLARE client_scope_evidence INT DEFAULT 0;
  DECLARE latest_contact_version BIGINT UNSIGNED DEFAULT 0;
  DECLARE conflicting_same_version INT DEFAULT 0;
  SELECT tenant_id INTO locked_binding_tenant
    FROM business_report_id_tenant_bindings
   WHERE tenant_id = NEW.tenant_id
     AND BINARY id_tenant_key = BINARY NEW.id_tenant_key
   FOR UPDATE;
  IF locked_binding_tenant IS NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID contact snapshot requires its exact tenant binding';
  END IF;
  SELECT COUNT(*) INTO snapshot_matches
    FROM business_report_schedule_versions s
    JOIN business_report_id_tenant_bindings b
      ON b.tenant_id = s.tenant_id
     AND BINARY b.id_tenant_key = BINARY NEW.id_tenant_key
    JOIN users u ON u.tenant_id = s.tenant_id
   WHERE s.tenant_id = NEW.tenant_id
     AND s.id = NEW.schedule_version_id
     AND s.status = 'disabled'
     AND BINARY s.recipient_email = BINARY NEW.recipient_email
     AND s.created_by_user_id = NEW.created_by_user_id
     AND u.id = NEW.created_by_user_id
     AND u.is_active = 1
     AND u.role IN ('owner','admin');
  IF snapshot_matches <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID contact snapshot must match its disabled schedule and active actor';
  END IF;
  SELECT schedule_key, version_no
    INTO logical_schedule_key, logical_schedule_version
    FROM business_report_schedule_versions
   WHERE tenant_id = NEW.tenant_id AND id = NEW.schedule_version_id
   FOR UPDATE;
  SELECT contact_scope INTO locked_contact_scope
    FROM business_report_contact_scope_bindings
   WHERE tenant_id = NEW.tenant_id
     AND BINARY schedule_key = BINARY logical_schedule_key
   FOR UPDATE;
  IF locked_contact_scope IS NULL OR BINARY locked_contact_scope <> BINARY 'TENANT' THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Report schedule immutable contact scope is not tenant ID';
  END IF;
  SELECT COUNT(*) INTO logical_history_versions
    FROM business_report_schedule_versions
   WHERE tenant_id = NEW.tenant_id
     AND BINARY schedule_key = BINARY logical_schedule_key;
  SELECT COUNT(*) INTO tenant_scope_evidence
    FROM business_report_id_contact_snapshots e
    JOIN business_report_schedule_versions s
      ON s.tenant_id = e.tenant_id AND s.id = e.schedule_version_id
   WHERE e.tenant_id = NEW.tenant_id
     AND BINARY s.schedule_key = BINARY logical_schedule_key;
  SELECT COUNT(*) INTO client_scope_evidence
    FROM business_report_id_client_contact_snapshots e
    JOIN business_report_schedule_versions s
      ON s.tenant_id = e.tenant_id AND s.id = e.schedule_version_id
   WHERE e.tenant_id = NEW.tenant_id
     AND BINARY s.schedule_key = BINARY logical_schedule_key;
  IF client_scope_evidence <> 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Report schedule contact scope is already client ID';
  END IF;
  IF tenant_scope_evidence = 0
     AND (logical_schedule_version <> 1 OR logical_history_versions <> 1) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Report schedule contact scope is already manual';
  END IF;
  SELECT COALESCE(MAX(contact_version), 0) INTO latest_contact_version
    FROM business_report_id_contact_snapshots
   WHERE tenant_id = NEW.tenant_id
     AND BINARY id_tenant_key = BINARY NEW.id_tenant_key;
  IF NEW.contact_version < latest_contact_version THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID contact version cannot move backward';
  END IF;
  SELECT COUNT(*) INTO conflicting_same_version
    FROM business_report_id_contact_snapshots
   WHERE tenant_id = NEW.tenant_id
     AND BINARY id_tenant_key = BINARY NEW.id_tenant_key
     AND contact_version = NEW.contact_version
     AND BINARY recipient_email <> BINARY NEW.recipient_email;
  IF conflicting_same_version > 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID contact version cannot name different recipients';
  END IF;
END$$

CREATE TRIGGER trg_business_report_id_snapshot_no_update
BEFORE UPDATE ON business_report_id_contact_snapshots
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '8 West ID contact snapshots are immutable'$$

CREATE TRIGGER trg_business_report_id_snapshot_no_delete
BEFORE DELETE ON business_report_id_contact_snapshots
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '8 West ID contact snapshots are immutable'$$

CREATE TRIGGER trg_br_id_client_binding_before_insert
BEFORE INSERT ON business_report_id_client_bindings
FOR EACH ROW
BEGIN
  DECLARE binding_matches INT DEFAULT 0;
  DECLARE tenant_scope_key VARCHAR(32) DEFAULT NULL;
  SELECT COUNT(*) INTO binding_matches
    FROM clients c
    JOIN users u ON u.tenant_id = c.tenant_id
   WHERE c.tenant_id = NEW.tenant_id
     AND c.id = NEW.client_id
     AND u.id = NEW.created_by_user_id
     AND u.is_active = 1
     AND u.role IN ('owner','admin');
  IF binding_matches <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Client report binding must match its tenant, client, and active actor';
  END IF;
  SELECT id_tenant_key INTO tenant_scope_key
    FROM business_report_id_tenant_bindings
         FORCE INDEX (uq_business_report_id_binding_key)
   WHERE id_tenant_key = NEW.id_tenant_key
   LIMIT 1 FOR UPDATE;
  IF tenant_scope_key IS NOT NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = '8 West ID report tenant is already bound at tenant scope';
  END IF;
END$$

CREATE TRIGGER trg_br_id_client_binding_no_update
BEFORE UPDATE ON business_report_id_client_bindings
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Client report bindings are immutable'$$

CREATE TRIGGER trg_br_id_client_binding_no_delete
BEFORE DELETE ON business_report_id_client_bindings
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Client report bindings are immutable'$$

CREATE TRIGGER trg_br_id_client_snapshot_before_insert
BEFORE INSERT ON business_report_id_client_contact_snapshots
FOR EACH ROW
BEGIN
  DECLARE locked_binding_client INT UNSIGNED DEFAULT NULL;
  DECLARE snapshot_matches INT DEFAULT 0;
  DECLARE logical_schedule_key VARCHAR(64) DEFAULT NULL;
  DECLARE logical_schedule_version INT UNSIGNED DEFAULT 0;
  DECLARE logical_history_versions INT DEFAULT 0;
  DECLARE locked_contact_scope VARCHAR(16) DEFAULT NULL;
  DECLARE tenant_scope_evidence INT DEFAULT 0;
  DECLARE client_scope_evidence INT DEFAULT 0;
  DECLARE latest_contact_version BIGINT UNSIGNED DEFAULT 0;
  DECLARE conflicting_same_version INT DEFAULT 0;
  SELECT client_id INTO locked_binding_client
    FROM business_report_id_client_bindings
   WHERE tenant_id = NEW.tenant_id
     AND client_id = NEW.client_id
     AND BINARY id_tenant_key = BINARY NEW.id_tenant_key
   FOR UPDATE;
  IF locked_binding_client IS NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Client contact snapshot requires its exact client binding';
  END IF;
  SELECT COUNT(*) INTO snapshot_matches
    FROM business_report_schedule_versions s
    JOIN clients c ON c.tenant_id = s.tenant_id AND c.id = s.client_id
    JOIN business_report_id_client_bindings b
      ON b.tenant_id = s.tenant_id
     AND b.client_id = s.client_id
     AND BINARY b.id_tenant_key = BINARY NEW.id_tenant_key
    JOIN users u ON u.tenant_id = s.tenant_id
   WHERE s.tenant_id = NEW.tenant_id
     AND s.client_id = NEW.client_id
     AND s.id = NEW.schedule_version_id
     AND s.status = 'disabled'
     AND BINARY s.recipient_email = BINARY NEW.recipient_email
     AND s.created_by_user_id = NEW.created_by_user_id
     AND u.id = NEW.created_by_user_id
     AND u.is_active = 1
     AND u.role IN ('owner','admin');
  IF snapshot_matches <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Client contact snapshot must match its disabled client schedule and active actor';
  END IF;
  SELECT schedule_key, version_no
    INTO logical_schedule_key, logical_schedule_version
    FROM business_report_schedule_versions
   WHERE tenant_id = NEW.tenant_id AND id = NEW.schedule_version_id
   FOR UPDATE;
  SELECT contact_scope INTO locked_contact_scope
    FROM business_report_contact_scope_bindings
   WHERE tenant_id = NEW.tenant_id
     AND BINARY schedule_key = BINARY logical_schedule_key
   FOR UPDATE;
  IF locked_contact_scope IS NULL OR BINARY locked_contact_scope <> BINARY 'CLIENT' THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Report schedule immutable contact scope is not client ID';
  END IF;
  SELECT COUNT(*) INTO logical_history_versions
    FROM business_report_schedule_versions
   WHERE tenant_id = NEW.tenant_id
     AND BINARY schedule_key = BINARY logical_schedule_key;
  SELECT COUNT(*) INTO tenant_scope_evidence
    FROM business_report_id_contact_snapshots e
    JOIN business_report_schedule_versions s
      ON s.tenant_id = e.tenant_id AND s.id = e.schedule_version_id
   WHERE e.tenant_id = NEW.tenant_id
     AND BINARY s.schedule_key = BINARY logical_schedule_key;
  SELECT COUNT(*) INTO client_scope_evidence
    FROM business_report_id_client_contact_snapshots e
    JOIN business_report_schedule_versions s
      ON s.tenant_id = e.tenant_id AND s.id = e.schedule_version_id
   WHERE e.tenant_id = NEW.tenant_id
     AND BINARY s.schedule_key = BINARY logical_schedule_key;
  IF tenant_scope_evidence <> 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Report schedule contact scope is already tenant ID';
  END IF;
  IF client_scope_evidence = 0
     AND (logical_schedule_version <> 1 OR logical_history_versions <> 1) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Report schedule contact scope is already manual';
  END IF;
  SELECT COALESCE(MAX(contact_version), 0) INTO latest_contact_version
    FROM business_report_id_client_contact_snapshots
   WHERE tenant_id = NEW.tenant_id
     AND client_id = NEW.client_id
     AND BINARY id_tenant_key = BINARY NEW.id_tenant_key;
  IF NEW.contact_version < latest_contact_version THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Client contact version cannot move backward';
  END IF;
  SELECT COUNT(*) INTO conflicting_same_version
    FROM business_report_id_client_contact_snapshots
   WHERE tenant_id = NEW.tenant_id
     AND client_id = NEW.client_id
     AND BINARY id_tenant_key = BINARY NEW.id_tenant_key
     AND contact_version = NEW.contact_version
     AND BINARY recipient_email <> BINARY NEW.recipient_email;
  IF conflicting_same_version > 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Client contact version cannot name different recipients';
  END IF;
END$$

CREATE TRIGGER trg_br_id_client_snapshot_no_update
BEFORE UPDATE ON business_report_id_client_contact_snapshots
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Client contact snapshots are immutable'$$

CREATE TRIGGER trg_br_id_client_snapshot_no_delete
BEFORE DELETE ON business_report_id_client_contact_snapshots
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Client contact snapshots are immutable'$$

CREATE TRIGGER trg_business_report_archives_before_insert
BEFORE INSERT ON business_report_archives
FOR EACH ROW
BEGIN
  DECLARE schedule_matches INT DEFAULT 0;
  SELECT COUNT(*) INTO schedule_matches
    FROM business_report_schedule_versions s
    JOIN tenants t ON t.id = s.tenant_id
    JOIN clients c ON c.tenant_id = s.tenant_id AND c.id = s.client_id
    JOIN business_report_definition_versions d
      ON d.tenant_id = s.tenant_id AND d.id = s.definition_version_id
   WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.schedule_version_id
     AND s.schedule_key = NEW.schedule_key AND s.client_id = NEW.client_id
     AND s.definition_version_id = NEW.definition_version_id AND s.status = 'active'
     AND s.version_no = (
       SELECT MAX(latest.version_no) FROM business_report_schedule_versions latest
        WHERE latest.tenant_id = NEW.tenant_id AND latest.schedule_key = NEW.schedule_key
     )
     AND JSON_EXTRACT(NEW.metrics_json, '$.schema_version') = 1
     AND BINARY JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.report_type')) = BINARY d.report_type
     AND BINARY JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.definition.key')) = BINARY d.definition_key
     AND JSON_EXTRACT(NEW.metrics_json, '$.definition.version') = d.version_no
     AND JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.definition.sha256')) = d.contract_sha256
     AND BINARY JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.source.tenant_key')) = BINARY t.slug
     AND JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.source.client_key'))
         = CONCAT('safeharbor-client:', NEW.client_id)
     AND BINARY JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.source.client_name')) = BINARY c.name
     AND JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.period.start_utc'))
         = CONCAT(DATE_FORMAT(NEW.period_start, '%Y-%m-%dT%H:%i:%s'), 'Z')
     AND JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.period.end_utc_exclusive'))
         = CONCAT(DATE_FORMAT(NEW.period_end, '%Y-%m-%dT%H:%i:%s'), 'Z')
     AND BINARY JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.period.schedule_timezone'))
         = BINARY s.schedule_timezone
     AND JSON_UNQUOTE(JSON_EXTRACT(NEW.metrics_json, '$.generated_at'))
         = CONCAT(DATE_FORMAT(NEW.generated_at, '%Y-%m-%dT%H:%i:%s'), 'Z');
  IF schedule_matches <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report archive must match an active schedule snapshot';
  END IF;
  IF SHA2(CONCAT(NEW.metrics_json, CHAR(10), NEW.report_text), 256) <> NEW.content_sha256 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report archive hash must match exact content bytes';
  END IF;
END$$

CREATE TRIGGER trg_business_report_archives_no_update
BEFORE UPDATE ON business_report_archives
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report archives are immutable'$$

CREATE TRIGGER trg_business_report_archives_no_delete
BEFORE DELETE ON business_report_archives
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report archives are immutable'$$

CREATE TRIGGER trg_business_report_deliveries_before_insert
BEFORE INSERT ON business_report_deliveries
FOR EACH ROW
BEGIN
  DECLARE archive_matches INT DEFAULT 0;
  IF NEW.status <> 'pending' OR NEW.lease_token_hash IS NOT NULL
     OR NEW.lease_expires_at IS NOT NULL OR NEW.last_attempt_at IS NOT NULL
     OR NEW.submitted_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report deliveries must start pending';
  END IF;
  SELECT COUNT(*) INTO archive_matches
    FROM business_report_archives a
    JOIN business_report_schedule_versions s
      ON s.tenant_id = a.tenant_id AND s.id = a.schedule_version_id
   WHERE a.tenant_id = NEW.tenant_id AND a.id = NEW.archive_id
     AND a.schedule_version_id = NEW.schedule_version_id
     AND s.recipient_email = NEW.recipient_email
     AND s.status = 'active'
     AND s.version_no = (
       SELECT MAX(latest.version_no) FROM business_report_schedule_versions latest
        WHERE latest.tenant_id = s.tenant_id AND latest.schedule_key = s.schedule_key
     );
  IF archive_matches <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report delivery must match its archived schedule recipient';
  END IF;
END$$

CREATE TRIGGER trg_business_report_deliveries_before_update
BEFORE UPDATE ON business_report_deliveries
FOR EACH ROW
BEGIN
  DECLARE matching_attempts INT DEFAULT 0;
  IF NOT (OLD.tenant_id <=> NEW.tenant_id) OR NOT (OLD.archive_id <=> NEW.archive_id)
     OR NOT (OLD.schedule_version_id <=> NEW.schedule_version_id)
     OR NOT (OLD.recipient_email <=> NEW.recipient_email)
     OR NOT (OLD.created_at <=> NEW.created_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report delivery facts are immutable';
  END IF;
  IF OLD.status = 'pending' AND NEW.status = 'sending' THEN
    IF NEW.lease_token_hash IS NULL OR NEW.lease_expires_at IS NULL
       OR NEW.last_attempt_at IS NULL OR NEW.submitted_at IS NOT NULL
       OR NEW.lease_expires_at <= NEW.last_attempt_at THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report send lease is invalid';
    END IF;
  ELSEIF OLD.status = 'sending' AND NEW.status = 'submitted' THEN
    IF NEW.lease_token_hash IS NOT NULL OR NEW.lease_expires_at IS NOT NULL
       OR NEW.submitted_at IS NULL OR NEW.submitted_at < NEW.last_attempt_at
       OR NOT (OLD.last_attempt_at <=> NEW.last_attempt_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report submitted state is invalid';
    END IF;
    SELECT COUNT(*) INTO matching_attempts FROM business_report_delivery_attempts
     WHERE tenant_id = NEW.tenant_id AND delivery_id = NEW.id AND status = 'submitted';
    IF matching_attempts <> 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report submission requires matching attempt evidence';
    END IF;
  ELSEIF OLD.status = 'sending' AND NEW.status = 'uncertain' THEN
    IF NEW.lease_token_hash IS NOT NULL OR NEW.lease_expires_at IS NOT NULL
       OR NEW.submitted_at IS NOT NULL
       OR NOT (OLD.last_attempt_at <=> NEW.last_attempt_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report uncertain state is invalid';
    END IF;
    SELECT COUNT(*) INTO matching_attempts FROM business_report_delivery_attempts
     WHERE tenant_id = NEW.tenant_id AND delivery_id = NEW.id AND status = 'uncertain';
    IF matching_attempts <> 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report uncertainty requires matching attempt evidence';
    END IF;
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report delivery transition is forbidden';
  END IF;
END$$

CREATE TRIGGER trg_business_report_deliveries_no_delete
BEFORE DELETE ON business_report_deliveries
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report deliveries cannot be deleted'$$

CREATE TRIGGER trg_business_report_attempts_before_insert
BEFORE INSERT ON business_report_delivery_attempts
FOR EACH ROW
BEGIN
  DECLARE delivery_matches INT DEFAULT 0;
  IF NEW.provider <> 'microsoft_graph' OR NEW.status <> 'started'
     OR NEW.completed_at IS NOT NULL OR NEW.provider_http IS NOT NULL
     OR NEW.outcome_code IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report attempts must start at the send boundary';
  END IF;
  SELECT COUNT(*) INTO delivery_matches FROM business_report_deliveries
   WHERE tenant_id = NEW.tenant_id AND id = NEW.delivery_id AND status = 'sending';
  IF delivery_matches <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report attempt requires a sending delivery';
  END IF;
END$$

CREATE TRIGGER trg_business_report_attempts_before_update
BEFORE UPDATE ON business_report_delivery_attempts
FOR EACH ROW
BEGIN
  IF NOT (OLD.tenant_id <=> NEW.tenant_id) OR NOT (OLD.delivery_id <=> NEW.delivery_id)
     OR NOT (OLD.attempt_key <=> NEW.attempt_key) OR NOT (OLD.provider <=> NEW.provider)
     OR NOT (OLD.started_at <=> NEW.started_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report attempt facts are immutable';
  END IF;
  IF OLD.status <> 'started' OR NEW.status NOT IN ('submitted','uncertain')
     OR NEW.completed_at IS NULL OR NEW.completed_at < NEW.started_at
     OR NEW.outcome_code IS NULL OR NEW.outcome_code NOT REGEXP '^[a-z0-9_]{1,64}$' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report attempt transition is invalid';
  END IF;
  IF NEW.status = 'submitted'
     AND (NEW.provider_http <> 202 OR NEW.outcome_code <> 'graph_accepted') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report submission evidence must be exact';
  END IF;
END$$

CREATE TRIGGER trg_business_report_attempts_no_delete
BEFORE DELETE ON business_report_delivery_attempts
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Business report attempts cannot be deleted'$$
DELIMITER ;

-- --------------------------------------------------------
-- Atomic managed-customer portal/report activation receipts (migration 022)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS managed_customer_activation_receipts (
  id                           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                    INT UNSIGNED NOT NULL,
  client_id                    INT UNSIGNED NOT NULL,
  source_binding_id            BIGINT UNSIGNED NOT NULL,
  customer_id                  CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version               BIGINT UNSIGNED NOT NULL,
  customer_receipt_id          CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_tenant_key                VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant_slug         VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_version              BIGINT UNSIGNED NOT NULL,
  portal_binding_id            INT UNSIGNED NOT NULL,
  schedule_key                 VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  prepared_schedule_version_id INT UNSIGNED NOT NULL,
  active_schedule_version_id   INT UNSIGNED NOT NULL,
  actor_user_id                INT UNSIGNED NOT NULL,
  id_response_sha256           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  recipient_sha256             CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_sha256              CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at                   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mc_activation_customer (customer_id),
  UNIQUE KEY uq_mc_activation_client (tenant_id, client_id),
  UNIQUE KEY uq_mc_activation_schedule (tenant_id, schedule_key),
  UNIQUE KEY uq_mc_activation_tenant_id (tenant_id, id),
  KEY ix_mc_activation_source (tenant_id, source_binding_id),
  KEY ix_mc_activation_actor (tenant_id, actor_user_id, created_at),
  KEY ix_mc_activation_id_binding (tenant_id, client_id, id_tenant_key),
  KEY ix_mc_activation_portal (tenant_id, client_id, portal_binding_id),
  KEY ix_mc_activation_prepared_schedule (tenant_id, prepared_schedule_version_id),
  KEY ix_mc_activation_active_schedule (tenant_id, active_schedule_version_id),
  CONSTRAINT fk_mc_activation_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_mc_activation_client
    FOREIGN KEY (tenant_id, client_id) REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_mc_activation_source
    FOREIGN KEY (tenant_id, source_binding_id)
    REFERENCES suite_customer_sync_bindings (tenant_id, id),
  CONSTRAINT fk_mc_activation_id_binding
    FOREIGN KEY (tenant_id, client_id, id_tenant_key)
    REFERENCES business_report_id_client_bindings (tenant_id, client_id, id_tenant_key),
  CONSTRAINT fk_mc_activation_portal
    FOREIGN KEY (tenant_id, client_id, portal_binding_id)
    REFERENCES customer_portal_bindings (tenant_id, client_id, id),
  CONSTRAINT fk_mc_activation_prepared_schedule
    FOREIGN KEY (tenant_id, prepared_schedule_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_activation_active_schedule
    FOREIGN KEY (tenant_id, active_schedule_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_activation_actor
    FOREIGN KEY (tenant_id, actor_user_id) REFERENCES users (tenant_id, id),
  CONSTRAINT ck_mc_activation_customer CHECK (
    REGEXP_LIKE(customer_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
    AND customer_id <> _ascii'4ebaeefa-b101-47f8-ac76-e49ab309d272'
  ) ENFORCED,
  CONSTRAINT ck_mc_activation_source_version CHECK (source_version >= 1) ENFORCED,
  CONSTRAINT ck_mc_activation_customer_receipt CHECK (
    REGEXP_LIKE(customer_receipt_id, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_activation_contact_version CHECK (contact_version >= 1) ENFORCED,
  CONSTRAINT ck_mc_activation_schedule_key CHECK (
    BINARY schedule_key = BINARY CONCAT(_ascii'managed-weekly-v3:', customer_id)
  ) ENFORCED,
  CONSTRAINT ck_mc_activation_id_response_hash CHECK (
    REGEXP_LIKE(id_response_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_activation_recipient_hash CHECK (
    REGEXP_LIKE(recipient_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_activation_evidence_hash CHECK (
    REGEXP_LIKE(evidence_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_activation_install_lock CHECK (0 = 1) ENFORCED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TRIGGER IF EXISTS trg_mc_activation_privilege_preflight;
CREATE TRIGGER trg_mc_activation_privilege_preflight
BEFORE INSERT ON managed_customer_activation_receipts
FOR EACH ROW SET @mc_activation_trigger_privilege_preflight = 1;
DROP TRIGGER trg_mc_activation_privilege_preflight;

DROP TRIGGER IF EXISTS trg_mc_activation_before_insert;
DROP TRIGGER IF EXISTS trg_mc_activation_no_update;
DROP TRIGGER IF EXISTS trg_mc_activation_no_delete;

DELIMITER $$
CREATE TRIGGER trg_mc_activation_before_insert
BEFORE INSERT ON managed_customer_activation_receipts
FOR EACH ROW
BEGIN
  DECLARE source_ok INT DEFAULT 0;
  DECLARE actor_ok INT DEFAULT 0;
  DECLARE id_binding_ok INT DEFAULT 0;
  DECLARE portal_ok INT DEFAULT 0;
  DECLARE schedule_ok INT DEFAULT 0;
  DECLARE evidence_ok INT DEFAULT 0;
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-activation-receipt-v1';

  SELECT COUNT(*) INTO source_ok
    FROM suite_customer_sync_bindings binding
    JOIN clients client
      ON client.tenant_id = binding.tenant_id
     AND client.id = binding.client_id
   WHERE binding.tenant_id = NEW.tenant_id
     AND binding.id = NEW.source_binding_id
     AND binding.client_id = NEW.client_id
     AND BINARY binding.customer_id = BINARY NEW.customer_id
     AND binding.source_version = NEW.source_version
     AND binding.status = 'active';
  IF source_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt requires the exact active Milepost binding';
  END IF;

  SELECT COUNT(*) INTO actor_ok
    FROM users actor
   WHERE actor.tenant_id = NEW.tenant_id
     AND actor.id = NEW.actor_user_id
     AND actor.is_active = 1
     AND actor.role IN ('owner','admin');
  IF actor_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt actor must be an active owner or admin';
  END IF;

  SELECT COUNT(*) INTO id_binding_ok
    FROM business_report_id_client_bindings id_binding
   WHERE id_binding.tenant_id = NEW.tenant_id
     AND id_binding.client_id = NEW.client_id
     AND BINARY id_binding.id_tenant_key = BINARY NEW.id_tenant_key
     AND BINARY id_binding.id_tenant_slug = BINARY NEW.identity_tenant_slug;
  IF id_binding_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt ID binding does not match';
  END IF;

  SELECT COUNT(*) INTO portal_ok
    FROM customer_portal_bindings portal
   WHERE portal.tenant_id = NEW.tenant_id
     AND portal.client_id = NEW.client_id
     AND portal.id = NEW.portal_binding_id
     AND BINARY portal.identity_tenant_slug = BINARY NEW.identity_tenant_slug
     AND portal.status = 'active';
  IF portal_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt portal binding is not exact and active';
  END IF;

  SELECT COUNT(*) INTO schedule_ok
    FROM business_report_schedule_versions prepared
    JOIN business_report_schedule_versions active
      ON active.tenant_id = prepared.tenant_id
     AND BINARY active.schedule_key = BINARY prepared.schedule_key
     AND active.version_no = prepared.version_no + 1
     AND active.definition_version_id = prepared.definition_version_id
     AND active.client_id = prepared.client_id
     AND BINARY active.recipient_email = BINARY prepared.recipient_email
     AND BINARY active.schedule_timezone = BINARY prepared.schedule_timezone
     AND active.delivery_weekday = prepared.delivery_weekday
     AND active.delivery_local_time = prepared.delivery_local_time
     AND active.canary = prepared.canary
    JOIN business_report_definition_versions definition
      ON definition.tenant_id = prepared.tenant_id
     AND definition.id = prepared.definition_version_id
   WHERE prepared.tenant_id = NEW.tenant_id
     AND prepared.id = NEW.prepared_schedule_version_id
     AND active.id = NEW.active_schedule_version_id
     AND prepared.client_id = NEW.client_id
     AND BINARY prepared.schedule_key = BINARY NEW.schedule_key
     AND prepared.status = 'disabled'
     AND active.status = 'active'
     AND prepared.canary = 1
     AND definition.definition_key = 'weekly-client-service-summary'
     AND definition.version_no = 3;
  IF schedule_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt schedule pair is not exact version 3';
  END IF;

  SELECT COUNT(*) INTO evidence_ok
    FROM business_report_id_client_contact_snapshots contact
    JOIN business_report_schedule_versions prepared
      ON prepared.tenant_id = contact.tenant_id
     AND prepared.id = contact.schedule_version_id
   WHERE contact.tenant_id = NEW.tenant_id
     AND contact.client_id = NEW.client_id
     AND contact.schedule_version_id = NEW.prepared_schedule_version_id
     AND BINARY contact.id_tenant_key = BINARY NEW.id_tenant_key
     AND contact.contact_version = NEW.contact_version
     AND BINARY contact.response_sha256 = BINARY NEW.id_response_sha256
     AND BINARY SHA2(contact.recipient_email, 256) = BINARY NEW.recipient_sha256
     AND BINARY prepared.schedule_key = BINARY NEW.schedule_key;
  IF evidence_ok <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt contact evidence is not exact';
  END IF;

  IF BINARY NEW.evidence_sha256 <> BINARY SHA2(CONCAT_WS('\n',
       'safeharbor-managed-customer-activation-v1',
       NEW.tenant_id, NEW.client_id, NEW.source_binding_id, NEW.customer_id,
       NEW.source_version, NEW.customer_receipt_id, NEW.id_tenant_key,
       NEW.identity_tenant_slug, NEW.contact_version, NEW.portal_binding_id,
       NEW.schedule_key, NEW.prepared_schedule_version_id,
       NEW.active_schedule_version_id, NEW.actor_user_id,
       NEW.id_response_sha256, NEW.recipient_sha256), 256) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activation receipt digest is invalid';
  END IF;
  SET NEW.created_at = UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_mc_activation_no_update
BEFORE UPDATE ON managed_customer_activation_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-activation-immutable-v1';
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer activation receipts are immutable';
END$$

CREATE TRIGGER trg_mc_activation_no_delete
BEFORE DELETE ON managed_customer_activation_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-activation-immutable-v1';
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'managed customer activation receipts are immutable';
END$$
DELIMITER ;

SET @mc_activation_install_lock_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'managed_customer_activation_receipts'
      AND constraint_name = 'ck_mc_activation_install_lock'
      AND constraint_type = 'CHECK') = 1,
  'ALTER TABLE managed_customer_activation_receipts DROP CHECK ck_mc_activation_install_lock',
  'DO 0'
);
PREPARE mc_activation_statement FROM @mc_activation_install_lock_ddl;
EXECUTE mc_activation_statement;
DEALLOCATE PREPARE mc_activation_statement;

-- --------------------------------------------------------
-- Managed-customer lifecycle scheduling cursor (migration 033): one fixed row of
-- round-robin metadata. It carries no approval, status or completion authority.
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS managed_customer_lifecycle_progress (
  id              TINYINT UNSIGNED NOT NULL,
  last_binding_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  updated_at      DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT ck_mc_lifecycle_progress_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO managed_customer_lifecycle_progress (id, last_binding_id, updated_at)
SELECT 1, 0, UTC_TIMESTAMP(6) FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM managed_customer_lifecycle_progress WHERE id = 1);

-- --------------------------------------------------------
-- Managed-customer lifecycle containment receipts (migration 024)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS managed_customer_lifecycle_receipts (
  id                           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                    INT UNSIGNED NOT NULL,
  client_id                    INT UNSIGNED NOT NULL,
  source_binding_id            BIGINT UNSIGNED NOT NULL,
  customer_id                  CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_event_receipt_id      BIGINT UNSIGNED NOT NULL,
  source_event_id              CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version               BIGINT UNSIGNED NOT NULL,
  source_status                ENUM('active','inactive') NOT NULL,
  action                       ENUM('contained','reactivation_blocked') NOT NULL,
  portal_binding_id            INT UNSIGNED NULL,
  portal_was_active            TINYINT(1) NOT NULL,
  portal_before_event_id       BIGINT UNSIGNED NULL,
  portal_state_event_id        BIGINT UNSIGNED NULL,
  portal_disabled_event_id     BIGINT UNSIGNED NULL,
  portal_state_sha256          CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  schedule_key                 VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_was_active          TINYINT(1) NOT NULL,
  schedule_active_version_id   INT UNSIGNED NULL,
  schedule_state_version_id    INT UNSIGNED NULL,
  schedule_disabled_version_id INT UNSIGNED NULL,
  schedule_state_sha256        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_user_id                INT UNSIGNED NOT NULL,
  source_request_sha256        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_sha256              CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at                   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mc_lifecycle_customer_version_action (customer_id, source_version, action),
  UNIQUE KEY uq_mc_lifecycle_source_event_action (source_event_receipt_id, action),
  KEY ix_mc_lifecycle_scope (tenant_id, client_id, id),
  KEY ix_mc_lifecycle_source (tenant_id, source_binding_id, source_version),
  KEY ix_mc_lifecycle_source_event (tenant_id, source_event_receipt_id),
  KEY ix_mc_lifecycle_actor (tenant_id, actor_user_id, created_at),
  KEY ix_mc_lifecycle_portal_binding (tenant_id, client_id, portal_binding_id),
  KEY ix_mc_lifecycle_portal_before (portal_before_event_id),
  KEY ix_mc_lifecycle_portal_state (portal_state_event_id),
  KEY ix_mc_lifecycle_portal_disabled (portal_disabled_event_id),
  KEY ix_mc_lifecycle_schedule_active (tenant_id, schedule_active_version_id),
  KEY ix_mc_lifecycle_schedule_state (tenant_id, schedule_state_version_id),
  KEY ix_mc_lifecycle_schedule_disabled (tenant_id, schedule_disabled_version_id),
  CONSTRAINT fk_mc_lifecycle_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_mc_lifecycle_source_binding FOREIGN KEY (tenant_id, source_binding_id)
    REFERENCES suite_customer_sync_bindings (tenant_id, id),
  CONSTRAINT fk_mc_lifecycle_source_event FOREIGN KEY (tenant_id, source_event_receipt_id)
    REFERENCES suite_customer_sync_events (tenant_id, id),
  CONSTRAINT fk_mc_lifecycle_portal_binding FOREIGN KEY (tenant_id, client_id, portal_binding_id)
    REFERENCES customer_portal_bindings (tenant_id, client_id, id),
  CONSTRAINT fk_mc_lifecycle_portal_before FOREIGN KEY (portal_before_event_id)
    REFERENCES customer_portal_binding_events (id),
  CONSTRAINT fk_mc_lifecycle_portal_state FOREIGN KEY (portal_state_event_id)
    REFERENCES customer_portal_binding_events (id),
  CONSTRAINT fk_mc_lifecycle_portal_disabled FOREIGN KEY (portal_disabled_event_id)
    REFERENCES customer_portal_binding_events (id),
  CONSTRAINT fk_mc_lifecycle_schedule_active FOREIGN KEY (tenant_id, schedule_active_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_lifecycle_schedule_state FOREIGN KEY (tenant_id, schedule_state_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_lifecycle_schedule_disabled FOREIGN KEY (tenant_id, schedule_disabled_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_lifecycle_actor FOREIGN KEY (tenant_id, actor_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_mc_lifecycle_customer CHECK (
    REGEXP_LIKE(customer_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
    AND BINARY customer_id <> BINARY _ascii'4ebaeefa-b101-47f8-ac76-e49ab309d272'
  ) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_version CHECK (source_version >= 1) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_portal_flag CHECK (portal_was_active IN (0,1)) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_schedule_flag CHECK (schedule_was_active IN (0,1)) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_schedule_key CHECK (
    BINARY schedule_key = BINARY CONCAT(_ascii'managed-weekly-v3:', customer_id)
  ) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_source_hash CHECK (
    REGEXP_LIKE(source_request_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_portal_hash CHECK (
    portal_state_sha256 IS NULL
    OR REGEXP_LIKE(portal_state_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_schedule_hash CHECK (
    schedule_state_sha256 IS NULL
    OR REGEXP_LIKE(schedule_state_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_lifecycle_evidence_hash CHECK (
    REGEXP_LIKE(evidence_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS managed_customer_lifecycle_restore_receipts (
  id                            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                     INT UNSIGNED NOT NULL,
  client_id                     INT UNSIGNED NOT NULL,
  source_binding_id             BIGINT UNSIGNED NOT NULL,
  customer_id                   CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_event_receipt_id       BIGINT UNSIGNED NOT NULL,
  source_event_id               CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version                BIGINT UNSIGNED NOT NULL,
  source_request_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_customer_receipt_id        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_customer_status            ENUM('active') NOT NULL,
  id_lifecycle_version          SMALLINT UNSIGNED NOT NULL,
  id_lifecycle_transition_id    BIGINT UNSIGNED NOT NULL,
  -- Migration 034: observed_active, the identity-only NULL report-map carrier and NULL contact facts.
  id_lifecycle_action           ENUM('restored','observed_active') NOT NULL,
  id_lifecycle_evidence_sha256  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_identity_tenant_status     ENUM('active') NOT NULL,
  id_oauth_session_version      BIGINT UNSIGNED NOT NULL,
  id_lifecycle_owned            TINYINT(1) NOT NULL,
  id_tenant_key                 VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  identity_tenant_slug          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_version               BIGINT UNSIGNED NULL,
  recipient_sha256              CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_response_generated_at      DATETIME NOT NULL,
  id_request_nonce_sha256       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_response_sha256            CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  portal_owner_receipt_id       BIGINT UNSIGNED NULL,
  portal_binding_id             INT UNSIGNED NULL,
  portal_before_event_id        BIGINT UNSIGNED NULL,
  portal_active_event_id        BIGINT UNSIGNED NULL,
  portal_restored               TINYINT(1) NOT NULL,
  portal_state_sha256           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  schedule_owner_receipt_id     BIGINT UNSIGNED NULL,
  schedule_key                  VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_before_version_id    INT UNSIGNED NULL,
  schedule_prepared_version_id  INT UNSIGNED NULL,
  contact_snapshot_id           BIGINT UNSIGNED NULL,
  schedule_active_version_id    INT UNSIGNED NULL,
  schedule_restored             TINYINT(1) NOT NULL,
  schedule_state_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_user_id                 INT UNSIGNED NOT NULL,
  evidence_sha256               CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at                    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Migration 034: signed identity-only proof metadata and the five restoration-anchor facts.
  id_proof_scope                ENUM('identity_lifecycle_only') CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  id_initial_receipt_id         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_provider_tenant_slug       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_issuer_suite_tenant_id     BIGINT UNSIGNED NULL,
  id_projection_binding_sha256  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_projection_tenant_key      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_restore_anchor_source_version BIGINT UNSIGNED NULL,
  id_restore_anchor_receipt_id  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_restore_anchor_event_id    CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  id_restore_anchor_transition_id BIGINT UNSIGNED NULL,
  id_restore_anchor_evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mc_restore_customer_version (customer_id, source_version),
  UNIQUE KEY uq_mc_restore_source_event (source_event_receipt_id),
  UNIQUE KEY uq_mc_restore_tenant_id (tenant_id, id),
  KEY ix_mc_restore_scope (tenant_id, client_id, id),
  KEY ix_mc_restore_source (tenant_id, source_binding_id, source_version),
  KEY ix_mc_restore_source_event (tenant_id, source_event_receipt_id),
  KEY ix_mc_restore_id_binding (tenant_id, client_id, id_tenant_key),
  KEY ix_mc_restore_actor (tenant_id, actor_user_id, created_at),
  KEY ix_mc_restore_portal_owner (portal_owner_receipt_id),
  KEY ix_mc_restore_portal_binding (tenant_id, client_id, portal_binding_id),
  KEY ix_mc_restore_portal_before (portal_before_event_id),
  KEY ix_mc_restore_portal_active (portal_active_event_id),
  KEY ix_mc_restore_schedule_owner (schedule_owner_receipt_id),
  KEY ix_mc_restore_schedule_before (tenant_id, schedule_before_version_id),
  KEY ix_mc_restore_schedule_prepared (tenant_id, schedule_prepared_version_id),
  KEY ix_mc_restore_contact_snapshot (tenant_id, contact_snapshot_id),
  KEY ix_mc_restore_schedule_active (tenant_id, schedule_active_version_id),
  CONSTRAINT fk_mc_restore_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_mc_restore_source_binding FOREIGN KEY (tenant_id, source_binding_id)
    REFERENCES suite_customer_sync_bindings (tenant_id, id),
  CONSTRAINT fk_mc_restore_source_event FOREIGN KEY (tenant_id, source_event_receipt_id)
    REFERENCES suite_customer_sync_events (tenant_id, id),
  CONSTRAINT fk_mc_restore_id_binding FOREIGN KEY (tenant_id, client_id, id_tenant_key)
    REFERENCES business_report_id_client_bindings (tenant_id, client_id, id_tenant_key),
  CONSTRAINT fk_mc_restore_portal_owner FOREIGN KEY (portal_owner_receipt_id)
    REFERENCES managed_customer_lifecycle_receipts (id),
  CONSTRAINT fk_mc_restore_portal_binding FOREIGN KEY (tenant_id, client_id, portal_binding_id)
    REFERENCES customer_portal_bindings (tenant_id, client_id, id),
  CONSTRAINT fk_mc_restore_portal_before FOREIGN KEY (portal_before_event_id)
    REFERENCES customer_portal_binding_events (id),
  CONSTRAINT fk_mc_restore_portal_active FOREIGN KEY (portal_active_event_id)
    REFERENCES customer_portal_binding_events (id),
  CONSTRAINT fk_mc_restore_schedule_owner FOREIGN KEY (schedule_owner_receipt_id)
    REFERENCES managed_customer_lifecycle_receipts (id),
  CONSTRAINT fk_mc_restore_schedule_before FOREIGN KEY (tenant_id, schedule_before_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_restore_schedule_prepared FOREIGN KEY (tenant_id, schedule_prepared_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_restore_contact_snapshot FOREIGN KEY (tenant_id, contact_snapshot_id)
    REFERENCES business_report_id_client_contact_snapshots (tenant_id, id),
  CONSTRAINT fk_mc_restore_schedule_active FOREIGN KEY (tenant_id, schedule_active_version_id)
    REFERENCES business_report_schedule_versions (tenant_id, id),
  CONSTRAINT fk_mc_restore_actor FOREIGN KEY (tenant_id, actor_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT ck_mc_restore_customer CHECK (
    REGEXP_LIKE(customer_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
    AND BINARY customer_id <> BINARY _ascii'4ebaeefa-b101-47f8-ac76-e49ab309d272'
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_source_event CHECK (
    REGEXP_LIKE(source_event_id, _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_source_version CHECK (source_version>=1) ENFORCED,
  CONSTRAINT ck_mc_restore_source_hash CHECK (
    REGEXP_LIKE(source_request_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_id_receipt CHECK (
    REGEXP_LIKE(id_customer_receipt_id, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_lifecycle CHECK (
    id_lifecycle_version=1 AND id_lifecycle_transition_id>=1 AND id_lifecycle_owned=0
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_lifecycle_hash CHECK (
    REGEXP_LIKE(id_lifecycle_evidence_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_oauth_version CHECK (id_oauth_session_version>=1) ENFORCED,
  CONSTRAINT ck_mc_restore_tenant_key CHECK (
    REGEXP_LIKE(id_tenant_key, _ascii'^ewid-t[1-9][0-9]{0,9}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_tenant_slug CHECK (
    REGEXP_LIKE(identity_tenant_slug, _ascii'^[a-z0-9][a-z0-9-]{0,63}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_contact_version CHECK (contact_version>=1) ENFORCED,
  CONSTRAINT ck_mc_restore_transport_hashes CHECK (
    REGEXP_LIKE(recipient_sha256, _ascii'^[0-9a-f]{64}$')
    AND REGEXP_LIKE(id_request_nonce_sha256, _ascii'^[0-9a-f]{64}$')
    AND REGEXP_LIKE(id_response_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_portal_shape CHECK (
    portal_restored IN (0,1)
    AND ((portal_binding_id IS NULL AND portal_owner_receipt_id IS NULL
          AND portal_before_event_id IS NULL AND portal_active_event_id IS NULL
          AND portal_restored=0 AND portal_state_sha256 IS NULL)
      OR (portal_binding_id IS NOT NULL AND portal_before_event_id IS NOT NULL
          AND portal_state_sha256 IS NOT NULL
          AND ((portal_restored=0 AND portal_active_event_id IS NULL)
            OR (portal_restored=1 AND portal_owner_receipt_id IS NOT NULL
                AND portal_active_event_id IS NOT NULL))))
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_portal_hash CHECK (
    portal_state_sha256 IS NULL
    OR REGEXP_LIKE(portal_state_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_schedule_key CHECK (
    BINARY schedule_key=BINARY CONCAT(_ascii'managed-weekly-v3:',customer_id)
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_schedule_shape CHECK (
    schedule_restored IN (0,1)
    AND ((schedule_before_version_id IS NULL AND schedule_owner_receipt_id IS NULL
          AND schedule_prepared_version_id IS NULL AND contact_snapshot_id IS NULL
          AND schedule_active_version_id IS NULL AND schedule_restored=0
          AND schedule_state_sha256 IS NULL)
      OR (schedule_before_version_id IS NOT NULL AND schedule_state_sha256 IS NOT NULL
          AND ((schedule_restored=0 AND schedule_prepared_version_id IS NULL
                AND contact_snapshot_id IS NULL AND schedule_active_version_id IS NULL)
            OR (schedule_restored=1 AND schedule_owner_receipt_id IS NOT NULL
                AND schedule_prepared_version_id IS NOT NULL
                AND contact_snapshot_id IS NOT NULL
                AND schedule_active_version_id IS NOT NULL))))
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_schedule_hash CHECK (
    schedule_state_sha256 IS NULL
    OR REGEXP_LIKE(schedule_state_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_evidence_hash CHECK (
    REGEXP_LIKE(evidence_sha256, _ascii'^[0-9a-f]{64}$')
  ) ENFORCED,
  CONSTRAINT ck_mc_restore_proof_scope CHECK (
    (id_proof_scope IS NULL
     AND id_lifecycle_action = 'restored'
     AND id_tenant_key IS NOT NULL AND contact_version IS NOT NULL AND recipient_sha256 IS NOT NULL
     AND id_initial_receipt_id IS NULL AND id_provider_tenant_slug IS NULL
     AND id_issuer_suite_tenant_id IS NULL AND id_projection_binding_sha256 IS NULL
     AND id_projection_tenant_key IS NULL
     AND id_restore_anchor_source_version IS NULL AND id_restore_anchor_receipt_id IS NULL
     AND id_restore_anchor_event_id IS NULL AND id_restore_anchor_transition_id IS NULL
     AND id_restore_anchor_evidence_sha256 IS NULL)
    OR (id_proof_scope IS NOT NULL AND id_proof_scope = 'identity_lifecycle_only'
     AND id_lifecycle_action IN ('restored','observed_active')
     AND id_tenant_key IS NULL AND contact_version IS NULL AND recipient_sha256 IS NULL
     AND schedule_restored = 0 AND schedule_owner_receipt_id IS NULL
     AND schedule_prepared_version_id IS NULL AND contact_snapshot_id IS NULL
     AND schedule_active_version_id IS NULL
     AND id_initial_receipt_id IS NOT NULL AND REGEXP_LIKE(id_initial_receipt_id, '^[0-9a-f]{64}$')
     AND id_provider_tenant_slug IS NOT NULL AND REGEXP_LIKE(id_provider_tenant_slug, '^[a-z0-9][a-z0-9-]{0,63}$')
     AND id_issuer_suite_tenant_id IS NOT NULL AND id_issuer_suite_tenant_id BETWEEN 1 AND 4294967295
     AND id_projection_binding_sha256 IS NOT NULL AND REGEXP_LIKE(id_projection_binding_sha256, '^[0-9a-f]{64}$')
     AND id_projection_tenant_key IS NOT NULL AND REGEXP_LIKE(id_projection_tenant_key, '^ewid-t[1-9][0-9]{0,9}$')
     AND id_restore_anchor_source_version IS NOT NULL AND id_restore_anchor_source_version >= 2
     AND id_restore_anchor_source_version <= source_version
     AND id_restore_anchor_receipt_id IS NOT NULL AND REGEXP_LIKE(id_restore_anchor_receipt_id, '^[0-9a-f]{64}$')
     AND id_restore_anchor_event_id IS NOT NULL
     AND REGEXP_LIKE(id_restore_anchor_event_id, '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
     AND id_restore_anchor_transition_id IS NOT NULL AND id_restore_anchor_transition_id >= 1
     AND id_restore_anchor_evidence_sha256 IS NOT NULL AND REGEXP_LIKE(id_restore_anchor_evidence_sha256, '^[0-9a-f]{64}$'))
  ) ENFORCED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TRIGGER IF EXISTS trg_mc_lifecycle_before_insert;
DROP TRIGGER IF EXISTS trg_mc_lifecycle_no_update;
DROP TRIGGER IF EXISTS trg_mc_lifecycle_no_delete;
DROP TRIGGER IF EXISTS trg_mc_restore_before_insert;
DROP TRIGGER IF EXISTS trg_mc_restore_no_update;
DROP TRIGGER IF EXISTS trg_mc_restore_no_delete;

DELIMITER $$
CREATE TRIGGER trg_mc_lifecycle_before_insert
BEFORE INSERT ON managed_customer_lifecycle_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-lifecycle-receipt-v1';
  DECLARE actor_matches INT DEFAULT 0;
  DECLARE source_matches INT DEFAULT 0;
  DECLARE inactive_history INT DEFAULT 0;
  DECLARE portal_matches INT DEFAULT 0;
  DECLARE portal_history INT DEFAULT 0;
  DECLARE schedule_matches INT DEFAULT 0;
  DECLARE schedule_history INT DEFAULT 0;
  DECLARE expected_portal_hash CHAR(64) DEFAULT NULL;
  DECLARE expected_schedule_hash CHAR(64) DEFAULT NULL;
  DECLARE expected_evidence_hash CHAR(64) DEFAULT NULL;

  IF NOT REGEXP_LIKE(
       NEW.customer_id,
       _ascii'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
     )
     OR BINARY NEW.customer_id=BINARY _ascii'4ebaeefa-b101-47f8-ac76-e49ab309d272'
     OR BINARY NEW.schedule_key<>BINARY CONCAT(_ascii'managed-weekly-v3:',NEW.customer_id) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Lifecycle receipt customer or schedule key is invalid';
  END IF;

  SELECT COUNT(*) INTO actor_matches
    FROM users
   WHERE tenant_id=NEW.tenant_id AND id=NEW.actor_user_id
     AND is_active=1 AND role IN ('owner','admin');
  IF actor_matches <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Lifecycle actor must be an active owner or admin';
  END IF;
  SELECT COUNT(*) INTO source_matches
    FROM suite_customer_sync_bindings binding
    JOIN suite_customer_sync_events receipt
      ON receipt.tenant_id=binding.tenant_id
     AND receipt.id=NEW.source_event_receipt_id
     AND receipt.binding_id=binding.id
   WHERE binding.tenant_id=NEW.tenant_id
     AND binding.id=NEW.source_binding_id
     AND binding.client_id=NEW.client_id
     AND BINARY binding.customer_id=BINARY NEW.customer_id
     AND binding.source_version=NEW.source_version
     AND binding.status=NEW.source_status
     AND BINARY binding.last_event_id=BINARY NEW.source_event_id
     AND BINARY binding.last_request_sha256=BINARY NEW.source_request_sha256
     AND BINARY receipt.event_id=BINARY NEW.source_event_id
     AND receipt.source_version=NEW.source_version
     AND receipt.status=NEW.source_status
     AND BINARY receipt.request_sha256=BINARY NEW.source_request_sha256;
  IF source_matches <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Lifecycle receipt must match the exact current source event';
  END IF;
  SELECT COUNT(*) INTO inactive_history
    FROM suite_customer_sync_events
   WHERE tenant_id=NEW.tenant_id AND binding_id=NEW.source_binding_id
     AND status='inactive';
  IF NOT (
       (NEW.action='contained' AND NEW.source_status='inactive')
    OR (NEW.action='reactivation_blocked' AND NEW.source_status='active' AND inactive_history>0)
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Lifecycle action does not match immutable source history';
  END IF;

  IF NEW.portal_binding_id IS NULL THEN
    SELECT COUNT(*) INTO portal_history
      FROM customer_portal_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id;
    IF portal_history<>0 OR NEW.portal_was_active<>0
       OR NEW.portal_before_event_id IS NOT NULL
       OR NEW.portal_state_event_id IS NOT NULL
       OR NEW.portal_disabled_event_id IS NOT NULL
       OR NEW.portal_state_sha256 IS NOT NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Lifecycle portal-absence evidence is inconsistent';
    END IF;
  ELSE
    SELECT COUNT(*), MAX(SHA2(CAST(state_event.snapshot_json AS CHAR),256))
      INTO portal_matches, expected_portal_hash
      FROM customer_portal_bindings portal
      JOIN customer_portal_binding_events state_event
        ON state_event.id=NEW.portal_state_event_id
       AND state_event.tenant_id=portal.tenant_id
       AND state_event.client_id=portal.client_id
       AND state_event.binding_id=portal.id
     WHERE portal.tenant_id=NEW.tenant_id
       AND portal.client_id=NEW.client_id
       AND portal.id=NEW.portal_binding_id
       AND portal.status='disabled'
       AND state_event.id=(
         SELECT MAX(latest_event.id)
           FROM customer_portal_binding_events latest_event
          WHERE latest_event.tenant_id=portal.tenant_id
            AND latest_event.client_id=portal.client_id
            AND latest_event.binding_id=portal.id
       );
    IF portal_matches<>1 OR NEW.portal_before_event_id IS NULL
       OR NEW.portal_state_event_id IS NULL
       OR NEW.portal_state_sha256 IS NULL
       OR BINARY expected_portal_hash<>BINARY NEW.portal_state_sha256 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Lifecycle portal state evidence is inconsistent';
    END IF;
    IF NEW.portal_was_active=1 THEN
      SELECT COUNT(*) INTO portal_matches
        FROM customer_portal_binding_events disabled_event
       WHERE disabled_event.id=NEW.portal_disabled_event_id
         AND disabled_event.id=NEW.portal_state_event_id
         AND disabled_event.event_kind='disabled'
         AND disabled_event.from_status='active'
         AND disabled_event.to_status='disabled'
         AND NEW.portal_before_event_id=(
           SELECT MAX(before_event.id)
             FROM customer_portal_binding_events before_event
            WHERE before_event.tenant_id=disabled_event.tenant_id
              AND before_event.client_id=disabled_event.client_id
              AND before_event.binding_id=disabled_event.binding_id
              AND before_event.id<disabled_event.id
         );
      IF portal_matches<>1 THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Lifecycle portal transition evidence is inconsistent';
      END IF;
    ELSEIF NEW.portal_disabled_event_id IS NOT NULL
       OR NEW.portal_before_event_id<>NEW.portal_state_event_id THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Lifecycle receipt claims an unperformed portal transition';
    END IF;
  END IF;

  IF NEW.schedule_state_version_id IS NULL THEN
    SELECT COUNT(*) INTO schedule_history
      FROM business_report_schedule_versions
     WHERE tenant_id=NEW.tenant_id AND BINARY schedule_key=BINARY NEW.schedule_key;
    IF schedule_history<>0 OR NEW.schedule_was_active<>0
       OR NEW.schedule_active_version_id IS NOT NULL
       OR NEW.schedule_disabled_version_id IS NOT NULL
       OR NEW.schedule_state_sha256 IS NOT NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Lifecycle report-schedule absence evidence is inconsistent';
    END IF;
  ELSE
    SELECT COUNT(*), MAX(SHA2(CONCAT(
             'safeharbor-managed-customer-schedule-state-v1','\n',schedule.id,'\n',schedule.tenant_id,
             '\n',schedule.schedule_key,'\n',schedule.version_no,'\n',schedule.definition_version_id,
             '\n',schedule.client_id,'\n',schedule.recipient_email,'\n',schedule.schedule_timezone,
             '\n',schedule.delivery_weekday,'\n',schedule.delivery_local_time,'\n',schedule.canary,
             '\n',schedule.status,'\n',schedule.created_by_user_id,'\n',schedule.reason
           ),256))
      INTO schedule_matches, expected_schedule_hash
      FROM business_report_schedule_versions schedule
     WHERE schedule.tenant_id=NEW.tenant_id
       AND schedule.id=NEW.schedule_state_version_id
       AND schedule.client_id=NEW.client_id
       AND BINARY schedule.schedule_key=BINARY NEW.schedule_key
       AND schedule.status='disabled'
       AND schedule.version_no=(
         SELECT MAX(latest.version_no)
           FROM business_report_schedule_versions latest
          WHERE latest.tenant_id=schedule.tenant_id
            AND BINARY latest.schedule_key=BINARY schedule.schedule_key
       );
    IF schedule_matches<>1 OR NEW.schedule_state_sha256 IS NULL
       OR BINARY expected_schedule_hash<>BINARY NEW.schedule_state_sha256 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Lifecycle report-schedule state evidence is inconsistent';
    END IF;
    IF NEW.schedule_was_active=1 THEN
      SELECT COUNT(*) INTO schedule_matches
        FROM business_report_schedule_versions disabled_schedule
        JOIN business_report_schedule_versions active_schedule
          ON active_schedule.tenant_id=disabled_schedule.tenant_id
         AND active_schedule.id=NEW.schedule_active_version_id
         AND active_schedule.schedule_key=disabled_schedule.schedule_key
         AND active_schedule.version_no=disabled_schedule.version_no-1
         AND active_schedule.status='active'
       WHERE disabled_schedule.tenant_id=NEW.tenant_id
         AND disabled_schedule.id=NEW.schedule_disabled_version_id
         AND disabled_schedule.id=NEW.schedule_state_version_id
         AND disabled_schedule.status='disabled';
      IF schedule_matches<>1 THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Lifecycle report-schedule transition evidence is inconsistent';
      END IF;
    ELSEIF NEW.schedule_active_version_id IS NOT NULL
       OR NEW.schedule_disabled_version_id IS NOT NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Lifecycle receipt claims an unperformed report transition';
    END IF;
  END IF;

  SET expected_evidence_hash=SHA2(CONCAT(
    'safeharbor-managed-customer-lifecycle-v1','\n',NEW.tenant_id,'\n',NEW.client_id,
    '\n',NEW.source_binding_id,'\n',NEW.customer_id,'\n',NEW.source_event_receipt_id,
    '\n',NEW.source_event_id,'\n',NEW.source_version,'\n',NEW.source_status,'\n',NEW.action,
    '\n',COALESCE(CAST(NEW.portal_binding_id AS CHAR),'-'),'\n',NEW.portal_was_active,
    '\n',COALESCE(CAST(NEW.portal_before_event_id AS CHAR),'-'),
    '\n',COALESCE(CAST(NEW.portal_state_event_id AS CHAR),'-'),
    '\n',COALESCE(CAST(NEW.portal_disabled_event_id AS CHAR),'-'),
    '\n',COALESCE(NEW.portal_state_sha256,'-'),'\n',NEW.schedule_key,
    '\n',NEW.schedule_was_active,
    '\n',COALESCE(CAST(NEW.schedule_active_version_id AS CHAR),'-'),
    '\n',COALESCE(CAST(NEW.schedule_state_version_id AS CHAR),'-'),
    '\n',COALESCE(CAST(NEW.schedule_disabled_version_id AS CHAR),'-'),
    '\n',COALESCE(NEW.schedule_state_sha256,'-'),'\n',NEW.actor_user_id,
    '\n',NEW.source_request_sha256
  ),256);
  IF BINARY expected_evidence_hash<>BINARY NEW.evidence_sha256 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Lifecycle evidence digest does not match exact facts';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_mc_lifecycle_no_update
BEFORE UPDATE ON managed_customer_lifecycle_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-lifecycle-immutable-v1';
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Managed-customer lifecycle receipts are immutable';
END$$

CREATE TRIGGER trg_mc_lifecycle_no_delete
BEFORE DELETE ON managed_customer_lifecycle_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-lifecycle-immutable-v1';
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Managed-customer lifecycle receipts are immutable';
END$$

CREATE TRIGGER trg_mc_restore_before_insert
BEFORE INSERT ON managed_customer_lifecycle_restore_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-lifecycle-restore-receipt-v3';
  DECLARE actor_matches INT DEFAULT 0;
  DECLARE source_matches INT DEFAULT 0;
  DECLARE inactive_history INT DEFAULT 0;
  DECLARE id_binding_matches INT DEFAULT 0;
  DECLARE id_binding_present INT DEFAULT 0;
  DECLARE provider_matches INT DEFAULT 0;
  DECLARE anchor_matches INT DEFAULT 0;
  DECLARE later_inactive INT DEFAULT 0;
  DECLARE portal_owner_matches INT DEFAULT 0;
  DECLARE portal_state_matches INT DEFAULT 0;
  DECLARE schedule_owner_matches INT DEFAULT 0;
  DECLARE schedule_state_matches INT DEFAULT 0;
  DECLARE expected_portal_hash CHAR(64) DEFAULT NULL;
  DECLARE expected_schedule_hash CHAR(64) DEFAULT NULL;
  DECLARE expected_evidence_hash CHAR(64) DEFAULT NULL;

  IF NEW.id_customer_status<>'active' OR NEW.id_lifecycle_version<>1
     OR NOT ((NEW.id_proof_scope IS NULL AND NEW.id_lifecycle_action='restored')
          OR (NEW.id_proof_scope IS NOT NULL AND NEW.id_proof_scope='identity_lifecycle_only'
              AND NEW.id_lifecycle_action IN ('restored','observed_active')))
     OR NEW.id_identity_tenant_status<>'active' OR NEW.id_lifecycle_owned<>0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT='Restore receipt requires exact active restored-only ID evidence';
  END IF;
  SELECT COUNT(*) INTO actor_matches
    FROM users
   WHERE tenant_id=NEW.tenant_id AND id=NEW.actor_user_id
     AND is_active=1 AND role IN ('owner','admin');
  IF actor_matches<>1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT='Restore actor must be an active owner or admin';
  END IF;
  SELECT COUNT(*) INTO source_matches
    FROM suite_customer_sync_bindings binding
    JOIN suite_customer_sync_events receipt
      ON receipt.tenant_id=binding.tenant_id
     AND receipt.id=NEW.source_event_receipt_id
     AND receipt.binding_id=binding.id
   WHERE binding.tenant_id=NEW.tenant_id AND binding.id=NEW.source_binding_id
     AND binding.client_id=NEW.client_id
     AND BINARY binding.customer_id=BINARY NEW.customer_id
     AND binding.source_version=NEW.source_version AND binding.status='active'
     AND BINARY binding.last_event_id=BINARY NEW.source_event_id
     AND BINARY binding.last_request_sha256=BINARY NEW.source_request_sha256
     AND BINARY receipt.event_id=BINARY NEW.source_event_id
     AND receipt.source_version=NEW.source_version AND receipt.status='active'
     AND BINARY receipt.request_sha256=BINARY NEW.source_request_sha256;
  SELECT COUNT(*) INTO inactive_history
    FROM suite_customer_sync_events
   WHERE tenant_id=NEW.tenant_id AND binding_id=NEW.source_binding_id
     AND status='inactive';
  IF source_matches<>1 OR inactive_history<1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT='Restore receipt must match the current active source after inactive history';
  END IF;
  IF NEW.id_proof_scope IS NULL THEN
    SELECT COUNT(*) INTO id_binding_matches
      FROM business_report_id_client_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id
       AND BINARY id_tenant_key=BINARY NEW.id_tenant_key
       AND BINARY id_tenant_slug=BINARY NEW.identity_tenant_slug;
    IF id_binding_matches<>1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore receipt ID mapping is not exact';
    END IF;
  ELSE
    SELECT COUNT(*) INTO id_binding_present
      FROM business_report_id_client_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id;
    SELECT COUNT(*) INTO id_binding_matches
      FROM business_report_id_client_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id
       AND BINARY id_tenant_key=BINARY NEW.id_projection_tenant_key
       AND BINARY id_tenant_slug=BINARY NEW.identity_tenant_slug;
    IF id_binding_present<>id_binding_matches THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore receipt ID mapping is not exact';
    END IF;
    SELECT COUNT(*) INTO provider_matches
      FROM tenants
     WHERE id=NEW.tenant_id AND BINARY slug=BINARY NEW.id_provider_tenant_slug;
    IF provider_matches<>1
       OR (BINARY NEW.id_provider_tenant_slug<>BINARY '8west' AND NOT EXISTS (
         SELECT 1 FROM suite_managed_providers provider
          WHERE provider.tenant_id=NEW.tenant_id
            AND BINARY provider.provider_slug=BINARY NEW.id_provider_tenant_slug
            AND provider.issuer_tenant_id=NEW.id_issuer_suite_tenant_id)) THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore receipt provider or issuer is not exact';
    END IF;
    SELECT COUNT(*) INTO anchor_matches
      FROM suite_customer_sync_events anchor_event
      JOIN suite_customer_sync_events before_anchor
        ON before_anchor.tenant_id=anchor_event.tenant_id
       AND before_anchor.binding_id=anchor_event.binding_id
       AND before_anchor.source_version=anchor_event.source_version-1
       AND before_anchor.status='inactive'
     WHERE anchor_event.tenant_id=NEW.tenant_id AND anchor_event.binding_id=NEW.source_binding_id
       AND BINARY anchor_event.event_id=BINARY NEW.id_restore_anchor_event_id
       AND anchor_event.source_version=NEW.id_restore_anchor_source_version
       AND anchor_event.status='active';
    SELECT COUNT(*) INTO later_inactive
      FROM suite_customer_sync_events
     WHERE tenant_id=NEW.tenant_id AND binding_id=NEW.source_binding_id
       AND source_version>NEW.id_restore_anchor_source_version AND status='inactive';
    IF anchor_matches<>1 OR later_inactive<>0
       OR NEW.id_restore_anchor_source_version>NEW.source_version
       OR (NEW.id_lifecycle_action='restored'
           AND NOT (NEW.id_restore_anchor_source_version<=>NEW.source_version
             AND NEW.id_restore_anchor_receipt_id<=>NEW.id_customer_receipt_id
             AND NEW.id_restore_anchor_event_id<=>NEW.source_event_id
             AND NEW.id_restore_anchor_transition_id<=>NEW.id_lifecycle_transition_id
             AND NEW.id_restore_anchor_evidence_sha256<=>NEW.id_lifecycle_evidence_sha256))
       OR (NEW.id_lifecycle_action='observed_active'
           AND COALESCE(NEW.id_restore_anchor_source_version>=NEW.source_version
             OR NEW.id_restore_anchor_transition_id>=NEW.id_lifecycle_transition_id, TRUE)) THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore receipt anchor does not match local history';
    END IF;
  END IF;

  IF NEW.portal_owner_receipt_id IS NOT NULL THEN
    SELECT COUNT(*) INTO portal_owner_matches
      FROM managed_customer_lifecycle_receipts owner_receipt
     WHERE owner_receipt.id=NEW.portal_owner_receipt_id
       AND owner_receipt.tenant_id=NEW.tenant_id
       AND owner_receipt.client_id=NEW.client_id
       AND owner_receipt.source_binding_id=NEW.source_binding_id
       AND BINARY owner_receipt.customer_id=BINARY NEW.customer_id
       AND owner_receipt.portal_was_active=1
       AND owner_receipt.portal_binding_id=NEW.portal_binding_id;
    IF portal_owner_matches<>1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore portal ownership evidence is not exact';
    END IF;
  END IF;
  IF NEW.portal_binding_id IS NULL THEN
    SELECT COUNT(*) INTO portal_state_matches
      FROM customer_portal_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id;
    IF portal_state_matches<>0 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore portal absence is not exact';
    END IF;
  ELSE
    SELECT COUNT(*),MAX(SHA2(CAST(before_event.snapshot_json AS CHAR),256))
      INTO portal_state_matches,expected_portal_hash
      FROM customer_portal_bindings portal
      JOIN customer_portal_binding_events before_event
        ON before_event.id=NEW.portal_before_event_id
       AND before_event.tenant_id=portal.tenant_id
       AND before_event.client_id=portal.client_id
       AND before_event.binding_id=portal.id
     WHERE portal.tenant_id=NEW.tenant_id AND portal.client_id=NEW.client_id
       AND portal.id=NEW.portal_binding_id
       AND BINARY portal.identity_tenant_slug=BINARY NEW.identity_tenant_slug;
    IF portal_state_matches<>1
       OR BINARY expected_portal_hash<>BINARY NEW.portal_state_sha256 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore portal state evidence is not exact';
    END IF;
    IF NEW.portal_restored=1 THEN
      SELECT COUNT(*) INTO portal_state_matches
        FROM customer_portal_bindings portal
        JOIN customer_portal_binding_events active_event
          ON active_event.id=NEW.portal_active_event_id
         AND active_event.tenant_id=portal.tenant_id
         AND active_event.client_id=portal.client_id
         AND active_event.binding_id=portal.id
       WHERE portal.tenant_id=NEW.tenant_id AND portal.client_id=NEW.client_id
         AND portal.id=NEW.portal_binding_id AND portal.status='active'
         AND active_event.event_kind='enabled'
         AND active_event.from_status='disabled' AND active_event.to_status='active'
         AND active_event.actor_user_id=NEW.actor_user_id
         AND active_event.id=(SELECT MAX(latest.id)
                                FROM customer_portal_binding_events latest
                               WHERE latest.tenant_id=portal.tenant_id
                                 AND latest.client_id=portal.client_id
                                 AND latest.binding_id=portal.id)
         AND EXISTS (
           SELECT 1 FROM managed_customer_lifecycle_receipts owner_receipt
            WHERE owner_receipt.id=NEW.portal_owner_receipt_id
              AND owner_receipt.portal_state_event_id=NEW.portal_before_event_id
              AND BINARY owner_receipt.portal_state_sha256=BINARY NEW.portal_state_sha256
         );
    ELSE
      SELECT COUNT(*) INTO portal_state_matches
        FROM customer_portal_bindings portal
       WHERE portal.tenant_id=NEW.tenant_id AND portal.client_id=NEW.client_id
         AND portal.id=NEW.portal_binding_id AND portal.status='disabled'
         AND NEW.portal_before_event_id=(SELECT MAX(latest.id)
                                          FROM customer_portal_binding_events latest
                                         WHERE latest.tenant_id=portal.tenant_id
                                           AND latest.client_id=portal.client_id
                                           AND latest.binding_id=portal.id);
      IF portal_state_matches=0 THEN
        SELECT COUNT(*) INTO portal_state_matches
          FROM customer_portal_bindings portal
         WHERE portal.tenant_id=NEW.tenant_id AND portal.client_id=NEW.client_id
           AND portal.id=NEW.portal_binding_id AND portal.status='active'
           AND NEW.portal_owner_receipt_id IS NULL AND NEW.portal_active_event_id IS NULL
           AND NEW.portal_before_event_id=(SELECT MAX(latest.id)
                                            FROM customer_portal_binding_events latest
                                           WHERE latest.tenant_id=portal.tenant_id
                                             AND latest.client_id=portal.client_id
                                             AND latest.binding_id=portal.id)
           AND NOT EXISTS (
             SELECT 1 FROM managed_customer_lifecycle_receipts owner_receipt
              WHERE owner_receipt.tenant_id=NEW.tenant_id
                AND owner_receipt.client_id=NEW.client_id
                AND owner_receipt.source_binding_id=NEW.source_binding_id
                AND BINARY owner_receipt.customer_id=BINARY NEW.customer_id
                AND owner_receipt.portal_was_active=1
                AND owner_receipt.portal_binding_id=portal.id
                AND owner_receipt.portal_state_event_id=NEW.portal_before_event_id
                AND BINARY owner_receipt.portal_state_sha256=BINARY NEW.portal_state_sha256
           );
      END IF;
    END IF;
    IF portal_state_matches<>1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore portal transition or preserved hold is not exact';
    END IF;
  END IF;

  IF NEW.schedule_owner_receipt_id IS NOT NULL THEN
    SELECT COUNT(*) INTO schedule_owner_matches
      FROM managed_customer_lifecycle_receipts owner_receipt
     WHERE owner_receipt.id=NEW.schedule_owner_receipt_id
       AND owner_receipt.tenant_id=NEW.tenant_id
       AND owner_receipt.client_id=NEW.client_id
       AND owner_receipt.source_binding_id=NEW.source_binding_id
       AND BINARY owner_receipt.customer_id=BINARY NEW.customer_id
       AND owner_receipt.schedule_was_active=1
       AND BINARY owner_receipt.schedule_key=BINARY NEW.schedule_key;
    IF schedule_owner_matches<>1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore schedule ownership evidence is not exact';
    END IF;
  END IF;
  IF NEW.schedule_before_version_id IS NULL THEN
    SELECT COUNT(*) INTO schedule_state_matches
      FROM business_report_schedule_versions
     WHERE tenant_id=NEW.tenant_id
       AND BINARY schedule_key=BINARY NEW.schedule_key;
    IF schedule_state_matches<>0 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore schedule absence is not exact';
    END IF;
  ELSE
    SELECT COUNT(*),MAX(SHA2(CONCAT(
             'safeharbor-managed-customer-schedule-state-v1','\n',schedule.id,
             '\n',schedule.tenant_id,'\n',schedule.schedule_key,'\n',schedule.version_no,
             '\n',schedule.definition_version_id,'\n',schedule.client_id,
             '\n',schedule.recipient_email,'\n',schedule.schedule_timezone,
             '\n',schedule.delivery_weekday,'\n',schedule.delivery_local_time,
             '\n',schedule.canary,'\n',schedule.status,'\n',schedule.created_by_user_id,
             '\n',schedule.reason
           ),256))
      INTO schedule_state_matches,expected_schedule_hash
      FROM business_report_schedule_versions schedule
     WHERE schedule.tenant_id=NEW.tenant_id AND schedule.id=NEW.schedule_before_version_id
       AND schedule.client_id=NEW.client_id
       AND BINARY schedule.schedule_key=BINARY NEW.schedule_key
       AND schedule.status='disabled';
    IF schedule_state_matches=0 AND NEW.schedule_restored=0 THEN
      SELECT COUNT(*),MAX(SHA2(CONCAT(
               'safeharbor-managed-customer-schedule-state-v1','\n',schedule.id,
               '\n',schedule.tenant_id,'\n',schedule.schedule_key,'\n',schedule.version_no,
               '\n',schedule.definition_version_id,'\n',schedule.client_id,
               '\n',schedule.recipient_email,'\n',schedule.schedule_timezone,
               '\n',schedule.delivery_weekday,'\n',schedule.delivery_local_time,
               '\n',schedule.canary,'\n',schedule.status,'\n',schedule.created_by_user_id,
               '\n',schedule.reason
             ),256))
        INTO schedule_state_matches,expected_schedule_hash
        FROM business_report_schedule_versions schedule
       WHERE schedule.tenant_id=NEW.tenant_id AND schedule.id=NEW.schedule_before_version_id
         AND schedule.client_id=NEW.client_id
         AND BINARY schedule.schedule_key=BINARY NEW.schedule_key
         AND schedule.status='active';
    END IF;
    IF schedule_state_matches<>1
       OR BINARY expected_schedule_hash<>BINARY NEW.schedule_state_sha256 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore schedule state evidence is not exact';
    END IF;
    IF NEW.schedule_restored=1 THEN
      SELECT COUNT(*) INTO schedule_state_matches
        FROM business_report_schedule_versions before_schedule
        JOIN business_report_schedule_versions prepared
          ON prepared.tenant_id=before_schedule.tenant_id
         AND prepared.id=NEW.schedule_prepared_version_id
         AND BINARY prepared.schedule_key=BINARY before_schedule.schedule_key
         AND prepared.version_no=before_schedule.version_no+1
         AND prepared.definition_version_id=before_schedule.definition_version_id
         AND prepared.client_id=before_schedule.client_id
         AND prepared.schedule_timezone=before_schedule.schedule_timezone
         AND prepared.delivery_weekday=before_schedule.delivery_weekday
         AND prepared.delivery_local_time=before_schedule.delivery_local_time
         AND prepared.canary=before_schedule.canary AND prepared.status='disabled'
         AND prepared.created_by_user_id=NEW.actor_user_id
        JOIN business_report_id_client_contact_snapshots contact
          ON contact.tenant_id=prepared.tenant_id
         AND contact.id=NEW.contact_snapshot_id
         AND contact.schedule_version_id=prepared.id
         AND contact.client_id=NEW.client_id
         AND BINARY contact.id_tenant_key=BINARY NEW.id_tenant_key
         AND contact.contact_version=NEW.contact_version
         AND SHA2(contact.recipient_email,256)=NEW.recipient_sha256
         AND contact.response_generated_at=NEW.id_response_generated_at
         AND BINARY contact.request_nonce_sha256=BINARY NEW.id_request_nonce_sha256
         AND BINARY contact.response_sha256=BINARY NEW.id_response_sha256
         AND contact.created_by_user_id=NEW.actor_user_id
        JOIN business_report_schedule_versions active_schedule
          ON active_schedule.tenant_id=prepared.tenant_id
         AND active_schedule.id=NEW.schedule_active_version_id
         AND BINARY active_schedule.schedule_key=BINARY prepared.schedule_key
         AND active_schedule.version_no=prepared.version_no+1
         AND active_schedule.definition_version_id=prepared.definition_version_id
         AND active_schedule.client_id=prepared.client_id
         AND BINARY active_schedule.recipient_email=BINARY prepared.recipient_email
         AND active_schedule.schedule_timezone=prepared.schedule_timezone
         AND active_schedule.delivery_weekday=prepared.delivery_weekday
         AND active_schedule.delivery_local_time=prepared.delivery_local_time
         AND active_schedule.canary=prepared.canary AND active_schedule.status='active'
         AND active_schedule.created_by_user_id=NEW.actor_user_id
       WHERE before_schedule.tenant_id=NEW.tenant_id
         AND before_schedule.id=NEW.schedule_before_version_id
         AND before_schedule.status='disabled'
         AND active_schedule.version_no=(SELECT MAX(latest.version_no)
                                           FROM business_report_schedule_versions latest
                                          WHERE latest.tenant_id=NEW.tenant_id
                                            AND BINARY latest.schedule_key=BINARY NEW.schedule_key)
         AND EXISTS (
           SELECT 1 FROM managed_customer_lifecycle_receipts owner_receipt
            WHERE owner_receipt.id=NEW.schedule_owner_receipt_id
              AND owner_receipt.schedule_state_version_id=NEW.schedule_before_version_id
              AND BINARY owner_receipt.schedule_state_sha256=BINARY NEW.schedule_state_sha256
         );
    ELSE
      SELECT COUNT(*) INTO schedule_state_matches
        FROM business_report_schedule_versions schedule
       WHERE schedule.tenant_id=NEW.tenant_id
         AND schedule.id=NEW.schedule_before_version_id
         AND schedule.status='disabled'
         AND schedule.version_no=(SELECT MAX(latest.version_no)
                                    FROM business_report_schedule_versions latest
                                   WHERE latest.tenant_id=NEW.tenant_id
                                     AND BINARY latest.schedule_key=BINARY NEW.schedule_key);
      IF schedule_state_matches=0 THEN
        SELECT COUNT(*) INTO schedule_state_matches
          FROM business_report_schedule_versions schedule
         WHERE schedule.tenant_id=NEW.tenant_id
           AND schedule.id=NEW.schedule_before_version_id
           AND schedule.client_id=NEW.client_id
           AND BINARY schedule.schedule_key=BINARY NEW.schedule_key
           AND schedule.status='active'
           AND NEW.schedule_owner_receipt_id IS NULL AND NEW.schedule_prepared_version_id IS NULL
           AND NEW.contact_snapshot_id IS NULL AND NEW.schedule_active_version_id IS NULL
           AND schedule.version_no=(SELECT MAX(latest.version_no)
                                      FROM business_report_schedule_versions latest
                                     WHERE latest.tenant_id=NEW.tenant_id
                                       AND BINARY latest.schedule_key=BINARY NEW.schedule_key)
           AND NOT EXISTS (
             SELECT 1 FROM managed_customer_lifecycle_receipts owner_receipt
              WHERE owner_receipt.tenant_id=NEW.tenant_id
                AND owner_receipt.client_id=NEW.client_id
                AND owner_receipt.source_binding_id=NEW.source_binding_id
                AND BINARY owner_receipt.customer_id=BINARY NEW.customer_id
                AND owner_receipt.schedule_was_active=1
                AND BINARY owner_receipt.schedule_key=BINARY NEW.schedule_key
                AND owner_receipt.schedule_state_version_id=NEW.schedule_before_version_id
                AND BINARY owner_receipt.schedule_state_sha256=BINARY NEW.schedule_state_sha256
           );
      END IF;
    END IF;
    IF schedule_state_matches<>1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT='Restore schedule transition or preserved hold is not exact';
    END IF;
  END IF;

  IF NEW.id_proof_scope IS NULL THEN
    SET expected_evidence_hash=SHA2(CONCAT(
      'safeharbor-managed-customer-lifecycle-restore-v1','\n',NEW.tenant_id,
      '\n',NEW.client_id,'\n',NEW.source_binding_id,'\n',NEW.customer_id,
      '\n',NEW.source_event_receipt_id,'\n',NEW.source_event_id,'\n',NEW.source_version,
      '\n',NEW.source_request_sha256,'\n',NEW.id_customer_receipt_id,
      '\n',NEW.id_customer_status,'\n',NEW.id_lifecycle_version,
      '\n',NEW.id_lifecycle_transition_id,'\n',NEW.id_lifecycle_action,
      '\n',NEW.id_lifecycle_evidence_sha256,'\n',NEW.id_identity_tenant_status,
      '\n',NEW.id_oauth_session_version,'\n',NEW.id_lifecycle_owned,
      '\n',NEW.id_tenant_key,'\n',NEW.identity_tenant_slug,'\n',NEW.contact_version,
      '\n',NEW.recipient_sha256,'\n',CAST(NEW.id_response_generated_at AS CHAR),
      '\n',NEW.id_request_nonce_sha256,'\n',NEW.id_response_sha256,
      '\n',COALESCE(CAST(NEW.portal_owner_receipt_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.portal_binding_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.portal_before_event_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.portal_active_event_id AS CHAR),'-'),
      '\n',NEW.portal_restored,'\n',COALESCE(NEW.portal_state_sha256,'-'),
      '\n',COALESCE(CAST(NEW.schedule_owner_receipt_id AS CHAR),'-'),
      '\n',NEW.schedule_key,
      '\n',COALESCE(CAST(NEW.schedule_before_version_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.schedule_prepared_version_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.contact_snapshot_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.schedule_active_version_id AS CHAR),'-'),
      '\n',NEW.schedule_restored,'\n',COALESCE(NEW.schedule_state_sha256,'-'),
      '\n',NEW.actor_user_id
    ),256);
  ELSE
    SET expected_evidence_hash=SHA2(CONCAT(
      'safeharbor-managed-customer-lifecycle-identity-restore-v1','\n',NEW.tenant_id,
      '\n',NEW.client_id,'\n',NEW.source_binding_id,'\n',NEW.customer_id,
      '\n',NEW.source_event_receipt_id,'\n',NEW.source_event_id,'\n',NEW.source_version,
      '\n',NEW.source_request_sha256,'\n',NEW.id_proof_scope,
      '\n',NEW.id_customer_receipt_id,'\n',NEW.id_initial_receipt_id,
      '\n',NEW.id_customer_status,'\n',NEW.id_lifecycle_version,
      '\n',NEW.id_lifecycle_transition_id,'\n',NEW.id_lifecycle_action,
      '\n',NEW.id_lifecycle_evidence_sha256,'\n',NEW.id_identity_tenant_status,
      '\n',NEW.id_oauth_session_version,'\n',NEW.id_lifecycle_owned,
      '\n',NEW.id_projection_tenant_key,'\n',NEW.identity_tenant_slug,
      '\n',NEW.id_provider_tenant_slug,'\n',NEW.id_issuer_suite_tenant_id,
      '\n',NEW.id_projection_binding_sha256,
      '\n',NEW.id_restore_anchor_source_version,'\n',NEW.id_restore_anchor_receipt_id,
      '\n',NEW.id_restore_anchor_event_id,'\n',NEW.id_restore_anchor_transition_id,
      '\n',NEW.id_restore_anchor_evidence_sha256,
      '\n',CAST(NEW.id_response_generated_at AS CHAR),
      '\n',NEW.id_request_nonce_sha256,'\n',NEW.id_response_sha256,
      '\n',COALESCE(CAST(NEW.portal_owner_receipt_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.portal_binding_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.portal_before_event_id AS CHAR),'-'),
      '\n',COALESCE(CAST(NEW.portal_active_event_id AS CHAR),'-'),
      '\n',NEW.portal_restored,'\n',COALESCE(NEW.portal_state_sha256,'-'),
      '\n',NEW.schedule_key,
      '\n',COALESCE(CAST(NEW.schedule_before_version_id AS CHAR),'-'),
      '\n',NEW.schedule_restored,'\n',COALESCE(NEW.schedule_state_sha256,'-'),
      '\n',NEW.actor_user_id
    ),256);
  END IF;
  IF expected_evidence_hash IS NULL OR NEW.evidence_sha256 IS NULL
     OR BINARY expected_evidence_hash<>BINARY NEW.evidence_sha256 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT='Restore evidence digest does not match exact facts';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_mc_restore_no_update
BEFORE UPDATE ON managed_customer_lifecycle_restore_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-lifecycle-restore-immutable-v1';
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT='Managed-customer lifecycle restore receipts are immutable';
END$$

CREATE TRIGGER trg_mc_restore_no_delete
BEFORE DELETE ON managed_customer_lifecycle_restore_receipts
FOR EACH ROW
BEGIN
  DECLARE guard_version VARCHAR(64) DEFAULT 'safeharbor-managed-customer-lifecycle-restore-immutable-v1';
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT='Managed-customer lifecycle restore receipts are immutable';
END$$
DELIMITER ;

-- --------------------------------------------------------
-- Versioned service-goal policies and immutable per-priority targets
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS service_goal_policy_versions (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id      INT UNSIGNED NOT NULL,
  policy_key     VARCHAR(32) NOT NULL,
  version_no     SMALLINT UNSIGNED NOT NULL,
  display_name   VARCHAR(80) NOT NULL,
  effective_from DATETIME NOT NULL,
  clock_mode     ENUM('elapsed','business_hours') NOT NULL DEFAULT 'elapsed',
  time_zone      VARCHAR(64) NOT NULL DEFAULT 'UTC',
  pause_mode     ENUM('none','waiting') NOT NULL DEFAULT 'none',
  created_by_user_id INT UNSIGNED NULL,
  reason         VARCHAR(500) NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_goal_policy_version (tenant_id, policy_key, version_no),
  UNIQUE KEY uq_goal_policy_tenant_id (tenant_id, id),
  KEY ix_goal_policy_effective (tenant_id, policy_key, effective_from, version_no),
  KEY ix_goal_policy_actor (tenant_id, created_by_user_id),
  CONSTRAINT fk_goal_policy_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_goal_policy_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id) ON UPDATE NO ACTION ON DELETE NO ACTION,
  CONSTRAINT ck_goal_policy_version_positive CHECK (version_no >= 1) ENFORCED,
  CONSTRAINT ck_goal_policy_attribution_pair CHECK (
    (created_by_user_id IS NULL AND reason IS NULL)
    OR (created_by_user_id IS NOT NULL AND reason IS NOT NULL
        AND CHAR_LENGTH(TRIM(reason)) BETWEEN 1 AND 500)
  ) ENFORCED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_goal_policy_targets (
  id                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id              INT UNSIGNED NOT NULL,
  policy_version_id      INT UNSIGNED NOT NULL,
  priority               ENUM('low','normal','high','urgent') NOT NULL,
  first_response_minutes INT UNSIGNED NOT NULL,
  resolution_minutes     INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_goal_target_priority (tenant_id, policy_version_id, priority),
  UNIQUE KEY uq_goal_target_tenant_id (tenant_id, id),
  KEY ix_goal_target_policy (tenant_id, policy_version_id),
  CONSTRAINT fk_goal_target_policy FOREIGN KEY (tenant_id, policy_version_id)
    REFERENCES service_goal_policy_versions (tenant_id, id),
  CONSTRAINT ck_goal_target_response_range
    CHECK (first_response_minutes BETWEEN 1 AND 525600) ENFORCED,
  CONSTRAINT ck_goal_target_resolution_null CHECK (resolution_minutes IS NULL) ENFORCED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Contacts (people at a client who open tickets)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS contacts (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id  INT UNSIGNED NOT NULL,
  name       VARCHAR(128) NOT NULL,
  email      VARCHAR(190) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_contacts_client (client_id),
  CONSTRAINT fk_contacts_client FOREIGN KEY (client_id) REFERENCES clients (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Tickets
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS tickets (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id   INT UNSIGNED NOT NULL,
  client_id   INT UNSIGNED NOT NULL,
  contact_id  INT UNSIGNED NULL,
  subject     VARCHAR(190) NOT NULL,
  status      ENUM('open','in_progress','waiting','resolved') NOT NULL DEFAULT 'open',
  priority    ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
  assignee_id INT UNSIGNED NULL,
  channel     ENUM('email','portal','alert','phone') NOT NULL DEFAULT 'email',
  sla_due_at  DATETIME NOT NULL,  -- elapsed-time first-response deadline (not resolution)
  service_goal_target_id INT UNSIGNED NULL, -- exact policy target captured when opened
  resurface_at DATETIME NULL,   -- waiting auto-resurface (housekeeping reopens)
  merged_into_id INT UNSIGNED NULL,   -- merged tickets keep a stub to the survivor
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  resolved_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tickets_tenant_id (tenant_id, id),
  KEY ix_tickets_tenant_status (tenant_id, status),
  KEY ix_tickets_client (client_id),
  KEY ix_tickets_assignee (assignee_id),
  KEY ix_tickets_service_goal_target (tenant_id, service_goal_target_id),
  KEY ix_tickets_merged_into (tenant_id, merged_into_id),
  FULLTEXT ft_tickets_subject (subject),
  CONSTRAINT fk_tickets_tenant   FOREIGN KEY (tenant_id)   REFERENCES tenants (id),
  CONSTRAINT fk_tickets_client   FOREIGN KEY (client_id)   REFERENCES clients (id),
  CONSTRAINT fk_tickets_contact  FOREIGN KEY (contact_id)  REFERENCES contacts (id),
  CONSTRAINT fk_tickets_assignee FOREIGN KEY (assignee_id) REFERENCES users (id),
  CONSTRAINT fk_tickets_service_goal_target
    FOREIGN KEY (tenant_id, service_goal_target_id)
    REFERENCES service_goal_policy_targets (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ticket snapshots remain truthful only while their referenced policy rows
-- are insert-only. Publish a new version; never rewrite or remove history.
-- Prove this connection can create triggers before replacing any existing
-- guard; an under-privileged replay must fail without weakening history.
DROP TRIGGER IF EXISTS trg_goal_policy_privilege_preflight;
CREATE TRIGGER trg_goal_policy_privilege_preflight
BEFORE INSERT ON service_goal_policy_versions
FOR EACH ROW
SET @goal_trigger_privilege_preflight = 1;
DROP TRIGGER trg_goal_policy_privilege_preflight;

DROP TRIGGER IF EXISTS trg_goal_policy_versions_before_insert;
DROP TRIGGER IF EXISTS trg_goal_policy_targets_before_insert;

DELIMITER $$
CREATE TRIGGER trg_goal_policy_versions_before_insert
BEFORE INSERT ON service_goal_policy_versions
FOR EACH ROW
BEGIN
  DECLARE latest_version_no INT DEFAULT 0;
  DECLARE latest_effective_from DATETIME DEFAULT NULL;
  DECLARE actor_is_authorized INT DEFAULT 0;

  IF NOT (
       (BINARY NEW.policy_key = BINARY 'standard' AND BINARY NEW.display_name = BINARY 'Standard')
    OR (BINARY NEW.policy_key = BINARY 'premium' AND BINARY NEW.display_name = BINARY 'Premium')
  )
     OR NEW.clock_mode <> 'elapsed'
     OR BINARY NEW.time_zone <> BINARY 'UTC'
     OR NEW.pause_mode <> 'none' THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Service-goal policy shape is unsupported';
  END IF;

  SELECT version_no, effective_from
    INTO latest_version_no, latest_effective_from
    FROM service_goal_policy_versions
   WHERE tenant_id = NEW.tenant_id
     AND policy_key = NEW.policy_key
   ORDER BY version_no DESC
   LIMIT 1;

  IF NEW.version_no = 1 THEN
    IF latest_version_no <> 0
       OR NEW.effective_from <> '1970-01-01 00:00:00'
       OR NEW.created_by_user_id IS NOT NULL
       OR NEW.reason IS NOT NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Service-goal v1 is reserved for the exact lazy baseline';
    END IF;
  ELSE
    SET NEW.reason = TRIM(NEW.reason);
    IF NEW.version_no <> latest_version_no + 1 OR latest_version_no < 1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Service-goal policy versions must be sequential';
    END IF;
    IF NEW.effective_from <= UTC_TIMESTAMP()
       OR NEW.effective_from <= latest_effective_from THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Service-goal policy effective time must move forward in the future';
    END IF;
    IF NEW.created_by_user_id IS NULL OR NEW.reason IS NULL OR NEW.reason = '' THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Service-goal publication requires actor and reason';
    END IF;
    SELECT COUNT(*) INTO actor_is_authorized
      FROM users
     WHERE tenant_id = NEW.tenant_id
       AND id = NEW.created_by_user_id
       AND is_active = 1
       AND role IN ('owner','admin');
    IF actor_is_authorized <> 1 THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Service-goal actor must be an active owner or admin';
    END IF;
  END IF;

  SET NEW.created_at = UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_goal_policy_targets_before_insert
BEFORE INSERT ON service_goal_policy_targets
FOR EACH ROW
BEGIN
  DECLARE parent_count INT DEFAULT 0;
  DECLARE parent_policy_key VARCHAR(32) DEFAULT NULL;
  DECLARE parent_version_no INT DEFAULT 0;
  DECLARE parent_effective_from DATETIME DEFAULT NULL;

  SELECT COUNT(*), MAX(policy_key), MAX(version_no), MAX(effective_from)
    INTO parent_count, parent_policy_key, parent_version_no, parent_effective_from
    FROM service_goal_policy_versions
   WHERE tenant_id = NEW.tenant_id
     AND id = NEW.policy_version_id;
  IF parent_count <> 1 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Service-goal target parent must belong to the exact tenant';
  END IF;
  IF NEW.first_response_minutes < 1
     OR NEW.first_response_minutes > 525600
     OR NEW.resolution_minutes IS NOT NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Service-goal targets require a positive response and no resolution goal';
  END IF;
  IF parent_version_no = 1
     AND NEW.first_response_minutes <> CASE parent_policy_key
          WHEN 'standard' THEN 480 WHEN 'premium' THEN 120 ELSE 0 END THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Service-goal v1 target must match the exact lazy baseline';
  END IF;
  IF parent_version_no > 1 AND parent_effective_from <= UTC_TIMESTAMP() THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Service-goal targets must be completed before the version becomes effective';
  END IF;
END$$
DELIMITER ;

DROP TRIGGER IF EXISTS trg_goal_policy_versions_no_update;
CREATE TRIGGER trg_goal_policy_versions_no_update
BEFORE UPDATE ON service_goal_policy_versions
FOR EACH ROW
SIGNAL SQLSTATE '45000'
  SET MESSAGE_TEXT = 'Service-goal policy versions are immutable';

DROP TRIGGER IF EXISTS trg_goal_policy_versions_no_delete;
CREATE TRIGGER trg_goal_policy_versions_no_delete
BEFORE DELETE ON service_goal_policy_versions
FOR EACH ROW
SIGNAL SQLSTATE '45000'
  SET MESSAGE_TEXT = 'Service-goal policy versions are immutable';

DROP TRIGGER IF EXISTS trg_goal_policy_targets_no_update;
CREATE TRIGGER trg_goal_policy_targets_no_update
BEFORE UPDATE ON service_goal_policy_targets
FOR EACH ROW
SIGNAL SQLSTATE '45000'
  SET MESSAGE_TEXT = 'Service-goal policy targets are immutable';

DROP TRIGGER IF EXISTS trg_goal_policy_targets_no_delete;
CREATE TRIGGER trg_goal_policy_targets_no_delete
BEFORE DELETE ON service_goal_policy_targets
FOR EACH ROW
SIGNAL SQLSTATE '45000'
  SET MESSAGE_TEXT = 'Service-goal policy targets are immutable';

-- --------------------------------------------------------
-- Messages (conversation thread + internal notes + system lines)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS messages (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ticket_id   INT UNSIGNED NOT NULL,
  author_name VARCHAR(128) NOT NULL,
  kind        ENUM('client','tech','note','system') NOT NULL DEFAULT 'tech',
  body        TEXT NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_messages_ticket (ticket_id),
  FULLTEXT ft_messages_body (body),
  CONSTRAINT fk_messages_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Ticket presence (collision detection heartbeats; stale after ~40s)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_presence (
  ticket_id INT UNSIGNED NOT NULL,
  user_id   INT UNSIGNED NOT NULL,
  mode      ENUM('viewing','typing') NOT NULL DEFAULT 'viewing',
  last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (ticket_id, user_id),
  CONSTRAINT fk_presence_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE CASCADE,
  CONSTRAINT fk_presence_user   FOREIGN KEY (user_id)   REFERENCES users (id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Attachments (uploads + inbound email files; bytes outside the deploy tree)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS attachments (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ticket_id   INT UNSIGNED NOT NULL,
  message_id  INT UNSIGNED NULL,
  filename    VARCHAR(190) NOT NULL,
  mime        VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
  size_bytes  INT UNSIGNED NOT NULL DEFAULT 0,
  stored_name CHAR(40) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_att_ticket (ticket_id),
  KEY ix_att_message (message_id),
  CONSTRAINT fk_att_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets (id),
  CONSTRAINT fk_att_message FOREIGN KEY (message_id) REFERENCES messages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Email conversation threading (Graph conversationId → ticket) + dedupe
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS email_threads (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ticket_id       INT UNSIGNED NOT NULL,
  conversation_id VARCHAR(190) NOT NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_thread_conv (conversation_id),
  KEY ix_thread_ticket (ticket_id),
  CONSTRAINT fk_thread_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS processed_mail (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  internet_message_id VARCHAR(255) NOT NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pm_id (internet_message_id(190))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Canned responses (saved replies; merge fields resolve at insert)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS canned_responses (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id  INT UNSIGNED NOT NULL,
  title      VARCHAR(80)  NOT NULL,
  body       TEXT NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_canned_tenant (tenant_id),
  CONSTRAINT fk_canned_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_canned_user   FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Westy usage/audit (lengths + outcomes only, never message content;
-- drives the per-user rate limit in api/westy_chat.php)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS assistant_log (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    INT UNSIGNED NOT NULL,
  action     VARCHAR(32)  NOT NULL,
  meta       VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_assistant_user_action_created (user_id, action, created_at),
  CONSTRAINT fk_assistant_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- CSAT (one-click resolution surveys; token is the whole auth)
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS csat (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ticket_id    INT UNSIGNED NOT NULL,
  token        CHAR(40) NOT NULL,
  score        TINYINT UNSIGNED NULL,          -- 1 rough · 2 okay · 3 great
  comment      VARCHAR(500) NOT NULL DEFAULT '',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  responded_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_csat_ticket (ticket_id),
  UNIQUE KEY uq_csat_token (token),
  CONSTRAINT fk_csat_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------
-- Ticket deletions (owner/admin bulk delete, migration 035). One insert-only row per deleted
-- ticket: who deleted it, when, in which run, and the ticket's non-content facts. No foreign key to
-- the ticket (it is gone) or to the client (an emptied client must stay deletable); ticket ids are
-- never reused, so UNIQUE(tenant_id, ticket_id) is a tripwire.
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS ticket_deletions (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  run_key            CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ticket_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  channel            ENUM('email','portal','alert','phone') NOT NULL,
  status             ENUM('open','in_progress','waiting','resolved') NOT NULL,
  external_key       VARCHAR(64) NULL,
  merged_into_id     INT UNSIGNED NULL,
  ticket_created_at  DATETIME NOT NULL,
  ticket_resolved_at DATETIME NULL,
  message_count      INT UNSIGNED NOT NULL,
  attachment_count   INT UNSIGNED NOT NULL,
  csat_score         TINYINT UNSIGNED NULL,
  mail_cancelled     INT UNSIGNED NOT NULL,
  deleted_by_user_id INT UNSIGNED NOT NULL,
  deleted_at         DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ticket_deletions_ticket (tenant_id, ticket_id),
  KEY ix_ticket_deletions_run (tenant_id, run_key),
  CONSTRAINT fk_ticket_deletions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_ticket_deletions_actor FOREIGN KEY (tenant_id, deleted_by_user_id) REFERENCES users (tenant_id, id),
  CONSTRAINT ck_ticket_deletions_run_key CHECK (REGEXP_LIKE(run_key, _ascii'^[0-9a-f]{32}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$

DROP TRIGGER IF EXISTS trg_ticket_deletions_no_update$$
CREATE TRIGGER trg_ticket_deletions_no_update
BEFORE UPDATE ON ticket_deletions
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket deletion records are immutable';
END$$

DROP TRIGGER IF EXISTS trg_ticket_deletions_no_delete$$
CREATE TRIGGER trg_ticket_deletions_no_delete
BEFORE DELETE ON ticket_deletions
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket deletion records are immutable';
END$$

DELIMITER ;

-- --------------------------------------------------------
-- Approval-grade technician time. Facts are immutable after logging; a
-- separate review transition decides whether a billable row may leave
-- Safeharbor for a downstream draft-invoice seam.
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS time_entries (
  id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id           INT UNSIGNED NOT NULL,
  client_id           INT UNSIGNED NOT NULL,
  entry_key           VARCHAR(64) NOT NULL,
  ticket_id           INT UNSIGNED NOT NULL,
  user_id             INT UNSIGNED NOT NULL,
  minutes             INT UNSIGNED NOT NULL,
  note                VARCHAR(255) NOT NULL DEFAULT '',
  billable            TINYINT(1) NOT NULL DEFAULT 1,
  source              ENUM('timer','reply','suggestion','legacy') NOT NULL DEFAULT 'legacy',
  worked_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at          DATETIME NULL,
  ended_at            DATETIME NULL,
  approval_status     ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reviewed_by_user_id INT UNSIGNED NULL,
  reviewed_at         DATETIME NULL,
  review_note         VARCHAR(500) NOT NULL DEFAULT '',
  corrects_time_entry_id INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_time_entries_tenant_key (tenant_id, entry_key),
  UNIQUE KEY uq_time_entries_tenant_id (tenant_id, id),
  UNIQUE KEY uq_time_entries_one_correction (tenant_id, corrects_time_entry_id),
  KEY ix_time_ticket (ticket_id),
  KEY ix_time_user_created (user_id, created_at),
  KEY ix_time_entries_ticket (tenant_id, ticket_id),
  KEY ix_time_entries_user_worked (tenant_id, user_id, worked_at),
  KEY ix_time_entries_client_status (tenant_id, client_id, approval_status, worked_at),
  KEY ix_time_entries_approval_queue (tenant_id, approval_status, worked_at, id),
  KEY ix_time_entries_reviewer (tenant_id, reviewed_by_user_id, reviewed_at),
  CONSTRAINT ck_time_entries_minutes CHECK (minutes BETWEEN 1 AND 1440),
  CONSTRAINT ck_time_entries_billable CHECK (billable IN (0, 1)),
  CONSTRAINT fk_time_ticket FOREIGN KEY (ticket_id) REFERENCES tickets (id),
  CONSTRAINT fk_time_user   FOREIGN KEY (user_id)   REFERENCES users (id),
  CONSTRAINT fk_time_entries_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_time_entries_ticket_tenant FOREIGN KEY (tenant_id, ticket_id)
    REFERENCES tickets (tenant_id, id),
  CONSTRAINT fk_time_entries_client_tenant FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients (tenant_id, id),
  CONSTRAINT fk_time_entries_user_tenant FOREIGN KEY (tenant_id, user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT fk_time_entries_reviewer_tenant FOREIGN KEY (tenant_id, reviewed_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT fk_time_entries_correction_tenant FOREIGN KEY (tenant_id, corrects_time_entry_id)
    REFERENCES time_entries (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS time_entry_events (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id     INT UNSIGNED NOT NULL,
  time_entry_id INT UNSIGNED NOT NULL,
  actor_user_id INT UNSIGNED NOT NULL,
  event_kind    ENUM('logged','approved','rejected') NOT NULL,
  from_status   ENUM('pending','approved','rejected') NULL,
  to_status     ENUM('pending','approved','rejected') NOT NULL,
  reason        VARCHAR(500) NOT NULL DEFAULT '',
  snapshot_json JSON NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_time_entry_events_entry_kind (tenant_id, time_entry_id, event_kind),
  KEY ix_time_entry_events_entry (tenant_id, time_entry_id, id),
  KEY ix_time_entry_events_actor_created (tenant_id, actor_user_id, created_at),
  CONSTRAINT fk_time_entry_events_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_time_entry_events_entry FOREIGN KEY (tenant_id, time_entry_id)
    REFERENCES time_entries (tenant_id, id),
  CONSTRAINT fk_time_entry_events_actor FOREIGN KEY (tenant_id, actor_user_id)
    REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Persistent UTC-day rows provide a small transaction lock target. Every
-- measured insert locks its one or two covered UTC days before consulting the
-- interval registry, so concurrent requests for the same technician cannot
-- both pass an overlap check against an old snapshot.
CREATE TABLE IF NOT EXISTS time_entry_interval_guards (
  tenant_id  INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  guard_date DATE NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, user_id, guard_date),
  CONSTRAINT fk_time_interval_guards_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT fk_time_interval_guards_user FOREIGN KEY (tenant_id, user_id)
    REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Database-owned mirror of measured facts. The parent time row remains the
-- immutable source of truth; this narrow table exists only so the BEFORE
-- INSERT trigger can take a current locking read without reading the table
-- that invoked it.
CREATE TABLE IF NOT EXISTS time_entry_measured_intervals (
  tenant_id       INT UNSIGNED NOT NULL,
  time_entry_id   INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  started_at      DATETIME NOT NULL,
  ended_at        DATETIME NOT NULL,
  approval_status ENUM('pending','approved','rejected') NOT NULL,
  PRIMARY KEY (tenant_id, time_entry_id),
  KEY ix_time_measured_overlap
    (tenant_id, user_id, approval_status, started_at, ended_at, time_entry_id),
  CONSTRAINT ck_time_measured_positive CHECK (ended_at > started_at),
  CONSTRAINT fk_time_measured_entry FOREIGN KEY (tenant_id, time_entry_id)
    REFERENCES time_entries (tenant_id, id),
  CONSTRAINT fk_time_measured_user FOREIGN KEY (tenant_id, user_id)
    REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Prove TRIGGER privilege before replacing any audit guard. The migration
-- uses the same preflight before installing these canonical fresh-schema
-- definitions.
DROP TRIGGER IF EXISTS trg_time_entry_privilege_preflight;
CREATE TRIGGER trg_time_entry_privilege_preflight
BEFORE INSERT ON time_entries
FOR EACH ROW
SET @time_entry_trigger_privilege_preflight = 1;
DROP TRIGGER trg_time_entry_privilege_preflight;

DROP TRIGGER IF EXISTS trg_time_entries_before_insert;
DROP TRIGGER IF EXISTS trg_time_entries_after_insert;
DROP TRIGGER IF EXISTS trg_time_entries_before_update;
DROP TRIGGER IF EXISTS trg_time_entries_after_update;
DROP TRIGGER IF EXISTS trg_time_entries_no_delete;
DROP TRIGGER IF EXISTS trg_time_entry_events_no_update;
DROP TRIGGER IF EXISTS trg_time_entry_events_no_delete;
DROP TRIGGER IF EXISTS trg_time_interval_guards_no_update;
DROP TRIGGER IF EXISTS trg_time_interval_guards_no_delete;
DROP TRIGGER IF EXISTS trg_time_measured_before_insert;
DROP TRIGGER IF EXISTS trg_time_measured_before_update;
DROP TRIGGER IF EXISTS trg_time_measured_no_delete;

DELIMITER $$
CREATE TRIGGER trg_time_entries_before_insert
BEFORE INSERT ON time_entries
FOR EACH ROW
BEGIN
  DECLARE ticket_tenant_id INT UNSIGNED;
  DECLARE ticket_client_id INT UNSIGNED;
  DECLARE correction_count INT DEFAULT 0;
  DECLARE correction_status VARCHAR(16) DEFAULT NULL;
  DECLARE correction_ticket_id INT UNSIGNED DEFAULT NULL;
  DECLARE correction_client_id INT UNSIGNED DEFAULT NULL;
  DECLARE correction_user_id INT UNSIGNED DEFAULT NULL;
  DECLARE correction_source VARCHAR(16) DEFAULT NULL;
  DECLARE locked_guard_date DATE DEFAULT NULL;
  DECLARE conflicting_time_entry_id INT UNSIGNED DEFAULT NULL;

  SELECT tenant_id, client_id
    INTO ticket_tenant_id, ticket_client_id
    FROM tickets
   WHERE id = NEW.ticket_id;

  IF ticket_tenant_id IS NULL OR ticket_client_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry ticket does not exist';
  END IF;
  IF NEW.tenant_id IS NOT NULL AND NEW.tenant_id <> ticket_tenant_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry tenant must match ticket';
  END IF;
  IF NEW.client_id IS NOT NULL AND NEW.client_id <> ticket_client_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry client must match ticket';
  END IF;

  SET NEW.tenant_id = ticket_tenant_id;
  SET NEW.client_id = ticket_client_id;
  SET NEW.entry_key = COALESCE(NULLIF(TRIM(NEW.entry_key), ''), CONCAT('legacy:', UUID()));
  SET NEW.source = COALESCE(NEW.source, 'legacy');
  SET NEW.worked_at = COALESCE(NEW.worked_at, UTC_TIMESTAMP());
  SET NEW.approval_status = COALESCE(NEW.approval_status, 'pending');
  SET NEW.review_note = COALESCE(NEW.review_note, '');

  IF NEW.approval_status <> 'pending' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'New time entries must be pending';
  END IF;
  IF NEW.reviewed_by_user_id IS NOT NULL OR NEW.reviewed_at IS NOT NULL
     OR NEW.review_note <> '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'New time entries cannot be pre-reviewed';
  END IF;
  IF (NEW.started_at IS NULL) <> (NEW.ended_at IS NULL)
     OR (NEW.started_at IS NOT NULL AND NEW.ended_at <= NEW.started_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry interval is invalid';
  END IF;
  IF NEW.source = 'timer' AND NEW.started_at IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Timer time requires start and end evidence';
  END IF;
  IF NEW.source = 'suggestion' AND NEW.started_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Suggested time cannot claim timer evidence';
  END IF;

  IF NEW.corrects_time_entry_id IS NOT NULL THEN
    SELECT COUNT(*), MAX(approval_status), MAX(ticket_id), MAX(client_id),
           MAX(user_id), MAX(source)
      INTO correction_count, correction_status, correction_ticket_id,
           correction_client_id, correction_user_id, correction_source
      FROM time_entries
     WHERE tenant_id = NEW.tenant_id
       AND id = NEW.corrects_time_entry_id;
    IF correction_count <> 1 OR BINARY correction_status <> BINARY 'rejected' THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only rejected time entries may be corrected';
    END IF;
    IF correction_user_id <> NEW.user_id THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry correction technician must match';
    END IF;
    IF correction_ticket_id <> NEW.ticket_id OR correction_client_id <> NEW.client_id THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry correction ticket and client must match';
    END IF;
    IF BINARY correction_source <> BINARY NEW.source THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry correction source must match';
    END IF;
  END IF;

  IF NEW.started_at IS NOT NULL THEN
    IF TIMESTAMPDIFF(SECOND, NEW.started_at, NEW.ended_at) > 86400 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry interval cannot exceed 24 hours';
    END IF;
    IF NEW.worked_at < NEW.started_at OR NEW.worked_at > NEW.ended_at THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Worked time must fall inside measured interval';
    END IF;
    IF ABS(
         NEW.minutes
         - ROUND(TIMESTAMPDIFF(SECOND, NEW.started_at, NEW.ended_at) / 60.0)
       ) > 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Minutes must match measured interval';
    END IF;

    INSERT IGNORE INTO time_entry_interval_guards
      (tenant_id, user_id, guard_date)
    VALUES
      (NEW.tenant_id, NEW.user_id, DATE(NEW.started_at));
    IF DATE(DATE_SUB(NEW.ended_at, INTERVAL 1 SECOND)) <> DATE(NEW.started_at) THEN
      INSERT IGNORE INTO time_entry_interval_guards
        (tenant_id, user_id, guard_date)
      VALUES
        (NEW.tenant_id, NEW.user_id,
         DATE(DATE_SUB(NEW.ended_at, INTERVAL 1 SECOND)));
    END IF;

    SELECT guard_date
      INTO locked_guard_date
      FROM time_entry_interval_guards
     WHERE tenant_id = NEW.tenant_id
       AND user_id = NEW.user_id
       AND guard_date = DATE(NEW.started_at)
     FOR UPDATE;
    IF DATE(DATE_SUB(NEW.ended_at, INTERVAL 1 SECOND)) <> DATE(NEW.started_at) THEN
      SELECT guard_date
        INTO locked_guard_date
        FROM time_entry_interval_guards
       WHERE tenant_id = NEW.tenant_id
         AND user_id = NEW.user_id
         AND guard_date = DATE(DATE_SUB(NEW.ended_at, INTERVAL 1 SECOND))
       FOR UPDATE;
    END IF;

    SET conflicting_time_entry_id = NULL;
    SELECT time_entry_id
      INTO conflicting_time_entry_id
      FROM time_entry_measured_intervals
     WHERE tenant_id = NEW.tenant_id
       AND user_id = NEW.user_id
       AND approval_status IN ('pending', 'approved')
       AND started_at < NEW.ended_at
       AND ended_at > NEW.started_at
     ORDER BY started_at, time_entry_id
     LIMIT 1
     FOR UPDATE;
    IF conflicting_time_entry_id IS NOT NULL THEN
      SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Measured time overlaps existing pending or approved time';
    END IF;
  END IF;
END$$

CREATE TRIGGER trg_time_entries_after_insert
AFTER INSERT ON time_entries
FOR EACH ROW
BEGIN
  INSERT INTO time_entry_events
    (tenant_id, time_entry_id, actor_user_id, event_kind, from_status,
     to_status, reason, snapshot_json, created_at)
  VALUES
    (NEW.tenant_id, NEW.id, NEW.user_id, 'logged', NULL, 'pending', '',
     JSON_OBJECT(
       'id', NEW.id,
       'tenant_id', NEW.tenant_id,
       'client_id', NEW.client_id,
       'entry_key', NEW.entry_key,
       'ticket_id', NEW.ticket_id,
       'user_id', NEW.user_id,
       'minutes', NEW.minutes,
       'note', NEW.note,
       'billable', NEW.billable,
       'source', NEW.source,
       'worked_at', NEW.worked_at,
       'started_at', NEW.started_at,
       'ended_at', NEW.ended_at,
       'approval_status', NEW.approval_status,
       'reviewed_by_user_id', NEW.reviewed_by_user_id,
       'reviewed_at', NEW.reviewed_at,
       'review_note', NEW.review_note,
       'corrects_time_entry_id', NEW.corrects_time_entry_id,
       'created_at', NEW.created_at
     ), UTC_TIMESTAMP());

  IF NEW.started_at IS NOT NULL THEN
    INSERT IGNORE INTO time_entry_measured_intervals
      (tenant_id, time_entry_id, user_id, started_at, ended_at, approval_status)
    VALUES
      (NEW.tenant_id, NEW.id, NEW.user_id, NEW.started_at, NEW.ended_at,
       NEW.approval_status);
  END IF;
END$$

CREATE TRIGGER trg_time_entries_before_update
BEFORE UPDATE ON time_entries
FOR EACH ROW
BEGIN
  DECLARE reviewer_is_authorized INT DEFAULT 0;

  IF NOT (
       NEW.tenant_id <=> OLD.tenant_id
   AND NEW.client_id <=> OLD.client_id
   AND NEW.entry_key <=> OLD.entry_key
   AND NEW.ticket_id <=> OLD.ticket_id
   AND NEW.user_id <=> OLD.user_id
   AND NEW.minutes <=> OLD.minutes
   AND NEW.note <=> OLD.note
   AND NEW.billable <=> OLD.billable
   AND NEW.source <=> OLD.source
   AND NEW.worked_at <=> OLD.worked_at
   AND NEW.started_at <=> OLD.started_at
   AND NEW.ended_at <=> OLD.ended_at
   AND NEW.corrects_time_entry_id <=> OLD.corrects_time_entry_id
   AND NEW.created_at <=> OLD.created_at
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry facts are immutable';
  END IF;

  IF OLD.approval_status <> 'pending'
     OR NEW.approval_status NOT IN ('approved', 'rejected') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only pending time entries may be reviewed';
  END IF;
  IF NEW.reviewed_by_user_id IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry review requires a reviewer';
  END IF;

  SELECT COUNT(*)
    INTO reviewer_is_authorized
    FROM users
   WHERE tenant_id = NEW.tenant_id
     AND id = NEW.reviewed_by_user_id
     AND is_active = 1
     AND role IN ('owner', 'admin');
  IF reviewer_is_authorized <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry reviewer must be an active owner or admin';
  END IF;

  SET NEW.reviewed_at = UTC_TIMESTAMP();
  SET NEW.review_note = TRIM(COALESCE(NEW.review_note, ''));
  IF NEW.approval_status = 'rejected' AND NEW.review_note = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rejected time requires a reason';
  END IF;
END$$

CREATE TRIGGER trg_time_entries_after_update
AFTER UPDATE ON time_entries
FOR EACH ROW
BEGIN
  DECLARE measured_registry_count INT DEFAULT 0;
  DECLARE measured_registry_status VARCHAR(16) DEFAULT NULL;

  IF NEW.started_at IS NOT NULL THEN
    UPDATE time_entry_measured_intervals
       SET approval_status = NEW.approval_status
     WHERE tenant_id = NEW.tenant_id
       AND time_entry_id = NEW.id
       AND approval_status <> NEW.approval_status;
    SELECT COUNT(*), MAX(approval_status)
      INTO measured_registry_count, measured_registry_status
      FROM time_entry_measured_intervals
     WHERE tenant_id = NEW.tenant_id
       AND time_entry_id = NEW.id;
    IF measured_registry_count <> 1
       OR BINARY measured_registry_status <> BINARY NEW.approval_status THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Measured time registry is incomplete';
    END IF;
  END IF;

  INSERT INTO time_entry_events
    (tenant_id, time_entry_id, actor_user_id, event_kind, from_status,
     to_status, reason, snapshot_json, created_at)
  VALUES
    (NEW.tenant_id, NEW.id, NEW.reviewed_by_user_id, NEW.approval_status,
     OLD.approval_status, NEW.approval_status, NEW.review_note,
     JSON_OBJECT(
       'id', NEW.id,
       'tenant_id', NEW.tenant_id,
       'client_id', NEW.client_id,
       'entry_key', NEW.entry_key,
       'ticket_id', NEW.ticket_id,
       'user_id', NEW.user_id,
       'minutes', NEW.minutes,
       'note', NEW.note,
       'billable', NEW.billable,
       'source', NEW.source,
       'worked_at', NEW.worked_at,
       'started_at', NEW.started_at,
       'ended_at', NEW.ended_at,
       'approval_status', NEW.approval_status,
       'reviewed_by_user_id', NEW.reviewed_by_user_id,
       'reviewed_at', NEW.reviewed_at,
       'review_note', NEW.review_note,
       'corrects_time_entry_id', NEW.corrects_time_entry_id,
       'created_at', NEW.created_at
     ), NEW.reviewed_at);
END$$

CREATE TRIGGER trg_time_entries_no_delete
BEFORE DELETE ON time_entries
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entries cannot be deleted';
END$$

CREATE TRIGGER trg_time_entry_events_no_update
BEFORE UPDATE ON time_entry_events
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry events are immutable';
END$$

CREATE TRIGGER trg_time_entry_events_no_delete
BEFORE DELETE ON time_entry_events
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry events are immutable';
END$$

CREATE TRIGGER trg_time_interval_guards_no_update
BEFORE UPDATE ON time_entry_interval_guards
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time interval guard rows are immutable';
END$$

CREATE TRIGGER trg_time_interval_guards_no_delete
BEFORE DELETE ON time_entry_interval_guards
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time interval guard rows cannot be deleted';
END$$

CREATE TRIGGER trg_time_measured_before_insert
BEFORE INSERT ON time_entry_measured_intervals
FOR EACH ROW
BEGIN
  DECLARE parent_count INT DEFAULT 0;
  DECLARE parent_user_id INT UNSIGNED DEFAULT NULL;
  DECLARE parent_started_at DATETIME DEFAULT NULL;
  DECLARE parent_ended_at DATETIME DEFAULT NULL;
  DECLARE parent_status VARCHAR(16) DEFAULT NULL;

  SELECT COUNT(*), MAX(user_id), MAX(started_at), MAX(ended_at),
         MAX(approval_status)
    INTO parent_count, parent_user_id, parent_started_at, parent_ended_at,
         parent_status
    FROM time_entries
   WHERE tenant_id = NEW.tenant_id
     AND id = NEW.time_entry_id;
  IF parent_count <> 1
     OR NOT (parent_user_id <=> NEW.user_id)
     OR NOT (parent_started_at <=> NEW.started_at)
     OR NOT (parent_ended_at <=> NEW.ended_at)
     OR NOT (BINARY parent_status <=> BINARY NEW.approval_status) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Measured time registry must match its immutable parent';
  END IF;
END$$

CREATE TRIGGER trg_time_measured_before_update
BEFORE UPDATE ON time_entry_measured_intervals
FOR EACH ROW
BEGIN
  DECLARE parent_status VARCHAR(16) DEFAULT NULL;

  IF NOT (
       NEW.tenant_id <=> OLD.tenant_id
   AND NEW.time_entry_id <=> OLD.time_entry_id
   AND NEW.user_id <=> OLD.user_id
   AND NEW.started_at <=> OLD.started_at
   AND NEW.ended_at <=> OLD.ended_at
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Measured time registry facts are immutable';
  END IF;

  SELECT approval_status
    INTO parent_status
    FROM time_entries
   WHERE tenant_id = NEW.tenant_id
     AND id = NEW.time_entry_id;
  IF parent_status IS NULL OR BINARY parent_status <> BINARY NEW.approval_status THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Measured time registry status must match its parent';
  END IF;
  IF OLD.approval_status <> 'pending'
     OR NEW.approval_status NOT IN ('approved', 'rejected') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Measured time registry permits one review transition';
  END IF;
END$$

CREATE TRIGGER trg_time_measured_no_delete
BEFORE DELETE ON time_entry_measured_intervals
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Measured time registry rows cannot be deleted';
END$$
DELIMITER ;

-- --------------------------------------------------------
-- Append-only effective corrections to approved time. The approved parent
-- remains unchanged; each version records what reports and draft exports may
-- treat as effective after an owner/admin correction.
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS time_entry_approval_adjustments (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  time_entry_id      INT UNSIGNED NOT NULL,
  adjustment_key     VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  version_no         INT UNSIGNED NOT NULL,
  effective_minutes  INT UNSIGNED NOT NULL,
  effective_billable TINYINT(1) NOT NULL,
  reason             VARCHAR(500) NOT NULL,
  actor_user_id      INT UNSIGNED NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_time_adjustment_tenant_key (tenant_id, adjustment_key),
  UNIQUE KEY uq_time_adjustment_entry_version (tenant_id, time_entry_id, version_no),
  KEY ix_time_adjustment_entry_created (tenant_id, time_entry_id, created_at, id),
  KEY ix_time_adjustment_actor_created (tenant_id, actor_user_id, created_at, id),
  CONSTRAINT ck_time_adjustment_version CHECK (version_no >= 1),
  CONSTRAINT ck_time_adjustment_minutes CHECK (effective_minutes BETWEEN 0 AND 1440),
  CONSTRAINT ck_time_adjustment_billable CHECK (effective_billable IN (0, 1)),
  CONSTRAINT ck_time_adjustment_zero_nonbillable
    CHECK (effective_minutes <> 0 OR effective_billable = 0),
  CONSTRAINT ck_time_adjustment_reason
    CHECK (CHAR_LENGTH(TRIM(reason)) BETWEEN 1 AND 500),
  -- Removed after the permanent triggers below are created. Until then, a
  -- fresh schema interrupted after CREATE TABLE cannot accept any row.
  CONSTRAINT ck_time_adjustment_install_lock CHECK (0 = 1),
  CONSTRAINT fk_time_adjustment_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT fk_time_adjustment_entry FOREIGN KEY (tenant_id, time_entry_id)
    REFERENCES time_entries (tenant_id, id),
  CONSTRAINT fk_time_adjustment_actor FOREIGN KEY (tenant_id, actor_user_id)
    REFERENCES users (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TRIGGER IF EXISTS trg_time_adjustment_privilege_preflight;
CREATE TRIGGER trg_time_adjustment_privilege_preflight
BEFORE INSERT ON time_entry_approval_adjustments
FOR EACH ROW
SET @time_adjustment_trigger_privilege_preflight = 1;
DROP TRIGGER trg_time_adjustment_privilege_preflight;

DROP TRIGGER IF EXISTS trg_time_adjustments_before_insert;
DROP TRIGGER IF EXISTS trg_time_adjustments_no_update;
DROP TRIGGER IF EXISTS trg_time_adjustments_no_delete;

DELIMITER $$
CREATE TRIGGER trg_time_adjustments_before_insert
BEFORE INSERT ON time_entry_approval_adjustments
FOR EACH ROW
BEGIN
  DECLARE tenant_found INT DEFAULT 0;
  DECLARE parent_found INT DEFAULT 0;
  DECLARE parent_minutes INT UNSIGNED DEFAULT NULL;
  DECLARE parent_billable TINYINT DEFAULT NULL;
  DECLARE parent_status VARCHAR(16) DEFAULT NULL;
  DECLARE parent_reviewer_id INT UNSIGNED DEFAULT NULL;
  DECLARE parent_reviewed_at DATETIME DEFAULT NULL;
  DECLARE actor_found INT DEFAULT 0;
  DECLARE actor_role VARCHAR(32) DEFAULT NULL;
  DECLARE actor_active TINYINT DEFAULT NULL;
  DECLARE latest_version INT UNSIGNED DEFAULT 0;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET tenant_found = 0;
    SELECT 1
      INTO tenant_found
      FROM tenants
     WHERE id = NEW.tenant_id
     FOR UPDATE;
  END;
  IF tenant_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Adjustment tenant does not exist';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET parent_found = 0;
    SELECT 1, minutes, billable, approval_status,
           reviewed_by_user_id, reviewed_at
      INTO parent_found, parent_minutes, parent_billable, parent_status,
           parent_reviewer_id, parent_reviewed_at
      FROM time_entries
     WHERE tenant_id = NEW.tenant_id
       AND id = NEW.time_entry_id
     FOR UPDATE;
  END;
  IF parent_found <> 1 OR BINARY parent_status <> BINARY 'approved'
     OR parent_reviewer_id IS NULL OR parent_reviewed_at IS NULL THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Adjustments require approved time with review evidence';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET actor_found = 0;
    SELECT 1, role, is_active
      INTO actor_found, actor_role, actor_active
      FROM users
     WHERE tenant_id = NEW.tenant_id
       AND id = NEW.actor_user_id
     FOR UPDATE;
  END;
  IF actor_found <> 1 OR actor_active <> 1
     OR (BINARY actor_role <> BINARY 'owner'
         AND BINARY actor_role <> BINARY 'admin') THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Adjustment actor must be an active owner or admin';
  END IF;

  IF NEW.adjustment_key IS NULL
     OR OCTET_LENGTH(NEW.adjustment_key) NOT BETWEEN 16 AND 64
     OR NOT (BINARY NEW.adjustment_key REGEXP BINARY '^[A-Za-z0-9][A-Za-z0-9._:-]*$') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Adjustment key is not conservative';
  END IF;
  -- Match PHP trim() exactly at the database boundary: space, tab, LF, VT,
  -- CR, and NUL are removed from both ends in any mixture.
  SET NEW.reason = COALESCE(NEW.reason, '');
  time_adjustment_reason_left: WHILE CHAR_LENGTH(NEW.reason) > 0 DO
    IF ASCII(LEFT(NEW.reason, 1)) IN (0, 9, 10, 11, 13, 32) THEN
      SET NEW.reason = SUBSTRING(NEW.reason, 2);
    ELSE
      LEAVE time_adjustment_reason_left;
    END IF;
  END WHILE time_adjustment_reason_left;
  time_adjustment_reason_right: WHILE CHAR_LENGTH(NEW.reason) > 0 DO
    IF ASCII(RIGHT(NEW.reason, 1)) IN (0, 9, 10, 11, 13, 32) THEN
      SET NEW.reason = LEFT(NEW.reason, CHAR_LENGTH(NEW.reason) - 1);
    ELSE
      LEAVE time_adjustment_reason_right;
    END IF;
  END WHILE time_adjustment_reason_right;
  IF CHAR_LENGTH(NEW.reason) NOT BETWEEN 1 AND 500 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Adjustment reason is required';
  END IF;
  IF NEW.effective_minutes > parent_minutes THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Effective minutes exceed original approved time';
  END IF;
  IF parent_billable = 0 AND NEW.effective_billable <> 0 THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Originally internal time cannot become billable';
  END IF;
  IF NEW.effective_minutes = 0 AND NEW.effective_billable <> 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zero effective minutes must be nonbillable';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET latest_version = 0;
    SELECT version_no
      INTO latest_version
      FROM time_entry_approval_adjustments
     WHERE tenant_id = NEW.tenant_id
       AND time_entry_id = NEW.time_entry_id
     ORDER BY version_no DESC
     LIMIT 1;
  END;
  IF NEW.version_no <> latest_version + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Adjustment does not follow current adjustment version';
  END IF;

  SET NEW.created_at = UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_time_adjustments_no_update
BEFORE UPDATE ON time_entry_approval_adjustments
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved-time adjustments are immutable';
END$$

CREATE TRIGGER trg_time_adjustments_no_delete
BEFORE DELETE ON time_entry_approval_adjustments
FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved-time adjustments cannot be deleted';
END$$
DELIMITER ;

SET @time_adjustment_schema_install_lock_ddl = IF(
  (SELECT COUNT(*)
     FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE()
      AND table_name = 'time_entry_approval_adjustments'
      AND constraint_type = 'CHECK'
      AND constraint_name = 'ck_time_adjustment_install_lock') = 1,
  'ALTER TABLE time_entry_approval_adjustments DROP CHECK ck_time_adjustment_install_lock',
  'DO 0'
);
PREPARE time_adjustment_schema_statement FROM @time_adjustment_schema_install_lock_ddl;
EXECUTE time_adjustment_schema_statement;
DEALLOCATE PREPARE time_adjustment_schema_statement;

-- --------------------------------------------------------
-- Receipt-backed Coastmark v3 approved-time export.
-- --------------------------------------------------------
-- CREATE TABLE IF NOT EXISTS is only a convenience for a fresh install. It
-- must never bless a same-named object whose columns, constraints, or storage
-- engine have drifted. Serialize the complete migration before its first DDL.
-- A failed statement intentionally retains this one connection-scoped lock;
-- the migration runner must use a dedicated connection and close it on abort.
-- A retry on the same connection recognizes (and never re-enters) its lock.
SET @cm_m021_lock_name = CONCAT(
  'safeharbor:m021:',
  LEFT(SHA2(COALESCE(DATABASE(),''),256),48)
);
SET @cm_m021_lock_owner_before = IS_USED_LOCK(@cm_m021_lock_name);
SET @cm_m021_previous_lock_wait_timeout=IF(
  @cm_m021_lock_owner_before <=> CONNECTION_ID(),
  COALESCE(@cm_m021_previous_lock_wait_timeout,@@SESSION.lock_wait_timeout),
  @@SESSION.lock_wait_timeout
);
SET @cm_m021_lock_acquired = NULL;
SET @cm_m021_lock_acquire_sql = IF(
  @cm_m021_lock_owner_before <=> CONNECTION_ID(),
  'SET @cm_m021_lock_acquired=1',
  'SET @cm_m021_lock_acquired=GET_LOCK(@cm_m021_lock_name,0)'
);
PREPARE cm_export_statement FROM @cm_m021_lock_acquire_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;
SET @cm_m021_lock_owned = (
  DATABASE() IS NOT NULL
  AND @cm_m021_lock_acquired=1
  AND (IS_USED_LOCK(@cm_m021_lock_name) <=> CONNECTION_ID())
);
SET @cm_m021_lock_sql = IF(
  @cm_m021_lock_owned=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_advisory_lock_failed'
);
PREPARE cm_export_statement FROM @cm_m021_lock_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

CREATE TABLE IF NOT EXISTS coastmark_time_export_claims (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  time_entry_id        INT UNSIGNED NOT NULL,
  source_version       INT UNSIGNED NOT NULL,
  event_key            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  predecessor_claim_id BIGINT UNSIGNED NULL,
  payload_sha256       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  -- Preserve the exact canonical bytes whose SHA-256 is claimed. MySQL's
  -- binary JSON representation may reorder object keys when read back.
  payload_json         LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_by_user_id   INT UNSIGNED NOT NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cm_export_claim_tenant_id (tenant_id, id),
  UNIQUE KEY uq_cm_export_claim_event (tenant_id, event_key),
  UNIQUE KEY uq_cm_export_claim_version (tenant_id, time_entry_id, source_version),
  UNIQUE KEY uq_cm_export_claim_predecessor (tenant_id, predecessor_claim_id),
  KEY ix_cm_export_claim_actor (tenant_id, created_by_user_id, created_at, id),
  CONSTRAINT fk_cm_export_claim_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT fk_cm_export_claim_entry FOREIGN KEY (tenant_id, time_entry_id)
    REFERENCES time_entries (tenant_id, id),
  CONSTRAINT fk_cm_export_claim_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT fk_cm_export_claim_predecessor FOREIGN KEY (tenant_id, predecessor_claim_id)
    REFERENCES coastmark_time_export_claims (tenant_id, id),
  CONSTRAINT ck_cm_export_claim_event_key
    CHECK (event_key REGEXP '^safeharbor-time:[0-9a-f]{32}$'),
  CONSTRAINT ck_cm_export_claim_hash
    CHECK (payload_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_cm_export_claim_payload CHECK (JSON_VALID(payload_json)),
  CONSTRAINT ck_cm_export_claim_predecessor_shape
    CHECK ((source_version = 0 AND predecessor_claim_id IS NULL)
        OR (source_version > 0 AND predecessor_claim_id IS NOT NULL)),
  -- Removed only after all three permanent guards are installed.
  CONSTRAINT ck_cm_export_claim_install_lock CHECK (0 = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS coastmark_time_export_receipts (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  claim_id           BIGINT UNSIGNED NOT NULL,
  operation_key      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation_kind     ENUM('dispatch_started','dispatch_result','status_started','status_result') NOT NULL,
  outcome            ENUM('dispatching','checking','accepted','replayed','absent','ambiguous','conflict','manual_exception') NOT NULL,
  response_status    SMALLINT UNSIGNED NULL,
  response_sha256    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  coastmark_event_id BIGINT UNSIGNED NULL,
  invoice_id         BIGINT UNSIGNED NULL,
  invoice_line_id    BIGINT UNSIGNED NULL,
  detail_code        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cm_export_receipt_operation (tenant_id, operation_key),
  KEY ix_cm_export_receipt_claim (tenant_id, claim_id, id),
  KEY ix_cm_export_receipt_outcome (tenant_id, outcome, created_at, id),
  CONSTRAINT fk_cm_export_receipt_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT fk_cm_export_receipt_claim FOREIGN KEY (tenant_id, claim_id)
    REFERENCES coastmark_time_export_claims (tenant_id, id),
  CONSTRAINT ck_cm_export_receipt_operation_key
    CHECK (operation_key REGEXP '^safeharbor-op:[0-9a-f]{32}$'),
  CONSTRAINT ck_cm_export_receipt_response_status
    CHECK (response_status IS NULL OR response_status BETWEEN 100 AND 599),
  CONSTRAINT ck_cm_export_receipt_response_hash
    CHECK (response_sha256 IS NULL OR response_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_cm_export_receipt_detail
    CHECK (detail_code REGEXP '^[a-z][a-z0-9_]{2,63}$'),
  CONSTRAINT ck_cm_export_receipt_ack_shape CHECK (
       (outcome = 'accepted'
        AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL AND invoice_line_id IS NOT NULL)
    OR (outcome = 'replayed'
        AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL)
    OR (outcome = 'manual_exception'
        AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL AND invoice_line_id IS NULL)
    OR (outcome NOT IN ('accepted','replayed','manual_exception')
        AND coastmark_event_id IS NULL AND invoice_id IS NULL AND invoice_line_id IS NULL)
  ),
  CONSTRAINT ck_cm_export_receipt_install_lock CHECK (0 = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Reference objects are durable only so an interrupted statement-by-statement
-- migration can be inspected and safely resumed. Their exact owner marker,
-- empty state, dependencies, shape, and triggers are re-proved before either
-- object is ever dropped.
CREATE TABLE IF NOT EXISTS safeharbor_m021_reference_claims (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  time_entry_id        INT UNSIGNED NOT NULL,
  source_version       INT UNSIGNED NOT NULL,
  event_key            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  predecessor_claim_id BIGINT UNSIGNED NULL,
  payload_sha256       CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_json         LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_by_user_id   INT UNSIGNED NOT NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cm_export_claim_tenant_id (tenant_id, id),
  UNIQUE KEY uq_cm_export_claim_event (tenant_id, event_key),
  UNIQUE KEY uq_cm_export_claim_version (tenant_id, time_entry_id, source_version),
  UNIQUE KEY uq_cm_export_claim_predecessor (tenant_id, predecessor_claim_id),
  KEY ix_cm_export_claim_actor (tenant_id, created_by_user_id, created_at, id),
  CONSTRAINT rf21_claim_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT rf21_claim_entry FOREIGN KEY (tenant_id, time_entry_id)
    REFERENCES time_entries (tenant_id, id),
  CONSTRAINT rf21_claim_actor FOREIGN KEY (tenant_id, created_by_user_id)
    REFERENCES users (tenant_id, id),
  CONSTRAINT rf21_claim_predecessor FOREIGN KEY (tenant_id, predecessor_claim_id)
    REFERENCES safeharbor_m021_reference_claims (tenant_id, id),
  CONSTRAINT rc21_claim_event_key
    CHECK (event_key REGEXP '^safeharbor-time:[0-9a-f]{32}$'),
  CONSTRAINT rc21_claim_hash
    CHECK (payload_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT rc21_claim_payload CHECK (JSON_VALID(payload_json)),
  CONSTRAINT rc21_claim_predecessor_shape
    CHECK ((source_version = 0 AND predecessor_claim_id IS NULL)
        OR (source_version > 0 AND predecessor_claim_id IS NOT NULL)),
  CONSTRAINT rc21_claim_install_lock CHECK (0 = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COMMENT='safeharbor:migration:021:reference:claims:v1';

CREATE TABLE IF NOT EXISTS safeharbor_m021_reference_receipts (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  claim_id           BIGINT UNSIGNED NOT NULL,
  operation_key      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation_kind     ENUM('dispatch_started','dispatch_result','status_started','status_result') NOT NULL,
  outcome            ENUM('dispatching','checking','accepted','replayed','absent','ambiguous','conflict','manual_exception') NOT NULL,
  response_status    SMALLINT UNSIGNED NULL,
  response_sha256    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  coastmark_event_id BIGINT UNSIGNED NULL,
  invoice_id         BIGINT UNSIGNED NULL,
  invoice_line_id    BIGINT UNSIGNED NULL,
  detail_code        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cm_export_receipt_operation (tenant_id, operation_key),
  KEY ix_cm_export_receipt_claim (tenant_id, claim_id, id),
  KEY ix_cm_export_receipt_outcome (tenant_id, outcome, created_at, id),
  CONSTRAINT rf21_receipt_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants (id),
  CONSTRAINT rf21_receipt_claim FOREIGN KEY (tenant_id, claim_id)
    REFERENCES safeharbor_m021_reference_claims (tenant_id, id),
  CONSTRAINT rc21_receipt_operation_key
    CHECK (operation_key REGEXP '^safeharbor-op:[0-9a-f]{32}$'),
  CONSTRAINT rc21_receipt_response_status
    CHECK (response_status IS NULL OR response_status BETWEEN 100 AND 599),
  CONSTRAINT rc21_receipt_response_hash
    CHECK (response_sha256 IS NULL OR response_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT rc21_receipt_detail
    CHECK (detail_code REGEXP '^[a-z][a-z0-9_]{2,63}$'),
  CONSTRAINT rc21_receipt_ack_shape CHECK (
       (outcome = 'accepted'
        AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL AND invoice_line_id IS NOT NULL)
    OR (outcome = 'replayed'
        AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL)
    OR (outcome = 'manual_exception'
        AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL AND invoice_line_id IS NULL)
    OR (outcome NOT IN ('accepted','replayed','manual_exception')
        AND coastmark_event_id IS NULL AND invoice_id IS NULL AND invoice_line_id IS NULL)
  ),
  CONSTRAINT rc21_receipt_install_lock CHECK (0 = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COMMENT='safeharbor:migration:021:reference:receipts:v1';

-- These connection-local manifests are the source-owned answer key. Durable
-- reference objects may survive a failed run, so neither their owner comment
-- nor agreement with the live tables is enough to make their shape canonical.
DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_source_columns;
CREATE TEMPORARY TABLE safeharbor_m021_source_columns (
  table_name            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ordinal_position      SMALLINT UNSIGNED NOT NULL,
  column_name           VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  column_type           VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  is_nullable           VARCHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  column_default        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  extra                 VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  generation_expression VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  character_set_name    VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  collation_name        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (table_name,ordinal_position),
  UNIQUE KEY uq_m021_source_column (table_name,column_name)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_source_columns VALUES
  ('safeharbor_m021_reference_claims',1,'id','bigint unsigned','NO',NULL,'auto_increment','',NULL,NULL),
  ('safeharbor_m021_reference_claims',2,'tenant_id','int unsigned','NO',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_claims',3,'time_entry_id','int unsigned','NO',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_claims',4,'source_version','int unsigned','NO',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_claims',5,'event_key','varchar(64)','NO',NULL,'','','ascii','ascii_bin'),
  ('safeharbor_m021_reference_claims',6,'predecessor_claim_id','bigint unsigned','YES',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_claims',7,'payload_sha256','char(64)','NO',NULL,'','','ascii','ascii_bin'),
  ('safeharbor_m021_reference_claims',8,'payload_json','longtext','NO',NULL,'','','utf8mb4','utf8mb4_bin'),
  ('safeharbor_m021_reference_claims',9,'created_by_user_id','int unsigned','NO',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_claims',10,'created_at','datetime','NO','CURRENT_TIMESTAMP','DEFAULT_GENERATED','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',1,'id','bigint unsigned','NO',NULL,'auto_increment','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',2,'tenant_id','int unsigned','NO',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',3,'claim_id','bigint unsigned','NO',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',4,'operation_key','varchar(64)','NO',NULL,'','','ascii','ascii_bin'),
  ('safeharbor_m021_reference_receipts',5,'operation_kind',
   'enum(''dispatch_started'',''dispatch_result'',''status_started'',''status_result'')',
   'NO',NULL,'','','utf8mb4','@table'),
  ('safeharbor_m021_reference_receipts',6,'outcome',
   'enum(''dispatching'',''checking'',''accepted'',''replayed'',''absent'',''ambiguous'',''conflict'',''manual_exception'')',
   'NO',NULL,'','','utf8mb4','@table'),
  ('safeharbor_m021_reference_receipts',7,'response_status','smallint unsigned','YES',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',8,'response_sha256','char(64)','YES',NULL,'','','ascii','ascii_bin'),
  ('safeharbor_m021_reference_receipts',9,'coastmark_event_id','bigint unsigned','YES',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',10,'invoice_id','bigint unsigned','YES',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',11,'invoice_line_id','bigint unsigned','YES',NULL,'','',NULL,NULL),
  ('safeharbor_m021_reference_receipts',12,'detail_code','varchar(64)','NO',NULL,'','','ascii','ascii_bin'),
  ('safeharbor_m021_reference_receipts',13,'created_at','datetime','NO','CURRENT_TIMESTAMP','DEFAULT_GENERATED','',NULL,NULL);

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_source_indexes;
CREATE TEMPORARY TABLE safeharbor_m021_source_indexes (
  table_name       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  index_name       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  non_unique       TINYINT UNSIGNED NOT NULL,
  seq_in_index     SMALLINT UNSIGNED NOT NULL,
  column_name      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (table_name,index_name,seq_in_index)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_source_indexes VALUES
  ('safeharbor_m021_reference_claims','PRIMARY',0,1,'id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_tenant_id',0,1,'tenant_id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_tenant_id',0,2,'id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_event',0,1,'tenant_id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_event',0,2,'event_key'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_version',0,1,'tenant_id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_version',0,2,'time_entry_id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_version',0,3,'source_version'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_predecessor',0,1,'tenant_id'),
  ('safeharbor_m021_reference_claims','uq_cm_export_claim_predecessor',0,2,'predecessor_claim_id'),
  ('safeharbor_m021_reference_claims','ix_cm_export_claim_actor',1,1,'tenant_id'),
  ('safeharbor_m021_reference_claims','ix_cm_export_claim_actor',1,2,'created_by_user_id'),
  ('safeharbor_m021_reference_claims','ix_cm_export_claim_actor',1,3,'created_at'),
  ('safeharbor_m021_reference_claims','ix_cm_export_claim_actor',1,4,'id'),
  ('safeharbor_m021_reference_receipts','PRIMARY',0,1,'id'),
  ('safeharbor_m021_reference_receipts','uq_cm_export_receipt_operation',0,1,'tenant_id'),
  ('safeharbor_m021_reference_receipts','uq_cm_export_receipt_operation',0,2,'operation_key'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_claim',1,1,'tenant_id'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_claim',1,2,'claim_id'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_claim',1,3,'id'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_outcome',1,1,'tenant_id'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_outcome',1,2,'outcome'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_outcome',1,3,'created_at'),
  ('safeharbor_m021_reference_receipts','ix_cm_export_receipt_outcome',1,4,'id');

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_source_fks;
CREATE TEMPORARY TABLE safeharbor_m021_source_fks (
  table_name             VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  constraint_name        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ordinal_position       SMALLINT UNSIGNED NOT NULL,
  unique_position        SMALLINT UNSIGNED NOT NULL,
  column_name            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  referenced_table_name  VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  referenced_column_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  unique_constraint_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (table_name,constraint_name,ordinal_position)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_source_fks VALUES
  ('safeharbor_m021_reference_claims','rf21_claim_tenant',1,1,'tenant_id','tenants','id','PRIMARY'),
  ('safeharbor_m021_reference_claims','rf21_claim_entry',1,1,'tenant_id','time_entries','tenant_id','uq_time_entries_tenant_id'),
  ('safeharbor_m021_reference_claims','rf21_claim_entry',2,2,'time_entry_id','time_entries','id','uq_time_entries_tenant_id'),
  ('safeharbor_m021_reference_claims','rf21_claim_actor',1,1,'tenant_id','users','tenant_id','uq_users_tenant_id'),
  ('safeharbor_m021_reference_claims','rf21_claim_actor',2,2,'created_by_user_id','users','id','uq_users_tenant_id'),
  ('safeharbor_m021_reference_claims','rf21_claim_predecessor',1,1,'tenant_id','safeharbor_m021_reference_claims','tenant_id','uq_cm_export_claim_tenant_id'),
  ('safeharbor_m021_reference_claims','rf21_claim_predecessor',2,2,'predecessor_claim_id','safeharbor_m021_reference_claims','id','uq_cm_export_claim_tenant_id'),
  ('safeharbor_m021_reference_receipts','rf21_receipt_tenant',1,1,'tenant_id','tenants','id','PRIMARY'),
  ('safeharbor_m021_reference_receipts','rf21_receipt_claim',1,1,'tenant_id','safeharbor_m021_reference_claims','tenant_id','uq_cm_export_claim_tenant_id'),
  ('safeharbor_m021_reference_receipts','rf21_receipt_claim',2,2,'claim_id','safeharbor_m021_reference_claims','id','uq_cm_export_claim_tenant_id');

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_source_checks;
CREATE TEMPORARY TABLE safeharbor_m021_source_checks (
  table_name              VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  constraint_name         VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_clause           VARCHAR(1000) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  locked_clause_sha256    CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  unlocked_clause_sha256  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  failure_code            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  install_lock            TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (table_name,constraint_name)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_source_checks VALUES
  ('safeharbor_m021_reference_claims','rc21_claim_event_key',
   'event_key REGEXP ''^safeharbor-time:[0-9a-f]{32}$''',
   'b0ff62ea39436a737b7ac4a46104b0ac9de4c6ed6c973585288514fa96f81d6a',
   '1ab6e193b53d31e5319bcd7c0a1a0a5c5577ffd0eda5626982239b8df942774a',
   'migration_021_refcheck_claim_event_key_failed',0),
  ('safeharbor_m021_reference_claims','rc21_claim_hash',
   'payload_sha256 REGEXP ''^[0-9a-f]{64}$''',
   'e41382c12829cc003743061b7b98e1ffa2874ff693d40fa58d98edf47112b50e',
   '3945f0cbf0db8bde8cc0d151a21d25b856766a4c08394a58d67b4f89a74b4754',
   'migration_021_refcheck_claim_hash_failed',0),
  ('safeharbor_m021_reference_claims','rc21_claim_payload','JSON_VALID(payload_json)',
   '6cb5f6e924903937bfbf7d1babec06a276dfa7113254caf211c67eb34bce1bee',
   '6cb5f6e924903937bfbf7d1babec06a276dfa7113254caf211c67eb34bce1bee',
   'migration_021_refcheck_claim_payload_failed',0),
  ('safeharbor_m021_reference_claims','rc21_claim_predecessor_shape',
   '(source_version = 0 AND predecessor_claim_id IS NULL) OR (source_version > 0 AND predecessor_claim_id IS NOT NULL)',
   '6cbec1772ed27db3294e3c8f3e37861f7019b91cf963bb49f1e9a6460bb06354',
   '6cbec1772ed27db3294e3c8f3e37861f7019b91cf963bb49f1e9a6460bb06354',
   'migration_021_refcheck_claim_predecessor_failed',0),
  ('safeharbor_m021_reference_claims','rc21_claim_install_lock','0 = 1',
   'eead36e44ca02fb5bb86f314e618a18c9655c8f768fc947bde4e2c62ae81ed34',
   'eead36e44ca02fb5bb86f314e618a18c9655c8f768fc947bde4e2c62ae81ed34',
   'migration_021_refcheck_claim_install_lock_failed',1),
  ('safeharbor_m021_reference_receipts','rc21_receipt_operation_key',
   'operation_key REGEXP ''^safeharbor-op:[0-9a-f]{32}$''',
   '6a57f35e63aebc7e443fb1232f1342aedfde2ab967ae742e08ec264c9ea23122',
   '22c934a8902ae4ef0b7cbe51fc44bad948cbf7f0eebf40a849860901f6320143',
   'migration_021_refcheck_receipt_operation_key_failed',0),
  ('safeharbor_m021_reference_receipts','rc21_receipt_response_status',
   'response_status IS NULL OR response_status BETWEEN 100 AND 599',
   'f5979ef55263fbd6b1467a8f0f4ce8dc2b7d2b534e0fc8dd8a04e6ad3516694a',
   'f5979ef55263fbd6b1467a8f0f4ce8dc2b7d2b534e0fc8dd8a04e6ad3516694a',
   'migration_021_refcheck_receipt_status_failed',0),
  ('safeharbor_m021_reference_receipts','rc21_receipt_response_hash',
   'response_sha256 IS NULL OR response_sha256 REGEXP ''^[0-9a-f]{64}$''',
   '2f15defae536cb4bcbe22e1011303a8b3fd5763f712a9203d3cc619873e9e2fa',
   '0786410651b6a286a6e81946abe037804b6a831bc86504efed64adeb1a04ccd9',
   'migration_021_refcheck_receipt_hash_failed',0),
  ('safeharbor_m021_reference_receipts','rc21_receipt_detail',
   'detail_code REGEXP ''^[a-z][a-z0-9_]{2,63}$''',
   '752d32cd375870edce405dd5e0bf7e6090fb4ab4fc3480d72665f913424a5dcf',
   'e03ddc4b91e807cdfcf60b8ca00776b09544a78db5c61212cb0f196bfd7939e1',
   'migration_021_refcheck_receipt_detail_failed',0),
  ('safeharbor_m021_reference_receipts','rc21_receipt_ack_shape',
   '(outcome = ''accepted'' AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL AND invoice_line_id IS NOT NULL) OR (outcome = ''replayed'' AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL) OR (outcome = ''manual_exception'' AND coastmark_event_id IS NOT NULL AND invoice_id IS NOT NULL AND invoice_line_id IS NULL) OR (outcome NOT IN (''accepted'',''replayed'',''manual_exception'') AND coastmark_event_id IS NULL AND invoice_id IS NULL AND invoice_line_id IS NULL)',
   'e8e6bb3ba683e341ad1e5215ef718b7bbc2b28480173fc5b628546f997990ccb',
   'e8e6bb3ba683e341ad1e5215ef718b7bbc2b28480173fc5b628546f997990ccb',
   'migration_021_refcheck_receipt_ack_failed',0),
  ('safeharbor_m021_reference_receipts','rc21_receipt_install_lock','0 = 1',
   'eead36e44ca02fb5bb86f314e618a18c9655c8f768fc947bde4e2c62ae81ed34',
   'eead36e44ca02fb5bb86f314e618a18c9655c8f768fc947bde4e2c62ae81ed34',
   'migration_021_refcheck_receipt_install_lock_failed',1);

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_boundary_objects;
CREATE TEMPORARY TABLE safeharbor_m021_boundary_objects (
  source_table_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actual_table_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  object_kind       ENUM('reference','live') NOT NULL,
  expected_comment  VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (actual_table_name),
  KEY ix_m021_boundary_source (source_table_name)
) ENGINE=MEMORY;

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_reference_trigger_allowlist;
CREATE TEMPORARY TABLE safeharbor_m021_reference_trigger_allowlist (
  trigger_name       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_object_table VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_manipulation VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (trigger_name)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_reference_trigger_allowlist
  (trigger_name,event_object_table,event_manipulation)
VALUES
  ('trg_cm_ref_021_claim_insert_swap','safeharbor_m021_reference_claims','INSERT'),
  ('trg_cm_ref_021_claim_update_swap','safeharbor_m021_reference_claims','UPDATE'),
  ('trg_cm_ref_021_claim_delete_swap','safeharbor_m021_reference_claims','DELETE'),
  ('trg_cm_ref_021_receipt_insert_swap','safeharbor_m021_reference_receipts','INSERT'),
  ('trg_cm_ref_021_receipt_update_swap','safeharbor_m021_reference_receipts','UPDATE'),
  ('trg_cm_ref_021_receipt_delete_swap','safeharbor_m021_reference_receipts','DELETE'),
  ('trg_cm_ref_021_claim_before_insert','safeharbor_m021_reference_claims','INSERT'),
  ('trg_cm_ref_021_claim_no_update','safeharbor_m021_reference_claims','UPDATE'),
  ('trg_cm_ref_021_claim_no_delete','safeharbor_m021_reference_claims','DELETE'),
  ('trg_cm_ref_021_receipt_before_insert','safeharbor_m021_reference_receipts','INSERT'),
  ('trg_cm_ref_021_receipt_no_update','safeharbor_m021_reference_receipts','UPDATE'),
  ('trg_cm_ref_021_receipt_no_delete','safeharbor_m021_reference_receipts','DELETE');

SET @cm_reference_source_tables_ok = (
  SELECT COUNT(*)=2
     AND COALESCE(SUM(
       live.engine='InnoDB'
       AND charset_map.character_set_name='utf8mb4'
       AND CAST(live.table_comment AS BINARY)=CAST(
         IF(live.table_name='safeharbor_m021_reference_claims',
            'safeharbor:migration:021:reference:claims:v1',
            'safeharbor:migration:021:reference:receipts:v1') AS BINARY)
     ),0)=2
    FROM information_schema.tables live
    JOIN information_schema.collation_character_set_applicability charset_map
      ON charset_map.collation_name=live.table_collation
   WHERE live.table_schema=DATABASE()
     AND live.table_type='BASE TABLE'
     AND live.table_name IN
         ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
);
SET @cm_reference_source_columns_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.columns
           WHERE table_schema=DATABASE()
             AND table_name IN
                 ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))
           = COUNT(*)
     AND COALESCE(SUM(
           live.column_name <=> expected.column_name
       AND CAST(live.column_type AS BINARY) <=> CAST(expected.column_type AS BINARY)
       AND live.is_nullable <=> expected.is_nullable
       AND CAST(live.column_default AS BINARY) <=> CAST(expected.column_default AS BINARY)
       AND CAST(live.extra AS BINARY) <=> CAST(expected.extra AS BINARY)
       AND CAST(live.generation_expression AS BINARY)
             <=> CAST(expected.generation_expression AS BINARY)
       AND live.character_set_name <=> expected.character_set_name
       AND live.collation_name <=> IF(expected.collation_name='@table',
             reference_table.table_collation,expected.collation_name)
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_columns expected
    JOIN information_schema.tables reference_table
      ON reference_table.table_schema=DATABASE()
     AND reference_table.table_name=expected.table_name
    LEFT JOIN information_schema.columns live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.ordinal_position=expected.ordinal_position
);
SET @cm_reference_source_indexes_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema=DATABASE()
             AND table_name IN
                 ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))
           = COUNT(*)
     AND COALESCE(SUM(
           live.index_name <=> expected.index_name
       AND live.non_unique <=> expected.non_unique
       AND live.seq_in_index <=> expected.seq_in_index
       AND live.column_name <=> expected.column_name
       AND live.collation='A'
       AND live.sub_part IS NULL
       AND live.packed IS NULL
       AND live.nullable <=> IF(source_column.is_nullable='YES','YES','')
       AND live.index_type='BTREE'
       AND live.comment=''
       AND live.index_comment=''
       AND live.is_visible='YES'
       AND live.expression IS NULL
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_indexes expected
    JOIN safeharbor_m021_source_columns source_column
      ON source_column.table_name=expected.table_name
     AND source_column.column_name=expected.column_name
    LEFT JOIN information_schema.statistics live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.index_name=expected.index_name
     AND live.seq_in_index=expected.seq_in_index
);
SET @cm_reference_source_fks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.key_column_usage
           WHERE table_schema=DATABASE()
             AND table_name IN
                 ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
             AND referenced_table_name IS NOT NULL)=COUNT(*)
     AND COALESCE(SUM(
           live.constraint_name <=> expected.constraint_name
       AND live.ordinal_position <=> expected.ordinal_position
       AND live.position_in_unique_constraint <=> expected.unique_position
       AND live.column_name <=> expected.column_name
       AND live.referenced_table_schema=DATABASE()
       AND live.referenced_table_name <=> expected.referenced_table_name
       AND live.referenced_column_name <=> expected.referenced_column_name
       AND rule.unique_constraint_schema=DATABASE()
       AND rule.unique_constraint_name <=> expected.unique_constraint_name
       AND rule.match_option='NONE'
       AND rule.update_rule='NO ACTION'
       AND rule.delete_rule='NO ACTION'
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_fks expected
    LEFT JOIN information_schema.key_column_usage live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.constraint_name=expected.constraint_name
     AND live.ordinal_position=expected.ordinal_position
    LEFT JOIN information_schema.referential_constraints rule
      ON rule.constraint_schema=live.constraint_schema
     AND rule.table_name=live.table_name
     AND rule.constraint_name=live.constraint_name
);
SET @cm_reference_source_check_definition_failure = (
  SELECT MIN(COALESCE(expected.failure_code,
                      'migration_021_refcheck_unexpected_failed'))
     FROM information_schema.table_constraints live_constraint
     JOIN information_schema.check_constraints live_check
       ON live_check.constraint_schema=live_constraint.constraint_schema
      AND live_check.constraint_name=live_constraint.constraint_name
     LEFT JOIN safeharbor_m021_source_checks expected
       ON expected.table_name=live_constraint.table_name
      AND expected.constraint_name=live_constraint.constraint_name
    WHERE live_constraint.constraint_schema=DATABASE()
      AND live_constraint.table_name IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
      AND live_constraint.constraint_type='CHECK'
      AND (expected.constraint_name IS NULL
           OR live_constraint.enforced<>'YES'
           OR NOT (
             SHA2(CAST(live_check.check_clause AS BINARY),256)
               <=> expected.locked_clause_sha256
             OR SHA2(CAST(live_check.check_clause AS BINARY),256)
               <=> expected.unlocked_clause_sha256
           ))
);
SET @cm_reference_source_check_definitions_ok = (
  @cm_reference_source_check_definition_failure IS NULL
);
SET @cm_reference_source_required_check_failure = (
  SELECT MIN(expected.failure_code)
     FROM safeharbor_m021_source_checks expected
     LEFT JOIN information_schema.table_constraints live_constraint
       ON live_constraint.constraint_schema=DATABASE()
      AND live_constraint.table_name=expected.table_name
      AND live_constraint.constraint_name=expected.constraint_name
      AND live_constraint.constraint_type='CHECK'
      AND live_constraint.enforced='YES'
    WHERE expected.install_lock=0
      AND live_constraint.constraint_name IS NULL
);
SET @cm_reference_source_required_checks_ok = (
  @cm_reference_source_required_check_failure IS NULL
);
SET @cm_reference_source_claim_install_lock_count = (
  SELECT COUNT(*) FROM information_schema.table_constraints
   WHERE constraint_schema=DATABASE()
     AND table_name='safeharbor_m021_reference_claims'
     AND constraint_type='CHECK'
     AND constraint_name='rc21_claim_install_lock'
);
SET @cm_reference_source_receipt_install_lock_count = (
  SELECT COUNT(*) FROM information_schema.table_constraints
   WHERE constraint_schema=DATABASE()
     AND table_name='safeharbor_m021_reference_receipts'
     AND constraint_type='CHECK'
     AND constraint_name='rc21_receipt_install_lock'
);
SET @cm_reference_source_checks_ok = (
  @cm_reference_source_check_definitions_ok=1
  AND @cm_reference_source_required_checks_ok=1
  AND @cm_reference_source_claim_install_lock_count<=1
  AND @cm_reference_source_receipt_install_lock_count<=1
);
SET @cm_reference_entry_source_shape_ok = (
  @cm_reference_source_tables_ok=1
  AND @cm_reference_source_columns_ok=1
  AND @cm_reference_source_indexes_ok=1
  AND @cm_reference_source_fks_ok=1
  AND @cm_reference_source_checks_ok=1
);

SET @cm_reference_entry_owned = (
  SELECT COUNT(*)=2
     AND COALESCE(SUM(
       table_name='safeharbor_m021_reference_claims'
       AND CAST(table_comment AS BINARY)=
           CAST('safeharbor:migration:021:reference:claims:v1' AS BINARY)
     ),0)=1
     AND COALESCE(SUM(
       table_name='safeharbor_m021_reference_receipts'
       AND CAST(table_comment AS BINARY)=
           CAST('safeharbor:migration:021:reference:receipts:v1' AS BINARY)
     ),0)=1
    FROM information_schema.tables
   WHERE table_schema=DATABASE()
     AND table_type='BASE TABLE'
     AND table_name IN
         ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
);
SET @cm_reference_entry_empty = (
  (SELECT COUNT(*) FROM safeharbor_m021_reference_claims)=0
  AND (SELECT COUNT(*) FROM safeharbor_m021_reference_receipts)=0
);
SET @cm_reference_entry_dependencies_ok = (
  (SELECT COUNT(*)
     FROM information_schema.key_column_usage dependent
    WHERE dependent.referenced_table_schema=DATABASE()
      AND dependent.referenced_table_name IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
      AND NOT (
        dependent.table_schema=DATABASE()
        AND (
          (dependent.table_name='safeharbor_m021_reference_claims'
           AND dependent.constraint_name='rf21_claim_predecessor'
           AND ((dependent.ordinal_position=1
                 AND dependent.column_name='tenant_id'
                 AND dependent.referenced_column_name='tenant_id')
             OR (dependent.ordinal_position=2
                 AND dependent.column_name='predecessor_claim_id'
                 AND dependent.referenced_column_name='id')))
          OR
          (dependent.table_name='safeharbor_m021_reference_receipts'
           AND dependent.constraint_name='rf21_receipt_claim'
           AND ((dependent.ordinal_position=1
                 AND dependent.column_name='tenant_id'
                 AND dependent.referenced_column_name='tenant_id')
             OR (dependent.ordinal_position=2
                 AND dependent.column_name='claim_id'
                 AND dependent.referenced_column_name='id')))
        )
      ))=0
  AND (SELECT COUNT(*)
         FROM information_schema.view_table_usage
        WHERE table_schema=DATABASE()
          AND table_name IN
              ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))=0
  AND (SELECT COUNT(*)
         FROM information_schema.routines
        WHERE routine_schema=DATABASE()
          AND (routine_definition IS NULL
               OR LOCATE('safeharbor_m021_reference_claims',
                         LOWER(routine_definition))>0
               OR LOCATE('safeharbor_m021_reference_receipts',
                         LOWER(routine_definition))>0))=0
);
-- MySQL cannot reopen one temporary table twice in a statement. Validate
-- reference-table attachments and schema-reserved names in separate exact
-- statements, then combine the two fail-closed answers.
SET @cm_reference_entry_object_triggers_ok = (
  SELECT COUNT(*)=0
    FROM information_schema.triggers live
    LEFT JOIN safeharbor_m021_reference_trigger_allowlist allowed
      ON CAST(allowed.trigger_name AS BINARY)=CAST(live.trigger_name AS BINARY)
     AND CAST(allowed.event_object_table AS BINARY)=CAST(live.event_object_table AS BINARY)
     AND CAST(allowed.event_manipulation AS BINARY)=CAST(live.event_manipulation AS BINARY)
   WHERE live.trigger_schema=DATABASE()
     AND live.event_object_table IN
         ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
     AND (allowed.trigger_name IS NULL
          OR live.action_timing<>'BEFORE'
          OR live.action_orientation<>'ROW'
          OR live.action_condition IS NOT NULL)
);
SET @cm_reference_entry_reserved_triggers_ok = (
  SELECT COUNT(*)=0
    FROM information_schema.triggers live
    JOIN safeharbor_m021_reference_trigger_allowlist reserved
      ON LOWER(reserved.trigger_name)=LOWER(live.trigger_name)
   WHERE live.trigger_schema=DATABASE()
     AND (CAST(reserved.trigger_name AS BINARY)<>CAST(live.trigger_name AS BINARY)
          OR CAST(reserved.event_object_table AS BINARY)<>
             CAST(live.event_object_table AS BINARY)
          OR CAST(reserved.event_manipulation AS BINARY)<>
             CAST(live.event_manipulation AS BINARY)
          OR live.action_timing<>'BEFORE'
          OR live.action_orientation<>'ROW'
          OR live.action_condition IS NOT NULL)
);
SET @cm_reference_entry_triggers_ok = (
  @cm_reference_entry_object_triggers_ok=1
  AND @cm_reference_entry_reserved_triggers_ok=1
);
SET @cm_reference_entry_failure = CASE
  WHEN NOT (@cm_m021_lock_owned <=> 1) THEN 'migration_021_advisory_lock_lost'
  WHEN NOT (@cm_reference_entry_owned <=> 1) THEN 'migration_021_reference_owner_failed'
  WHEN NOT (@cm_reference_entry_empty <=> 1) THEN 'migration_021_reference_rows_not_empty'
  WHEN NOT (@cm_reference_entry_dependencies_ok <=> 1) THEN 'migration_021_reference_dependency_failed'
  WHEN NOT (@cm_reference_source_tables_ok <=> 1) THEN 'migration_021_reference_source_tables_failed'
  WHEN NOT (@cm_reference_source_columns_ok <=> 1) THEN 'migration_021_reference_source_columns_failed'
  WHEN NOT (@cm_reference_source_indexes_ok <=> 1) THEN 'migration_021_reference_source_indexes_failed'
  WHEN NOT (@cm_reference_source_fks_ok <=> 1) THEN 'migration_021_reference_source_fks_failed'
  WHEN @cm_reference_source_check_definition_failure IS NOT NULL
    THEN @cm_reference_source_check_definition_failure
  WHEN @cm_reference_source_required_check_failure IS NOT NULL
    THEN @cm_reference_source_required_check_failure
  WHEN NOT (@cm_reference_source_claim_install_lock_count<=1)
    THEN 'migration_021_refcheck_claim_install_lifecycle_failed'
  WHEN NOT (@cm_reference_source_receipt_install_lock_count<=1)
    THEN 'migration_021_refcheck_receipt_install_lifecycle_failed'
  WHEN NOT (@cm_reference_entry_triggers_ok <=> 1) THEN 'migration_021_reference_trigger_state_failed'
  ELSE NULL
END;
SET @cm_reference_entry_sql = IF(
  @cm_reference_entry_failure IS NULL,
  'DO 0',
  CONCAT('SELECT * FROM information_schema.',@cm_reference_entry_failure)
);
PREPARE cm_export_statement FROM @cm_reference_entry_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

DROP TRIGGER IF EXISTS trg_cm_ref_021_claim_insert_swap;
DROP TRIGGER IF EXISTS trg_cm_ref_021_claim_update_swap;
DROP TRIGGER IF EXISTS trg_cm_ref_021_claim_delete_swap;
DROP TRIGGER IF EXISTS trg_cm_ref_021_receipt_insert_swap;
DROP TRIGGER IF EXISTS trg_cm_ref_021_receipt_update_swap;
DROP TRIGGER IF EXISTS trg_cm_ref_021_receipt_delete_swap;
DROP TRIGGER IF EXISTS trg_cm_ref_021_claim_before_insert;
DROP TRIGGER IF EXISTS trg_cm_ref_021_claim_no_update;
DROP TRIGGER IF EXISTS trg_cm_ref_021_claim_no_delete;
DROP TRIGGER IF EXISTS trg_cm_ref_021_receipt_before_insert;
DROP TRIGGER IF EXISTS trg_cm_ref_021_receipt_no_update;
DROP TRIGGER IF EXISTS trg_cm_ref_021_receipt_no_delete;

DELIMITER $$
-- Build the exact trigger answer key on migration-owned reference tables.
-- MySQL serializes both the reference and live bodies on this same server;
-- binary ACTION_STATEMENT hashes therefore preserve every quoted byte
-- without depending on formatting differences between MySQL versions.
CREATE TRIGGER trg_cm_ref_021_claim_insert_swap
BEFORE INSERT ON safeharbor_m021_reference_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 claim trigger swap';
END$$
CREATE TRIGGER trg_cm_ref_021_claim_update_swap
BEFORE UPDATE ON safeharbor_m021_reference_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 claim trigger swap';
END$$
CREATE TRIGGER trg_cm_ref_021_claim_delete_swap
BEFORE DELETE ON safeharbor_m021_reference_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 claim trigger swap';
END$$
CREATE TRIGGER trg_cm_ref_021_receipt_insert_swap
BEFORE INSERT ON safeharbor_m021_reference_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 receipt trigger swap';
END$$
CREATE TRIGGER trg_cm_ref_021_receipt_update_swap
BEFORE UPDATE ON safeharbor_m021_reference_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 receipt trigger swap';
END$$
CREATE TRIGGER trg_cm_ref_021_receipt_delete_swap
BEFORE DELETE ON safeharbor_m021_reference_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 receipt trigger swap';
END$$
CREATE TRIGGER trg_cm_ref_021_claim_before_insert
BEFORE INSERT ON safeharbor_m021_reference_claims
FOR EACH ROW
BEGIN
  DECLARE tenant_found INT DEFAULT 0;
  DECLARE parent_found INT DEFAULT 0;
  DECLARE parent_status VARCHAR(16) DEFAULT NULL;
  DECLARE parent_billable TINYINT DEFAULT NULL;
  DECLARE parent_reviewer INT UNSIGNED DEFAULT NULL;
  DECLARE parent_reviewed DATETIME DEFAULT NULL;
  DECLARE parent_client_id INT UNSIGNED DEFAULT NULL;
  DECLARE binding_found INT DEFAULT 0;
  DECLARE binding_customer_id CHAR(36) DEFAULT NULL;
  DECLARE binding_status VARCHAR(16) DEFAULT NULL;
  DECLARE payload_client_key VARCHAR(128) DEFAULT NULL;
  DECLARE actor_found INT DEFAULT 0;
  DECLARE actor_role VARCHAR(32) DEFAULT NULL;
  DECLARE actor_active TINYINT DEFAULT NULL;
  DECLARE latest_version INT DEFAULT -1;
  DECLARE latest_claim_id BIGINT UNSIGNED DEFAULT NULL;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET tenant_found = 0;
    SELECT 1 INTO tenant_found FROM tenants WHERE id=NEW.tenant_id FOR UPDATE;
  END;
  IF tenant_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim tenant does not exist';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET parent_found = 0;
    SELECT 1,approval_status,billable,reviewed_by_user_id,reviewed_at,client_id
      INTO parent_found,parent_status,parent_billable,parent_reviewer,parent_reviewed,
           parent_client_id
      FROM time_entries
     WHERE tenant_id=NEW.tenant_id AND id=NEW.time_entry_id
     FOR UPDATE;
  END;
  IF parent_found <> 1 OR BINARY parent_status <> BINARY 'approved' OR parent_billable <> 1
     OR parent_reviewer IS NULL OR parent_reviewed IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claims require approved billable reviewed time';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND
      BEGIN
        SET binding_found=0;
        SET binding_customer_id=NULL;
        SET binding_status=NULL;
      END;
    SELECT 1,customer_id,status
      INTO binding_found,binding_customer_id,binding_status
      FROM suite_customer_sync_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=parent_client_id
     FOR UPDATE;
  END;
  SET payload_client_key=JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json,'$.client_key'));
  IF binding_found <> 1 OR BINARY binding_status <> BINARY 'active'
     OR NOT (BINARY payload_client_key <=>
             BINARY CONCAT('milepost-customer:',binding_customer_id)) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Export claims require an active matching customer binding';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET actor_found = 0;
    SELECT 1,role,is_active INTO actor_found,actor_role,actor_active
      FROM users
     WHERE tenant_id=NEW.tenant_id AND id=NEW.created_by_user_id
     FOR UPDATE;
  END;
  IF actor_found <> 1 OR actor_active <> 1
     OR (BINARY actor_role <> BINARY 'owner'
         AND BINARY actor_role <> BINARY 'admin') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim actor is not authorized';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND
      BEGIN SET latest_version=-1; SET latest_claim_id=NULL; END;
    SELECT source_version,id INTO latest_version,latest_claim_id
      FROM coastmark_time_export_claims
     WHERE tenant_id=NEW.tenant_id AND time_entry_id=NEW.time_entry_id
     ORDER BY source_version DESC LIMIT 1;
  END;
  IF NEW.source_version <> latest_version + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim does not follow current source version';
  END IF;
  IF NOT (NEW.predecessor_claim_id <=> latest_claim_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim predecessor is not current';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$
CREATE TRIGGER trg_cm_ref_021_claim_no_update
BEFORE UPDATE ON safeharbor_m021_reference_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export claims are immutable';
END$$
CREATE TRIGGER trg_cm_ref_021_claim_no_delete
BEFORE DELETE ON safeharbor_m021_reference_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export claims cannot be deleted';
END$$
CREATE TRIGGER trg_cm_ref_021_receipt_before_insert
BEFORE INSERT ON safeharbor_m021_reference_receipts
FOR EACH ROW
BEGIN
  DECLARE tenant_found INT DEFAULT 0;
  DECLARE claim_found INT DEFAULT 0;
  DECLARE latest_found INT DEFAULT 0;
  DECLARE latest_kind VARCHAR(32) DEFAULT NULL;
  DECLARE latest_outcome VARCHAR(32) DEFAULT NULL;
  DECLARE latest_created DATETIME DEFAULT NULL;
  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET tenant_found=0;
    SELECT 1 INTO tenant_found FROM tenants WHERE id=NEW.tenant_id FOR UPDATE;
  END;
  IF tenant_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export receipt tenant does not exist';
  END IF;
  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET claim_found=0;
    SELECT 1 INTO claim_found
      FROM coastmark_time_export_claims
     WHERE tenant_id=NEW.tenant_id AND id=NEW.claim_id
     FOR UPDATE;
  END;
  IF claim_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export receipt claim does not exist';
  END IF;
  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND
      BEGIN
        SET latest_found=0;
        SET latest_kind=NULL;
        SET latest_outcome=NULL;
        SET latest_created=NULL;
      END;
    SELECT 1,operation_kind,outcome,created_at
      INTO latest_found,latest_kind,latest_outcome,latest_created
      FROM coastmark_time_export_receipts
     WHERE tenant_id=NEW.tenant_id AND claim_id=NEW.claim_id
     ORDER BY id DESC LIMIT 1;
  END;
  IF NEW.operation_kind = 'dispatch_started' THEN
    IF NEW.outcome <> 'dispatching'
       OR (latest_found=1 AND latest_outcome <> 'absent') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export dispatch transition is not permitted';
    END IF;
  ELSEIF NEW.operation_kind = 'status_started' THEN
    IF NEW.outcome <> 'checking'
       OR NOT (IS_USED_LOCK(CONCAT('safeharbor:cm-status:',NEW.claim_id))
               <=> CONNECTION_ID())
       OR (latest_found=1 AND latest_outcome IN
           ('accepted','replayed','manual_exception','conflict'))
       OR (latest_found=1
           AND latest_outcome IN ('dispatching','checking')
           AND latest_created > DATE_SUB(UTC_TIMESTAMP(),INTERVAL 35 SECOND)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export status transition is not permitted';
    END IF;
  ELSEIF NEW.operation_kind = 'dispatch_result' THEN
    IF latest_found<>1 OR latest_kind <> 'dispatch_started' OR latest_outcome <> 'dispatching'
       OR NEW.outcome NOT IN ('accepted','replayed','ambiguous','conflict','manual_exception') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export dispatch result transition is not permitted';
    END IF;
  ELSEIF NEW.operation_kind = 'status_result' THEN
    IF latest_found<>1 OR latest_kind <> 'status_started' OR latest_outcome <> 'checking'
       OR NEW.outcome NOT IN ('accepted','replayed','absent','ambiguous','conflict','manual_exception') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export status result transition is not permitted';
    END IF;
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export receipt operation is not permitted';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$
CREATE TRIGGER trg_cm_ref_021_receipt_no_update
BEFORE UPDATE ON safeharbor_m021_reference_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export receipts are immutable';
END$$
CREATE TRIGGER trg_cm_ref_021_receipt_no_delete
BEFORE DELETE ON safeharbor_m021_reference_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export receipts cannot be deleted';
END$$
DELIMITER ;


SET @cm_claim_table_ok = (
  SELECT COUNT(*) = 2
     AND COUNT(DISTINCT engine) = 1
     AND COUNT(DISTINCT table_collation) = 1
    FROM information_schema.tables
   WHERE table_schema = DATABASE()
     AND table_name IN
         ('coastmark_time_export_claims','safeharbor_m021_reference_claims')
);
SET @cm_receipt_table_ok = (
  SELECT COUNT(*) = 2
     AND COUNT(DISTINCT engine) = 1
     AND COUNT(DISTINCT table_collation) = 1
    FROM information_schema.tables
   WHERE table_schema = DATABASE()
     AND table_name IN
         ('coastmark_time_export_receipts','safeharbor_m021_reference_receipts')
);
SET @cm_claim_columns_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.columns
           WHERE table_schema=DATABASE()
             AND table_name='coastmark_time_export_claims') = COUNT(*)
     AND COALESCE(SUM(
           live_column.column_name <=> canonical_column.column_name
       AND CAST(live_column.column_type AS BINARY)
             <=> CAST(canonical_column.column_type AS BINARY)
       AND live_column.is_nullable <=> canonical_column.is_nullable
       AND CAST(live_column.column_default AS BINARY)
             <=> CAST(canonical_column.column_default AS BINARY)
       AND CAST(live_column.extra AS BINARY)
             <=> CAST(canonical_column.extra AS BINARY)
       AND CAST(live_column.generation_expression AS BINARY)
             <=> CAST(canonical_column.generation_expression AS BINARY)
       AND live_column.character_set_name <=> canonical_column.character_set_name
       AND live_column.collation_name <=> canonical_column.collation_name
     ),0) = COUNT(*)
    FROM information_schema.columns canonical_column
    LEFT JOIN information_schema.columns live_column
      ON live_column.table_schema=canonical_column.table_schema
     AND live_column.table_name='coastmark_time_export_claims'
     AND live_column.ordinal_position=canonical_column.ordinal_position
   WHERE canonical_column.table_schema=DATABASE()
     AND canonical_column.table_name='safeharbor_m021_reference_claims'
);
SET @cm_receipt_columns_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.columns
           WHERE table_schema=DATABASE()
             AND table_name='coastmark_time_export_receipts') = COUNT(*)
     AND COALESCE(SUM(
           live_column.column_name <=> canonical_column.column_name
       AND CAST(live_column.column_type AS BINARY)
             <=> CAST(canonical_column.column_type AS BINARY)
       AND live_column.is_nullable <=> canonical_column.is_nullable
       AND CAST(live_column.column_default AS BINARY)
             <=> CAST(canonical_column.column_default AS BINARY)
       AND CAST(live_column.extra AS BINARY)
             <=> CAST(canonical_column.extra AS BINARY)
       AND CAST(live_column.generation_expression AS BINARY)
             <=> CAST(canonical_column.generation_expression AS BINARY)
       AND live_column.character_set_name <=> canonical_column.character_set_name
       AND live_column.collation_name <=> canonical_column.collation_name
     ),0) = COUNT(*)
    FROM information_schema.columns canonical_column
    LEFT JOIN information_schema.columns live_column
      ON live_column.table_schema=canonical_column.table_schema
     AND live_column.table_name='coastmark_time_export_receipts'
     AND live_column.ordinal_position=canonical_column.ordinal_position
   WHERE canonical_column.table_schema=DATABASE()
     AND canonical_column.table_name='safeharbor_m021_reference_receipts'
);
SET @cm_claim_indexes_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema=DATABASE()
             AND table_name='coastmark_time_export_claims') = COUNT(*)
     AND COALESCE(SUM(
           live_index.index_name <=> canonical_index.index_name
       AND live_index.non_unique <=> canonical_index.non_unique
       AND live_index.seq_in_index <=> canonical_index.seq_in_index
       AND live_index.column_name <=> canonical_index.column_name
       AND live_index.collation <=> canonical_index.collation
       AND live_index.sub_part <=> canonical_index.sub_part
       AND live_index.packed <=> canonical_index.packed
       AND live_index.nullable <=> canonical_index.nullable
       AND live_index.index_type <=> canonical_index.index_type
       AND live_index.comment <=> canonical_index.comment
       AND live_index.index_comment <=> canonical_index.index_comment
       AND live_index.is_visible <=> canonical_index.is_visible
       AND CAST(live_index.expression AS BINARY)
             <=> CAST(canonical_index.expression AS BINARY)
     ),0) = COUNT(*)
    FROM information_schema.statistics canonical_index
    LEFT JOIN information_schema.statistics live_index
      ON live_index.table_schema=canonical_index.table_schema
     AND live_index.table_name='coastmark_time_export_claims'
     AND live_index.index_name=canonical_index.index_name
     AND live_index.seq_in_index=canonical_index.seq_in_index
   WHERE canonical_index.table_schema=DATABASE()
     AND canonical_index.table_name='safeharbor_m021_reference_claims'
);
SET @cm_receipt_indexes_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema=DATABASE()
             AND table_name='coastmark_time_export_receipts') = COUNT(*)
     AND COALESCE(SUM(
           live_index.index_name <=> canonical_index.index_name
       AND live_index.non_unique <=> canonical_index.non_unique
       AND live_index.seq_in_index <=> canonical_index.seq_in_index
       AND live_index.column_name <=> canonical_index.column_name
       AND live_index.collation <=> canonical_index.collation
       AND live_index.sub_part <=> canonical_index.sub_part
       AND live_index.packed <=> canonical_index.packed
       AND live_index.nullable <=> canonical_index.nullable
       AND live_index.index_type <=> canonical_index.index_type
       AND live_index.comment <=> canonical_index.comment
       AND live_index.index_comment <=> canonical_index.index_comment
       AND live_index.is_visible <=> canonical_index.is_visible
       AND CAST(live_index.expression AS BINARY)
             <=> CAST(canonical_index.expression AS BINARY)
     ),0) = COUNT(*)
    FROM information_schema.statistics canonical_index
    LEFT JOIN information_schema.statistics live_index
      ON live_index.table_schema=canonical_index.table_schema
     AND live_index.table_name='coastmark_time_export_receipts'
     AND live_index.index_name=canonical_index.index_name
     AND live_index.seq_in_index=canonical_index.seq_in_index
   WHERE canonical_index.table_schema=DATABASE()
     AND canonical_index.table_name='safeharbor_m021_reference_receipts'
);
SET @cm_claim_fks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.key_column_usage
           WHERE table_schema=DATABASE()
             AND table_name='coastmark_time_export_claims'
             AND referenced_table_name IS NOT NULL) = COUNT(*)
     AND COALESCE(SUM(
           live_key.constraint_name
             <=> CONCAT('fk_cm_export_',SUBSTRING(canonical_key.constraint_name,6))
       AND live_key.constraint_schema <=> canonical_key.constraint_schema
       AND live_key.table_schema <=> canonical_key.table_schema
       AND live_key.ordinal_position <=> canonical_key.ordinal_position
       AND live_key.position_in_unique_constraint
             <=> canonical_key.position_in_unique_constraint
       AND live_key.column_name <=> canonical_key.column_name
       AND live_key.referenced_table_schema <=> canonical_key.referenced_table_schema
       AND live_key.referenced_table_name <=>
             IF(canonical_key.referenced_table_name='safeharbor_m021_reference_claims',
                'coastmark_time_export_claims',canonical_key.referenced_table_name)
       AND live_key.referenced_column_name <=> canonical_key.referenced_column_name
       AND live_rule.unique_constraint_schema <=> canonical_rule.unique_constraint_schema
       AND live_rule.unique_constraint_name <=> canonical_rule.unique_constraint_name
       AND live_rule.match_option <=> canonical_rule.match_option
       AND live_rule.update_rule <=> canonical_rule.update_rule
       AND live_rule.delete_rule <=> canonical_rule.delete_rule
     ),0) = COUNT(*)
    FROM information_schema.key_column_usage canonical_key
    JOIN information_schema.referential_constraints canonical_rule
      ON canonical_rule.constraint_schema=canonical_key.constraint_schema
     AND canonical_rule.table_name=canonical_key.table_name
     AND canonical_rule.constraint_name=canonical_key.constraint_name
    LEFT JOIN information_schema.key_column_usage live_key
      ON live_key.table_schema=canonical_key.table_schema
     AND live_key.table_name='coastmark_time_export_claims'
     AND live_key.constraint_name=
           CONCAT('fk_cm_export_',SUBSTRING(canonical_key.constraint_name,6))
     AND live_key.ordinal_position=canonical_key.ordinal_position
    LEFT JOIN information_schema.referential_constraints live_rule
      ON live_rule.constraint_schema=live_key.constraint_schema
     AND live_rule.table_name=live_key.table_name
     AND live_rule.constraint_name=live_key.constraint_name
   WHERE canonical_key.table_schema=DATABASE()
     AND canonical_key.table_name='safeharbor_m021_reference_claims'
     AND canonical_key.referenced_table_name IS NOT NULL
);
SET @cm_receipt_fks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.key_column_usage
           WHERE table_schema=DATABASE()
             AND table_name='coastmark_time_export_receipts'
             AND referenced_table_name IS NOT NULL) = COUNT(*)
     AND COALESCE(SUM(
           live_key.constraint_name
             <=> CONCAT('fk_cm_export_',SUBSTRING(canonical_key.constraint_name,6))
       AND live_key.constraint_schema <=> canonical_key.constraint_schema
       AND live_key.table_schema <=> canonical_key.table_schema
       AND live_key.ordinal_position <=> canonical_key.ordinal_position
       AND live_key.position_in_unique_constraint
             <=> canonical_key.position_in_unique_constraint
       AND live_key.column_name <=> canonical_key.column_name
       AND live_key.referenced_table_schema <=> canonical_key.referenced_table_schema
       AND live_key.referenced_table_name <=>
             IF(canonical_key.referenced_table_name='safeharbor_m021_reference_claims',
                'coastmark_time_export_claims',canonical_key.referenced_table_name)
       AND live_key.referenced_column_name <=> canonical_key.referenced_column_name
       AND live_rule.unique_constraint_schema <=> canonical_rule.unique_constraint_schema
       AND live_rule.unique_constraint_name <=> canonical_rule.unique_constraint_name
       AND live_rule.match_option <=> canonical_rule.match_option
       AND live_rule.update_rule <=> canonical_rule.update_rule
       AND live_rule.delete_rule <=> canonical_rule.delete_rule
     ),0) = COUNT(*)
    FROM information_schema.key_column_usage canonical_key
    JOIN information_schema.referential_constraints canonical_rule
      ON canonical_rule.constraint_schema=canonical_key.constraint_schema
     AND canonical_rule.table_name=canonical_key.table_name
     AND canonical_rule.constraint_name=canonical_key.constraint_name
    LEFT JOIN information_schema.key_column_usage live_key
      ON live_key.table_schema=canonical_key.table_schema
     AND live_key.table_name='coastmark_time_export_receipts'
     AND live_key.constraint_name=
           CONCAT('fk_cm_export_',SUBSTRING(canonical_key.constraint_name,6))
     AND live_key.ordinal_position=canonical_key.ordinal_position
    LEFT JOIN information_schema.referential_constraints live_rule
      ON live_rule.constraint_schema=live_key.constraint_schema
     AND live_rule.table_name=live_key.table_name
     AND live_rule.constraint_name=live_key.constraint_name
   WHERE canonical_key.table_schema=DATABASE()
     AND canonical_key.table_name='safeharbor_m021_reference_receipts'
     AND canonical_key.referenced_table_name IS NOT NULL
);
SET @cm_claim_install_lock_present = (
  SELECT COALESCE(SUM(
           live_constraint.constraint_name='ck_cm_export_claim_install_lock'
       AND live_constraint.enforced=canonical_constraint.enforced
       AND CAST(live_check.check_clause AS BINARY)
             <=> CAST(canonical_check.check_clause AS BINARY)
     ),0)=1
    FROM information_schema.table_constraints canonical_constraint
    JOIN information_schema.check_constraints canonical_check
      ON canonical_check.constraint_schema=canonical_constraint.constraint_schema
     AND canonical_check.constraint_name=canonical_constraint.constraint_name
    LEFT JOIN information_schema.table_constraints live_constraint
      ON live_constraint.constraint_schema=canonical_constraint.constraint_schema
     AND live_constraint.table_name='coastmark_time_export_claims'
     AND live_constraint.constraint_name='ck_cm_export_claim_install_lock'
     AND live_constraint.constraint_type='CHECK'
    LEFT JOIN information_schema.check_constraints live_check
      ON live_check.constraint_schema=live_constraint.constraint_schema
     AND live_check.constraint_name=live_constraint.constraint_name
   WHERE canonical_constraint.constraint_schema=DATABASE()
     AND canonical_constraint.table_name='safeharbor_m021_reference_claims'
     AND canonical_constraint.constraint_name='rc21_claim_install_lock'
     AND canonical_constraint.constraint_type='CHECK'
);
SET @cm_receipt_install_lock_present = (
  SELECT COALESCE(SUM(
           live_constraint.constraint_name='ck_cm_export_receipt_install_lock'
       AND live_constraint.enforced=canonical_constraint.enforced
       AND CAST(live_check.check_clause AS BINARY)
             <=> CAST(canonical_check.check_clause AS BINARY)
     ),0)=1
    FROM information_schema.table_constraints canonical_constraint
    JOIN information_schema.check_constraints canonical_check
      ON canonical_check.constraint_schema=canonical_constraint.constraint_schema
     AND canonical_check.constraint_name=canonical_constraint.constraint_name
    LEFT JOIN information_schema.table_constraints live_constraint
      ON live_constraint.constraint_schema=canonical_constraint.constraint_schema
     AND live_constraint.table_name='coastmark_time_export_receipts'
     AND live_constraint.constraint_name='ck_cm_export_receipt_install_lock'
     AND live_constraint.constraint_type='CHECK'
    LEFT JOIN information_schema.check_constraints live_check
      ON live_check.constraint_schema=live_constraint.constraint_schema
     AND live_check.constraint_name=live_constraint.constraint_name
   WHERE canonical_constraint.constraint_schema=DATABASE()
     AND canonical_constraint.table_name='safeharbor_m021_reference_receipts'
     AND canonical_constraint.constraint_name='rc21_receipt_install_lock'
      AND canonical_constraint.constraint_type='CHECK'
);
-- Removing an install lock causes MySQL to reserialize the surviving check
-- clauses. Put the trusted reference through that same lifecycle only when
-- the live table has no exact install lock, then keep the clause comparison
-- binary-exact for the live lifecycle state.
SET @cm_claim_reference_lock_ddl=IF(
  @cm_claim_install_lock_present=0
  AND (SELECT COUNT(*) FROM information_schema.table_constraints
        WHERE constraint_schema=DATABASE()
          AND table_name='safeharbor_m021_reference_claims'
          AND constraint_type='CHECK'
          AND constraint_name='rc21_claim_install_lock')=1,
  'ALTER TABLE safeharbor_m021_reference_claims DROP CHECK rc21_claim_install_lock',
  'DO 0'
);
PREPARE cm_export_statement FROM @cm_claim_reference_lock_ddl;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;
SET @cm_receipt_reference_lock_ddl=IF(
  @cm_receipt_install_lock_present=0
  AND (SELECT COUNT(*) FROM information_schema.table_constraints
        WHERE constraint_schema=DATABASE()
          AND table_name='safeharbor_m021_reference_receipts'
          AND constraint_type='CHECK'
          AND constraint_name='rc21_receipt_install_lock')=1,
  'ALTER TABLE safeharbor_m021_reference_receipts DROP CHECK rc21_receipt_install_lock',
  'DO 0'
);
PREPARE cm_export_statement FROM @cm_receipt_reference_lock_ddl;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;
SET @cm_claim_checks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.table_constraints
           WHERE constraint_schema=DATABASE()
             AND table_name='coastmark_time_export_claims'
             AND constraint_type='CHECK') = COUNT(*) + @cm_claim_install_lock_present
     AND COALESCE(SUM(
           live_constraint.constraint_name
             <=> CONCAT('ck_cm_export_',SUBSTRING(expected.constraint_name,6))
       AND live_constraint.enforced='YES'
       AND (
         SHA2(CAST(live_check.check_clause AS BINARY),256)
           <=> expected.locked_clause_sha256
         OR SHA2(CAST(live_check.check_clause AS BINARY),256)
           <=> expected.unlocked_clause_sha256
       )
     ),0) = COUNT(*)
    FROM safeharbor_m021_source_checks expected
    LEFT JOIN information_schema.table_constraints live_constraint
      ON live_constraint.constraint_schema=DATABASE()
     AND live_constraint.table_name='coastmark_time_export_claims'
     AND live_constraint.constraint_name=
           CONCAT('ck_cm_export_',SUBSTRING(expected.constraint_name,6))
     AND live_constraint.constraint_type='CHECK'
    LEFT JOIN information_schema.check_constraints live_check
      ON live_check.constraint_schema=live_constraint.constraint_schema
     AND live_check.constraint_name=live_constraint.constraint_name
   WHERE expected.table_name='safeharbor_m021_reference_claims'
     AND expected.install_lock=0
);
SET @cm_receipt_checks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.table_constraints
           WHERE constraint_schema=DATABASE()
             AND table_name='coastmark_time_export_receipts'
             AND constraint_type='CHECK') = COUNT(*) + @cm_receipt_install_lock_present
     AND COALESCE(SUM(
           live_constraint.constraint_name
             <=> CONCAT('ck_cm_export_',SUBSTRING(expected.constraint_name,6))
       AND live_constraint.enforced='YES'
       AND (
         SHA2(CAST(live_check.check_clause AS BINARY),256)
           <=> expected.locked_clause_sha256
         OR SHA2(CAST(live_check.check_clause AS BINARY),256)
           <=> expected.unlocked_clause_sha256
       )
     ),0) = COUNT(*)
    FROM safeharbor_m021_source_checks expected
    LEFT JOIN information_schema.table_constraints live_constraint
      ON live_constraint.constraint_schema=DATABASE()
     AND live_constraint.table_name='coastmark_time_export_receipts'
     AND live_constraint.constraint_name=
           CONCAT('ck_cm_export_',SUBSTRING(expected.constraint_name,6))
     AND live_constraint.constraint_type='CHECK'
    LEFT JOIN information_schema.check_constraints live_check
      ON live_check.constraint_schema=live_constraint.constraint_schema
     AND live_check.constraint_name=live_constraint.constraint_name
   WHERE expected.table_name='safeharbor_m021_reference_receipts'
     AND expected.install_lock=0
);

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_trigger_manifest;
CREATE TEMPORARY TABLE safeharbor_m021_trigger_manifest (
  trigger_name          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference_trigger_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  guard_kind            VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_object_table    VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference_object_table VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_manipulation    VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  action_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (trigger_name),
  UNIQUE KEY uq_m021_reference_trigger (reference_trigger_name)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_trigger_manifest
  (trigger_name,reference_trigger_name,guard_kind,event_object_table,
   reference_object_table,event_manipulation)
VALUES
  ('trg_cm_claim_021_insert_swap','trg_cm_ref_021_claim_insert_swap','swap',
   'coastmark_time_export_claims','safeharbor_m021_reference_claims','INSERT'),
  ('trg_cm_claim_021_update_swap','trg_cm_ref_021_claim_update_swap','swap',
   'coastmark_time_export_claims','safeharbor_m021_reference_claims','UPDATE'),
  ('trg_cm_claim_021_delete_swap','trg_cm_ref_021_claim_delete_swap','swap',
   'coastmark_time_export_claims','safeharbor_m021_reference_claims','DELETE'),
  ('trg_cm_receipt_021_insert_swap','trg_cm_ref_021_receipt_insert_swap','swap',
   'coastmark_time_export_receipts','safeharbor_m021_reference_receipts','INSERT'),
  ('trg_cm_receipt_021_update_swap','trg_cm_ref_021_receipt_update_swap','swap',
   'coastmark_time_export_receipts','safeharbor_m021_reference_receipts','UPDATE'),
  ('trg_cm_receipt_021_delete_swap','trg_cm_ref_021_receipt_delete_swap','swap',
   'coastmark_time_export_receipts','safeharbor_m021_reference_receipts','DELETE'),
  ('trg_cm_export_claim_before_insert','trg_cm_ref_021_claim_before_insert','permanent',
   'coastmark_time_export_claims','safeharbor_m021_reference_claims','INSERT'),
  ('trg_cm_export_claim_no_update','trg_cm_ref_021_claim_no_update','permanent',
   'coastmark_time_export_claims','safeharbor_m021_reference_claims','UPDATE'),
  ('trg_cm_export_claim_no_delete','trg_cm_ref_021_claim_no_delete','permanent',
   'coastmark_time_export_claims','safeharbor_m021_reference_claims','DELETE'),
  ('trg_cm_export_receipt_before_insert','trg_cm_ref_021_receipt_before_insert','permanent',
   'coastmark_time_export_receipts','safeharbor_m021_reference_receipts','INSERT'),
  ('trg_cm_export_receipt_no_update','trg_cm_ref_021_receipt_no_update','permanent',
   'coastmark_time_export_receipts','safeharbor_m021_reference_receipts','UPDATE'),
  ('trg_cm_export_receipt_no_delete','trg_cm_ref_021_receipt_no_delete','permanent',
   'coastmark_time_export_receipts','safeharbor_m021_reference_receipts','DELETE');

UPDATE safeharbor_m021_trigger_manifest expected
JOIN information_schema.triggers reference
  ON reference.trigger_schema=DATABASE()
 AND CAST(reference.trigger_name AS BINARY)=CAST(expected.reference_trigger_name AS BINARY)
SET expected.action_sha256=SHA2(CAST(reference.action_statement AS BINARY),256)
WHERE reference.action_timing='BEFORE'
  AND reference.action_orientation='ROW'
  AND reference.action_condition IS NULL
  AND CAST(reference.event_object_table AS BINARY)=CAST(expected.reference_object_table AS BINARY)
  AND CAST(reference.event_manipulation AS BINARY)=CAST(expected.event_manipulation AS BINARY);

SET @cm_reference_triggers_ok = (
  SELECT COUNT(*)=12 AND COUNT(action_sha256)=12
    FROM safeharbor_m021_trigger_manifest
);

DROP TEMPORARY TABLE IF EXISTS safeharbor_m021_validated_triggers;
CREATE TEMPORARY TABLE safeharbor_m021_validated_triggers (
  trigger_name       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  guard_kind         VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_object_table VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_manipulation VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (trigger_name)
) ENGINE=MEMORY;
INSERT INTO safeharbor_m021_validated_triggers
  (trigger_name,guard_kind,event_object_table,event_manipulation)
SELECT expected.trigger_name,expected.guard_kind,expected.event_object_table,
       expected.event_manipulation
  FROM safeharbor_m021_trigger_manifest expected
  JOIN information_schema.triggers live
    ON live.trigger_schema=DATABASE()
   AND CAST(live.trigger_name AS BINARY)=CAST(expected.trigger_name AS BINARY)
 WHERE live.action_timing='BEFORE'
   AND live.action_orientation='ROW'
   AND live.action_condition IS NULL
   AND CAST(live.event_object_table AS BINARY)=CAST(expected.event_object_table AS BINARY)
   AND CAST(live.event_manipulation AS BINARY)=CAST(expected.event_manipulation AS BINARY)
   AND SHA2(CAST(live.action_statement AS BINARY),256)=expected.action_sha256;

SET @cm_validated_trigger_count =
  (SELECT COUNT(*) FROM safeharbor_m021_validated_triggers);

SET @cm_initial_trigger_set_ok = (
  SELECT COUNT(*)=@cm_validated_trigger_count
    FROM information_schema.triggers live
   WHERE live.trigger_schema=DATABASE()
     AND (live.event_object_table IN
             ('coastmark_time_export_claims','coastmark_time_export_receipts')
          OR EXISTS (
               SELECT 1 FROM safeharbor_m021_trigger_manifest reserved
                WHERE LOWER(reserved.trigger_name)=LOWER(live.trigger_name)
          ))
);
SET @cm_initial_guard_coverage_ok = (
  SELECT
       (@cm_claim_install_lock_present=1 OR
        COALESCE(SUM(trigger_name IN ('trg_cm_export_claim_before_insert',
                                     'trg_cm_claim_021_insert_swap')),0)>0)
   AND (@cm_claim_install_lock_present=1 OR
        COALESCE(SUM(trigger_name IN ('trg_cm_export_claim_no_update',
                                     'trg_cm_claim_021_update_swap')),0)>0)
   AND (@cm_claim_install_lock_present=1 OR
        COALESCE(SUM(trigger_name IN ('trg_cm_export_claim_no_delete',
                                     'trg_cm_claim_021_delete_swap')),0)>0)
   AND (@cm_receipt_install_lock_present=1 OR
        COALESCE(SUM(trigger_name IN ('trg_cm_export_receipt_before_insert',
                                     'trg_cm_receipt_021_insert_swap')),0)>0)
   AND (@cm_receipt_install_lock_present=1 OR
        COALESCE(SUM(trigger_name IN ('trg_cm_export_receipt_no_update',
                                     'trg_cm_receipt_021_update_swap')),0)>0)
   AND (@cm_receipt_install_lock_present=1 OR
        COALESCE(SUM(trigger_name IN ('trg_cm_export_receipt_no_delete',
                                     'trg_cm_receipt_021_delete_swap')),0)>0)
    FROM safeharbor_m021_validated_triggers
);
SET @cm_export_preflight_failure = CASE
  WHEN NOT (@cm_claim_table_ok <=> 1) THEN 'migration_021_claim_table_failed'
  WHEN NOT (@cm_receipt_table_ok <=> 1) THEN 'migration_021_receipt_table_failed'
  WHEN NOT (@cm_claim_columns_ok <=> 1) THEN 'migration_021_claim_columns_failed'
  WHEN NOT (@cm_receipt_columns_ok <=> 1) THEN 'migration_021_receipt_columns_failed'
  WHEN NOT (@cm_claim_indexes_ok <=> 1) THEN 'migration_021_claim_indexes_failed'
  WHEN NOT (@cm_receipt_indexes_ok <=> 1) THEN 'migration_021_receipt_indexes_failed'
  WHEN NOT (@cm_claim_fks_ok <=> 1) THEN 'migration_021_claim_fks_failed'
  WHEN NOT (@cm_receipt_fks_ok <=> 1) THEN 'migration_021_receipt_fks_failed'
  WHEN NOT (@cm_claim_checks_ok <=> 1) THEN 'migration_021_claim_checks_failed'
  WHEN NOT (@cm_receipt_checks_ok <=> 1) THEN 'migration_021_receipt_checks_failed'
  WHEN NOT (@cm_reference_triggers_ok <=> 1) THEN 'migration_021_reference_triggers_failed'
  WHEN NOT (@cm_initial_trigger_set_ok <=> 1) THEN 'migration_021_initial_triggers_failed'
  WHEN NOT (@cm_initial_guard_coverage_ok <=> 1) THEN 'migration_021_guard_coverage_failed'
  ELSE NULL
END;
SET @cm_export_preflight_sql = IF(
  @cm_export_preflight_failure IS NULL,
  'DO 0',
  CONCAT('SELECT * FROM information_schema.', @cm_export_preflight_failure)
);
PREPARE cm_export_statement FROM @cm_export_preflight_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

-- Prove the receipt reference is individually disposable while the migration
-- lock is still owned. This repeats the ownership/zero/dependency evidence at
-- the destructive boundary instead of trusting an earlier observation.
SET @cm_reference_cleanup_locked =
  (IS_USED_LOCK(@cm_m021_lock_name) <=> CONNECTION_ID());
SET @cm_reference_cleanup_owned = (
  SELECT COUNT(*)=2
     AND COALESCE(SUM(
       table_name='safeharbor_m021_reference_claims'
       AND CAST(table_comment AS BINARY)=
           CAST('safeharbor:migration:021:reference:claims:v1' AS BINARY)
     ),0)=1
     AND COALESCE(SUM(
       table_name='safeharbor_m021_reference_receipts'
       AND CAST(table_comment AS BINARY)=
           CAST('safeharbor:migration:021:reference:receipts:v1' AS BINARY)
     ),0)=1
    FROM information_schema.tables
   WHERE table_schema=DATABASE()
     AND table_type='BASE TABLE'
     AND table_name IN
         ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
);
SET @cm_reference_cleanup_empty = (
  (SELECT COUNT(*) FROM safeharbor_m021_reference_claims)=0
  AND (SELECT COUNT(*) FROM safeharbor_m021_reference_receipts)=0
);
SET @cm_reference_cleanup_shape = (
  @cm_claim_table_ok=1
  AND @cm_receipt_table_ok=1
  AND @cm_claim_columns_ok=1
  AND @cm_receipt_columns_ok=1
  AND @cm_claim_indexes_ok=1
  AND @cm_receipt_indexes_ok=1
  AND @cm_claim_fks_ok=1
  AND @cm_receipt_fks_ok=1
  AND @cm_claim_checks_ok=1
  AND @cm_receipt_checks_ok=1
);
SET @cm_reference_cleanup_triggers = (
  (SELECT COUNT(*)=12
       AND COALESCE(SUM(
         reference.action_timing='BEFORE'
         AND reference.action_orientation='ROW'
         AND reference.action_condition IS NULL
         AND CAST(reference.event_object_table AS BINARY)=
             CAST(expected.reference_object_table AS BINARY)
         AND CAST(reference.event_manipulation AS BINARY)=
             CAST(expected.event_manipulation AS BINARY)
         AND SHA2(CAST(reference.action_statement AS BINARY),256)=expected.action_sha256
       ),0)=12
     FROM safeharbor_m021_trigger_manifest expected
     LEFT JOIN information_schema.triggers reference
       ON reference.trigger_schema=DATABASE()
      AND CAST(reference.trigger_name AS BINARY)=
          CAST(expected.reference_trigger_name AS BINARY))
  AND (SELECT COUNT(*)
         FROM information_schema.triggers live
        WHERE live.trigger_schema=DATABASE()
          AND (live.event_object_table IN
                  ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
               OR EXISTS (
                    SELECT 1
                      FROM safeharbor_m021_reference_trigger_allowlist reserved
                     WHERE LOWER(reserved.trigger_name)=LOWER(live.trigger_name)
               )))=12
);
SET @cm_reference_cleanup_dependencies = (
  (SELECT COUNT(*)
     FROM information_schema.key_column_usage dependent
    WHERE dependent.referenced_table_schema=DATABASE()
      AND dependent.referenced_table_name IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
      AND NOT (
        dependent.table_schema=DATABASE()
        AND (
          (dependent.table_name='safeharbor_m021_reference_claims'
           AND dependent.constraint_name='rf21_claim_predecessor'
           AND ((dependent.ordinal_position=1
                 AND dependent.column_name='tenant_id'
                 AND dependent.referenced_column_name='tenant_id')
             OR (dependent.ordinal_position=2
                 AND dependent.column_name='predecessor_claim_id'
                 AND dependent.referenced_column_name='id')))
          OR
          (dependent.table_name='safeharbor_m021_reference_receipts'
           AND dependent.constraint_name='rf21_receipt_claim'
           AND ((dependent.ordinal_position=1
                 AND dependent.column_name='tenant_id'
                 AND dependent.referenced_column_name='tenant_id')
             OR (dependent.ordinal_position=2
                 AND dependent.column_name='claim_id'
                 AND dependent.referenced_column_name='id')))
        )
      ))=0
  AND (SELECT COUNT(*)
         FROM information_schema.view_table_usage
        WHERE table_schema=DATABASE()
          AND table_name IN
              ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))=0
  AND (SELECT COUNT(*)
         FROM information_schema.routines
        WHERE routine_schema=DATABASE()
          AND (routine_definition IS NULL
               OR LOCATE('safeharbor_m021_reference_claims',
                         LOWER(routine_definition))>0
               OR LOCATE('safeharbor_m021_reference_receipts',
                          LOWER(routine_definition))>0))=0
);
-- Re-read every source-anchored shape at the destructive boundary. The named
-- advisory lock serializes migration runners, but it does not stop an
-- unrelated DDL-capable connection from changing these evidence objects.
SET @cm_reference_cleanup_source_tables_ok = (
  SELECT COUNT(*)=2
     AND COALESCE(SUM(
       live.engine='InnoDB'
       AND charset_map.character_set_name='utf8mb4'
       AND CAST(live.table_comment AS BINARY)=CAST(
         IF(live.table_name='safeharbor_m021_reference_claims',
            'safeharbor:migration:021:reference:claims:v1',
            'safeharbor:migration:021:reference:receipts:v1') AS BINARY)
     ),0)=2
    FROM information_schema.tables live
    JOIN information_schema.collation_character_set_applicability charset_map
      ON charset_map.collation_name=live.table_collation
   WHERE live.table_schema=DATABASE()
     AND live.table_type='BASE TABLE'
     AND live.table_name IN
         ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
);
SET @cm_reference_cleanup_source_columns_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.columns
           WHERE table_schema=DATABASE()
             AND table_name IN
                 ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))
           = COUNT(*)
     AND COALESCE(SUM(
           live.column_name <=> expected.column_name
       AND CAST(live.column_type AS BINARY) <=> CAST(expected.column_type AS BINARY)
       AND live.is_nullable <=> expected.is_nullable
       AND CAST(live.column_default AS BINARY) <=> CAST(expected.column_default AS BINARY)
       AND CAST(live.extra AS BINARY) <=> CAST(expected.extra AS BINARY)
       AND CAST(live.generation_expression AS BINARY)
             <=> CAST(expected.generation_expression AS BINARY)
       AND live.character_set_name <=> expected.character_set_name
       AND live.collation_name <=> IF(expected.collation_name='@table',
             reference_table.table_collation,expected.collation_name)
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_columns expected
    JOIN information_schema.tables reference_table
      ON reference_table.table_schema=DATABASE()
     AND reference_table.table_name=expected.table_name
    LEFT JOIN information_schema.columns live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.ordinal_position=expected.ordinal_position
);
SET @cm_reference_cleanup_source_indexes_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema=DATABASE()
             AND table_name IN
                 ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))
           = COUNT(*)
     AND COALESCE(SUM(
           live.index_name <=> expected.index_name
       AND live.non_unique <=> expected.non_unique
       AND live.seq_in_index <=> expected.seq_in_index
       AND live.column_name <=> expected.column_name
       AND live.collation='A'
       AND live.sub_part IS NULL
       AND live.packed IS NULL
       AND live.nullable <=> IF(source_column.is_nullable='YES','YES','')
       AND live.index_type='BTREE'
       AND live.comment=''
       AND live.index_comment=''
       AND live.is_visible='YES'
       AND live.expression IS NULL
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_indexes expected
    JOIN safeharbor_m021_source_columns source_column
      ON source_column.table_name=expected.table_name
     AND source_column.column_name=expected.column_name
    LEFT JOIN information_schema.statistics live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.index_name=expected.index_name
     AND live.seq_in_index=expected.seq_in_index
);
SET @cm_reference_cleanup_source_fks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.key_column_usage
           WHERE table_schema=DATABASE()
             AND table_name IN
                 ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
             AND referenced_table_name IS NOT NULL)=COUNT(*)
     AND COALESCE(SUM(
           live.constraint_name <=> expected.constraint_name
       AND live.ordinal_position <=> expected.ordinal_position
       AND live.position_in_unique_constraint <=> expected.unique_position
       AND live.column_name <=> expected.column_name
       AND live.referenced_table_schema=DATABASE()
       AND live.referenced_table_name <=> expected.referenced_table_name
       AND live.referenced_column_name <=> expected.referenced_column_name
       AND rule.unique_constraint_schema=DATABASE()
       AND rule.unique_constraint_name <=> expected.unique_constraint_name
       AND rule.match_option='NONE'
       AND rule.update_rule='NO ACTION'
       AND rule.delete_rule='NO ACTION'
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_fks expected
    LEFT JOIN information_schema.key_column_usage live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.constraint_name=expected.constraint_name
     AND live.ordinal_position=expected.ordinal_position
    LEFT JOIN information_schema.referential_constraints rule
      ON rule.constraint_schema=live.constraint_schema
     AND rule.table_name=live.table_name
     AND rule.constraint_name=live.constraint_name
);
SET @cm_reference_cleanup_source_check_definitions_ok = (
  SELECT COUNT(*)=0
     FROM information_schema.table_constraints live_constraint
     JOIN information_schema.check_constraints live_check
       ON live_check.constraint_schema=live_constraint.constraint_schema
      AND live_check.constraint_name=live_constraint.constraint_name
     LEFT JOIN safeharbor_m021_source_checks expected
       ON expected.table_name=live_constraint.table_name
      AND expected.constraint_name=live_constraint.constraint_name
    WHERE live_constraint.constraint_schema=DATABASE()
      AND live_constraint.table_name IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
      AND live_constraint.constraint_type='CHECK'
      AND (expected.constraint_name IS NULL
           OR live_constraint.enforced<>'YES'
           OR NOT (
             SHA2(CAST(live_check.check_clause AS BINARY),256)
               <=> expected.locked_clause_sha256
             OR SHA2(CAST(live_check.check_clause AS BINARY),256)
               <=> expected.unlocked_clause_sha256
           ))
);
SET @cm_reference_cleanup_source_required_checks_ok = (
  SELECT COUNT(*)=9
     FROM safeharbor_m021_source_checks expected
     JOIN information_schema.table_constraints live_constraint
       ON live_constraint.constraint_schema=DATABASE()
      AND live_constraint.table_name=expected.table_name
      AND live_constraint.constraint_name=expected.constraint_name
      AND live_constraint.constraint_type='CHECK'
      AND live_constraint.enforced='YES'
    WHERE expected.install_lock=0
);
SET @cm_reference_cleanup_source_checks_ok = (
  @cm_reference_cleanup_source_check_definitions_ok=1
  AND @cm_reference_cleanup_source_required_checks_ok=1
);
SET @cm_reference_cleanup_source_shape_ok = (
  @cm_reference_cleanup_source_tables_ok=1
  AND @cm_reference_cleanup_source_columns_ok=1
  AND @cm_reference_cleanup_source_indexes_ok=1
  AND @cm_reference_cleanup_source_fks_ok=1
  AND @cm_reference_cleanup_source_checks_ok=1
);
SET @cm_reference_receipt_disposable = (
  @cm_reference_cleanup_locked=1
  AND @cm_reference_cleanup_owned=1
  AND @cm_reference_cleanup_empty=1
  AND @cm_reference_cleanup_shape=1
  AND @cm_reference_cleanup_source_shape_ok=1
  AND @cm_reference_cleanup_triggers=1
  AND @cm_reference_cleanup_dependencies=1
);
SET @cm_reference_receipt_cleanup_sql = IF(
  @cm_reference_receipt_disposable=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_reference_receipt_cleanup_refused'
);
PREPARE cm_export_statement FROM @cm_reference_receipt_cleanup_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

-- Retain both source-anchored evidence tables until the permanent guards and
-- install-lock removals have passed a fresh, explicitly locked postflight.
DO 0;

-- Receipt removal eliminates the only allowed cross-table dependency. Re-prove
-- the claim reference on its own before deleting the final evidence object.
SET @cm_reference_claim_cleanup_owned = (
  SELECT COUNT(*)=1
     AND COALESCE(SUM(
       CAST(table_comment AS BINARY)=
         CAST('safeharbor:migration:021:reference:claims:v1' AS BINARY)
     ),0)=1
    FROM information_schema.tables
   WHERE table_schema=DATABASE()
     AND table_type='BASE TABLE'
     AND table_name='safeharbor_m021_reference_claims'
);
SET @cm_reference_claim_cleanup_empty =
  ((SELECT COUNT(*) FROM safeharbor_m021_reference_claims)=0);
SET @cm_reference_claim_cleanup_triggers = (
  (SELECT COUNT(*)=6
       AND COALESCE(SUM(
         reference.action_timing='BEFORE'
         AND reference.action_orientation='ROW'
         AND reference.action_condition IS NULL
         AND CAST(reference.event_object_table AS BINARY)=
             CAST(expected.reference_object_table AS BINARY)
         AND CAST(reference.event_manipulation AS BINARY)=
             CAST(expected.event_manipulation AS BINARY)
         AND SHA2(CAST(reference.action_statement AS BINARY),256)=expected.action_sha256
       ),0)=6
     FROM safeharbor_m021_trigger_manifest expected
     LEFT JOIN information_schema.triggers reference
       ON reference.trigger_schema=DATABASE()
      AND CAST(reference.trigger_name AS BINARY)=
          CAST(expected.reference_trigger_name AS BINARY)
    WHERE expected.reference_object_table='safeharbor_m021_reference_claims')
  AND (SELECT COUNT(*)
         FROM information_schema.triggers live
        WHERE live.trigger_schema=DATABASE()
          AND (live.event_object_table='safeharbor_m021_reference_claims'
               OR EXISTS (
                    SELECT 1
                      FROM safeharbor_m021_reference_trigger_allowlist reserved
                     WHERE reserved.event_object_table='safeharbor_m021_reference_claims'
                       AND LOWER(reserved.trigger_name)=LOWER(live.trigger_name)
               )))=6
);
SET @cm_reference_claim_cleanup_dependencies = (
  (SELECT COUNT(*)
     FROM information_schema.key_column_usage dependent
    WHERE dependent.referenced_table_schema=DATABASE()
      AND dependent.referenced_table_name='safeharbor_m021_reference_claims'
       AND NOT (
         dependent.table_schema=DATABASE()
         AND (
           (dependent.table_name='safeharbor_m021_reference_claims'
            AND dependent.constraint_name='rf21_claim_predecessor'
            AND ((dependent.ordinal_position=1
                  AND dependent.column_name='tenant_id'
                  AND dependent.referenced_column_name='tenant_id')
              OR (dependent.ordinal_position=2
                  AND dependent.column_name='predecessor_claim_id'
                  AND dependent.referenced_column_name='id')))
           OR
           (dependent.table_name='safeharbor_m021_reference_receipts'
            AND dependent.constraint_name='rf21_receipt_claim'
            AND ((dependent.ordinal_position=1
                  AND dependent.column_name='tenant_id'
                  AND dependent.referenced_column_name='tenant_id')
              OR (dependent.ordinal_position=2
                  AND dependent.column_name='claim_id'
                  AND dependent.referenced_column_name='id')))
         )
       ))=0
  AND (SELECT COUNT(*)
         FROM information_schema.view_table_usage
        WHERE table_schema=DATABASE()
          AND table_name='safeharbor_m021_reference_claims')=0
  AND (SELECT COUNT(*)
         FROM information_schema.routines
        WHERE routine_schema=DATABASE()
          AND (routine_definition IS NULL
               OR LOCATE('safeharbor_m021_reference_claims',
                          LOWER(routine_definition))>0))=0
);
SET @cm_reference_claim_source_table_ok = (
  SELECT COUNT(*)=1
     AND COALESCE(SUM(
       live.engine='InnoDB'
       AND charset_map.character_set_name='utf8mb4'
       AND CAST(live.table_comment AS BINARY)=
           CAST('safeharbor:migration:021:reference:claims:v1' AS BINARY)
     ),0)=1
    FROM information_schema.tables live
    JOIN information_schema.collation_character_set_applicability charset_map
      ON charset_map.collation_name=live.table_collation
   WHERE live.table_schema=DATABASE()
     AND live.table_type='BASE TABLE'
     AND live.table_name='safeharbor_m021_reference_claims'
);
SET @cm_reference_claim_source_columns_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.columns
           WHERE table_schema=DATABASE()
             AND table_name='safeharbor_m021_reference_claims')=COUNT(*)
     AND COALESCE(SUM(
           live.column_name <=> expected.column_name
       AND CAST(live.column_type AS BINARY) <=> CAST(expected.column_type AS BINARY)
       AND live.is_nullable <=> expected.is_nullable
       AND CAST(live.column_default AS BINARY) <=> CAST(expected.column_default AS BINARY)
       AND CAST(live.extra AS BINARY) <=> CAST(expected.extra AS BINARY)
       AND CAST(live.generation_expression AS BINARY)
             <=> CAST(expected.generation_expression AS BINARY)
       AND live.character_set_name <=> expected.character_set_name
       AND live.collation_name <=> IF(expected.collation_name='@table',
             reference_table.table_collation,expected.collation_name)
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_columns expected
    JOIN information_schema.tables reference_table
      ON reference_table.table_schema=DATABASE()
     AND reference_table.table_name=expected.table_name
    LEFT JOIN information_schema.columns live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.ordinal_position=expected.ordinal_position
   WHERE expected.table_name='safeharbor_m021_reference_claims'
);
SET @cm_reference_claim_source_indexes_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.statistics
           WHERE table_schema=DATABASE()
             AND table_name='safeharbor_m021_reference_claims')=COUNT(*)
     AND COALESCE(SUM(
           live.index_name <=> expected.index_name
       AND live.non_unique <=> expected.non_unique
       AND live.seq_in_index <=> expected.seq_in_index
       AND live.column_name <=> expected.column_name
       AND live.collation='A'
       AND live.sub_part IS NULL
       AND live.packed IS NULL
       AND live.nullable <=> IF(source_column.is_nullable='YES','YES','')
       AND live.index_type='BTREE'
       AND live.comment=''
       AND live.index_comment=''
       AND live.is_visible='YES'
       AND live.expression IS NULL
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_indexes expected
    JOIN safeharbor_m021_source_columns source_column
      ON source_column.table_name=expected.table_name
     AND source_column.column_name=expected.column_name
    LEFT JOIN information_schema.statistics live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.index_name=expected.index_name
     AND live.seq_in_index=expected.seq_in_index
   WHERE expected.table_name='safeharbor_m021_reference_claims'
);
SET @cm_reference_claim_source_fks_ok = (
  SELECT (SELECT COUNT(*) FROM information_schema.key_column_usage
           WHERE table_schema=DATABASE()
             AND table_name='safeharbor_m021_reference_claims'
             AND referenced_table_name IS NOT NULL)=COUNT(*)
     AND COALESCE(SUM(
           live.constraint_name <=> expected.constraint_name
       AND live.ordinal_position <=> expected.ordinal_position
       AND live.position_in_unique_constraint <=> expected.unique_position
       AND live.column_name <=> expected.column_name
       AND live.referenced_table_schema=DATABASE()
       AND live.referenced_table_name <=> expected.referenced_table_name
       AND live.referenced_column_name <=> expected.referenced_column_name
       AND rule.unique_constraint_schema=DATABASE()
       AND rule.unique_constraint_name <=> expected.unique_constraint_name
       AND rule.match_option='NONE'
       AND rule.update_rule='NO ACTION'
       AND rule.delete_rule='NO ACTION'
     ),0)=COUNT(*)
    FROM safeharbor_m021_source_fks expected
    LEFT JOIN information_schema.key_column_usage live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.table_name
     AND live.constraint_name=expected.constraint_name
     AND live.ordinal_position=expected.ordinal_position
    LEFT JOIN information_schema.referential_constraints rule
      ON rule.constraint_schema=live.constraint_schema
     AND rule.table_name=live.table_name
     AND rule.constraint_name=live.constraint_name
   WHERE expected.table_name='safeharbor_m021_reference_claims'
);
SET @cm_reference_claim_source_check_definitions_ok = (
  SELECT COUNT(*)=0
     FROM information_schema.table_constraints live_constraint
     JOIN information_schema.check_constraints live_check
       ON live_check.constraint_schema=live_constraint.constraint_schema
      AND live_check.constraint_name=live_constraint.constraint_name
     LEFT JOIN safeharbor_m021_source_checks expected
       ON expected.table_name=live_constraint.table_name
      AND expected.constraint_name=live_constraint.constraint_name
    WHERE live_constraint.constraint_schema=DATABASE()
      AND live_constraint.table_name='safeharbor_m021_reference_claims'
      AND live_constraint.constraint_type='CHECK'
      AND (expected.constraint_name IS NULL
           OR live_constraint.enforced<>'YES'
           OR NOT (
             SHA2(CAST(live_check.check_clause AS BINARY),256)
               <=> expected.locked_clause_sha256
             OR SHA2(CAST(live_check.check_clause AS BINARY),256)
               <=> expected.unlocked_clause_sha256
           ))
);
SET @cm_reference_claim_source_required_checks_ok = (
  SELECT COUNT(*)=4
     FROM safeharbor_m021_source_checks expected
     JOIN information_schema.table_constraints live_constraint
       ON live_constraint.constraint_schema=DATABASE()
      AND live_constraint.table_name=expected.table_name
      AND live_constraint.constraint_name=expected.constraint_name
      AND live_constraint.constraint_type='CHECK'
      AND live_constraint.enforced='YES'
    WHERE expected.table_name='safeharbor_m021_reference_claims'
      AND expected.install_lock=0
);
SET @cm_reference_claim_source_checks_ok = (
  @cm_reference_claim_source_check_definitions_ok=1
  AND @cm_reference_claim_source_required_checks_ok=1
);
SET @cm_reference_claim_source_shape_ok = (
  @cm_reference_claim_source_table_ok=1
  AND @cm_reference_claim_source_columns_ok=1
  AND @cm_reference_claim_source_indexes_ok=1
  AND @cm_reference_claim_source_fks_ok=1
  AND @cm_reference_claim_source_checks_ok=1
);
SET @cm_reference_claim_disposable = (
  (IS_USED_LOCK(@cm_m021_lock_name) <=> CONNECTION_ID())
  AND @cm_reference_claim_cleanup_owned=1
  AND @cm_reference_claim_cleanup_empty=1
  AND @cm_claim_table_ok=1
  AND @cm_claim_columns_ok=1
  AND @cm_claim_indexes_ok=1
  AND @cm_claim_fks_ok=1
  AND @cm_claim_checks_ok=1
  AND @cm_reference_claim_source_shape_ok=1
  AND @cm_reference_claim_cleanup_triggers=1
  AND @cm_reference_claim_cleanup_dependencies=1
);
SET @cm_reference_claim_cleanup_sql = IF(
  @cm_reference_claim_disposable=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_reference_claim_cleanup_refused'
);
PREPARE cm_export_statement FROM @cm_reference_claim_cleanup_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

DO 0;

DELIMITER $$
-- Fail closed while permanent triggers are installed or replaced on replay.
CREATE TRIGGER IF NOT EXISTS trg_cm_claim_021_insert_swap
BEFORE INSERT ON coastmark_time_export_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 claim trigger swap';
END$$
CREATE TRIGGER IF NOT EXISTS trg_cm_claim_021_update_swap
BEFORE UPDATE ON coastmark_time_export_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 claim trigger swap';
END$$
CREATE TRIGGER IF NOT EXISTS trg_cm_claim_021_delete_swap
BEFORE DELETE ON coastmark_time_export_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 claim trigger swap';
END$$
CREATE TRIGGER IF NOT EXISTS trg_cm_receipt_021_insert_swap
BEFORE INSERT ON coastmark_time_export_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 receipt trigger swap';
END$$
CREATE TRIGGER IF NOT EXISTS trg_cm_receipt_021_update_swap
BEFORE UPDATE ON coastmark_time_export_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 receipt trigger swap';
END$$
CREATE TRIGGER IF NOT EXISTS trg_cm_receipt_021_delete_swap
BEFORE DELETE ON coastmark_time_export_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'migration 021 receipt trigger swap';
END$$
DELIMITER ;

DELETE FROM safeharbor_m021_validated_triggers;
INSERT INTO safeharbor_m021_validated_triggers
  (trigger_name,guard_kind,event_object_table,event_manipulation)
SELECT expected.trigger_name,expected.guard_kind,expected.event_object_table,
       expected.event_manipulation
  FROM safeharbor_m021_trigger_manifest expected
  JOIN information_schema.triggers live
    ON live.trigger_schema=DATABASE()
   AND CAST(live.trigger_name AS BINARY)=CAST(expected.trigger_name AS BINARY)
 WHERE live.action_timing='BEFORE'
   AND live.action_orientation='ROW'
   AND live.action_condition IS NULL
   AND CAST(live.event_object_table AS BINARY)=CAST(expected.event_object_table AS BINARY)
   AND CAST(live.event_manipulation AS BINARY)=CAST(expected.event_manipulation AS BINARY)
   AND SHA2(CAST(live.action_statement AS BINARY),256)=expected.action_sha256;

SET @cm_validated_trigger_count =
  (SELECT COUNT(*) FROM safeharbor_m021_validated_triggers);
SET @cm_validated_swap_count =
  (SELECT COUNT(*) FROM safeharbor_m021_validated_triggers WHERE guard_kind='swap');

SET @cm_after_swap_trigger_set_ok = (
  SELECT COUNT(*)=@cm_validated_trigger_count
    FROM information_schema.triggers live
   WHERE live.trigger_schema=DATABASE()
     AND (live.event_object_table IN
             ('coastmark_time_export_claims','coastmark_time_export_receipts')
          OR EXISTS (
               SELECT 1 FROM safeharbor_m021_trigger_manifest reserved
                WHERE LOWER(reserved.trigger_name)=LOWER(live.trigger_name)
          ))
);
SET @cm_swaps_ready = (@cm_validated_swap_count=6);
SET @cm_swap_precondition_sql=IF(
  @cm_after_swap_trigger_set_ok=1 AND @cm_swaps_ready=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_swap_guard_precondition_failed'
);
PREPARE cm_export_statement FROM @cm_swap_precondition_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

DROP TRIGGER IF EXISTS trg_cm_export_claim_before_insert;
DROP TRIGGER IF EXISTS trg_cm_export_claim_no_update;
DROP TRIGGER IF EXISTS trg_cm_export_claim_no_delete;
DROP TRIGGER IF EXISTS trg_cm_export_receipt_before_insert;
DROP TRIGGER IF EXISTS trg_cm_export_receipt_no_update;
DROP TRIGGER IF EXISTS trg_cm_export_receipt_no_delete;

DELIMITER $$
CREATE TRIGGER trg_cm_export_claim_before_insert
BEFORE INSERT ON coastmark_time_export_claims
FOR EACH ROW
BEGIN
  DECLARE tenant_found INT DEFAULT 0;
  DECLARE parent_found INT DEFAULT 0;
  DECLARE parent_status VARCHAR(16) DEFAULT NULL;
  DECLARE parent_billable TINYINT DEFAULT NULL;
  DECLARE parent_reviewer INT UNSIGNED DEFAULT NULL;
  DECLARE parent_reviewed DATETIME DEFAULT NULL;
  DECLARE parent_client_id INT UNSIGNED DEFAULT NULL;
  DECLARE binding_found INT DEFAULT 0;
  DECLARE binding_customer_id CHAR(36) DEFAULT NULL;
  DECLARE binding_status VARCHAR(16) DEFAULT NULL;
  DECLARE payload_client_key VARCHAR(128) DEFAULT NULL;
  DECLARE actor_found INT DEFAULT 0;
  DECLARE actor_role VARCHAR(32) DEFAULT NULL;
  DECLARE actor_active TINYINT DEFAULT NULL;
  DECLARE latest_version INT DEFAULT -1;
  DECLARE latest_claim_id BIGINT UNSIGNED DEFAULT NULL;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET tenant_found = 0;
    SELECT 1 INTO tenant_found FROM tenants WHERE id=NEW.tenant_id FOR UPDATE;
  END;
  IF tenant_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim tenant does not exist';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET parent_found = 0;
    SELECT 1,approval_status,billable,reviewed_by_user_id,reviewed_at,client_id
      INTO parent_found,parent_status,parent_billable,parent_reviewer,parent_reviewed,
           parent_client_id
      FROM time_entries
     WHERE tenant_id=NEW.tenant_id AND id=NEW.time_entry_id
     FOR UPDATE;
  END;
  IF parent_found <> 1 OR BINARY parent_status <> BINARY 'approved' OR parent_billable <> 1
     OR parent_reviewer IS NULL OR parent_reviewed IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claims require approved billable reviewed time';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND
      BEGIN
        SET binding_found=0;
        SET binding_customer_id=NULL;
        SET binding_status=NULL;
      END;
    SELECT 1,customer_id,status
      INTO binding_found,binding_customer_id,binding_status
      FROM suite_customer_sync_bindings
     WHERE tenant_id=NEW.tenant_id AND client_id=parent_client_id
     FOR UPDATE;
  END;
  SET payload_client_key=JSON_UNQUOTE(JSON_EXTRACT(NEW.payload_json,'$.client_key'));
  IF binding_found <> 1 OR BINARY binding_status <> BINARY 'active'
     OR NOT (BINARY payload_client_key <=>
             BINARY CONCAT('milepost-customer:',binding_customer_id)) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Export claims require an active matching customer binding';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET actor_found = 0;
    SELECT 1,role,is_active INTO actor_found,actor_role,actor_active
      FROM users
     WHERE tenant_id=NEW.tenant_id AND id=NEW.created_by_user_id
     FOR UPDATE;
  END;
  IF actor_found <> 1 OR actor_active <> 1
     OR (BINARY actor_role <> BINARY 'owner'
         AND BINARY actor_role <> BINARY 'admin') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim actor is not authorized';
  END IF;

  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND
      BEGIN SET latest_version=-1; SET latest_claim_id=NULL; END;
    SELECT source_version,id INTO latest_version,latest_claim_id
      FROM coastmark_time_export_claims
     WHERE tenant_id=NEW.tenant_id AND time_entry_id=NEW.time_entry_id
     ORDER BY source_version DESC LIMIT 1;
  END;
  IF NEW.source_version <> latest_version + 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim does not follow current source version';
  END IF;
  IF NOT (NEW.predecessor_claim_id <=> latest_claim_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export claim predecessor is not current';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$

CREATE TRIGGER trg_cm_export_claim_no_update
BEFORE UPDATE ON coastmark_time_export_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export claims are immutable';
END$$
CREATE TRIGGER trg_cm_export_claim_no_delete
BEFORE DELETE ON coastmark_time_export_claims FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export claims cannot be deleted';
END$$

CREATE TRIGGER trg_cm_export_receipt_before_insert
BEFORE INSERT ON coastmark_time_export_receipts
FOR EACH ROW
BEGIN
  DECLARE tenant_found INT DEFAULT 0;
  DECLARE claim_found INT DEFAULT 0;
  DECLARE latest_found INT DEFAULT 0;
  DECLARE latest_kind VARCHAR(32) DEFAULT NULL;
  DECLARE latest_outcome VARCHAR(32) DEFAULT NULL;
  DECLARE latest_created DATETIME DEFAULT NULL;
  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET tenant_found=0;
    SELECT 1 INTO tenant_found FROM tenants WHERE id=NEW.tenant_id FOR UPDATE;
  END;
  IF tenant_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export receipt tenant does not exist';
  END IF;
  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET claim_found=0;
    SELECT 1 INTO claim_found
      FROM coastmark_time_export_claims
     WHERE tenant_id=NEW.tenant_id AND id=NEW.claim_id
     FOR UPDATE;
  END;
  IF claim_found <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export receipt claim does not exist';
  END IF;
  BEGIN
    DECLARE CONTINUE HANDLER FOR NOT FOUND
      BEGIN
        SET latest_found=0;
        SET latest_kind=NULL;
        SET latest_outcome=NULL;
        SET latest_created=NULL;
      END;
    SELECT 1,operation_kind,outcome,created_at
      INTO latest_found,latest_kind,latest_outcome,latest_created
      FROM coastmark_time_export_receipts
     WHERE tenant_id=NEW.tenant_id AND claim_id=NEW.claim_id
     ORDER BY id DESC LIMIT 1;
  END;
  IF NEW.operation_kind = 'dispatch_started' THEN
    IF NEW.outcome <> 'dispatching'
       OR (latest_found=1 AND latest_outcome <> 'absent') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export dispatch transition is not permitted';
    END IF;
  ELSEIF NEW.operation_kind = 'status_started' THEN
    IF NEW.outcome <> 'checking'
       OR NOT (IS_USED_LOCK(CONCAT('safeharbor:cm-status:',NEW.claim_id))
               <=> CONNECTION_ID())
       OR (latest_found=1 AND latest_outcome IN
           ('accepted','replayed','manual_exception','conflict'))
       OR (latest_found=1
           AND latest_outcome IN ('dispatching','checking')
           AND latest_created > DATE_SUB(UTC_TIMESTAMP(),INTERVAL 35 SECOND)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export status transition is not permitted';
    END IF;
  ELSEIF NEW.operation_kind = 'dispatch_result' THEN
    IF latest_found<>1 OR latest_kind <> 'dispatch_started' OR latest_outcome <> 'dispatching'
       OR NEW.outcome NOT IN ('accepted','replayed','ambiguous','conflict','manual_exception') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export dispatch result transition is not permitted';
    END IF;
  ELSEIF NEW.operation_kind = 'status_result' THEN
    IF latest_found<>1 OR latest_kind <> 'status_started' OR latest_outcome <> 'checking'
       OR NEW.outcome NOT IN ('accepted','replayed','absent','ambiguous','conflict','manual_exception') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export status result transition is not permitted';
    END IF;
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Export receipt operation is not permitted';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$
CREATE TRIGGER trg_cm_export_receipt_no_update
BEFORE UPDATE ON coastmark_time_export_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export receipts are immutable';
END$$
CREATE TRIGGER trg_cm_export_receipt_no_delete
BEFORE DELETE ON coastmark_time_export_receipts FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Coastmark export receipts cannot be deleted';
END$$
DELIMITER ;

DELETE FROM safeharbor_m021_validated_triggers;
INSERT INTO safeharbor_m021_validated_triggers
  (trigger_name,guard_kind,event_object_table,event_manipulation)
SELECT expected.trigger_name,expected.guard_kind,expected.event_object_table,
       expected.event_manipulation
  FROM safeharbor_m021_trigger_manifest expected
  JOIN information_schema.triggers live
    ON live.trigger_schema=DATABASE()
   AND CAST(live.trigger_name AS BINARY)=CAST(expected.trigger_name AS BINARY)
 WHERE live.action_timing='BEFORE'
   AND live.action_orientation='ROW'
   AND live.action_condition IS NULL
   AND CAST(live.event_object_table AS BINARY)=CAST(expected.event_object_table AS BINARY)
   AND CAST(live.event_manipulation AS BINARY)=CAST(expected.event_manipulation AS BINARY)
   AND SHA2(CAST(live.action_statement AS BINARY),256)=expected.action_sha256;

SET @cm_validated_trigger_count =
  (SELECT COUNT(*) FROM safeharbor_m021_validated_triggers);
SET @cm_validated_permanent_count =
  (SELECT COUNT(*) FROM safeharbor_m021_validated_triggers WHERE guard_kind='permanent');

SET @cm_permanent_guards_ok = (@cm_validated_permanent_count=6);
SET @cm_all_guard_triggers_ok = (
  SELECT COUNT(*)=12
     AND COUNT(*)=@cm_validated_trigger_count
    FROM information_schema.triggers live
   WHERE live.trigger_schema=DATABASE()
     AND (live.event_object_table IN
             ('coastmark_time_export_claims','coastmark_time_export_receipts')
          OR EXISTS (
               SELECT 1 FROM safeharbor_m021_trigger_manifest reserved
                WHERE LOWER(reserved.trigger_name)=LOWER(live.trigger_name)
          ))
);
SET @cm_guard_removal_precondition_sql=IF(
  @cm_swaps_ready=1 AND @cm_permanent_guards_ok=1 AND @cm_all_guard_triggers_ok=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_guard_removal_precondition_failed'
);
PREPARE cm_export_statement FROM @cm_guard_removal_precondition_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

DROP TRIGGER trg_cm_claim_021_insert_swap;
DROP TRIGGER trg_cm_claim_021_update_swap;
DROP TRIGGER trg_cm_claim_021_delete_swap;
DROP TRIGGER trg_cm_receipt_021_insert_swap;
DROP TRIGGER trg_cm_receipt_021_update_swap;
DROP TRIGGER trg_cm_receipt_021_delete_swap;

SET @cm_claim_lock_ddl=IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema=DATABASE() AND table_name='coastmark_time_export_claims'
      AND constraint_name='ck_cm_export_claim_install_lock')=1,
  'ALTER TABLE coastmark_time_export_claims DROP CHECK ck_cm_export_claim_install_lock','DO 0');
PREPARE cm_export_statement FROM @cm_claim_lock_ddl;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

SET @cm_receipt_lock_ddl=IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema=DATABASE() AND table_name='coastmark_time_export_receipts'
      AND constraint_name='ck_cm_export_receipt_install_lock')=1,
  'ALTER TABLE coastmark_time_export_receipts DROP CHECK ck_cm_export_receipt_install_lock','DO 0');
PREPARE cm_export_statement FROM @cm_receipt_lock_ddl;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

-- Put both retained reference tables through the same unlocked CHECK lifecycle
-- before their final proof. The exact reference triggers still protect every
-- write, and the four-table WRITE lock below closes the final cleanup window.
SET @cm_reference_claim_lock_ddl=IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema=DATABASE()
      AND table_name='safeharbor_m021_reference_claims'
      AND constraint_name='rc21_claim_install_lock'
      AND constraint_type='CHECK')=1,
  'ALTER TABLE safeharbor_m021_reference_claims DROP CHECK rc21_claim_install_lock','DO 0');
PREPARE cm_export_statement FROM @cm_reference_claim_lock_ddl;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;
SET @cm_reference_receipt_lock_ddl=IF(
  (SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema=DATABASE()
      AND table_name='safeharbor_m021_reference_receipts'
      AND constraint_name='rc21_receipt_install_lock'
      AND constraint_type='CHECK')=1,
  'ALTER TABLE safeharbor_m021_reference_receipts DROP CHECK rc21_receipt_install_lock','DO 0');
PREPARE cm_export_statement FROM @cm_reference_receipt_lock_ddl;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

-- The reference evidence remains present through permanent-trigger install and
-- both install-lock ALTERs. Acquire explicit table locks before the fresh
-- source-manifest proof so unrelated DDL cannot win a check-to-DROP race.
DELETE FROM safeharbor_m021_boundary_objects;
INSERT INTO safeharbor_m021_boundary_objects VALUES
  ('safeharbor_m021_reference_claims','safeharbor_m021_reference_claims',
   'reference','safeharbor:migration:021:reference:claims:v1'),
  ('safeharbor_m021_reference_receipts','safeharbor_m021_reference_receipts',
   'reference','safeharbor:migration:021:reference:receipts:v1'),
  ('safeharbor_m021_reference_claims','coastmark_time_export_claims','live',''),
  ('safeharbor_m021_reference_receipts','coastmark_time_export_receipts','live','');
SET SESSION lock_wait_timeout=10;
LOCK TABLES
  safeharbor_m021_reference_claims WRITE,
  safeharbor_m021_reference_receipts WRITE,
  coastmark_time_export_claims WRITE,
  coastmark_time_export_receipts WRITE;

SET @cm_boundary_tables_ok = (
  SELECT COUNT(live.table_name)=COUNT(*)
     AND COALESCE(SUM(
       live.table_type='BASE TABLE'
       AND live.engine='InnoDB'
       AND charset_map.character_set_name='utf8mb4'
       AND CAST(live.table_comment AS BINARY)=CAST(expected.expected_comment AS BINARY)
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    LEFT JOIN information_schema.tables live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
    LEFT JOIN information_schema.collation_character_set_applicability charset_map
      ON charset_map.collation_name=live.table_collation
);
SET @cm_boundary_actual_column_count = (
  SELECT COUNT(*)
    FROM information_schema.columns live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
);
SET @cm_boundary_columns_ok = (
  SELECT @cm_boundary_actual_column_count=COUNT(*)
     AND COALESCE(SUM(
           live.column_name <=> source.column_name
       AND CAST(live.column_type AS BINARY) <=> CAST(source.column_type AS BINARY)
       AND live.is_nullable <=> source.is_nullable
       AND CAST(live.column_default AS BINARY) <=> CAST(source.column_default AS BINARY)
       AND CAST(live.extra AS BINARY) <=> CAST(source.extra AS BINARY)
       AND CAST(live.generation_expression AS BINARY)
             <=> CAST(source.generation_expression AS BINARY)
       AND live.character_set_name <=> source.character_set_name
       AND live.collation_name <=> IF(source.collation_name='@table',
             actual_table.table_collation,source.collation_name)
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_columns source
      ON source.table_name=expected.source_table_name
    JOIN information_schema.tables actual_table
      ON actual_table.table_schema=DATABASE()
     AND actual_table.table_name=expected.actual_table_name
    LEFT JOIN information_schema.columns live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
     AND live.ordinal_position=source.ordinal_position
);
SET @cm_boundary_actual_index_count = (
  SELECT COUNT(*)
    FROM information_schema.statistics live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
);
SET @cm_boundary_indexes_ok = (
  SELECT @cm_boundary_actual_index_count=COUNT(*)
     AND COALESCE(SUM(
           live.index_name <=> source.index_name
       AND live.non_unique <=> source.non_unique
       AND live.seq_in_index <=> source.seq_in_index
       AND live.column_name <=> source.column_name
       AND live.collation='A'
       AND live.sub_part IS NULL
       AND live.packed IS NULL
       AND live.nullable <=> IF(source_column.is_nullable='YES','YES','')
       AND live.index_type='BTREE'
       AND live.comment=''
       AND live.index_comment=''
       AND live.is_visible='YES'
       AND live.expression IS NULL
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_indexes source
      ON source.table_name=expected.source_table_name
    JOIN safeharbor_m021_source_columns source_column
      ON source_column.table_name=source.table_name
     AND source_column.column_name=source.column_name
    LEFT JOIN information_schema.statistics live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
     AND live.index_name=source.index_name
     AND live.seq_in_index=source.seq_in_index
);
SET @cm_boundary_actual_fk_count = (
  SELECT COUNT(*)
    FROM information_schema.key_column_usage live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
   WHERE live.referenced_table_name IS NOT NULL
);
SET @cm_boundary_fks_ok = (
  SELECT @cm_boundary_actual_fk_count=COUNT(*)
     AND COALESCE(SUM(
           live.constraint_name <=> IF(expected.object_kind='reference',
             source.constraint_name,
             CONCAT('fk_cm_export_',SUBSTRING(source.constraint_name,6)))
       AND live.ordinal_position <=> source.ordinal_position
       AND live.position_in_unique_constraint <=> source.unique_position
       AND live.column_name <=> source.column_name
       AND live.referenced_table_schema=DATABASE()
       AND live.referenced_table_name <=> IF(
             source.referenced_table_name='safeharbor_m021_reference_claims',
             IF(expected.object_kind='reference',
                'safeharbor_m021_reference_claims','coastmark_time_export_claims'),
             source.referenced_table_name)
       AND live.referenced_column_name <=> source.referenced_column_name
       AND rule.unique_constraint_schema=DATABASE()
       AND rule.unique_constraint_name <=> source.unique_constraint_name
       AND rule.match_option='NONE'
       AND rule.update_rule='NO ACTION'
       AND rule.delete_rule='NO ACTION'
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_fks source
      ON source.table_name=expected.source_table_name
    LEFT JOIN information_schema.key_column_usage live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
     AND live.constraint_name=IF(expected.object_kind='reference',
           source.constraint_name,
           CONCAT('fk_cm_export_',SUBSTRING(source.constraint_name,6)))
     AND live.ordinal_position=source.ordinal_position
    LEFT JOIN information_schema.referential_constraints rule
      ON rule.constraint_schema=live.constraint_schema
     AND rule.table_name=live.table_name
     AND rule.constraint_name=live.constraint_name
);
SET @cm_boundary_actual_check_count = (
  SELECT COUNT(*)
    FROM information_schema.table_constraints live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.constraint_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
   WHERE live.constraint_type='CHECK'
);
SET @cm_boundary_checks_ok = (
  SELECT @cm_boundary_actual_check_count=COUNT(*)
     AND COALESCE(SUM(
           live_constraint.constraint_name <=> IF(expected.object_kind='reference',
             source.constraint_name,
             CONCAT('ck_cm_export_',SUBSTRING(source.constraint_name,6)))
       AND live_constraint.enforced='YES'
       AND (SHA2(CAST(live_check.check_clause AS BINARY),256)
              <=> source.locked_clause_sha256
            OR SHA2(CAST(live_check.check_clause AS BINARY),256)
              <=> source.unlocked_clause_sha256)
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_checks source
      ON source.table_name=expected.source_table_name
     AND source.install_lock=0
    LEFT JOIN information_schema.table_constraints live_constraint
      ON live_constraint.constraint_schema=DATABASE()
     AND live_constraint.table_name=expected.actual_table_name
     AND live_constraint.constraint_name=IF(expected.object_kind='reference',
           source.constraint_name,
           CONCAT('ck_cm_export_',SUBSTRING(source.constraint_name,6)))
     AND live_constraint.constraint_type='CHECK'
    LEFT JOIN information_schema.check_constraints live_check
      ON live_check.constraint_schema=live_constraint.constraint_schema
     AND live_check.constraint_name=live_constraint.constraint_name
);
SET @cm_boundary_reference_empty = (
  (SELECT COUNT(*) FROM safeharbor_m021_reference_claims)=0
  AND (SELECT COUNT(*) FROM safeharbor_m021_reference_receipts)=0
);
SET @cm_boundary_reference_triggers_ok = (
  (SELECT COUNT(*)=12
       AND COALESCE(SUM(
         reference.action_timing='BEFORE'
         AND reference.action_orientation='ROW'
         AND reference.action_condition IS NULL
         AND CAST(reference.event_object_table AS BINARY)=
             CAST(source.reference_object_table AS BINARY)
         AND CAST(reference.event_manipulation AS BINARY)=
             CAST(source.event_manipulation AS BINARY)
         AND SHA2(CAST(reference.action_statement AS BINARY),256)=source.action_sha256
       ),0)=12
     FROM safeharbor_m021_trigger_manifest source
     LEFT JOIN information_schema.triggers reference
       ON reference.trigger_schema=DATABASE()
      AND CAST(reference.trigger_name AS BINARY)=
          CAST(source.reference_trigger_name AS BINARY))
  AND (SELECT COUNT(*) FROM information_schema.triggers reference
        WHERE reference.trigger_schema=DATABASE()
          AND reference.event_object_table IN
              ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))=12
);
SET @cm_boundary_live_triggers_ok = (
  (SELECT COUNT(*)=6
       AND COALESCE(SUM(
         live.action_timing='BEFORE'
         AND live.action_orientation='ROW'
         AND live.action_condition IS NULL
         AND CAST(live.event_object_table AS BINARY)=CAST(source.event_object_table AS BINARY)
         AND CAST(live.event_manipulation AS BINARY)=CAST(source.event_manipulation AS BINARY)
         AND SHA2(CAST(live.action_statement AS BINARY),256)=source.action_sha256
       ),0)=6
     FROM safeharbor_m021_trigger_manifest source
     LEFT JOIN information_schema.triggers live
       ON live.trigger_schema=DATABASE()
      AND CAST(live.trigger_name AS BINARY)=CAST(source.trigger_name AS BINARY)
    WHERE source.guard_kind='permanent')
  AND (SELECT COUNT(*) FROM information_schema.triggers live
        WHERE live.trigger_schema=DATABASE()
          AND live.event_object_table IN
              ('coastmark_time_export_claims','coastmark_time_export_receipts'))=6
);
SET @cm_boundary_reference_dependencies_ok = (
  (SELECT COUNT(*) FROM information_schema.key_column_usage dependent
    WHERE dependent.referenced_table_schema=DATABASE()
      AND dependent.referenced_table_name IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
      AND dependent.table_name NOT IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))=0
  AND (SELECT COUNT(*) FROM information_schema.view_table_usage dependent
        WHERE dependent.table_schema=DATABASE()
          AND dependent.table_name IN
              ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))=0
  AND (SELECT COUNT(*) FROM information_schema.routines dependent
        WHERE dependent.routine_schema=DATABASE()
          AND (dependent.routine_definition IS NULL
               OR LOCATE('safeharbor_m021_reference_claims',LOWER(dependent.routine_definition))>0
               OR LOCATE('safeharbor_m021_reference_receipts',LOWER(dependent.routine_definition))>0))=0
);
SET @cm_boundary_receipt_drop_ok = (
  (IS_USED_LOCK(@cm_m021_lock_name) <=> CONNECTION_ID())
  AND @cm_boundary_tables_ok=1
  AND @cm_boundary_columns_ok=1
  AND @cm_boundary_indexes_ok=1
  AND @cm_boundary_fks_ok=1
  AND @cm_boundary_checks_ok=1
  AND @cm_boundary_reference_empty=1
  AND @cm_boundary_reference_triggers_ok=1
  AND @cm_boundary_live_triggers_ok=1
  AND @cm_boundary_reference_dependencies_ok=1
);
SET @cm_boundary_receipt_drop_sql=IF(
  @cm_boundary_receipt_drop_ok=1,
  'DROP TABLE safeharbor_m021_reference_receipts',
  'DO 0'
);
PREPARE cm_export_statement FROM @cm_boundary_receipt_drop_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;
SET @cm_boundary_claim_drop_sql=IF(
  @cm_boundary_receipt_drop_ok=1,
  'DROP TABLE safeharbor_m021_reference_claims',
  'DO 0'
);
PREPARE cm_export_statement FROM @cm_boundary_claim_drop_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;
UNLOCK TABLES;
SET @cm_boundary_receipt_guard_sql=IF(
  @cm_boundary_receipt_drop_ok=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_reference_cleanup_boundary_failed'
);
PREPARE cm_export_statement FROM @cm_boundary_receipt_guard_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

-- DROP TABLE may release explicit table locks. Reacquire live-only WRITE locks
-- and recompute every source-owned shape and permanent-trigger postcondition so
-- a same-run DDL race cannot be mistaken for a completed migration.
DELETE FROM safeharbor_m021_boundary_objects;
INSERT INTO safeharbor_m021_boundary_objects VALUES
  ('safeharbor_m021_reference_claims','coastmark_time_export_claims','live',''),
  ('safeharbor_m021_reference_receipts','coastmark_time_export_receipts','live','');
SET SESSION lock_wait_timeout=10;
LOCK TABLES
  coastmark_time_export_claims WRITE,
  coastmark_time_export_receipts WRITE;

SET @cm_final_tables_ok = (
  SELECT COUNT(live.table_name)=COUNT(*)
     AND COALESCE(SUM(
       live.table_type='BASE TABLE'
       AND live.engine='InnoDB'
       AND charset_map.character_set_name='utf8mb4'
       AND CAST(live.table_comment AS BINARY)=CAST(expected.expected_comment AS BINARY)
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    LEFT JOIN information_schema.tables live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
    LEFT JOIN information_schema.collation_character_set_applicability charset_map
      ON charset_map.collation_name=live.table_collation
);
SET @cm_final_actual_column_count = (
  SELECT COUNT(*)
    FROM information_schema.columns live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
);
SET @cm_final_columns_ok = (
  SELECT @cm_final_actual_column_count=COUNT(*)
     AND COALESCE(SUM(
           live.column_name <=> source.column_name
       AND CAST(live.column_type AS BINARY) <=> CAST(source.column_type AS BINARY)
       AND live.is_nullable <=> source.is_nullable
       AND CAST(live.column_default AS BINARY) <=> CAST(source.column_default AS BINARY)
       AND CAST(live.extra AS BINARY) <=> CAST(source.extra AS BINARY)
       AND CAST(live.generation_expression AS BINARY)
             <=> CAST(source.generation_expression AS BINARY)
       AND live.character_set_name <=> source.character_set_name
       AND live.collation_name <=> IF(source.collation_name='@table',
             actual_table.table_collation,source.collation_name)
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_columns source
      ON source.table_name=expected.source_table_name
    JOIN information_schema.tables actual_table
      ON actual_table.table_schema=DATABASE()
     AND actual_table.table_name=expected.actual_table_name
    LEFT JOIN information_schema.columns live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
     AND live.ordinal_position=source.ordinal_position
);
SET @cm_final_actual_index_count = (
  SELECT COUNT(*)
    FROM information_schema.statistics live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
);
SET @cm_final_indexes_ok = (
  SELECT @cm_final_actual_index_count=COUNT(*)
     AND COALESCE(SUM(
           live.index_name <=> source.index_name
       AND live.non_unique <=> source.non_unique
       AND live.seq_in_index <=> source.seq_in_index
       AND live.column_name <=> source.column_name
       AND live.collation='A'
       AND live.sub_part IS NULL
       AND live.packed IS NULL
       AND live.nullable <=> IF(source_column.is_nullable='YES','YES','')
       AND live.index_type='BTREE'
       AND live.comment=''
       AND live.index_comment=''
       AND live.is_visible='YES'
       AND live.expression IS NULL
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_indexes source
      ON source.table_name=expected.source_table_name
    JOIN safeharbor_m021_source_columns source_column
      ON source_column.table_name=source.table_name
     AND source_column.column_name=source.column_name
    LEFT JOIN information_schema.statistics live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
     AND live.index_name=source.index_name
     AND live.seq_in_index=source.seq_in_index
);
SET @cm_final_actual_fk_count = (
  SELECT COUNT(*)
    FROM information_schema.key_column_usage live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
   WHERE live.referenced_table_name IS NOT NULL
);
SET @cm_final_fks_ok = (
  SELECT @cm_final_actual_fk_count=COUNT(*)
     AND COALESCE(SUM(
           live.constraint_name
             <=> CONCAT('fk_cm_export_',SUBSTRING(source.constraint_name,6))
       AND live.ordinal_position <=> source.ordinal_position
       AND live.position_in_unique_constraint <=> source.unique_position
       AND live.column_name <=> source.column_name
       AND live.referenced_table_schema=DATABASE()
       AND live.referenced_table_name <=> IF(
             source.referenced_table_name='safeharbor_m021_reference_claims',
             'coastmark_time_export_claims',source.referenced_table_name)
       AND live.referenced_column_name <=> source.referenced_column_name
       AND rule.unique_constraint_schema=DATABASE()
       AND rule.unique_constraint_name <=> source.unique_constraint_name
       AND rule.match_option='NONE'
       AND rule.update_rule='NO ACTION'
       AND rule.delete_rule='NO ACTION'
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_fks source
      ON source.table_name=expected.source_table_name
    LEFT JOIN information_schema.key_column_usage live
      ON live.table_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
     AND live.constraint_name=CONCAT('fk_cm_export_',SUBSTRING(source.constraint_name,6))
     AND live.ordinal_position=source.ordinal_position
    LEFT JOIN information_schema.referential_constraints rule
      ON rule.constraint_schema=live.constraint_schema
     AND rule.table_name=live.table_name
     AND rule.constraint_name=live.constraint_name
);
SET @cm_final_actual_check_count = (
  SELECT COUNT(*)
    FROM information_schema.table_constraints live
    JOIN safeharbor_m021_boundary_objects expected
      ON live.constraint_schema=DATABASE()
     AND live.table_name=expected.actual_table_name
   WHERE live.constraint_type='CHECK'
);
SET @cm_final_checks_ok = (
  SELECT @cm_final_actual_check_count=COUNT(*)
     AND COALESCE(SUM(
           live_constraint.constraint_name
             <=> CONCAT('ck_cm_export_',SUBSTRING(source.constraint_name,6))
       AND live_constraint.enforced='YES'
       AND (SHA2(CAST(live_check.check_clause AS BINARY),256)
              <=> source.locked_clause_sha256
            OR SHA2(CAST(live_check.check_clause AS BINARY),256)
              <=> source.unlocked_clause_sha256)
     ),0)=COUNT(*)
    FROM safeharbor_m021_boundary_objects expected
    JOIN safeharbor_m021_source_checks source
      ON source.table_name=expected.source_table_name
     AND source.install_lock=0
    LEFT JOIN information_schema.table_constraints live_constraint
      ON live_constraint.constraint_schema=DATABASE()
     AND live_constraint.table_name=expected.actual_table_name
     AND live_constraint.constraint_name=
           CONCAT('ck_cm_export_',SUBSTRING(source.constraint_name,6))
     AND live_constraint.constraint_type='CHECK'
    LEFT JOIN information_schema.check_constraints live_check
      ON live_check.constraint_schema=live_constraint.constraint_schema
     AND live_check.constraint_name=live_constraint.constraint_name
);
SET @cm_final_live_trigger_hashes_ok = (
  SELECT COUNT(*)=6
     AND COALESCE(SUM(
       live.action_timing='BEFORE'
       AND live.action_orientation='ROW'
       AND live.action_condition IS NULL
       AND CAST(live.event_object_table AS BINARY)=CAST(source.event_object_table AS BINARY)
       AND CAST(live.event_manipulation AS BINARY)=CAST(source.event_manipulation AS BINARY)
       AND SHA2(CAST(live.action_statement AS BINARY),256)=source.action_sha256
     ),0)=6
    FROM safeharbor_m021_trigger_manifest source
    LEFT JOIN information_schema.triggers live
      ON live.trigger_schema=DATABASE()
     AND CAST(live.trigger_name AS BINARY)=CAST(source.trigger_name AS BINARY)
   WHERE source.guard_kind='permanent'
);
SET @cm_final_live_trigger_names_ok = (
  SELECT COUNT(*)=6
    FROM information_schema.triggers live
   WHERE live.trigger_schema=DATABASE()
     AND (live.event_object_table IN
             ('coastmark_time_export_claims','coastmark_time_export_receipts')
          OR EXISTS (
               SELECT 1 FROM safeharbor_m021_trigger_manifest source
                WHERE LOWER(source.trigger_name)=LOWER(live.trigger_name)
          ))
);
SET @cm_final_reference_absent = (
  (SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema=DATABASE()
      AND table_name IN
          ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts'))=0
  AND (SELECT COUNT(*) FROM information_schema.triggers live
        WHERE live.trigger_schema=DATABASE()
          AND (live.event_object_table IN
                  ('safeharbor_m021_reference_claims','safeharbor_m021_reference_receipts')
               OR EXISTS (
                    SELECT 1 FROM safeharbor_m021_trigger_manifest source
                     WHERE CAST(source.reference_trigger_name AS BINARY)=
                           CAST(live.trigger_name AS BINARY)
               )))=0
);
SET @cm_final_live_postflight_ok = (
  (IS_USED_LOCK(@cm_m021_lock_name) <=> CONNECTION_ID())
  AND @cm_final_tables_ok=1
  AND @cm_final_columns_ok=1
  AND @cm_final_indexes_ok=1
  AND @cm_final_fks_ok=1
  AND @cm_final_checks_ok=1
  AND @cm_final_live_trigger_hashes_ok=1
  AND @cm_final_live_trigger_names_ok=1
  AND @cm_final_reference_absent=1
);
-- Success is committed only while both live tables remain WRITE locked. A
-- refusal keeps the advisory lock owned by the dedicated runner connection.
SET SESSION lock_wait_timeout=IF(
  @cm_final_live_postflight_ok=1,
  @cm_m021_previous_lock_wait_timeout,
  @@SESSION.lock_wait_timeout
);
DROP TEMPORARY TABLE safeharbor_m021_validated_triggers;
DROP TEMPORARY TABLE safeharbor_m021_trigger_manifest;
DROP TEMPORARY TABLE safeharbor_m021_reference_trigger_allowlist;
DROP TEMPORARY TABLE safeharbor_m021_boundary_objects;
DROP TEMPORARY TABLE safeharbor_m021_source_checks;
DROP TEMPORARY TABLE safeharbor_m021_source_fks;
DROP TEMPORARY TABLE safeharbor_m021_source_indexes;
DROP TEMPORARY TABLE safeharbor_m021_source_columns;
SET @cm_m021_lock_release_result=IF(
  @cm_final_live_postflight_ok=1,
  RELEASE_LOCK(@cm_m021_lock_name),
  NULL
);
SET @cm_final_completion_ok = (
  @cm_final_live_postflight_ok=1
  AND @cm_m021_lock_release_result=1
  AND NOT (IS_USED_LOCK(@cm_m021_lock_name) <=> CONNECTION_ID())
);
UNLOCK TABLES;
SET @cm_final_completion_guard_sql=IF(
  @cm_final_completion_ok=1,
  'DO 0',
  'SELECT * FROM information_schema.migration_021_final_locked_postcondition_failed'
);
PREPARE cm_export_statement FROM @cm_final_completion_guard_sql;
EXECUTE cm_export_statement;
DEALLOCATE PREPARE cm_export_statement;

-- Migration-only postflight result; canonical schema stops before this marker.
-- --------------------------------------------------------
-- Westy reports (failure + flagged-answer intake; migration 008)
-- One row per PROBLEM, not per occurrence — see db/migrations/008_westy_reports.sql
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS westy_reports (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id         INT UNSIGNED NOT NULL,
  fingerprint       VARCHAR(48)  NOT NULL,
  external_key      VARCHAR(64)  NOT NULL,
  app               VARCHAR(32)  NOT NULL,
  kind              ENUM('fail','flag') NOT NULL,
  generation        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  ticket_id         INT UNSIGNED NULL,
  system_message_id INT UNSIGNED NULL,
  occurrences       INT UNSIGNED NOT NULL DEFAULT 1,
  first_seen_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  detail_json       TEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_reports_key (tenant_id, external_key),
  KEY idx_westy_reports_fp (tenant_id, fingerprint, generation),
  KEY idx_westy_reports_ticket (ticket_id),
  CONSTRAINT fk_westy_reports_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Canonical fresh-install Westy workflow (migration 025).
-- 025: Controller-owned Westy workflow, immutable receipts, human takeover.
-- Migration FIRST under Safeharbor-only write freeze; no config activation.
-- Replay preserves every row. Verify backup + scratch restore before apply.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- Refuse DML-only application identities before additive DDL.
DROP TRIGGER IF EXISTS trg_westy_025_preflight;
CREATE TRIGGER trg_westy_025_preflight BEFORE INSERT ON tickets
FOR EACH ROW SET @westy_025_preflight = 1;
DROP TRIGGER trg_westy_025_preflight;

CREATE TABLE IF NOT EXISTS westy_workflows (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  workflow_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  alert_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state ENUM('working','needs_human','resolved','human_owned') NOT NULL,
  version INT UNSIGNED NOT NULL,
  summary TEXT NOT NULL,
  evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  job_id BIGINT UNSIGNED NULL,
  job_completed_at DATETIME NULL,
  alert_resolved_at DATETIME NULL,
  closed_at DATETIME NULL,
  started_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_workflow_scope (tenant_id,id),
  UNIQUE KEY uq_westy_workflow_key (tenant_id,workflow_key),
  UNIQUE KEY uq_westy_workflow_ticket (tenant_id,ticket_id),
  CONSTRAINT fk_westy_workflow_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients (tenant_id,id),
  CONSTRAINT fk_westy_workflow_ticket FOREIGN KEY (tenant_id,ticket_id) REFERENCES tickets (tenant_id,id),
  CONSTRAINT ck_westy_workflow_version CHECK (version >= 1),
  CONSTRAINT ck_westy_workflow_resolution CHECK (
    state <> 'resolved' OR (evidence_sha256 IS NOT NULL AND job_id IS NOT NULL
      AND job_completed_at IS NOT NULL AND alert_resolved_at IS NOT NULL AND closed_at IS NOT NULL
      AND job_completed_at >= started_at AND alert_resolved_at >= job_completed_at)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_workflow_receipts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  event_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  action ENUM('claim','progress','escalate','resolve') NOT NULL,
  version INT UNSIGNED NOT NULL,
  response_json JSON NOT NULL,
  received_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_receipt_key (tenant_id,event_key),
  UNIQUE KEY uq_westy_receipt_version (tenant_id,workflow_id,version),
  CONSTRAINT fk_westy_receipt_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_billing_outbox (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  event_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state ENUM('waiting_for_time','ready','sending','uncertain','accepted','blocked') NOT NULL DEFAULT 'waiting_for_time',
  payload_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  detail_code VARCHAR(64) NOT NULL DEFAULT 'approved_time_required',
  response_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  next_attempt_at DATETIME NULL,
  last_attempt_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_billing_workflow (tenant_id,workflow_id),
  UNIQUE KEY uq_westy_billing_event (tenant_id,event_key),
  KEY ix_westy_billing_due (state,next_attempt_at,id),
  CONSTRAINT fk_westy_billing_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id),
  CONSTRAINT ck_westy_billing_payload CHECK ((payload_json IS NULL AND payload_sha256 IS NULL)
    OR (JSON_VALID(payload_json) AND payload_sha256 REGEXP '^[0-9a-f]{64}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_westy_receipt_immutable_update$$
CREATE TRIGGER trg_westy_receipt_immutable_update BEFORE UPDATE ON westy_workflow_receipts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy receipts are immutable'$$
DROP TRIGGER IF EXISTS trg_westy_receipt_immutable_delete$$
CREATE TRIGGER trg_westy_receipt_immutable_delete BEFORE DELETE ON westy_workflow_receipts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy receipts are immutable'$$
DROP TRIGGER IF EXISTS trg_westy_workflow_identity_update$$
CREATE TRIGGER trg_westy_workflow_identity_update BEFORE UPDATE ON westy_workflows
FOR EACH ROW BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.client_id <=> OLD.client_id)
    OR NOT (NEW.customer_id <=> OLD.customer_id) OR NOT (NEW.ticket_id <=> OLD.ticket_id)
    OR NOT (NEW.workflow_key <=> OLD.workflow_key) OR NOT (NEW.alert_key <=> OLD.alert_key)
    OR NOT (NEW.started_at <=> OLD.started_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy workflow identity is immutable';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_workflow_immutable_delete$$
CREATE TRIGGER trg_westy_workflow_immutable_delete BEFORE DELETE ON westy_workflows
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy workflow history cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_westy_billing_identity_update$$
CREATE TRIGGER trg_westy_billing_identity_update BEFORE UPDATE ON westy_billing_outbox
FOR EACH ROW BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.workflow_id <=> OLD.workflow_id)
    OR NOT (NEW.event_key <=> OLD.event_key) OR NOT (NEW.created_at <=> OLD.created_at)
    OR (OLD.payload_json IS NOT NULL AND (NOT (NEW.payload_json <=> OLD.payload_json)
      OR NOT (NEW.payload_sha256 <=> OLD.payload_sha256)))
    OR (OLD.state = 'accepted' AND (NEW.state <> 'accepted' OR NOT (NEW.response_json <=> OLD.response_json))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy billing handoff facts are immutable';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_billing_immutable_delete$$
CREATE TRIGGER trg_westy_billing_immutable_delete BEFORE DELETE ON westy_billing_outbox
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy billing handoff history cannot be deleted'$$

-- Every ticket write transfers ownership, including change-and-revert. The
-- controller holds the ticket lock and writes its own final run state in the
-- same transaction AFTER its own ticket update. Concurrent staff always win
-- before the controller's next operation. No user variable can bypass guards.
DROP TRIGGER IF EXISTS trg_westy_ticket_takeover$$
CREATE TRIGGER trg_westy_ticket_takeover AFTER UPDATE ON tickets
FOR EACH ROW UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
  updated_at = UTC_TIMESTAMP() WHERE tenant_id = OLD.tenant_id AND ticket_id = OLD.id AND state <> 'human_owned'$$
DROP TRIGGER IF EXISTS trg_westy_message_insert_takeover$$
CREATE TRIGGER trg_westy_message_insert_takeover AFTER INSERT ON messages
FOR EACH ROW BEGIN
  IF NEW.kind <> 'system' THEN
    UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
      updated_at = UTC_TIMESTAMP() WHERE ticket_id = NEW.ticket_id AND state <> 'human_owned';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_message_update_takeover$$
CREATE TRIGGER trg_westy_message_update_takeover AFTER UPDATE ON messages
FOR EACH ROW BEGIN
  IF OLD.kind <> 'system' OR NEW.kind <> 'system' THEN
    UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
      updated_at = UTC_TIMESTAMP() WHERE ticket_id IN (OLD.ticket_id,NEW.ticket_id) AND state <> 'human_owned';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_message_delete_takeover$$
CREATE TRIGGER trg_westy_message_delete_takeover AFTER DELETE ON messages
FOR EACH ROW BEGIN
  IF OLD.kind <> 'system' THEN
    UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
      updated_at = UTC_TIMESTAMP() WHERE ticket_id = OLD.ticket_id AND state <> 'human_owned';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_time_insert_takeover$$
CREATE TRIGGER trg_westy_time_insert_takeover AFTER INSERT ON time_entries
FOR EACH ROW UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
  updated_at = UTC_TIMESTAMP() WHERE tenant_id = NEW.tenant_id AND ticket_id = NEW.ticket_id AND state <> 'human_owned'$$
DROP TRIGGER IF EXISTS trg_westy_time_update_takeover$$
CREATE TRIGGER trg_westy_time_update_takeover AFTER UPDATE ON time_entries
FOR EACH ROW UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
  updated_at = UTC_TIMESTAMP() WHERE (tenant_id = OLD.tenant_id AND ticket_id = OLD.ticket_id
    OR tenant_id = NEW.tenant_id AND ticket_id = NEW.ticket_id) AND state <> 'human_owned'$$
DROP TRIGGER IF EXISTS trg_westy_time_delete_takeover$$
CREATE TRIGGER trg_westy_time_delete_takeover AFTER DELETE ON time_entries
FOR EACH ROW UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
  updated_at = UTC_TIMESTAMP() WHERE tenant_id = OLD.tenant_id AND ticket_id = OLD.ticket_id AND state <> 'human_owned'$$
DELIMITER ;

DELIMITER $$
-- Runtime receives EXECUTE only on this read-only definer function.
-- Direct trigger metadata inspection would require dangerous TRIGGER rights.
DROP FUNCTION IF EXISTS westy_workflow_schema_health$$
CREATE FUNCTION westy_workflow_schema_health() RETURNS TINYINT
READS SQL DATA SQL SECURITY DEFINER
BEGIN
RETURN CASE WHEN
  (SELECT COUNT(*) FROM information_schema.triggers
   WHERE trigger_schema = DATABASE() AND (
     (trigger_name IN ('trg_westy_ticket_takeover','trg_westy_message_insert_takeover',
       'trg_westy_message_update_takeover','trg_westy_message_delete_takeover',
       'trg_westy_time_insert_takeover','trg_westy_time_update_takeover','trg_westy_time_delete_takeover')
      AND action_statement LIKE '%human_owned%')
     OR (trigger_name IN ('trg_westy_receipt_immutable_update','trg_westy_receipt_immutable_delete')
      AND action_statement LIKE '%Westy receipts are immutable%')
     OR (trigger_name = 'trg_westy_workflow_identity_update'
      AND action_statement LIKE '%Westy workflow identity is immutable%')
     OR (trigger_name = 'trg_westy_workflow_immutable_delete'
      AND action_statement LIKE '%Westy workflow history cannot be deleted%')
     OR (trigger_name = 'trg_westy_billing_identity_update'
      AND action_statement LIKE '%Westy billing handoff facts are immutable%')
     OR (trigger_name = 'trg_westy_billing_immutable_delete'
      AND action_statement LIKE '%Westy billing handoff history cannot be deleted%')
   )) = 13
  AND (SELECT COUNT(*) FROM information_schema.table_constraints
    WHERE constraint_schema = DATABASE() AND table_name = 'westy_workflows'
      AND constraint_name IN ('ck_westy_workflow_version','ck_westy_workflow_resolution')
      AND enforced = 'YES') = 2
THEN 1 ELSE 0 END;
END$$
DELIMITER ;
-- Migration first, exact archived bytes, Safeharbor-only write freeze and tested backup.
-- Two additive tables; no existing ticket/contact/mail/report/financial rows change.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE IF NOT EXISTS westy_client_poc (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 contact_id INT UNSIGNED NULL,
 actor_id INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY ix_westy_client_poc (tenant_id,client_id,id),
 CONSTRAINT fk_we_poc_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients(tenant_id,id),
 CONSTRAINT fk_we_poc_actor FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS westy_email_drafts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 ticket_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 contact_id INT UNSIGNED NOT NULL,
 recipient VARCHAR(190) NOT NULL,
 subject VARCHAR(190) NOT NULL,
 body_text TEXT NOT NULL,
 context_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 state ENUM('draft','revoked','uncertain','submitted') NOT NULL DEFAULT 'draft',
 approved_by INT UNSIGNED NULL,
 approved_at DATETIME NULL,
 attempted_at DATETIME NULL,
 provider_http SMALLINT UNSIGNED NULL,
 detail VARCHAR(64) NOT NULL DEFAULT 'human_review_required',
 UNIQUE KEY uq_westy_email_request (tenant_id,request_key),
 KEY ix_westy_email_ticket (tenant_id,ticket_id,id),
 CONSTRAINT fk_we_ticket FOREIGN KEY (tenant_id,ticket_id) REFERENCES tickets(tenant_id,id),
 CONSTRAINT fk_we_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients(tenant_id,id),
 CONSTRAINT fk_we_author FOREIGN KEY (created_by) REFERENCES users(id),
 CONSTRAINT fk_we_approver FOREIGN KEY (approved_by) REFERENCES users(id),
 CONSTRAINT ck_we_attempt CHECK ((attempted_at IS NULL AND approved_by IS NULL AND approved_at IS NULL AND state IN ('draft','revoked')) OR (attempted_at IS NOT NULL AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND state IN ('uncertain','submitted'))),
 CONSTRAINT ck_we_submission CHECK (state<>'submitted' OR (provider_http IS NOT NULL AND provider_http=202))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DELIMITER $$
DROP TRIGGER IF EXISTS trg_we_poc_update$$
CREATE TRIGGER trg_we_poc_update BEFORE UPDATE ON westy_client_poc FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='POC history is immutable'$$
DROP TRIGGER IF EXISTS trg_we_poc_delete$$
CREATE TRIGGER trg_we_poc_delete BEFORE DELETE ON westy_client_poc FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='POC history is immutable'$$
DROP TRIGGER IF EXISTS trg_we_draft_insert$$
CREATE TRIGGER trg_we_draft_insert BEFORE INSERT ON westy_email_drafts FOR EACH ROW BEGIN
 IF NEW.state<>'draft' OR NEW.attempted_at IS NOT NULL OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Emails start as unapproved drafts'; END IF;
END$$
DROP TRIGGER IF EXISTS trg_we_draft_update$$
CREATE TRIGGER trg_we_draft_update BEFORE UPDATE ON westy_email_drafts FOR EACH ROW BEGIN
 IF NOT(NEW.tenant_id<=>OLD.tenant_id) OR NOT(NEW.ticket_id<=>OLD.ticket_id) OR NOT(NEW.client_id<=>OLD.client_id)
 OR NOT(NEW.contact_id<=>OLD.contact_id) OR NOT(BINARY NEW.recipient<=>BINARY OLD.recipient)
 OR NOT(BINARY NEW.subject<=>BINARY OLD.subject) OR NOT(BINARY NEW.body_text<=>BINARY OLD.body_text)
 OR NOT(NEW.context_sha256<=>OLD.context_sha256) OR NOT(NEW.request_key<=>OLD.request_key)
 OR NOT(NEW.created_by<=>OLD.created_by) OR NOT(NEW.created_at<=>OLD.created_at)
 OR (OLD.state='revoked' AND NEW.state<>'revoked')
 OR (OLD.attempted_at IS NOT NULL AND (NOT(NEW.attempted_at<=>OLD.attempted_at) OR NOT(NEW.approved_by<=>OLD.approved_by) OR NOT(NEW.approved_at<=>OLD.approved_at)))
 OR (OLD.state='submitted' AND (NEW.state<>'submitted' OR NOT(NEW.provider_http<=>OLD.provider_http))) THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Reviewed message and send history cannot change'; END IF;
END$$
DROP TRIGGER IF EXISTS trg_we_draft_delete$$
CREATE TRIGGER trg_we_draft_delete BEFORE DELETE ON westy_email_drafts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Email history cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_we_ticket_changed$$
CREATE TRIGGER trg_we_ticket_changed AFTER UPDATE ON tickets FOR EACH ROW
 UPDATE westy_email_drafts SET state='revoked',detail='case_changed' WHERE ticket_id=OLD.id AND tenant_id=OLD.tenant_id AND state='draft'$$
DROP TRIGGER IF EXISTS trg_we_message_added$$
CREATE TRIGGER trg_we_message_added AFTER INSERT ON messages FOR EACH ROW
 UPDATE westy_email_drafts SET state='revoked',detail='case_evidence_changed' WHERE ticket_id=NEW.ticket_id AND state='draft'$$
DROP TRIGGER IF EXISTS trg_we_contact_changed$$
CREATE TRIGGER trg_we_contact_changed AFTER UPDATE ON contacts FOR EACH ROW
 UPDATE westy_email_drafts SET state='revoked',detail='contact_changed' WHERE contact_id=OLD.id AND state='draft'$$
DROP TRIGGER IF EXISTS trg_we_user_changed$$
CREATE TRIGGER trg_we_user_changed AFTER UPDATE ON users FOR EACH ROW BEGIN
 IF NOT(NEW.role<=>OLD.role) OR NOT(NEW.is_active<=>OLD.is_active) OR NOT(NEW.tenant_id<=>OLD.tenant_id) OR NOT(NEW.suite_subject<=>OLD.suite_subject) THEN
 UPDATE westy_email_drafts SET state='revoked',detail='author_authority_changed' WHERE created_by=OLD.id AND state='draft'; END IF;
END$$
DROP TRIGGER IF EXISTS trg_we_client_poc_added$$
CREATE TRIGGER trg_we_client_poc_added AFTER INSERT ON westy_client_poc FOR EACH ROW
 UPDATE westy_email_drafts SET state='revoked',detail='client_contact_changed' WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id AND state='draft'$$
DROP FUNCTION IF EXISTS westy_email_schema_health$$
CREATE FUNCTION westy_email_schema_health() RETURNS INT READS SQL DATA SQL SECURITY DEFINER
BEGIN
 RETURN (SELECT COUNT(*)=10 FROM information_schema.triggers WHERE trigger_schema=DATABASE()
 AND trigger_name IN ('trg_we_poc_update','trg_we_poc_delete','trg_we_draft_insert','trg_we_draft_update','trg_we_draft_delete','trg_we_ticket_changed','trg_we_message_added','trg_we_contact_changed','trg_we_user_changed','trg_we_client_poc_added'));
END$$
DELIMITER ;
-- 027: dedicated Westy mail conversations.  This is deliberately separate
-- from the retrying helpdesk queue and from repair, reporting, and billing.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

SET @wm_has_receipt_column := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='messages' AND column_name='westy_mail_receipt_id');
SET @wm_receipt_column_sql := IF(@wm_has_receipt_column=0,'ALTER TABLE messages ADD COLUMN westy_mail_receipt_id BIGINT UNSIGNED NULL','SET @wm_noop = 1');
PREPARE wm_receipt_column_stmt FROM @wm_receipt_column_sql;
EXECUTE wm_receipt_column_stmt;
DEALLOCATE PREPARE wm_receipt_column_stmt;
SET @wm_has_receipt_index := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='messages' AND index_name='uq_messages_westy_mail_receipt');
SET @wm_receipt_index_sql := IF(@wm_has_receipt_index=0,'ALTER TABLE messages ADD UNIQUE INDEX uq_messages_westy_mail_receipt (westy_mail_receipt_id)','SET @wm_noop = 1');
PREPARE wm_receipt_index_stmt FROM @wm_receipt_index_sql;
EXECUTE wm_receipt_index_stmt;
DEALLOCATE PREPARE wm_receipt_index_stmt;

-- A replay after an interrupted early 027 deployment must upgrade the
-- already-created table as well as a newly-created one.
SET @wm_has_authority_column := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_mail_conversations' AND column_name='authority_sha256');
SET @wm_authority_column_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='westy_mail_conversations')=1 AND @wm_has_authority_column=0,'ALTER TABLE westy_mail_conversations ADD COLUMN authority_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER context_sha256','SET @wm_noop = 1');
PREPARE wm_authority_column_stmt FROM @wm_authority_column_sql;
EXECUTE wm_authority_column_stmt;
DEALLOCATE PREPARE wm_authority_column_stmt;
SET @wm_has_approval_session_column := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_mail_conversations' AND column_name='approval_session_version');
SET @wm_approval_session_column_sql := IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='westy_mail_conversations')=1 AND @wm_has_approval_session_column=0,'ALTER TABLE westy_mail_conversations ADD COLUMN approval_session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER approved_at','SET @wm_noop = 1');
PREPARE wm_approval_session_column_stmt FROM @wm_approval_session_column_sql;
EXECUTE wm_approval_session_column_stmt;
DEALLOCATE PREPARE wm_approval_session_column_stmt;

CREATE TABLE IF NOT EXISTS westy_mail_reconciliations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 old_draft_id BIGINT UNSIGNED NOT NULL,
 actor_id INT UNSIGNED NOT NULL,
 evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 outcome ENUM('provider_rejected') NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wm_reconciliation_old (old_draft_id),
 CONSTRAINT fk_wmr_old_draft FOREIGN KEY (old_draft_id) REFERENCES westy_email_drafts(id),
 CONSTRAINT fk_wmr_actor FOREIGN KEY (actor_id) REFERENCES users(id),
 CONSTRAINT ck_wmr_evidence CHECK (evidence_sha256 REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_conversations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 ticket_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 contact_id INT UNSIGNED NOT NULL,
 recipient VARCHAR(190) NOT NULL,
 recipient_alias_json JSON NULL,
 sender VARCHAR(190) NOT NULL,
 mail_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 subject VARCHAR(190) NOT NULL,
 body_text TEXT NOT NULL,
 message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 context_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 authority_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reply_token_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 replacement_of_draft_id BIGINT UNSIGNED NULL,
 reconciliation_id BIGINT UNSIGNED NULL,
 created_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 approved_by INT UNSIGNED NULL,
 approved_at DATETIME NULL,
 approval_session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NULL,
 attempted_at DATETIME NULL,
 state ENUM('draft','approved','claimed','submitted','rejected','unknown','revoked') NOT NULL DEFAULT 'draft',
 provider_http SMALLINT UNSIGNED NULL,
 provider_request_id VARCHAR(190) NULL,
 outcome_code VARCHAR(64) NULL,
 message_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 UNIQUE KEY uq_wm_conversation_ticket (tenant_id,ticket_id),
 UNIQUE KEY uq_wm_conversation_old_draft (replacement_of_draft_id),
 UNIQUE KEY uq_wm_conversation_request (tenant_id,request_key),
 KEY ix_wm_conversation_contact (tenant_id,client_id,contact_id),
 CONSTRAINT fk_wmc_ticket FOREIGN KEY (tenant_id,ticket_id) REFERENCES tickets(tenant_id,id),
 CONSTRAINT fk_wmc_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients(tenant_id,id),
 CONSTRAINT fk_wmc_contact FOREIGN KEY (contact_id) REFERENCES contacts(id),
 CONSTRAINT fk_wmc_old_draft FOREIGN KEY (replacement_of_draft_id) REFERENCES westy_email_drafts(id),
 CONSTRAINT fk_wmc_reconciliation FOREIGN KEY (reconciliation_id) REFERENCES westy_mail_reconciliations(id),
 CONSTRAINT fk_wmc_creator FOREIGN KEY (created_by) REFERENCES users(id),
 CONSTRAINT fk_wmc_approver FOREIGN KEY (approved_by) REFERENCES users(id),
 CONSTRAINT ck_wmc_hashes CHECK (mail_identity_sha256 REGEXP '^[0-9a-f]{64}$' AND message_sha256 REGEXP '^[0-9a-f]{64}$' AND context_sha256 REGEXP '^[0-9a-f]{64}$' AND authority_sha256 REGEXP '^[0-9a-f]{64}$' AND reply_token_sha256 REGEXP '^[0-9a-f]{64}$'),
 CONSTRAINT ck_wmc_approval_session CHECK (approval_session_version IS NULL OR approval_session_version REGEXP '^[0-9]{1,20}\.[0-9]{1,20}$'),
 CONSTRAINT ck_wmc_attempt CHECK ((attempted_at IS NULL AND state IN ('draft','approved','revoked')) OR (attempted_at IS NOT NULL AND state IN ('claimed','submitted','rejected','unknown')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_delegations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 conversation_id BIGINT UNSIGNED NOT NULL,
 template_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 template_version SMALLINT UNSIGNED NOT NULL,
 template_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 expires_at DATETIME NOT NULL,
 approved_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wm_delegation_conversation (conversation_id),
 CONSTRAINT fk_wmd_conversation FOREIGN KEY (conversation_id) REFERENCES westy_mail_conversations(id),
 CONSTRAINT fk_wmd_approver FOREIGN KEY (approved_by) REFERENCES users(id),
 CONSTRAINT ck_wmd_template CHECK (template_sha256 REGEXP '^[0-9a-f]{64}$' AND expires_at > created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_delegation_revocations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 delegation_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wm_delegation_revoked (delegation_id),
 CONSTRAINT fk_wmdr_delegation FOREIGN KEY (delegation_id) REFERENCES westy_mail_delegations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- State alone says a draft was revoked but not why.  This insert-only ledger
-- preserves the first staff/source change that made an unsent conversation
-- permanently ineligible, including change-and-revert sequences.
CREATE TABLE IF NOT EXISTS westy_mail_conversation_revocations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 conversation_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wm_conversation_revoked (conversation_id),
 CONSTRAINT fk_wmcr_conversation FOREIGN KEY (conversation_id) REFERENCES westy_mail_conversations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_inbound_receipts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 conversation_id BIGINT UNSIGNED NOT NULL,
 provider_message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 internet_message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 sender_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reply_to_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 body_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 auth_verified TINYINT(1) NOT NULL,
 received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 disposition ENUM('accepted','held') NOT NULL,
 UNIQUE KEY uq_wmir_provider (provider_message_sha256),
 UNIQUE KEY uq_wmir_internet (internet_message_sha256),
 KEY ix_wmir_conversation (conversation_id,id),
 CONSTRAINT fk_wmir_conversation FOREIGN KEY (conversation_id) REFERENCES westy_mail_conversations(id),
 CONSTRAINT ck_wmir_hashes CHECK (provider_message_sha256 REGEXP '^[0-9a-f]{64}$' AND sender_sha256 REGEXP '^[0-9a-f]{64}$' AND reply_to_sha256 REGEXP '^[0-9a-f]{64}$' AND body_sha256 REGEXP '^[0-9a-f]{64}$' AND auth_verified=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_inbound_holds (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 provider_message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 internet_message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 sender_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 reply_to_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 auth_verified TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wmih_provider (tenant_id,provider_message_sha256),
 UNIQUE KEY uq_wmih_internet (internet_message_sha256),
 CONSTRAINT fk_wmih_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_auto_attempts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 delegation_id BIGINT UNSIGNED NOT NULL,
 receipt_id BIGINT UNSIGNED NOT NULL,
 state ENUM('claimed','submitted','rejected','unknown') NOT NULL DEFAULT 'claimed',
 attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 provider_http SMALLINT UNSIGNED NULL,
 provider_request_id VARCHAR(190) NULL,
 outcome_code VARCHAR(64) NULL,
 message_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 UNIQUE KEY uq_wmaa_delegation (delegation_id),
 UNIQUE KEY uq_wmaa_receipt (receipt_id),
 CONSTRAINT fk_wmaa_delegation FOREIGN KEY (delegation_id) REFERENCES westy_mail_delegations(id),
 CONSTRAINT fk_wmaa_receipt FOREIGN KEY (receipt_id) REFERENCES westy_mail_inbound_receipts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_wmr_immutable_update$$
CREATE TRIGGER trg_wmr_immutable_update BEFORE UPDATE ON westy_mail_reconciliations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail reconciliation is immutable'$$
DROP TRIGGER IF EXISTS trg_wmr_immutable_delete$$
CREATE TRIGGER trg_wmr_immutable_delete BEFORE DELETE ON westy_mail_reconciliations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail reconciliation cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmc_insert$$
CREATE TRIGGER trg_wmc_insert BEFORE INSERT ON westy_mail_conversations FOR EACH ROW BEGIN
 IF NEW.state<>'draft' OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.approval_session_version IS NOT NULL OR NEW.attempted_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail starts as an unapproved draft'; END IF;
END$$
DROP TRIGGER IF EXISTS trg_wmc_update$$
CREATE TRIGGER trg_wmc_update BEFORE UPDATE ON westy_mail_conversations FOR EACH ROW BEGIN
 IF NOT(NEW.tenant_id<=>OLD.tenant_id) OR NOT(NEW.ticket_id<=>OLD.ticket_id) OR NOT(NEW.client_id<=>OLD.client_id) OR NOT(BINARY NEW.customer_id<=>BINARY OLD.customer_id) OR NOT(NEW.contact_id<=>OLD.contact_id) OR NOT(BINARY NEW.recipient<=>BINARY OLD.recipient) OR NOT(BINARY NEW.recipient_alias_json<=>BINARY OLD.recipient_alias_json) OR NOT(BINARY NEW.sender<=>BINARY OLD.sender) OR NOT(BINARY NEW.mail_identity_sha256<=>BINARY OLD.mail_identity_sha256) OR NOT(BINARY NEW.subject<=>BINARY OLD.subject) OR NOT(BINARY NEW.body_text<=>BINARY OLD.body_text) OR NOT(BINARY NEW.message_sha256<=>BINARY OLD.message_sha256) OR NOT(BINARY NEW.context_sha256<=>BINARY OLD.context_sha256) OR NOT(BINARY NEW.authority_sha256<=>BINARY OLD.authority_sha256) OR NOT(BINARY NEW.reply_token_sha256<=>BINARY OLD.reply_token_sha256) OR NOT(BINARY NEW.request_key<=>BINARY OLD.request_key) OR NOT(BINARY NEW.message_key<=>BINARY OLD.message_key) OR NOT(NEW.replacement_of_draft_id<=>OLD.replacement_of_draft_id) OR NOT(NEW.reconciliation_id<=>OLD.reconciliation_id) OR NOT(NEW.created_by<=>OLD.created_by) OR NOT(NEW.created_at<=>OLD.created_at) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail draft identity is immutable'; END IF;
 IF (OLD.state='draft' AND NEW.state NOT IN ('approved','revoked')) OR (OLD.state='approved' AND NEW.state NOT IN ('claimed','revoked')) OR (OLD.state='claimed' AND NEW.state NOT IN ('submitted','rejected','unknown')) OR (OLD.state IN ('submitted','rejected','unknown','revoked') AND NEW.state<>OLD.state) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail state cannot be rewound'; END IF;
 IF OLD.attempted_at IS NOT NULL AND NOT(NEW.attempted_at<=>OLD.attempted_at) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail attempt cannot change'; END IF;
 IF OLD.approval_session_version IS NOT NULL AND NOT(BINARY NEW.approval_session_version<=>BINARY OLD.approval_session_version) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail approval session is immutable'; END IF;
 IF OLD.state='draft' AND NEW.state='approved' AND (NEW.approval_session_version IS NULL OR NEW.approval_session_version NOT REGEXP '^[0-9]{1,20}\\.[0-9]{1,20}$') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail approval requires a signed session version'; END IF;
 IF NOT (OLD.state='draft' AND NEW.state='approved') AND OLD.approval_session_version IS NULL AND NEW.approval_session_version IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail approval session can only be set on approval'; END IF;
END$$
DROP TRIGGER IF EXISTS trg_wmc_delete$$
CREATE TRIGGER trg_wmc_delete BEFORE DELETE ON westy_mail_conversations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail history cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmd_immutable_update$$
CREATE TRIGGER trg_wmd_immutable_update BEFORE UPDATE ON westy_mail_delegations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail delegation is immutable'$$
DROP TRIGGER IF EXISTS trg_wmd_immutable_delete$$
CREATE TRIGGER trg_wmd_immutable_delete BEFORE DELETE ON westy_mail_delegations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail delegation cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmdr_immutable_update$$
CREATE TRIGGER trg_wmdr_immutable_update BEFORE UPDATE ON westy_mail_delegation_revocations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail revocation is immutable'$$
DROP TRIGGER IF EXISTS trg_wmdr_immutable_delete$$
CREATE TRIGGER trg_wmdr_immutable_delete BEFORE DELETE ON westy_mail_delegation_revocations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail revocation cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmcr_immutable_update$$
CREATE TRIGGER trg_wmcr_immutable_update BEFORE UPDATE ON westy_mail_conversation_revocations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail conversation revocation is immutable'$$
DROP TRIGGER IF EXISTS trg_wmcr_immutable_delete$$
CREATE TRIGGER trg_wmcr_immutable_delete BEFORE DELETE ON westy_mail_conversation_revocations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail conversation revocation cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmir_immutable_update$$
CREATE TRIGGER trg_wmir_immutable_update BEFORE UPDATE ON westy_mail_inbound_receipts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail inbound receipt is immutable'$$
DROP TRIGGER IF EXISTS trg_wmir_immutable_delete$$
CREATE TRIGGER trg_wmir_immutable_delete BEFORE DELETE ON westy_mail_inbound_receipts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail inbound receipt cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmih_immutable_update$$
CREATE TRIGGER trg_wmih_immutable_update BEFORE UPDATE ON westy_mail_inbound_holds FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail inbound hold is immutable'$$
DROP TRIGGER IF EXISTS trg_wmih_immutable_delete$$
CREATE TRIGGER trg_wmih_immutable_delete BEFORE DELETE ON westy_mail_inbound_holds FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail inbound hold cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_wmaa_update$$
CREATE TRIGGER trg_wmaa_update BEFORE UPDATE ON westy_mail_auto_attempts FOR EACH ROW BEGIN
 IF NOT(NEW.delegation_id<=>OLD.delegation_id) OR NOT(NEW.receipt_id<=>OLD.receipt_id) OR NOT(BINARY NEW.message_key<=>BINARY OLD.message_key) OR NOT(NEW.attempted_at<=>OLD.attempted_at) OR (OLD.state='claimed' AND NEW.state NOT IN ('submitted','rejected','unknown')) OR (OLD.state<>'claimed' AND NEW.state<>OLD.state) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail automatic attempt cannot be rewound'; END IF;
END$$
DROP TRIGGER IF EXISTS trg_wmaa_delete$$
CREATE TRIGGER trg_wmaa_delete BEFORE DELETE ON westy_mail_auto_attempts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail automatic attempt cannot be deleted'$$

DROP PROCEDURE IF EXISTS westy_mail_revoke_ticket$$
CREATE PROCEDURE westy_mail_revoke_ticket(IN p_ticket BIGINT UNSIGNED, IN p_reason VARCHAR(64))
BEGIN
 INSERT IGNORE INTO westy_mail_conversation_revocations(conversation_id,reason)
 SELECT c.id,p_reason FROM westy_mail_conversations c WHERE c.ticket_id=p_ticket;
 INSERT IGNORE INTO westy_mail_delegation_revocations(delegation_id,reason)
 SELECT d.id,p_reason FROM westy_mail_delegations d JOIN westy_mail_conversations c ON c.id=d.conversation_id WHERE c.ticket_id=p_ticket;
 UPDATE westy_mail_conversations SET state='revoked' WHERE ticket_id=p_ticket AND state IN ('draft','approved');
END$$
DROP TRIGGER IF EXISTS trg_wm_ticket_revoke$$
CREATE TRIGGER trg_wm_ticket_revoke AFTER UPDATE ON tickets FOR EACH ROW CALL westy_mail_revoke_ticket(OLD.id,'case_changed')$$
DROP TRIGGER IF EXISTS trg_wm_message_insert_revoke$$
CREATE TRIGGER trg_wm_message_insert_revoke BEFORE INSERT ON messages FOR EACH ROW BEGIN
 IF NEW.westy_mail_receipt_id IS NOT NULL AND NOT EXISTS (
   SELECT 1 FROM westy_mail_inbound_receipts r
   JOIN westy_mail_conversations c ON c.id=r.conversation_id
   WHERE r.id=NEW.westy_mail_receipt_id AND c.ticket_id=NEW.ticket_id
     AND BINARY r.body_sha256=BINARY SHA2(NEW.body,256)
 ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail receipt must bind exact ticket and body'; END IF;
 IF NEW.kind<>'system' AND NEW.westy_mail_receipt_id IS NULL THEN CALL westy_mail_revoke_ticket(NEW.ticket_id,'human_message'); END IF;
END$$
DROP TRIGGER IF EXISTS trg_wm_message_update_revoke$$
CREATE TRIGGER trg_wm_message_update_revoke AFTER UPDATE ON messages FOR EACH ROW BEGIN
 CALL westy_mail_revoke_ticket(OLD.ticket_id,'message_changed');
 IF NEW.ticket_id<>OLD.ticket_id THEN CALL westy_mail_revoke_ticket(NEW.ticket_id,'message_changed'); END IF;
END$$
DROP TRIGGER IF EXISTS trg_wm_message_delete_revoke$$
CREATE TRIGGER trg_wm_message_delete_revoke AFTER DELETE ON messages FOR EACH ROW CALL westy_mail_revoke_ticket(OLD.ticket_id,'message_deleted')$$
DROP TRIGGER IF EXISTS trg_wm_contact_revoke$$
CREATE TRIGGER trg_wm_contact_revoke AFTER UPDATE ON contacts FOR EACH ROW BEGIN
 INSERT IGNORE INTO westy_mail_conversation_revocations(conversation_id,reason) SELECT c.id,'contact_changed' FROM westy_mail_conversations c WHERE c.contact_id=OLD.id;
 INSERT IGNORE INTO westy_mail_delegation_revocations(delegation_id,reason) SELECT d.id,'contact_changed' FROM westy_mail_delegations d JOIN westy_mail_conversations c ON c.id=d.conversation_id WHERE c.contact_id=OLD.id;
 UPDATE westy_mail_conversations SET state='revoked' WHERE contact_id=OLD.id AND state IN ('draft','approved');
END$$
DROP TRIGGER IF EXISTS trg_wm_binding_revoke$$
CREATE TRIGGER trg_wm_binding_revoke AFTER UPDATE ON suite_customer_sync_bindings FOR EACH ROW BEGIN
 INSERT IGNORE INTO westy_mail_conversation_revocations(conversation_id,reason) SELECT c.id,'customer_binding_changed' FROM westy_mail_conversations c WHERE c.tenant_id=OLD.tenant_id AND c.client_id=OLD.client_id AND BINARY c.customer_id=BINARY OLD.customer_id;
 INSERT IGNORE INTO westy_mail_delegation_revocations(delegation_id,reason) SELECT d.id,'customer_binding_changed' FROM westy_mail_delegations d JOIN westy_mail_conversations c ON c.id=d.conversation_id WHERE c.tenant_id=OLD.tenant_id AND c.client_id=OLD.client_id AND BINARY c.customer_id=BINARY OLD.customer_id;
 UPDATE westy_mail_conversations SET state='revoked' WHERE tenant_id=OLD.tenant_id AND client_id=OLD.client_id AND BINARY customer_id=BINARY OLD.customer_id AND state IN ('draft','approved');
END$$
DROP TRIGGER IF EXISTS trg_wm_poc_revoke$$
CREATE TRIGGER trg_wm_poc_revoke AFTER INSERT ON westy_client_poc FOR EACH ROW BEGIN
 INSERT IGNORE INTO westy_mail_conversation_revocations(conversation_id,reason) SELECT c.id,'poc_changed' FROM westy_mail_conversations c WHERE c.tenant_id=NEW.tenant_id AND c.client_id=NEW.client_id;
 INSERT IGNORE INTO westy_mail_delegation_revocations(delegation_id,reason) SELECT d.id,'poc_changed' FROM westy_mail_delegations d JOIN westy_mail_conversations c ON c.id=d.conversation_id WHERE c.tenant_id=NEW.tenant_id AND c.client_id=NEW.client_id;
 UPDATE westy_mail_conversations SET state='revoked' WHERE tenant_id=NEW.tenant_id AND client_id=NEW.client_id AND state IN ('draft','approved');
END$$
DROP TRIGGER IF EXISTS trg_wm_user_revoke$$
CREATE TRIGGER trg_wm_user_revoke AFTER UPDATE ON users FOR EACH ROW BEGIN
 IF NOT(NEW.role<=>OLD.role) OR NOT(NEW.is_active<=>OLD.is_active) OR NOT(NEW.tenant_id<=>OLD.tenant_id) OR NOT(NEW.suite_subject<=>OLD.suite_subject) THEN
   INSERT IGNORE INTO westy_mail_conversation_revocations(conversation_id,reason) SELECT id,'identity_changed' FROM westy_mail_conversations WHERE created_by=OLD.id OR approved_by=OLD.id;
   INSERT IGNORE INTO westy_mail_delegation_revocations(delegation_id,reason) SELECT id,'identity_changed' FROM westy_mail_delegations WHERE approved_by=OLD.id;
   UPDATE westy_mail_conversations SET state='revoked' WHERE (created_by=OLD.id OR approved_by=OLD.id) AND state IN ('draft','approved');
 END IF;
END$$
DROP TRIGGER IF EXISTS trg_wm_workflow_revoke$$
CREATE TRIGGER trg_wm_workflow_revoke AFTER UPDATE ON westy_workflows FOR EACH ROW CALL westy_mail_revoke_ticket(OLD.ticket_id,'workflow_changed')$$
DROP TRIGGER IF EXISTS trg_wm_time_insert_revoke$$
CREATE TRIGGER trg_wm_time_insert_revoke AFTER INSERT ON time_entries FOR EACH ROW CALL westy_mail_revoke_ticket(NEW.ticket_id,'time_changed')$$
DROP TRIGGER IF EXISTS trg_wm_time_update_revoke$$
CREATE TRIGGER trg_wm_time_update_revoke AFTER UPDATE ON time_entries FOR EACH ROW BEGIN
 CALL westy_mail_revoke_ticket(OLD.ticket_id,'time_changed');
 IF NEW.ticket_id<>OLD.ticket_id THEN CALL westy_mail_revoke_ticket(NEW.ticket_id,'time_changed'); END IF;
END$$
DROP TRIGGER IF EXISTS trg_wm_time_delete_revoke$$
CREATE TRIGGER trg_wm_time_delete_revoke AFTER DELETE ON time_entries FOR EACH ROW CALL westy_mail_revoke_ticket(OLD.ticket_id,'time_changed')$$
DROP FUNCTION IF EXISTS westy_mail_schema_health$$
CREATE FUNCTION westy_mail_schema_health() RETURNS TINYINT READS SQL DATA SQL SECURITY DEFINER
BEGIN
 RETURN (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name IN ('trg_wmr_immutable_update','trg_wmr_immutable_delete','trg_wmc_insert','trg_wmc_update','trg_wmc_delete','trg_wmd_immutable_update','trg_wmd_immutable_delete','trg_wmdr_immutable_update','trg_wmdr_immutable_delete','trg_wmcr_immutable_update','trg_wmcr_immutable_delete','trg_wmir_immutable_update','trg_wmir_immutable_delete','trg_wmih_immutable_update','trg_wmih_immutable_delete','trg_wmaa_update','trg_wmaa_delete','trg_wm_ticket_revoke','trg_wm_message_insert_revoke','trg_wm_message_update_revoke','trg_wm_message_delete_revoke','trg_wm_contact_revoke','trg_wm_binding_revoke','trg_wm_poc_revoke','trg_wm_user_revoke','trg_wm_workflow_revoke','trg_wm_time_insert_revoke','trg_wm_time_update_revoke','trg_wm_time_delete_revoke'))=29
 AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_mail_conversations' AND column_name IN ('authority_sha256','approval_session_version'))=2
 AND (SELECT action_statement FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='trg_wm_message_insert_revoke') LIKE '%body_sha256%'
 AND (SELECT action_statement FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='trg_wmc_update') LIKE '%approval session is immutable%'
 AND (SELECT action_statement FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='trg_wm_ticket_revoke') LIKE '%westy_mail_revoke_ticket%'
 AND (SELECT routine_definition FROM information_schema.routines WHERE routine_schema=DATABASE() AND routine_name='westy_mail_revoke_ticket' AND routine_type='PROCEDURE') LIKE '%westy_mail_conversation_revocations%';
END$$
DELIMITER ;

-- Dedicated Westy Graph poll progression.  This is not a generic mail cursor.
CREATE TABLE IF NOT EXISTS westy_mail_poll_cursors (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 mail_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 window_start_at DATETIME NOT NULL,
 window_end_at DATETIME NOT NULL,
 next_path VARCHAR(4096) CHARACTER SET ascii COLLATE ascii_bin NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wmpc_identity (tenant_id,mail_identity_sha256),
 CONSTRAINT ck_wmpc_identity CHECK (mail_identity_sha256 REGEXP '^[0-9a-f]{64}$'),
 CONSTRAINT ck_wmpc_window CHECK (window_end_at >= window_start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_mail_sent_reconciliations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 owner_kind ENUM('conversation','auto') NOT NULL,
 owner_id BIGINT UNSIGNED NOT NULL,
 message_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 graph_message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 recipient_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 subject_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wmpsr_owner (owner_kind,owner_id),
 UNIQUE KEY uq_wmpsr_graph (graph_message_sha256),
 CONSTRAINT ck_wmpsr_hashes CHECK (message_key REGEXP '^[0-9a-f]{32}$' AND graph_message_sha256 REGEXP '^[0-9a-f]{64}$' AND recipient_sha256 REGEXP '^[0-9a-f]{64}$' AND subject_sha256 REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP TRIGGER IF EXISTS trg_wmpsr_immutable_update;
CREATE TRIGGER trg_wmpsr_immutable_update BEFORE UPDATE ON westy_mail_sent_reconciliations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail reconciliation is immutable';
DROP TRIGGER IF EXISTS trg_wmpsr_immutable_delete;
CREATE TRIGGER trg_wmpsr_immutable_delete BEFORE DELETE ON westy_mail_sent_reconciliations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail reconciliation cannot be deleted';

CREATE TABLE IF NOT EXISTS westy_mail_attention_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 conversation_id BIGINT UNSIGNED NOT NULL,
 receipt_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_wmpae_once (conversation_id,receipt_id,reason),
 CONSTRAINT fk_wmpae_conversation FOREIGN KEY (conversation_id) REFERENCES westy_mail_conversations(id),
 CONSTRAINT fk_wmpae_receipt FOREIGN KEY (receipt_id) REFERENCES westy_mail_inbound_receipts(id),
 CONSTRAINT ck_wmpae_reason CHECK (reason REGEXP '^[a-z0-9_]{3,64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TRIGGER IF EXISTS trg_wmpae_immutable_update;
CREATE TRIGGER trg_wmpae_immutable_update BEFORE UPDATE ON westy_mail_attention_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail attention is immutable';
DROP TRIGGER IF EXISTS trg_wmpae_immutable_delete;
CREATE TRIGGER trg_wmpae_immutable_delete BEFORE DELETE ON westy_mail_attention_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Westy mail attention cannot be deleted';

DROP FUNCTION IF EXISTS westy_mail_poll_schema_health;
CREATE FUNCTION westy_mail_poll_schema_health() RETURNS TINYINT READS SQL DATA SQL SECURITY DEFINER
RETURN (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()
 AND trigger_name IN ('trg_wmpsr_immutable_update','trg_wmpsr_immutable_delete','trg_wmpae_immutable_update','trg_wmpae_immutable_delete')
 AND action_statement LIKE '%SIGNAL SQLSTATE%')=4;

-- Central issue history (migration 029)
-- Dedicated Central history. No tickets, notifications, time or billing writes.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS central_issue_accounts (
  account_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  customer_binding_id BIGINT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  provider_tenant_id BIGINT UNSIGNED NOT NULL,
  owner_sub VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  id_tenant_id VARCHAR(19) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  binding_version INT UNSIGNED NOT NULL DEFAULT 1,
  enabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_central_issue_account_scope (tenant_id, account_ref),
  UNIQUE KEY uq_central_issue_owner (tenant_id, owner_sub, id_tenant_id),
  UNIQUE KEY uq_central_issue_customer (tenant_id, customer_id),
  CONSTRAINT fk_central_issue_registry FOREIGN KEY (tenant_id, customer_binding_id)
    REFERENCES suite_customer_sync_bindings (tenant_id, id),
  CONSTRAINT ck_central_issue_account_enabled CHECK (enabled IN (0,1)),
  CONSTRAINT ck_central_issue_binding_version CHECK (binding_version >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS central_issues (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  account_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issue_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  title VARCHAR(140) NOT NULL,
  state ENUM('open','unresolved','resolved','cancelled') NOT NULL DEFAULT 'open',
  resolution_source ENUM('none','customer_reported') NOT NULL DEFAULT 'none',
  version INT UNSIGNED NOT NULL DEFAULT 1,
  erased TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_central_issue_ref (issue_ref),
  UNIQUE KEY uq_central_issue_scope (tenant_id, account_ref, issue_ref),
  KEY ix_central_issue_list (tenant_id, account_ref, erased, id),
  CONSTRAINT fk_central_issue_account FOREIGN KEY (tenant_id, account_ref)
    REFERENCES central_issue_accounts (tenant_id, account_ref),
  CONSTRAINT ck_central_issue_version CHECK (version >= 1),
  CONSTRAINT ck_central_issue_erased CHECK (erased IN (0,1)),
  CONSTRAINT ck_central_issue_title CHECK ((erased=1 AND title='') OR (erased=0 AND CHAR_LENGTH(title) BETWEEN 1 AND 140)),
  CONSTRAINT ck_central_issue_resolution CHECK ((state='resolved' AND resolution_source='customer_reported') OR (state<>'resolved' AND resolution_source='none'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS central_issue_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  account_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issue_ref CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  version INT UNSIGNED NOT NULL,
  actor ENUM('customer','assistant') NOT NULL,
  kind ENUM('opened','message','state','erased') NOT NULL,
  body TEXT NULL,
  state_after ENUM('open','unresolved','resolved','cancelled') NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_central_operation (tenant_id, account_ref, operation_key),
  UNIQUE KEY uq_central_event_version (tenant_id, account_ref, issue_ref, version),
  KEY ix_central_event_time (tenant_id, account_ref, created_at),
  CONSTRAINT fk_central_event_issue FOREIGN KEY (tenant_id, account_ref, issue_ref)
    REFERENCES central_issues (tenant_id, account_ref, issue_ref),
  CONSTRAINT ck_central_event_version CHECK (version >= 1),
  CONSTRAINT ck_central_event_body CHECK (body IS NULL OR (CHAR_LENGTH(body) BETWEEN 1 AND 4000 AND OCTET_LENGTH(body)<=8000)),
  CONSTRAINT ck_central_event_actor CHECK (actor='customer' OR kind='message')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- DML-only callers must stop before any existing guard is removed.
DROP TRIGGER IF EXISTS trg_ci_privilege_preflight;
CREATE TRIGGER trg_ci_privilege_preflight BEFORE INSERT ON central_issue_events
FOR EACH ROW SET @central_issue_privilege_preflight=1;
DROP TRIGGER trg_ci_privilege_preflight;

DROP FUNCTION IF EXISTS central_issue_schema_health;
DROP TRIGGER IF EXISTS trg_ci_account_insert;
DROP TRIGGER IF EXISTS trg_ci_account_update;
DROP TRIGGER IF EXISTS trg_ci_account_delete;
DROP TRIGGER IF EXISTS trg_ci_issue_insert;
DROP TRIGGER IF EXISTS trg_ci_issue_update;
DROP TRIGGER IF EXISTS trg_ci_issue_delete;
DROP TRIGGER IF EXISTS trg_ci_event_insert;
DROP TRIGGER IF EXISTS trg_ci_event_update;
DROP TRIGGER IF EXISTS trg_ci_event_delete;
DELIMITER $$
CREATE TRIGGER trg_ci_account_insert BEFORE INSERT ON central_issue_accounts FOR EACH ROW
BEGIN
  IF NEW.binding_version<>1 OR NEW.enabled<>0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central accounts must begin disabled at version 1';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM suite_customer_sync_bindings b WHERE b.tenant_id=NEW.tenant_id
      AND b.id=NEW.customer_binding_id AND BINARY b.customer_id=BINARY NEW.customer_id AND b.status='active') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central customer registry binding is not active';
  END IF;
END$$
CREATE TRIGGER trg_ci_account_update BEFORE UPDATE ON central_issue_accounts FOR EACH ROW
BEGIN
  IF NOT (NEW.account_ref<=>OLD.account_ref AND NEW.tenant_id<=>OLD.tenant_id
      AND NEW.customer_binding_id<=>OLD.customer_binding_id AND NEW.customer_id<=>OLD.customer_id
      AND NEW.provider_tenant_id<=>OLD.provider_tenant_id AND NEW.owner_sub<=>OLD.owner_sub
      AND NEW.id_tenant_id<=>OLD.id_tenant_id AND NEW.created_at<=>OLD.created_at)
      OR NEW.binding_version<OLD.binding_version OR NEW.binding_version>OLD.binding_version+1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central ownership is immutable and versions cannot regress';
  END IF;
END$$
CREATE TRIGGER trg_ci_account_delete BEFORE DELETE ON central_issue_accounts FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain Central account audit bindings'$$
CREATE TRIGGER trg_ci_issue_insert BEFORE INSERT ON central_issues FOR EACH ROW
BEGIN
  IF NEW.version<>1 OR NEW.state<>'open' OR NEW.resolution_source<>'none' OR NEW.erased<>0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central issues must begin open at version 1';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP(); SET NEW.updated_at=NEW.created_at;
END$$
CREATE TRIGGER trg_ci_issue_update BEFORE UPDATE ON central_issues FOR EACH ROW
BEGIN
  IF NOT (NEW.id<=>OLD.id AND NEW.tenant_id<=>OLD.tenant_id AND NEW.account_ref<=>OLD.account_ref
      AND NEW.issue_ref<=>OLD.issue_ref AND NEW.created_at<=>OLD.created_at)
      OR OLD.erased=1 OR NEW.version<>OLD.version+1
      OR (NEW.erased=0 AND NOT (NEW.title<=>OLD.title)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central issue identity and progression are protected';
  END IF;
  SET NEW.updated_at=UTC_TIMESTAMP();
END$$
CREATE TRIGGER trg_ci_issue_delete BEFORE DELETE ON central_issues FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Erase content while retaining the Central tombstone'$$
CREATE TRIGGER trg_ci_event_insert BEFORE INSERT ON central_issue_events FOR EACH ROW
BEGIN
  IF NOT EXISTS (SELECT 1 FROM central_issues i WHERE i.tenant_id=NEW.tenant_id
      AND i.account_ref=NEW.account_ref AND i.issue_ref=NEW.issue_ref
      AND i.version=NEW.version AND i.state=NEW.state_after
      AND ((i.erased=0 AND NEW.kind<>'erased' AND NEW.body IS NOT NULL)
        OR (i.erased=1 AND NEW.kind='erased' AND NEW.body IS NULL AND NEW.actor='customer'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central event must match the current issue version';
  END IF;
  SET NEW.created_at=UTC_TIMESTAMP();
END$$
CREATE TRIGGER trg_ci_event_update BEFORE UPDATE ON central_issue_events FOR EACH ROW
BEGIN
  IF NOT (NEW.id<=>OLD.id AND NEW.tenant_id<=>OLD.tenant_id AND NEW.account_ref<=>OLD.account_ref
      AND NEW.issue_ref<=>OLD.issue_ref AND NEW.operation_key<=>OLD.operation_key
      AND NEW.request_digest<=>OLD.request_digest AND NEW.version<=>OLD.version
      AND NEW.actor<=>OLD.actor AND NEW.kind<=>OLD.kind AND NEW.state_after<=>OLD.state_after
      AND NEW.created_at<=>OLD.created_at) OR NEW.body IS NOT NULL
      OR NOT EXISTS (SELECT 1 FROM central_issues i WHERE i.tenant_id=OLD.tenant_id
        AND i.account_ref=OLD.account_ref AND i.issue_ref=OLD.issue_ref AND i.erased=1) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Central events are immutable except for owner erasure';
  END IF;
END$$
CREATE TRIGGER trg_ci_event_delete BEFORE DELETE ON central_issue_events FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain content-free Central event receipts'$$
CREATE FUNCTION central_issue_schema_health() RETURNS TINYINT READS SQL DATA SQL SECURITY DEFINER
BEGIN
  RETURN (SELECT COUNT(*)=9 FROM information_schema.triggers WHERE trigger_schema=DATABASE()
    AND trigger_name IN ('trg_ci_account_insert','trg_ci_account_update','trg_ci_account_delete',
      'trg_ci_issue_insert','trg_ci_issue_update','trg_ci_issue_delete',
      'trg_ci_event_insert','trg_ci_event_update','trg_ci_event_delete'))
    AND (SELECT COUNT(*)=9 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND constraint_type='CHECK' AND enforced='YES' AND constraint_name IN (
        'ck_central_issue_account_enabled','ck_central_issue_binding_version','ck_central_issue_version',
        'ck_central_issue_erased','ck_central_issue_title','ck_central_issue_resolution',
        'ck_central_event_version','ck_central_event_body','ck_central_event_actor'))
    AND (SELECT COUNT(*)=3 FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE()
      AND constraint_name IN ('fk_central_issue_registry','fk_central_issue_account','fk_central_event_issue'));
END$$
DELIMITER ;

SET NAMES utf8mb4;
SET time_zone = '+00:00';
-- Explicit provider ownership; root coordinator renews a bounded eligibility lease.
CREATE TABLE IF NOT EXISTS suite_managed_providers (
  tenant_id INT UNSIGNED NOT NULL,
  issuer_tenant_id INT UNSIGNED NOT NULL,
  provider_slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  owner_user_id INT UNSIGNED NOT NULL,
  owner_subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  lease_until DATETIME NOT NULL,
  PRIMARY KEY (tenant_id),
  UNIQUE KEY uq_suite_managed_provider_issuer (issuer_tenant_id),
  UNIQUE KEY uq_suite_managed_provider_slug (provider_slug),
  CONSTRAINT fk_suite_managed_provider_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_suite_managed_provider_owner FOREIGN KEY (owner_user_id) REFERENCES users(id),
  CONSTRAINT ck_suite_managed_provider_external CHECK (
    provider_slug REGEXP '^[a-z0-9][a-z0-9-]{1,62}$'
    AND provider_slug NOT IN ('8west','internal') AND issuer_tenant_id > 0
    AND owner_subject REGEXP '^t[1-9][0-9]*u[1-9][0-9]*$'
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
DELIMITER $$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_immutable
BEFORE UPDATE ON suite_managed_providers FOR EACH ROW
BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.issuer_tenant_id <=> OLD.issuer_tenant_id)
    OR NOT (NEW.provider_slug <=> OLD.provider_slug) OR NOT (NEW.owner_user_id <=> OLD.owner_user_id)
    OR NOT (NEW.owner_subject <=> OLD.owner_subject) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'provider ownership is immutable';
  END IF;
END$$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_no_delete
BEFORE DELETE ON suite_managed_providers FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'provider ownership cannot be deleted'$$
DELIMITER ;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_insert_guard
BEFORE INSERT ON suite_managed_providers FOR EACH ROW
BEGIN
  IF NEW.lease_until>UTC_TIMESTAMP()+INTERVAL 300 SECOND OR NOT EXISTS (
    SELECT 1 FROM tenants t JOIN users u ON u.tenant_id=t.id
     WHERE t.id=NEW.tenant_id AND BINARY t.slug=BINARY NEW.provider_slug
       AND u.id=NEW.owner_user_id AND u.is_active=1 AND u.role IN ('owner','admin')
       AND BINARY u.suite_subject=BINARY NEW.owner_subject
  ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='provider ownership or lease invalid'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS suite_managed_provider_lease_guard
BEFORE UPDATE ON suite_managed_providers FOR EACH ROW
BEGIN
  IF NEW.lease_until>UTC_TIMESTAMP()+INTERVAL 300 SECOND THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='provider lease exceeds authorization window';
  END IF;
END$$
DELIMITER ;

-- Customer-private Westy storage (031).
-- Additive, migration FIRST under the Safeharbor-only write freeze.
-- Enable no feature and create no customer/provider record.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS portal_westy_accounts (
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 binding_id INT UNSIGNED NOT NULL,
 conversation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL,
 PRIMARY KEY(scope_key),
 UNIQUE KEY uq_portal_westy_account_scope(tenant_id,client_id,scope_key),
 CONSTRAINT fk_portal_westy_account_binding FOREIGN KEY(tenant_id,client_id,binding_id)
 REFERENCES customer_portal_bindings(tenant_id,client_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS portal_westy_turns (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 conversation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state ENUM('pending','complete','unavailable') NOT NULL,
 input_text TEXT NULL,
 reply_json JSON NULL,
 reason_code VARCHAR(40) CHARACTER SET ascii NOT NULL DEFAULT '',
 model_name VARCHAR(64) CHARACTER SET ascii NOT NULL,
 reserve_microusd BIGINT UNSIGNED NOT NULL,
 charged_microusd BIGINT UNSIGNED NOT NULL,
 input_tokens INT UNSIGNED NULL,
 output_tokens INT UNSIGNED NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 finished_at DATETIME NULL,
 PRIMARY KEY(id),
 UNIQUE KEY uq_portal_westy_turn_operation(scope_key,operation_key),
 KEY ix_portal_westy_turn_history(scope_key,conversation_key,id),
 KEY ix_portal_westy_turn_business(tenant_id,client_id,created_at),
 KEY ix_portal_westy_turn_expiry(expires_at),
 CONSTRAINT fk_portal_westy_turn_account FOREIGN KEY(tenant_id,client_id,scope_key)
 REFERENCES portal_westy_accounts(tenant_id,client_id,scope_key),
 CONSTRAINT ck_portal_westy_turn_charge CHECK(charged_microusd <= reserve_microusd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS portal_westy_budgets (
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 month_key CHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 charged_microusd BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(tenant_id,client_id,month_key),
 CONSTRAINT fk_portal_westy_budget_client FOREIGN KEY(tenant_id,client_id) REFERENCES clients(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS portal_westy_drafts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 draft_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 conversation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 state ENUM('draft','sent','expired') NOT NULL DEFAULT 'draft',
 subject VARCHAR(190) NULL,
 body TEXT NULL,
 priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
 ticket_id INT UNSIGNED NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 sent_at DATETIME NULL,
 PRIMARY KEY(draft_key),
 UNIQUE KEY uq_portal_westy_draft_id(id),
 KEY ix_portal_westy_draft_history(scope_key,conversation_key,created_at),
 CONSTRAINT fk_portal_westy_draft_account FOREIGN KEY(tenant_id,client_id,scope_key)
 REFERENCES portal_westy_accounts(tenant_id,client_id,scope_key),
 CONSTRAINT fk_portal_westy_draft_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id),
 CONSTRAINT ck_portal_westy_draft_receipt CHECK(
  (state='sent' AND ticket_id IS NOT NULL AND sent_at IS NOT NULL AND subject IS NULL AND body IS NULL)
  OR (state='draft' AND ticket_id IS NULL AND sent_at IS NULL AND subject IS NOT NULL AND body IS NOT NULL)
  OR (state='expired' AND ticket_id IS NULL AND sent_at IS NULL AND subject IS NULL AND body IS NULL)
 )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;



-- BEGIN EXACT SHAPE GUARD
-- Refuse incompatible existing tables or changed guards; never overwrite them.
SET @portal_westy_shape_ok =
 (SELECT COUNT(*)=6 AND SUM(column_name='scope_key' AND column_type='char(64)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='tenant_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='client_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='binding_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='conversation_key' AND column_type='char(32)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='created_at' AND column_type='datetime' AND is_nullable='NO')=1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='portal_westy_accounts')
 AND (SELECT COUNT(*)=1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='portal_westy_accounts' AND engine='InnoDB' AND table_collation='utf8mb4_bin')
 AND (SELECT COUNT(*)=3 AND SUM(column_name='tenant_id' AND referenced_column_name='tenant_id' AND ordinal_position=1)=1 AND SUM(column_name='client_id' AND referenced_column_name='client_id' AND ordinal_position=2)=1 AND SUM(column_name='binding_id' AND referenced_column_name='id' AND ordinal_position=3)=1 FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='portal_westy_accounts' AND constraint_name='fk_portal_westy_account_binding' AND referenced_table_name='customer_portal_bindings')
 AND (SELECT COUNT(*)=18 AND SUM(column_name='id' AND column_type='bigint unsigned' AND is_nullable='NO' AND extra='auto_increment')=1 AND SUM(column_name='tenant_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='client_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='scope_key' AND column_type='char(64)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='conversation_key' AND column_type='char(32)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='operation_key' AND column_type='char(32)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='state' AND column_type='enum(''pending'',''complete'',''unavailable'')' AND is_nullable='NO')=1 AND SUM(column_name='input_text' AND column_type='text' AND is_nullable='YES')=1 AND SUM(column_name='reply_json' AND column_type='json' AND is_nullable='YES')=1 AND SUM(column_name='reason_code' AND column_type='varchar(40)' AND is_nullable='NO')=1 AND SUM(column_name='model_name' AND column_type='varchar(64)' AND is_nullable='NO')=1 AND SUM(column_name='reserve_microusd' AND column_type='bigint unsigned' AND is_nullable='NO')=1 AND SUM(column_name='charged_microusd' AND column_type='bigint unsigned' AND is_nullable='NO')=1 AND SUM(column_name='input_tokens' AND column_type='int unsigned' AND is_nullable='YES')=1 AND SUM(column_name='output_tokens' AND column_type='int unsigned' AND is_nullable='YES')=1 AND SUM(column_name='created_at' AND column_type='datetime' AND is_nullable='NO')=1 AND SUM(column_name='expires_at' AND column_type='datetime' AND is_nullable='NO')=1 AND SUM(column_name='finished_at' AND column_type='datetime' AND is_nullable='YES')=1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='portal_westy_turns')
 AND (SELECT COUNT(*)=1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='portal_westy_turns' AND engine='InnoDB' AND table_collation='utf8mb4_bin')
 AND (SELECT COUNT(*)=3 AND SUM(column_name='tenant_id' AND referenced_column_name='tenant_id' AND ordinal_position=1)=1 AND SUM(column_name='client_id' AND referenced_column_name='client_id' AND ordinal_position=2)=1 AND SUM(column_name='scope_key' AND referenced_column_name='scope_key' AND ordinal_position=3)=1 FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='portal_westy_turns' AND constraint_name='fk_portal_westy_turn_account' AND referenced_table_name='portal_westy_accounts')
 AND (SELECT COUNT(*)=4 AND SUM(column_name='tenant_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='client_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='month_key' AND column_type='char(7)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='charged_microusd' AND column_type='bigint unsigned' AND is_nullable='NO')=1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='portal_westy_budgets')
 AND (SELECT COUNT(*)=1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='portal_westy_budgets' AND engine='InnoDB' AND table_collation='utf8mb4_bin')
 AND (SELECT COUNT(*)=2 AND SUM(column_name='tenant_id' AND referenced_column_name='tenant_id' AND ordinal_position=1)=1 AND SUM(column_name='client_id' AND referenced_column_name='id' AND ordinal_position=2)=1 FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='portal_westy_budgets' AND constraint_name='fk_portal_westy_budget_client' AND referenced_table_name='clients')
 AND (SELECT COUNT(*)=15 AND SUM(column_name='id' AND column_type='bigint unsigned' AND is_nullable='NO' AND extra='auto_increment')=1 AND SUM(column_name='draft_key' AND column_type='char(32)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='tenant_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='client_id' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='scope_key' AND column_type='char(64)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='conversation_key' AND column_type='char(32)' AND is_nullable='NO' AND collation_name='ascii_bin')=1 AND SUM(column_name='revision' AND column_type='int unsigned' AND is_nullable='NO')=1 AND SUM(column_name='state' AND column_type='enum(''draft'',''sent'',''expired'')' AND is_nullable='NO')=1 AND SUM(column_name='subject' AND column_type='varchar(190)' AND is_nullable='YES')=1 AND SUM(column_name='body' AND column_type='text' AND is_nullable='YES')=1 AND SUM(column_name='priority' AND column_type='enum(''low'',''normal'',''high'',''urgent'')' AND is_nullable='NO')=1 AND SUM(column_name='ticket_id' AND column_type='int unsigned' AND is_nullable='YES')=1 AND SUM(column_name='created_at' AND column_type='datetime' AND is_nullable='NO')=1 AND SUM(column_name='expires_at' AND column_type='datetime' AND is_nullable='NO')=1 AND SUM(column_name='sent_at' AND column_type='datetime' AND is_nullable='YES')=1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='portal_westy_drafts')
 AND (SELECT COUNT(*)=1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='portal_westy_drafts' AND engine='InnoDB' AND table_collation='utf8mb4_bin')
 AND (SELECT COUNT(*)=3 AND SUM(column_name='tenant_id' AND referenced_column_name='tenant_id' AND ordinal_position=1)=1 AND SUM(column_name='client_id' AND referenced_column_name='client_id' AND ordinal_position=2)=1 AND SUM(column_name='scope_key' AND referenced_column_name='scope_key' AND ordinal_position=3)=1 FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='portal_westy_drafts' AND constraint_name='fk_portal_westy_draft_account' AND referenced_table_name='portal_westy_accounts')
 AND (SELECT COUNT(*)=1 AND SUM(column_name='ticket_id' AND referenced_column_name='id' AND ordinal_position=1)=1 FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name='portal_westy_drafts' AND constraint_name='fk_portal_westy_draft_ticket' AND referenced_table_name='tickets')
 AND (SELECT COUNT(*)=1 AND SUM(non_unique)=0 AND SUM(sub_part IS NOT NULL)=0 AND SUM(column_name='scope_key' AND seq_in_index=1)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_accounts' AND index_name='PRIMARY')
 AND (SELECT COUNT(*)=3 AND SUM(non_unique)=0 AND SUM(sub_part IS NOT NULL)=0 AND SUM(column_name='tenant_id' AND seq_in_index=1)=1 AND SUM(column_name='client_id' AND seq_in_index=2)=1 AND SUM(column_name='scope_key' AND seq_in_index=3)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_accounts' AND index_name='uq_portal_westy_account_scope')
 AND (SELECT COUNT(*)=1 AND SUM(non_unique)=0 AND SUM(sub_part IS NOT NULL)=0 AND SUM(column_name='id' AND seq_in_index=1)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_turns' AND index_name='PRIMARY')
 AND (SELECT COUNT(*)=2 AND SUM(non_unique)=0 AND SUM(sub_part IS NOT NULL)=0 AND SUM(column_name='scope_key' AND seq_in_index=1)=1 AND SUM(column_name='operation_key' AND seq_in_index=2)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_turns' AND index_name='uq_portal_westy_turn_operation')
 AND (SELECT COUNT(*)=3 AND SUM(non_unique)=0 AND SUM(sub_part IS NOT NULL)=0 AND SUM(column_name='tenant_id' AND seq_in_index=1)=1 AND SUM(column_name='client_id' AND seq_in_index=2)=1 AND SUM(column_name='month_key' AND seq_in_index=3)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_budgets' AND index_name='PRIMARY')
 AND (SELECT COUNT(*)=1 AND SUM(non_unique)=0 AND SUM(sub_part IS NOT NULL)=0 AND SUM(column_name='draft_key' AND seq_in_index=1)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_drafts' AND index_name='PRIMARY')
 AND (SELECT COUNT(*)=1 AND SUM(non_unique)=0 AND SUM(column_name='id' AND seq_in_index=1)=1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='portal_westy_drafts' AND index_name='uq_portal_westy_draft_id')
 AND (SELECT COUNT(*)=1 FROM information_schema.table_constraints t JOIN information_schema.check_constraints c ON c.constraint_schema=t.constraint_schema AND c.constraint_name=t.constraint_name WHERE t.table_schema=DATABASE() AND t.table_name='portal_westy_turns' AND t.constraint_name='ck_portal_westy_turn_charge' AND t.enforced='YES' AND SHA2(c.check_clause,256)='7ac589fc228a24628b57f221599873bd37fd70d9e41a3f681fc38fc99263159a')
 AND (SELECT COUNT(*)=1 FROM information_schema.table_constraints t JOIN information_schema.check_constraints c ON c.constraint_schema=t.constraint_schema AND c.constraint_name=t.constraint_name WHERE t.table_schema=DATABASE() AND t.table_name='portal_westy_drafts' AND t.constraint_name='ck_portal_westy_draft_receipt' AND t.enforced='YES' AND SHA2(c.check_clause,256)='b1dbe6bb8b336938039f99fcd8216ea7e1d05b1d98d23b0c85618b3658fd695f')
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(event_object_table='portal_westy_drafts' AND action_timing='BEFORE' AND event_manipulation='INSERT' AND SHA2(REGEXP_REPLACE(action_statement,'[[:space:]]',''),256)='1b7e39583ef49efa454c2d3eed733a41cc8ada5562bd6cb6d7d98840e24e9c0b')=1) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='portal_westy_draft_insert')
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(event_object_table='portal_westy_accounts' AND action_timing='BEFORE' AND event_manipulation='UPDATE' AND SHA2(REGEXP_REPLACE(action_statement,'[[:space:]]',''),256)='a889367bf2ab6ad786b8a167dbc6c104f8dacf3c05c6d9b1c3f961e6a0c9af00')=1) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='portal_westy_account_immutable')
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(event_object_table='portal_westy_drafts' AND action_timing='BEFORE' AND event_manipulation='UPDATE' AND SHA2(REGEXP_REPLACE(action_statement,'[[:space:]]',''),256)='c56d7e995136b6c683e39ace0179289104d9202f4376d1e750d3a84650a7d63e')=1) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='portal_westy_draft_guard')
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(event_object_table='portal_westy_drafts' AND action_timing='BEFORE' AND event_manipulation='DELETE' AND SHA2(REGEXP_REPLACE(action_statement,'[[:space:]]',''),256)='3217e578643b704205543822f34e0744a4c9113f8e3a09fffd82667264976353')=1) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='portal_westy_receipt_no_delete');
SET @portal_westy_guard_sql=IF(COALESCE(@portal_westy_shape_ok,0)=1,'DO 0','SELECT * FROM PORTAL_WESTY_SCHEMA_MISMATCH_STOP');
PREPARE portal_westy_guard FROM @portal_westy_guard_sql;
EXECUTE portal_westy_guard;
-- END EXACT SHAPE GUARD
DEALLOCATE PREPARE portal_westy_guard;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS portal_westy_draft_insert BEFORE INSERT ON portal_westy_drafts FOR EACH ROW
BEGIN
 IF NEW.state<>'draft' OR NEW.revision<>1 OR NEW.ticket_id IS NOT NULL OR NEW.sent_at IS NOT NULL THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Portal drafts must start unsent'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS portal_westy_account_immutable BEFORE UPDATE ON portal_westy_accounts FOR EACH ROW
BEGIN
 IF NOT(NEW.scope_key <=> OLD.scope_key) OR NOT(NEW.tenant_id <=> OLD.tenant_id)
 OR NOT(NEW.client_id <=> OLD.client_id) OR NOT(NEW.binding_id <=> OLD.binding_id)
 OR NOT(NEW.created_at <=> OLD.created_at) THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Portal conversation ownership is immutable'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS portal_westy_draft_guard BEFORE UPDATE ON portal_westy_drafts FOR EACH ROW
BEGIN
 IF OLD.state='sent' OR OLD.state='expired'
 OR NOT(NEW.id <=> OLD.id) OR NOT(NEW.draft_key <=> OLD.draft_key) OR NOT(NEW.scope_key <=> OLD.scope_key)
 OR NOT(NEW.tenant_id <=> OLD.tenant_id) OR NOT(NEW.client_id <=> OLD.client_id)
 OR NOT(NEW.conversation_key <=> OLD.conversation_key) OR NOT(NEW.created_at <=> OLD.created_at)
 OR NOT(NEW.expires_at <=> OLD.expires_at) THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Portal draft ownership and receipt are immutable'; END IF;
 IF NEW.state='sent' AND NOT EXISTS(SELECT 1 FROM tickets WHERE id=NEW.ticket_id
 AND tenant_id=NEW.tenant_id AND client_id=NEW.client_id AND channel='portal') THEN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Portal receipt ticket scope mismatch'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS portal_westy_receipt_no_delete BEFORE DELETE ON portal_westy_drafts FOR EACH ROW
BEGIN
 IF OLD.state='sent' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Portal ticket receipts cannot be deleted'; END IF;
END$$
DELIMITER ;

-- BEGIN DESKTOP SESSION AUTHORITY 20261004
-- Additive desktop handoff and private continuation authority.
CREATE TABLE portal_desktop_handoffs (
 handoff_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 pairing_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 browser_session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state VARCHAR(16) NOT NULL,
 identity_json JSON NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 UNIQUE KEY desktop_handoff_pair(pairing_id),
 KEY desktop_handoff_expiry(expires_at),
 CONSTRAINT desktop_handoff_state CHECK(state IN ('pending','approved','consumed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE portal_desktop_bindings (
 session_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 subject VARCHAR(64) NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 conversation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 origin_channel VARCHAR(16) NULL,
 origin_session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 task_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 expires_at DATETIME NOT NULL,
 KEY desktop_private_binding(tenant_id,client_id,scope_key,conversation_id),
 KEY desktop_binding_expiry(expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- END DESKTOP SESSION AUTHORITY 20261004

CREATE TABLE portal_desktop_remembered (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 seat_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 binding_id INT UNSIGNED NOT NULL,
 subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 authority_json JSON NULL,
 device_name VARCHAR(200) NOT NULL DEFAULT '',
 state VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
 end_reason VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 use_count INT UNSIGNED NOT NULL DEFAULT 0,
 attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 attempt_window_at DATETIME NULL,
 last_pairing_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 last_used_at DATETIME NULL,
 ended_at DATETIME NULL,
 UNIQUE KEY desktop_remembered_token (token_hash),
 KEY desktop_remembered_seat (seat_hash, state),
 KEY desktop_remembered_person (tenant_id, client_id, subject, state),
 KEY desktop_remembered_expiry (state, expires_at),
 KEY desktop_remembered_ended (ended_at),
 CONSTRAINT desktop_remembered_state CHECK (state IN ('active','ended')),
 CONSTRAINT desktop_remembered_live CHECK ((state = 'active') = (token_hash IS NOT NULL AND authority_json IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- BEGIN TENANT AI RECEIPTS 20261004
-- BEGIN EXACT TENANT AI GUARD
-- Refuse drift, unrecognised partial order, or populated incomplete guards before DDL.
SET @tai_previous_group_concat=@@SESSION.group_concat_max_len;
SET SESSION group_concat_max_len=1048576;
SET @tai_shape_ok=
 (NOT EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts') OR ((SELECT COUNT(*)=19 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION) ORDER BY ORDINAL_POSITION SEPARATOR '|'),''),256)='0386e88ed4a5f643446664f232bb3e96fbbcf69801088f3b80b6dd307ced74e6' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts') AND (SELECT COUNT(*)=4 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,NULLABLE,INDEX_TYPE,EXPRESSION,IS_VISIBLE) ORDER BY INDEX_NAME,SEQ_IN_INDEX SEPARATOR '|'),''),256)='1efe1f5fcd41c2c1960cd1db8ddcfa3a21c60492b7d3717b333bd6eec96c02bb' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts') AND (SELECT COUNT(*)=1 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,POSITION_IN_UNIQUE_CONSTRAINT,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME) ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION SEPARATOR '|'),''),256)='5436deb051ebdb956d3eee1a2192a4b4070355c4a72750aae3de1821b89e121f' FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts' AND REFERENCED_TABLE_NAME IS NOT NULL) AND (SELECT COUNT(*)=1 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,UNIQUE_CONSTRAINT_NAME,MATCH_OPTION,UPDATE_RULE,DELETE_RULE,REFERENCED_TABLE_NAME) ORDER BY CONSTRAINT_NAME SEPARATOR '|'),''),256)='e58b2426a924cf62957a7db63244d75fe9be7e39051471f32911d018ee82f680' FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts') AND (SELECT COUNT(*)=1 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(ENGINE,TABLE_COLLATION,ROW_FORMAT,CREATE_OPTIONS) ORDER BY TABLE_NAME SEPARATOR '|'),''),256)='6072f8f4c21c155d166cdf9998bcfa298a32aa02a1426ed3178280659b5fa701' FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts') AND (SELECT COUNT(*)=1 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(t.CONSTRAINT_NAME,t.ENFORCED,c.CHECK_CLAUSE) ORDER BY t.CONSTRAINT_NAME SEPARATOR '|'),''),256)='5bf141ac7cd1dc9b64ce6dc1b1c0b5e2fa2957891c827f0515260910208a2974' FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='portal_westy_ai_attempts' AND t.CONSTRAINT_TYPE='CHECK')))
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(EVENT_OBJECT_TABLE='portal_westy_ai_attempts' AND EVENT_MANIPULATION='DELETE' AND ACTION_TIMING='BEFORE' AND SHA2(ACTION_STATEMENT,256)='c6335162a84b7d1e5f5d2931615fa4712a9262aba1e50f95d7ae6460fc9439a6')=1) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='portal_ai_attempt_expiry')
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(EVENT_OBJECT_TABLE='portal_westy_ai_attempts' AND EVENT_MANIPULATION='UPDATE' AND ACTION_TIMING='BEFORE' AND SHA2(ACTION_STATEMENT,256)='7b8614d44c7250368bb680ad1fe54fb0547a82a237603a25d67f9c9d0c1766e5')=1) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='portal_ai_attempt_immutable')
 AND (SELECT COUNT(*)=0 OR (COUNT(*)=1 AND SUM(EVENT_OBJECT_TABLE='portal_westy_ai_attempts' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND SHA2(ACTION_STATEMENT,256)='40051c617ccf9801183e3ea845256bdb3c8c89c703574f0ebf5e50005eb7941d')=1) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='portal_ai_attempt_scope')
 AND NOT EXISTS(SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='portal_westy_ai_attempts' AND TRIGGER_NAME NOT IN ('portal_ai_attempt_expiry','portal_ai_attempt_immutable','portal_ai_attempt_scope'));
SET @tai_schema_mask=IF(EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts'),1,0) + IF(EXISTS(SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='portal_ai_attempt_expiry'),2,0) + IF(EXISTS(SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='portal_ai_attempt_immutable'),4,0) + IF(EXISTS(SELECT 1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='portal_ai_attempt_scope'),8,0);
SET @tai_guard_sql=IF(COALESCE(@tai_shape_ok,0)=1 AND @tai_schema_mask IN (0,1,9,13,15),'DO 0','SELECT * FROM TENANT_AI_SCHEMA_MISMATCH_STOP');
PREPARE tai_guard FROM @tai_guard_sql;
EXECUTE tai_guard;
DEALLOCATE PREPARE tai_guard;
SET @tai_existing_rows=0;
SET @tai_guard_sql=IF(EXISTS(SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_ai_attempts'),'SELECT @tai_existing_rows+COUNT(*) INTO @tai_existing_rows FROM portal_westy_ai_attempts','DO 0');
PREPARE tai_guard FROM @tai_guard_sql;
EXECUTE tai_guard;
DEALLOCATE PREPARE tai_guard;
SET @tai_guard_sql=IF(@tai_schema_mask=15 OR @tai_existing_rows=0,'DO 0','SELECT * FROM TENANT_AI_POPULATED_PARTIAL_STOP');
PREPARE tai_guard FROM @tai_guard_sql;
EXECUTE tai_guard;
DEALLOCATE PREPARE tai_guard;
SET SESSION group_concat_max_len=@tai_previous_group_concat;
-- END EXACT TENANT AI GUARD
-- Additive tenant AI receipts. No credentials, prompts, reasoning or screenshots.
CREATE TABLE IF NOT EXISTS portal_westy_ai_attempts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 turn_id BIGINT UNSIGNED NOT NULL,
 sequence INT UNSIGNED NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 provider VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 model_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 catalog_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ai_revision BIGINT UNSIGNED NOT NULL,
 credential_version BIGINT UNSIGNED NOT NULL,
 desktop_task_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 request_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 state ENUM('pending','complete','unavailable') NOT NULL,
 reserve_microusd BIGINT UNSIGNED NOT NULL,
 charged_microusd BIGINT UNSIGNED NOT NULL,
 usage_json JSON NULL,
 created_at DATETIME NOT NULL,
 finished_at DATETIME NULL,
 PRIMARY KEY(id),
 UNIQUE KEY uq_portal_ai_sequence(turn_id,sequence),
 UNIQUE KEY uq_portal_ai_desktop_task(desktop_task_id),
 CONSTRAINT fk_portal_ai_turn FOREIGN KEY(turn_id) REFERENCES portal_westy_turns(id),
 CONSTRAINT ck_portal_ai_charge CHECK(charged_microusd <= reserve_microusd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
DELIMITER $$
CREATE TRIGGER IF NOT EXISTS portal_ai_attempt_scope BEFORE INSERT ON portal_westy_ai_attempts FOR EACH ROW
BEGIN
 IF NOT EXISTS(SELECT 1 FROM portal_westy_turns WHERE id=NEW.turn_id AND tenant_id=NEW.tenant_id
  AND client_id=NEW.client_id AND scope_key=NEW.scope_key) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI attempt scope mismatch'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS portal_ai_attempt_immutable BEFORE UPDATE ON portal_westy_ai_attempts FOR EACH ROW
BEGIN
 IF OLD.state<>'pending' OR NOT(NEW.id <=> OLD.id) OR NOT(NEW.turn_id <=> OLD.turn_id)
  OR NOT(NEW.sequence <=> OLD.sequence) OR NOT(NEW.tenant_id <=> OLD.tenant_id)
  OR NOT(NEW.client_id <=> OLD.client_id) OR NOT(NEW.scope_key <=> OLD.scope_key)
  OR NOT(NEW.provider <=> OLD.provider) OR NOT(NEW.model_name <=> OLD.model_name)
  OR NOT(NEW.catalog_version <=> OLD.catalog_version) OR NOT(NEW.ai_revision <=> OLD.ai_revision)
  OR NOT(NEW.credential_version <=> OLD.credential_version) OR NOT(NEW.desktop_task_id <=> OLD.desktop_task_id)
  OR NOT(NEW.request_fingerprint <=> OLD.request_fingerprint)
  OR NOT(NEW.reserve_microusd <=> OLD.reserve_microusd) OR NOT(NEW.created_at <=> OLD.created_at) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI attempt identity and completed receipts are immutable'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS portal_ai_attempt_expiry BEFORE DELETE ON portal_westy_ai_attempts FOR EACH ROW
BEGIN
 IF OLD.state='pending' OR NOT EXISTS(SELECT 1 FROM portal_westy_turns WHERE id=OLD.turn_id
   AND state<>'pending' AND created_at<UTC_TIMESTAMP()-INTERVAL 90 DAY-INTERVAL 60 SECOND AND expires_at<=UTC_TIMESTAMP()
   AND input_text IS NULL AND reply_json IS NULL) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI attempt receipt is within its retention window'; END IF;
END$$
DELIMITER ;
-- END TENANT AI RECEIPTS 20261004
DO 0;


-- Source-only additive migration. Apply only through the reviewed release procedure.
CREATE TABLE portal_westy_tool_runs (
 turn_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 conversation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 origin_channel VARCHAR(16) NOT NULL,
 origin_session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 companion_session CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 state VARCHAR(16) NOT NULL,
 sequence INT UNSIGNED NOT NULL DEFAULT 0,
 pending_json JSON NULL,
 replay_json JSON NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 UNIQUE KEY tool_run_operation(scope_key,operation_key),
 KEY tool_run_expiry(expires_at),
 CONSTRAINT tool_run_turn FOREIGN KEY(turn_id) REFERENCES portal_westy_turns(id),
 CONSTRAINT tool_run_state CHECK(state IN ('running','waiting','stopped','complete')),
 CONSTRAINT tool_run_origin CHECK(origin_channel IN ('portal','companion')),
 CONSTRAINT tool_run_sequence CHECK(sequence<=20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

DELIMITER $$
CREATE TRIGGER portal_westy_tool_run_scope_insert BEFORE INSERT ON portal_westy_tool_runs FOR EACH ROW
BEGIN
 IF NOT EXISTS(SELECT 1 FROM portal_westy_turns t WHERE t.id=NEW.turn_id AND t.tenant_id=NEW.tenant_id
  AND t.client_id=NEW.client_id AND t.scope_key=NEW.scope_key AND t.conversation_key=NEW.conversation_id AND t.operation_key=NEW.operation_key)
  OR (NEW.origin_channel='companion' AND NEW.companion_session IS NULL)
  OR (NEW.origin_channel='portal' AND NEW.companion_session IS NOT NULL) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Tool run scope mismatch';
 END IF;
END$$
CREATE TRIGGER portal_westy_tool_run_identity_update BEFORE UPDATE ON portal_westy_tool_runs FOR EACH ROW
BEGIN
 IF NOT(NEW.turn_id<=>OLD.turn_id) OR NOT(NEW.tenant_id<=>OLD.tenant_id) OR NOT(NEW.client_id<=>OLD.client_id)
  OR NOT(NEW.scope_key<=>OLD.scope_key) OR NOT(NEW.conversation_id<=>OLD.conversation_id) OR NOT(NEW.operation_key<=>OLD.operation_key)
  OR NOT(NEW.origin_channel<=>OLD.origin_channel) OR NOT(NEW.origin_session_hash<=>OLD.origin_session_hash)
  OR NOT(NEW.companion_session<=>OLD.companion_session) OR NOT(NEW.created_at<=>OLD.created_at) OR NOT(NEW.expires_at<=>OLD.expires_at)
  OR NEW.sequence<OLD.sequence THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Tool run identity is immutable';
 END IF;
END$$
DELIMITER ;

-- V2 uses the same ALTER as the protected populated-row migration.
-- Additive continuation ownership. Apply through the protected release procedure.
-- Opaque handles belong to the immutable scope/tenant/client/conversation/origin
-- and operation of this existing run row. No credentials or command text here.
ALTER TABLE portal_westy_tool_runs ADD COLUMN processes_json JSON NULL;

CREATE TABLE IF NOT EXISTS portal_westy_help_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 turn_id BIGINT UNSIGNED NULL,
 kind ENUM('cited','gap') NOT NULL,
 article_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 catalog_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 surface ENUM('portal','companion') NOT NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 PRIMARY KEY(id),
 KEY ix_portal_help_event_client(tenant_id,client_id,created_at),
 KEY ix_portal_help_event_article(tenant_id,article_id),
 KEY ix_portal_help_event_turn(turn_id),
 KEY ix_portal_help_event_expiry(expires_at),
 CONSTRAINT fk_portal_help_event_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_portal_help_event_turn FOREIGN KEY(turn_id) REFERENCES portal_westy_turns(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS help_gap_questions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NULL,
 surface ENUM('portal','companion','technician') NOT NULL,
 question VARCHAR(200) NOT NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 PRIMARY KEY(id),
 KEY ix_help_gap_client(tenant_id,client_id,created_at),
 KEY ix_help_gap_expiry(expires_at),
 CONSTRAINT fk_help_gap_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS portal_guide_votes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 article_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 catalog_version VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 helpful TINYINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 PRIMARY KEY(id),
 UNIQUE KEY uq_portal_guide_vote(scope_key,article_id),
 KEY ix_portal_guide_vote_article(tenant_id,article_id,helpful,updated_at),
 KEY ix_portal_guide_vote_expiry(expires_at),
 KEY ix_portal_guide_vote_scope(tenant_id,client_id,scope_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- BEGIN PORTAL WESTY REPLY FEEDBACK V1
-- Next-release candidate only. Apply migration-first under the protected
-- Safeharbor release procedure; this file is not permission to migrate live.
-- Requires 031_portal_westy.sql and 20261004_tenant_ai.sql.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS portal_westy_reply_feedback (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 turn_id BIGINT UNSIGNED NOT NULL,
 tenant_id INT UNSIGNED NOT NULL,
 client_id INT UNSIGNED NOT NULL,
 binding_id INT UNSIGNED NOT NULL,
 scope_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 conversation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 operation_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 response_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 reaction ENUM('up','down','none') NOT NULL,
 context_json JSON NOT NULL,
 created_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 PRIMARY KEY(id),
 UNIQUE KEY uq_portal_feedback_request(scope_key,request_key),
 UNIQUE KEY uq_portal_feedback_revision(turn_id,response_key,revision),
 KEY ix_portal_feedback_review(tenant_id,client_id,scope_key,reaction,created_at),
 KEY ix_portal_feedback_expiry(expires_at),
 CONSTRAINT fk_portal_feedback_turn FOREIGN KEY(turn_id) REFERENCES portal_westy_turns(id),
 CONSTRAINT fk_portal_feedback_account FOREIGN KEY(tenant_id,client_id,scope_key)
  REFERENCES portal_westy_accounts(tenant_id,client_id,scope_key),
 CONSTRAINT ck_portal_feedback_revision CHECK(revision>0),
 CONSTRAINT ck_portal_feedback_expiry CHECK(expires_at>created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

DELIMITER $$
CREATE TRIGGER IF NOT EXISTS portal_feedback_scope BEFORE INSERT ON portal_westy_reply_feedback FOR EACH ROW
BEGIN
 IF NOT EXISTS(SELECT 1 FROM portal_westy_turns t JOIN portal_westy_accounts a ON a.scope_key=t.scope_key
   WHERE t.id=NEW.turn_id AND t.tenant_id=NEW.tenant_id AND t.client_id=NEW.client_id
   AND t.scope_key=NEW.scope_key AND a.binding_id=NEW.binding_id
   AND t.conversation_key=NEW.conversation_key AND t.operation_key=NEW.operation_key
   AND t.state IN ('complete','unavailable') AND t.input_text IS NOT NULL AND t.reply_json IS NOT NULL
   AND t.expires_at=NEW.expires_at AND t.expires_at>UTC_TIMESTAMP()
   AND JSON_UNQUOTE(JSON_EXTRACT(NEW.context_json,'$.prompt'))=t.input_text
   AND JSON_UNQUOTE(JSON_EXTRACT(NEW.context_json,'$.response'))=JSON_UNQUOTE(JSON_EXTRACT(t.reply_json,'$.reply')))
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Feedback requires the owned saved response'; END IF;
END$$
CREATE TRIGGER IF NOT EXISTS portal_feedback_immutable BEFORE UPDATE ON portal_westy_reply_feedback FOR EACH ROW
BEGIN
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Feedback evidence is append only';
END$$
CREATE TRIGGER IF NOT EXISTS portal_feedback_erasure BEFORE DELETE ON portal_westy_reply_feedback FOR EACH ROW
BEGIN
 IF OLD.expires_at>UTC_TIMESTAMP() AND NOT EXISTS(SELECT 1 FROM portal_westy_turns
   WHERE id=OLD.turn_id AND input_text IS NULL AND reply_json IS NULL)
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Feedback follows conversation retention or exact erasure'; END IF;
END$$
DELIMITER ;

-- Exact structural postflight also rejects drift on a replay; no trigger is replaced.
SET SESSION group_concat_max_len=1048576;
DROP TEMPORARY TABLE IF EXISTS portal_feedback_schema_assert;
CREATE TEMPORARY TABLE portal_feedback_schema_assert(ok TINYINT NOT NULL CHECK(ok=1));
INSERT INTO portal_feedback_schema_assert(ok) SELECT IF(
 (SELECT COUNT(*)=16 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME,GENERATION_EXPRESSION) ORDER BY ORDINAL_POSITION SEPARATOR '|'),''),256)='ac99015a89694a3603f1102cd009ca9fdd50d69c92bb9fde5e61db7186e95410' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_reply_feedback')
 AND (SELECT COUNT(*)=12 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,COLLATION,SUB_PART,NULLABLE,INDEX_TYPE,EXPRESSION,IS_VISIBLE) ORDER BY INDEX_NAME,SEQ_IN_INDEX SEPARATOR '|'),''),256)='17624c1480716059edacee3eb5bab24ffb52cff08d4552fb185c66bf6420787d' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_reply_feedback')
 AND (SELECT COUNT(*)=4 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,COLUMN_NAME,ORDINAL_POSITION,POSITION_IN_UNIQUE_CONSTRAINT,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME) ORDER BY CONSTRAINT_NAME,ORDINAL_POSITION SEPARATOR '|'),''),256)='26fdc7df6ced1003654d1fb8d0caa87ef77361a1af15e49cb1ed62a39d13d849' FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_reply_feedback' AND REFERENCED_TABLE_NAME IS NOT NULL)
 AND (SELECT COUNT(*)=2 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(CONSTRAINT_NAME,UNIQUE_CONSTRAINT_NAME,MATCH_OPTION,UPDATE_RULE,DELETE_RULE,REFERENCED_TABLE_NAME) ORDER BY CONSTRAINT_NAME SEPARATOR '|'),''),256)='46f5cb7b407cf2ae686b25d814260de8af1052993a2b964bff30f9bb5d6ead11' FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_reply_feedback')
 AND (SELECT COUNT(*)=1 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(ENGINE,TABLE_COLLATION,ROW_FORMAT,CREATE_OPTIONS) ORDER BY TABLE_NAME SEPARATOR '|'),''),256)='6072f8f4c21c155d166cdf9998bcfa298a32aa02a1426ed3178280659b5fa701' FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='portal_westy_reply_feedback')
 AND (SELECT COUNT(*)=2 AND SHA2(COALESCE(GROUP_CONCAT(JSON_ARRAY(t.CONSTRAINT_NAME,t.ENFORCED,c.CHECK_CLAUSE) ORDER BY t.CONSTRAINT_NAME SEPARATOR '|'),''),256)='27c3e063cf468ea06bb08f01c9a96e4598655ba71662ccfde716732b588a24d8' FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='portal_westy_reply_feedback' AND t.CONSTRAINT_TYPE='CHECK')
 AND (SELECT COUNT(*)=3 AND SUM(TRIGGER_NAME='portal_feedback_erasure' AND EVENT_MANIPULATION='DELETE' AND ACTION_TIMING='BEFORE' AND SHA2(ACTION_STATEMENT,256)='e3646b5dba02cb5571dcfd94326756ea60e64450244db92936f5b416ffed4a0e')=1 AND SUM(TRIGGER_NAME='portal_feedback_immutable' AND EVENT_MANIPULATION='UPDATE' AND ACTION_TIMING='BEFORE' AND SHA2(ACTION_STATEMENT,256)='9a582febdcba5a6b8275531fbbbc9903985fb03c84cd703994d37dfca1bd3cf2')=1 AND SUM(TRIGGER_NAME='portal_feedback_scope' AND EVENT_MANIPULATION='INSERT' AND ACTION_TIMING='BEFORE' AND SHA2(ACTION_STATEMENT,256)='435797c33a0ae0ca43df9ef705f1c2c580459148926571ff370d9a8ba88564ab')=1 FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='portal_westy_reply_feedback'),1,0);
DROP TEMPORARY TABLE portal_feedback_schema_assert;


-- Immutable portal requester attribution (portal_ticket_requesters_v1.sql and v2.sql).
-- Additive; no historical requester inference. Apply only through the approved
-- protected deploy --migrate procedure with customer portal traffic held.
CREATE TABLE IF NOT EXISTS portal_ticket_requesters (
  ticket_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant_slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  requester_email VARCHAR(320) CHARACTER SET utf8mb4 NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ticket_id),
  KEY ix_portal_requester (tenant_id, client_id, subject, identity_tenant_slug),
  CONSTRAINT fk_portal_requester_ticket FOREIGN KEY (tenant_id, ticket_id) REFERENCES tickets (tenant_id, id),
  CONSTRAINT fk_portal_requester_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients (tenant_id, id),
  CONSTRAINT ck_portal_requester_subject CHECK (REGEXP_LIKE(subject, _ascii'^t[1-9][0-9]*u[1-9][0-9]*$')),
  CONSTRAINT ck_portal_requester_slug CHECK (REGEXP_LIKE(identity_tenant_slug, _ascii'^[a-z0-9][a-z0-9-]{0,63}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Refuse an incompatible existing table before replacing any immutable guards.
SET @portal_requester_shape_ok = (
  SELECT COUNT(*) = 7 AND SUM(is_nullable = 'NO') = 6
    AND SUM(column_name = 'requester_email' AND column_type = 'varchar(320)'
      AND character_set_name = 'utf8mb4' AND is_nullable = 'YES') = 1
    AND SUM(column_name = 'ticket_id' AND column_type = 'int unsigned' AND column_key = 'PRI') = 1
    AND SUM(column_name = 'tenant_id' AND column_type = 'int unsigned') = 1
    AND SUM(column_name = 'client_id' AND column_type = 'int unsigned') = 1
    AND SUM(column_name = 'subject' AND column_type = 'varchar(64)' AND collation_name = 'ascii_bin') = 1
    AND SUM(column_name = 'identity_tenant_slug' AND column_type = 'varchar(64)' AND collation_name = 'ascii_bin') = 1
    AND SUM(column_name = 'created_at' AND column_type = 'datetime') = 1
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'portal_ticket_requesters'
) AND (
  SELECT COUNT(*) = 1 FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'portal_ticket_requesters' AND engine = 'InnoDB'
) AND (
  SELECT COUNT(*) = 1 FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'portal_ticket_requesters'
    AND index_name = 'PRIMARY' AND column_name = 'ticket_id' AND non_unique = 0 AND sub_part IS NULL
) AND (
  SELECT COUNT(*) = 4
    AND SUM(constraint_name = 'fk_portal_requester_ticket' AND referenced_table_name = 'tickets'
      AND ((column_name = 'tenant_id' AND referenced_column_name = 'tenant_id')
        OR (column_name = 'ticket_id' AND referenced_column_name = 'id'))) = 2
    AND SUM(constraint_name = 'fk_portal_requester_client' AND referenced_table_name = 'clients'
      AND ((column_name = 'tenant_id' AND referenced_column_name = 'tenant_id')
        OR (column_name = 'client_id' AND referenced_column_name = 'id'))) = 2
  FROM information_schema.key_column_usage
  WHERE table_schema = DATABASE() AND table_name = 'portal_ticket_requesters' AND referenced_table_name IS NOT NULL
);
SET @portal_requester_guard_sql = IF(COALESCE(@portal_requester_shape_ok, 0) = 1,
  'DO 0', 'SELECT * FROM information_schema.portal_requester_schema_mismatch_stop');
PREPARE portal_requester_guard FROM @portal_requester_guard_sql;
EXECUTE portal_requester_guard;
DEALLOCATE PREPARE portal_requester_guard;

-- Prove trigger privilege before replacing guards on replay.
DROP TRIGGER IF EXISTS trg_portal_requester_preflight;
CREATE TRIGGER trg_portal_requester_preflight BEFORE INSERT ON portal_ticket_requesters
FOR EACH ROW SET @safeharbor_requester_preflight = 1;
DROP TRIGGER trg_portal_requester_preflight;
DELIMITER $$
DROP TRIGGER IF EXISTS trg_portal_requester_insert$$
CREATE TRIGGER trg_portal_requester_insert BEFORE INSERT ON portal_ticket_requesters
FOR EACH ROW
BEGIN
  IF NOT EXISTS (SELECT 1 FROM tickets WHERE id = NEW.ticket_id
      AND tenant_id = NEW.tenant_id AND client_id = NEW.client_id AND channel = 'portal') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Requester must match the portal ticket boundary';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_portal_requester_update$$
CREATE TRIGGER trg_portal_requester_update BEFORE UPDATE ON portal_ticket_requesters
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket requester attribution is immutable'$$
DROP TRIGGER IF EXISTS trg_portal_requester_delete$$
CREATE TRIGGER trg_portal_requester_delete BEFORE DELETE ON portal_ticket_requesters
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ticket requester attribution is immutable'$$
DELIMITER ;

-- 036: Assignee intent and one-use continuation, after 025. ARTIFACT ONLY until approved.
-- Apply through deploy.sh --migrate with its database backup/write freeze.
-- Additive replay: no backfill, history rewrite, new business trigger or runtime grant.
-- Roll application code back with this table/enum/receipts RETAINED. Do not shrink
-- the enum or drop grants after use; neither would undo an accepted continuation.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE westy_workflow_receipts
  MODIFY action ENUM('claim','progress','escalate','resolve','resume') NOT NULL;

CREATE TABLE IF NOT EXISTS westy_workflow_grants (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  workflow_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  alert_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  grant_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  assignee_id INT UNSIGNED NOT NULL,
  expected_version INT UNSIGNED NOT NULL,
  create_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  create_response JSON NOT NULL,
  created_at DATETIME NOT NULL,
  cancelled_by INT UNSIGNED NULL,
  cancelled_at DATETIME NULL,
  cancel_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  cancel_response JSON NULL,
  consumed_event_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  continuation_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  consumed_at DATETIME NULL,
  pending_workflow_id BIGINT UNSIGNED GENERATED ALWAYS AS
    (CASE WHEN cancelled_at IS NULL AND consumed_at IS NULL THEN workflow_id ELSE NULL END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_grant_key (tenant_id,grant_key),
  UNIQUE KEY uq_westy_grant_pending (tenant_id,pending_workflow_id),
  UNIQUE KEY uq_westy_grant_event (tenant_id,consumed_event_key),
  UNIQUE KEY uq_westy_grant_continuation (tenant_id,continuation_key),
  KEY ix_westy_grant_history (tenant_id,workflow_id,id),
  CONSTRAINT fk_westy_grant_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id),
  CONSTRAINT fk_westy_grant_receipt FOREIGN KEY (tenant_id,consumed_event_key) REFERENCES westy_workflow_receipts (tenant_id,event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 037: Additive hardware findings and notice intents. After 001, 025 and 036.
-- Apply only through deploy.sh --migrate. Retain all tables on source rollback.
-- No backfill, activation, recipient inference, workflow replay or mail submission.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS westy_hardware_notices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  device_binding_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issue_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  decision_revision INT UNSIGNED NOT NULL,
  source_json JSON NOT NULL,
  message_id INT UNSIGNED NOT NULL,
  mail_queue_id INT UNSIGNED NULL,
  state VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  claim_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  claim_until DATETIME NULL,
  verification_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  send_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  detail_code VARCHAR(64) NOT NULL DEFAULT 'recipient_verification_pending',
  contact_json JSON NULL,
  no_contact_message_id INT UNSIGNED NULL,
  next_try_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_hardware_notice_scope (tenant_id,id),
  UNIQUE KEY uq_westy_hardware_notice_decision (tenant_id,workflow_id,device_binding_key,issue_key,decision_revision),
  UNIQUE KEY uq_westy_hardware_notice_mail (mail_queue_id),
  KEY ix_westy_hardware_notice_due (state,next_try_at,id),
  CONSTRAINT fk_westy_hardware_notice_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id),
  CONSTRAINT fk_westy_hardware_notice_ticket FOREIGN KEY (tenant_id,ticket_id) REFERENCES tickets (tenant_id,id),
  CONSTRAINT fk_westy_hardware_notice_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients (tenant_id,id),
  CONSTRAINT ck_westy_hardware_notice_revision CHECK (decision_revision >= 1),
  CONSTRAINT ck_westy_hardware_notice_state CHECK (state IN ('pending','verifying','verification_failed','no_device_contact','queued','sending','failed','uncertain','provider_accepted','superseded','suppressed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_hardware_findings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  notice_id BIGINT UNSIGNED NOT NULL,
  finding_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  finding_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_json JSON NOT NULL,
  received_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_hardware_finding_scope (tenant_id,id),
  UNIQUE KEY uq_westy_hardware_finding_key (tenant_id,finding_key),
  CONSTRAINT fk_westy_hardware_finding_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id),
  CONSTRAINT fk_westy_hardware_finding_notice FOREIGN KEY (tenant_id,notice_id) REFERENCES westy_hardware_notices (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_hardware_receipts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  finding_id BIGINT UNSIGNED NOT NULL,
  event_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_json JSON NOT NULL,
  received_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_hardware_receipt_key (tenant_id,event_key),
  CONSTRAINT fk_westy_hardware_receipt_finding FOREIGN KEY (tenant_id,finding_id) REFERENCES westy_hardware_findings (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_hardware_mail_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  notice_id BIGINT UNSIGNED NOT NULL,
  attempt_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_json JSON NOT NULL,
  message_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  outcome VARCHAR(32) NOT NULL DEFAULT 'uncertain',
  transport VARCHAR(16) NOT NULL DEFAULT 'none',
  provider_http SMALLINT UNSIGNED NULL,
  outcome_code VARCHAR(64) NOT NULL DEFAULT 'submission_unknown',
  attempted_at DATETIME NOT NULL,
  completed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_hardware_attempt_key (tenant_id,attempt_key),
  KEY ix_westy_hardware_attempt_notice (tenant_id,notice_id,id),
  CONSTRAINT fk_westy_hardware_attempt_notice FOREIGN KEY (tenant_id,notice_id) REFERENCES westy_hardware_notices (tenant_id,id),
  CONSTRAINT ck_westy_hardware_attempt_outcome CHECK (outcome IN ('uncertain','failed','provider_accepted'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_westy_hardware_finding_update$$
CREATE TRIGGER trg_westy_hardware_finding_update BEFORE UPDATE ON westy_hardware_findings
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware findings are immutable'$$
DROP TRIGGER IF EXISTS trg_westy_hardware_finding_delete$$
CREATE TRIGGER trg_westy_hardware_finding_delete BEFORE DELETE ON westy_hardware_findings
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware findings cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_westy_hardware_receipt_update$$
CREATE TRIGGER trg_westy_hardware_receipt_update BEFORE UPDATE ON westy_hardware_receipts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware receipts are immutable'$$
DROP TRIGGER IF EXISTS trg_westy_hardware_receipt_delete$$
CREATE TRIGGER trg_westy_hardware_receipt_delete BEFORE DELETE ON westy_hardware_receipts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware receipts cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_westy_hardware_notice_identity$$
CREATE TRIGGER trg_westy_hardware_notice_identity BEFORE UPDATE ON westy_hardware_notices
FOR EACH ROW BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.client_id <=> OLD.client_id)
    OR NOT (NEW.workflow_id <=> OLD.workflow_id) OR NOT (NEW.ticket_id <=> OLD.ticket_id)
    OR NOT (NEW.device_id <=> OLD.device_id) OR NOT (NEW.device_binding_key <=> OLD.device_binding_key)
    OR NOT (NEW.issue_key <=> OLD.issue_key) OR NOT (NEW.decision_revision <=> OLD.decision_revision)
    OR NOT (NEW.source_json <=> OLD.source_json) OR NOT (NEW.message_id <=> OLD.message_id)
    OR NOT (NEW.created_at <=> OLD.created_at)
    OR (OLD.mail_queue_id IS NOT NULL AND NOT (NEW.mail_queue_id <=> OLD.mail_queue_id))
    OR (OLD.state IN ('provider_accepted','uncertain') AND NEW.state <> OLD.state) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware notice identity and accepted or unknown submission are retained';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_hardware_notice_delete$$
CREATE TRIGGER trg_westy_hardware_notice_delete BEFORE DELETE ON westy_hardware_notices
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware notice history cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_westy_hardware_attempt_identity$$
CREATE TRIGGER trg_westy_hardware_attempt_identity BEFORE UPDATE ON westy_hardware_mail_attempts
FOR EACH ROW BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.notice_id <=> OLD.notice_id)
    OR NOT (NEW.attempt_key <=> OLD.attempt_key) OR NOT (NEW.contact_json <=> OLD.contact_json)
    OR NOT (NEW.message_sha256 <=> OLD.message_sha256) OR NOT (NEW.attempted_at <=> OLD.attempted_at)
    OR OLD.completed_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware mail attempts retain original facts and terminal evidence';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_hardware_attempt_delete$$
CREATE TRIGGER trg_westy_hardware_attempt_delete BEFORE DELETE ON westy_hardware_mail_attempts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware mail attempts cannot be deleted'$$
DELIMITER ;

-- 038: Independent staff fallback receipts for terminal hardware notices.
-- Apply after 037 through the stock publisher. No backfill or mail is sent by SQL.
-- Keep both tables and held mail_queue rows on source rollback.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS westy_hardware_staff_notices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  notice_id BIGINT UNSIGNED NOT NULL,
  recipient_user_id INT UNSIGNED NULL,
  recipient_role ENUM('owner','admin','tech') NULL,
  recipient_email VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
  mail_queue_id INT UNSIGNED NULL,
  state ENUM('sending','provider_accepted','failed','uncertain','no_recipient','suppressed') NOT NULL,
  detail_code VARCHAR(64) NOT NULL,
  send_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_try_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hardware_staff_scope (tenant_id,id),
  UNIQUE KEY uq_hardware_staff_notice (tenant_id,notice_id),
  UNIQUE KEY uq_hardware_staff_queue (mail_queue_id),
  KEY ix_hardware_staff_due (state,next_try_at,id),
  CONSTRAINT fk_hardware_staff_source FOREIGN KEY (tenant_id,notice_id) REFERENCES westy_hardware_notices (tenant_id,id),
  CONSTRAINT ck_hardware_staff_recipient CHECK (
    (recipient_user_id IS NULL AND recipient_role IS NULL AND recipient_email IS NULL AND mail_queue_id IS NULL
      AND send_attempts=0 AND state IN ('no_recipient','suppressed'))
    OR (recipient_user_id IS NOT NULL AND recipient_role IS NOT NULL AND recipient_email IS NOT NULL AND mail_queue_id IS NOT NULL
      AND send_attempts BETWEEN 1 AND 5 AND state<>'no_recipient')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_hardware_staff_attempts (
  tenant_id INT UNSIGNED NOT NULL,
  staff_notice_id BIGINT UNSIGNED NOT NULL,
  attempt_number TINYINT UNSIGNED NOT NULL,
  outcome ENUM('provider_accepted','failed','uncertain') NULL,
  transport ENUM('none','graph','smtp','php_mail') NULL,
  provider_http SMALLINT UNSIGNED NULL,
  outcome_code VARCHAR(64) NULL,
  attempted_at DATETIME NOT NULL,
  completed_at DATETIME NULL,
  PRIMARY KEY (tenant_id,staff_notice_id,attempt_number),
  CONSTRAINT fk_hardware_staff_attempt FOREIGN KEY (tenant_id,staff_notice_id) REFERENCES westy_hardware_staff_notices (tenant_id,id),
  CONSTRAINT ck_hardware_staff_attempt CHECK (attempt_number BETWEEN 1 AND 5 AND (
    (completed_at IS NULL AND outcome IS NULL AND transport IS NULL AND provider_http IS NULL AND outcome_code IS NULL)
    OR (completed_at IS NOT NULL AND outcome IS NOT NULL AND transport IS NOT NULL AND outcome_code IS NOT NULL)
  ))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_hardware_staff_notice_identity$$
CREATE TRIGGER trg_hardware_staff_notice_identity BEFORE UPDATE ON westy_hardware_staff_notices
FOR EACH ROW BEGIN
  IF NOT (NEW.id <=> OLD.id) OR NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.notice_id <=> OLD.notice_id)
    OR NOT (NEW.recipient_user_id <=> OLD.recipient_user_id) OR NOT (NEW.recipient_role <=> OLD.recipient_role)
    OR NOT (NEW.recipient_email <=> OLD.recipient_email) OR NOT (NEW.mail_queue_id <=> OLD.mail_queue_id)
    OR NOT (NEW.created_at <=> OLD.created_at)
    OR OLD.state IN ('provider_accepted','uncertain','no_recipient','suppressed') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware staff identity and terminal outcomes are immutable';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_hardware_staff_notice_delete$$
CREATE TRIGGER trg_hardware_staff_notice_delete BEFORE DELETE ON westy_hardware_staff_notices
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware staff notices cannot be deleted'$$
DROP TRIGGER IF EXISTS trg_hardware_staff_attempt_identity$$
CREATE TRIGGER trg_hardware_staff_attempt_identity BEFORE UPDATE ON westy_hardware_staff_attempts
FOR EACH ROW BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.staff_notice_id <=> OLD.staff_notice_id)
    OR NOT (NEW.attempt_number <=> OLD.attempt_number) OR NOT (NEW.attempted_at <=> OLD.attempted_at)
    OR OLD.completed_at IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware staff attempt identity and final evidence are immutable';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_hardware_staff_attempt_delete$$
CREATE TRIGGER trg_hardware_staff_attempt_delete BEFORE DELETE ON westy_hardware_staff_attempts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Hardware staff attempts cannot be deleted'$$
DELIMITER ;

-- BEGIN S5 WORK LOG (039)
-- 039: Additive ticket work log and v4 QA receipts, after 038.
-- No pre-039 trigger or function is dropped. v1-v3 behave the same before,
-- during and after 039, including with the runtime's existing EXECUTE grant.
-- Apply through deploy.sh --migrate in a quiet period. No write freeze is required.
-- Verify backup and scratch restore first. Retain schema/history on code rollback.
-- Rerun to finish a partial apply. After each apply grant the runtime EXECUTE
-- on westy_work_log_schema_health only. A missing function or grant disables v4.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
DROP TRIGGER IF EXISTS trg_westy_039_preflight;
CREATE TRIGGER trg_westy_039_preflight BEFORE INSERT ON tickets
FOR EACH ROW SET @westy_039_preflight = 1;
DROP TRIGGER trg_westy_039_preflight;
-- Disable even a previously installed v4 capability before a migration rerun.
DROP FUNCTION IF EXISTS westy_work_log_schema_health;

CREATE TABLE IF NOT EXISTS ticket_work_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NULL,
  source ENUM('milepost','staff') NOT NULL,
  source_event_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  seq INT UNSIGNED NULL,
  kind ENUM('detect','triage','hypothesis','probe','finding','decision','action','verify','rollback','escalate','handoff','note','qa') NOT NULL,
  actor_type ENUM('user','ai_staff','system') NOT NULL,
  actor_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  summary VARCHAR(1000) NOT NULL,
  cause_code VARCHAR(64) NOT NULL DEFAULT 'unknown',
  evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  milepost_ref VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
  customer_visible TINYINT(1) NOT NULL DEFAULT 0,
  entry_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  occurred_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_work_log_event (tenant_id,source_event_key),
  UNIQUE KEY uq_westy_work_log_seq (tenant_id,workflow_id,seq),
  KEY ix_westy_work_log_ticket (tenant_id,ticket_id,occurred_at,id),
  CONSTRAINT fk_westy_work_log_ticket FOREIGN KEY (tenant_id,ticket_id) REFERENCES tickets (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_workflow_v4_receipts (
  tenant_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  event_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  action ENUM('log','qa') NOT NULL,
  response_json JSON NOT NULL,
  received_at DATETIME NOT NULL,
  UNIQUE KEY uq_westy_v4_receipt_key (tenant_id,event_key),
  CONSTRAINT fk_westy_v4_receipt_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_workflow_log_state (
  tenant_id INT UNSIGNED NOT NULL,
  workflow_id BIGINT UNSIGNED NOT NULL,
  log_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  log_sealed_seq INT UNSIGNED NOT NULL,
  qa_state ENUM('passed','fault_zero','void') NULL,
  qa_reason VARCHAR(64) NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id,workflow_id),
  CONSTRAINT fk_westy_log_state_workflow FOREIGN KEY (tenant_id,workflow_id) REFERENCES westy_workflows (tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE westy_billing_outbox
  MODIFY state ENUM('waiting_for_time','ready','sending','uncertain','accepted','blocked','qa_pending') NOT NULL DEFAULT 'waiting_for_time';
-- UPDATE guards cannot cover INSERT. This check also forbids an initial pending-QA payload.
SET @westy_039_ddl = IF(EXISTS (SELECT 1 FROM information_schema.table_constraints
  WHERE constraint_schema=DATABASE() AND table_name='westy_billing_outbox' AND constraint_name='ck_westy_billing_qa_payload'),
  'DO 0', 'ALTER TABLE westy_billing_outbox ADD CONSTRAINT ck_westy_billing_qa_payload CHECK (state <> ''qa_pending'' OR (payload_json IS NULL AND payload_sha256 IS NULL))');
PREPARE westy_039_stmt FROM @westy_039_ddl;
EXECUTE westy_039_stmt;
DEALLOCATE PREPARE westy_039_stmt;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_westy_work_log_immutable_update$$
CREATE TRIGGER trg_westy_work_log_immutable_update BEFORE UPDATE ON ticket_work_log
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy work log is immutable'$$
DROP TRIGGER IF EXISTS trg_westy_work_log_immutable_delete$$
CREATE TRIGGER trg_westy_work_log_immutable_delete BEFORE DELETE ON ticket_work_log
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy work log is immutable'$$
DROP TRIGGER IF EXISTS trg_westy_work_log_insert_shape$$
CREATE TRIGGER trg_westy_work_log_insert_shape BEFORE INSERT ON ticket_work_log
FOR EACH ROW BEGIN
  IF (NEW.source = 'staff' AND (NEW.actor_type <> 'user' OR NEW.seq IS NOT NULL
      OR NEW.workflow_id IS NOT NULL OR NEW.entry_sha256 IS NOT NULL))
    OR (NEW.source = 'milepost' AND (NEW.seq IS NULL OR NEW.workflow_id IS NULL OR NEW.entry_sha256 IS NULL)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy work log row shape is invalid';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_work_log_insert_takeover$$
CREATE TRIGGER trg_westy_work_log_insert_takeover AFTER INSERT ON ticket_work_log
FOR EACH ROW BEGIN
  IF NEW.source = 'staff' THEN
    UPDATE westy_workflows SET state = 'human_owned',version = version + 1,
      updated_at = UTC_TIMESTAMP() WHERE tenant_id = NEW.tenant_id AND ticket_id = NEW.ticket_id AND state <> 'human_owned';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_v4_receipt_immutable_update$$
CREATE TRIGGER trg_westy_v4_receipt_immutable_update BEFORE UPDATE ON westy_workflow_v4_receipts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy v4 receipts are immutable'$$
DROP TRIGGER IF EXISTS trg_westy_v4_receipt_immutable_delete$$
CREATE TRIGGER trg_westy_v4_receipt_immutable_delete BEFORE DELETE ON westy_workflow_v4_receipts
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy v4 receipts are immutable'$$
DROP TRIGGER IF EXISTS trg_westy_workflow_log_insert$$
CREATE TRIGGER trg_westy_workflow_log_insert BEFORE INSERT ON westy_workflow_log_state
FOR EACH ROW BEGIN
  IF NEW.qa_state IS NOT NULL OR NEW.qa_reason IS NOT NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy work log seal and QA are forward-only';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_workflow_log_guard$$
CREATE TRIGGER trg_westy_workflow_log_guard BEFORE UPDATE ON westy_workflow_log_state
FOR EACH ROW BEGIN
  IF NOT (NEW.tenant_id <=> OLD.tenant_id) OR NOT (NEW.workflow_id <=> OLD.workflow_id)
    OR NEW.log_sealed_seq < OLD.log_sealed_seq
    OR ((NEW.log_sealed_seq <=> OLD.log_sealed_seq) AND NOT (NEW.log_sha256 <=> OLD.log_sha256))
    OR (NEW.qa_state IS NULL) <> (NEW.qa_reason IS NULL)
    OR (OLD.qa_state IS NOT NULL AND NOT ((OLD.qa_state <=> 'passed') AND (NEW.qa_state <=> 'void'))
      AND (NOT (NEW.qa_state <=> OLD.qa_state)
        OR NOT (CAST(NEW.qa_reason AS BINARY) <=> CAST(OLD.qa_reason AS BINARY)))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy work log seal and QA are forward-only';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_workflow_log_delete$$
CREATE TRIGGER trg_westy_workflow_log_delete BEFORE DELETE ON westy_workflow_log_state
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy work log seal and QA are forward-only'$$
DROP TRIGGER IF EXISTS trg_westy_billing_qa_guard$$
CREATE TRIGGER trg_westy_billing_qa_guard BEFORE UPDATE ON westy_billing_outbox
FOR EACH ROW BEGIN
  IF ((OLD.state <=> 'qa_pending')
      AND NOT ((NEW.state <=> 'qa_pending') OR (NEW.state <=> 'waiting_for_time') OR (NEW.state <=> 'blocked')))
    OR (((OLD.state <=> 'qa_pending') OR (NEW.state <=> 'qa_pending'))
      AND (NEW.payload_json IS NOT NULL OR NEW.payload_sha256 IS NOT NULL)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy billing QA hold is restricted';
  END IF;
END$$

-- Last statement: never advertise v4 until every required object is installed.
CREATE FUNCTION westy_work_log_schema_health() RETURNS TINYINT
READS SQL DATA SQL SECURITY DEFINER
BEGIN
RETURN CASE WHEN westy_workflow_schema_health() = 1
  AND (SELECT COUNT(*) FROM information_schema.triggers
    WHERE trigger_schema=DATABASE() AND (
      (trigger_name IN ('trg_westy_work_log_immutable_update','trg_westy_work_log_immutable_delete')
        AND action_statement LIKE '%Westy work log is immutable%')
      OR (trigger_name='trg_westy_work_log_insert_shape' AND action_statement LIKE '%Westy work log row shape is invalid%')
      OR (trigger_name='trg_westy_work_log_insert_takeover' AND action_statement LIKE '%human_owned%' AND action_statement LIKE '%NEW.source%')
      OR (trigger_name IN ('trg_westy_v4_receipt_immutable_update','trg_westy_v4_receipt_immutable_delete')
        AND action_statement LIKE '%Westy v4 receipts are immutable%')
      OR (trigger_name IN ('trg_westy_workflow_log_insert','trg_westy_workflow_log_guard','trg_westy_workflow_log_delete')
        AND event_object_table='westy_workflow_log_state' AND action_statement LIKE '%Westy work log seal and QA are forward-only%')
      OR (trigger_name='trg_westy_billing_qa_guard' AND action_statement LIKE '%Westy billing QA hold is restricted%')
    )) = 10
  AND (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
    AND table_name IN ('ticket_work_log','westy_workflow_v4_receipts','westy_workflow_log_state') AND table_type='BASE TABLE') = 3
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_workflow_log_state'
    AND column_name IN ('tenant_id','workflow_id','log_sha256','log_sealed_seq','qa_state','qa_reason','updated_at')) = 7
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='ticket_work_log'
    AND column_name IN ('id','tenant_id','ticket_id','workflow_id','source','source_event_key','seq','kind','actor_type','actor_key','summary','cause_code','evidence_sha256','milepost_ref','customer_visible','entry_sha256','occurred_at','created_at')) = 18
  AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_workflow_v4_receipts'
    AND column_name IN ('tenant_id','workflow_id','event_key','request_sha256','action','response_json','received_at')) = 7
  AND EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='westy_billing_outbox'
    AND column_name='state' AND column_type LIKE '%''qa_pending''%')
  AND EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='westy_billing_outbox'
    AND constraint_name='ck_westy_billing_qa_payload' AND enforced='YES')
THEN 1 ELSE 0 END;
END$$
DELIMITER ;
-- BEGIN CUSTOMER SUMMARIES (040)
-- 040: Reviewed customer summaries. Retain history on rollback. After each apply
-- grant the application role EXECUTE on customer_summary_schema_health and
-- SELECT, INSERT, UPDATE on ticket_customer_summaries, as for existing review tables.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
DROP FUNCTION IF EXISTS customer_summary_schema_health;

SET @summary_ddl = IF(EXISTS (SELECT 1 FROM information_schema.columns
  WHERE table_schema=DATABASE() AND table_name='clients' AND column_name='work_summary_delivery'),
  'DO 0', 'ALTER TABLE clients ADD COLUMN work_summary_delivery ENUM(''none'',''portal'',''email'') NOT NULL DEFAULT ''portal''');
PREPARE summary_stmt FROM @summary_ddl;
EXECUTE summary_stmt;
DEALLOCATE PREPARE summary_stmt;

CREATE TABLE IF NOT EXISTS ticket_customer_summaries (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id INT UNSIGNED NOT NULL,
  ticket_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  body VARCHAR(2000) NOT NULL,
  state ENUM('draft','approved','revoked') NOT NULL DEFAULT 'draft',
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  last_log_id BIGINT UNSIGNED NOT NULL,
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  emailed_at DATETIME NULL,
  email_result ENUM('claimed','submitted','unconfirmed') NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_ticket_id INT UNSIGNED GENERATED ALWAYS AS (IF(state='approved',ticket_id,NULL)) STORED,
  emailed_ticket_id INT UNSIGNED GENERATED ALWAYS AS (IF(emailed_at IS NOT NULL,ticket_id,NULL)) STORED,
  UNIQUE KEY uq_summary_approved (tenant_id,approved_ticket_id),
  UNIQUE KEY uq_summary_emailed (tenant_id,emailed_ticket_id),
  KEY ix_summary_history (tenant_id,ticket_id,id),
  CONSTRAINT fk_summary_ticket FOREIGN KEY (tenant_id,ticket_id) REFERENCES tickets (tenant_id,id),
  CONSTRAINT fk_summary_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients (tenant_id,id),
  CONSTRAINT fk_summary_reviewer FOREIGN KEY (tenant_id,approved_by) REFERENCES users (tenant_id,id),
  CONSTRAINT ck_summary_review CHECK (
    (state='draft' AND approved_by IS NULL AND approved_at IS NULL AND emailed_at IS NULL)
    OR (state IN ('approved','revoked') AND approved_by IS NOT NULL AND approved_at IS NOT NULL)),
  CONSTRAINT ck_summary_mail CHECK ((emailed_at IS NULL) = (email_result IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_customer_summary_insert$$
CREATE TRIGGER trg_customer_summary_insert BEFORE INSERT ON ticket_customer_summaries
FOR EACH ROW BEGIN
  IF NEW.state <> 'draft' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer summaries start as drafts';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_customer_summary_update$$
CREATE TRIGGER trg_customer_summary_update BEFORE UPDATE ON ticket_customer_summaries
FOR EACH ROW BEGIN
  IF NEW.id <> OLD.id OR NEW.tenant_id <> OLD.tenant_id OR NEW.ticket_id <> OLD.ticket_id
    OR NEW.client_id <> OLD.client_id OR NEW.last_log_id <> OLD.last_log_id
    OR BINARY NEW.source_sha256 <> BINARY OLD.source_sha256 OR NEW.created_at <> OLD.created_at
    OR (OLD.state <> 'draft' AND (BINARY NEW.body <> BINARY OLD.body
      OR NOT (NEW.approved_by <=> OLD.approved_by) OR NOT (NEW.approved_at <=> OLD.approved_at)
      OR NOT (NEW.emailed_at <=> OLD.emailed_at) OR NEW.state = 'draft'))
    OR (OLD.state = 'revoked' AND NEW.state <> 'revoked')
    OR (OLD.state = 'draft' AND (NEW.state = 'revoked' OR
        (NEW.email_result IS NOT NULL AND NEW.email_result <> 'claimed')))
    OR (OLD.state <> 'draft' AND NOT (OLD.email_result <=> NEW.email_result)
        AND NOT ((OLD.email_result <=> 'claimed') AND NEW.email_result IN ('submitted','unconfirmed'))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reviewed customer summary is immutable';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_customer_summary_delete$$
CREATE TRIGGER trg_customer_summary_delete BEFORE DELETE ON ticket_customer_summaries
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer summary history is immutable'$$

CREATE FUNCTION customer_summary_schema_health() RETURNS TINYINT
READS SQL DATA SQL SECURITY DEFINER
BEGIN
  RETURN EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
      AND table_name='clients' AND column_name='work_summary_delivery'
      AND column_type='enum(''none'',''portal'',''email'')' AND column_default='portal' AND is_nullable='NO')
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
      AND table_name='westy_email_drafts' AND column_name IN ('tenant_id','client_id','ticket_id','state')) = 4
    AND (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
      AND table_name='ticket_customer_summaries' AND column_name IN
      ('id','tenant_id','ticket_id','client_id','body','state','source_sha256','last_log_id','approved_by',
       'approved_at','emailed_at','email_result','created_at','approved_ticket_id','emailed_ticket_id')) = 15
    AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND table_name='ticket_customer_summaries' AND constraint_type='UNIQUE'
      AND constraint_name IN ('uq_summary_approved','uq_summary_emailed')) = 2
    AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND table_name='ticket_customer_summaries' AND enforced='YES'
      AND constraint_name IN ('ck_summary_review','ck_summary_mail')) = 2
    AND (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()
      AND event_object_table='ticket_customer_summaries' AND action_timing='BEFORE' AND
      ((trigger_name='trg_customer_summary_insert' AND action_statement LIKE '%Customer summaries start as drafts%')
       OR (trigger_name='trg_customer_summary_update' AND action_statement LIKE '%Reviewed customer summary is immutable%')
       OR (trigger_name='trg_customer_summary_delete' AND action_statement LIKE '%Customer summary history is immutable%'))) = 3;
END$$
DELIMITER ;

-- BEGIN WESTY NO-ACTION CLOSURE (041)
-- 041: Terminal, non-billable read-only closure. Apply after 036.
-- Apply or replay under the Safeharbor write freeze. After 041, roll forward with the schema and rows intact.
-- The runtime needs EXECUTE only on the new health routine in addition to its existing grants.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
DROP FUNCTION IF EXISTS westy_close_no_action_schema_health;

ALTER TABLE westy_workflows
  MODIFY state ENUM('working','needs_human','resolved','human_owned','closed_no_action') NOT NULL;
ALTER TABLE westy_workflow_receipts
  MODIFY action ENUM('claim','progress','escalate','resolve','resume','close_no_action') NOT NULL;

SET @westy_041_ddl = IF(EXISTS (SELECT 1 FROM information_schema.table_constraints
  WHERE constraint_schema=DATABASE() AND table_name='westy_workflows' AND constraint_name='ck_westy_no_action_evidence'),
  'DO 0', 'ALTER TABLE westy_workflows ADD CONSTRAINT ck_westy_no_action_evidence CHECK (
    state <> ''closed_no_action'' OR (evidence_sha256 IS NOT NULL AND evidence_sha256 REGEXP ''^[0-9a-f]{64}$''
      AND job_id IS NOT NULL AND job_id >= 1 AND job_completed_at IS NOT NULL AND job_completed_at >= started_at
      AND alert_resolved_at IS NULL AND closed_at IS NOT NULL))');
PREPARE westy_041_stmt FROM @westy_041_ddl;
EXECUTE westy_041_stmt;
DEALLOCATE PREPARE westy_041_stmt;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_westy_no_action_start$$
CREATE TRIGGER trg_westy_no_action_start BEFORE INSERT ON westy_workflows
FOR EACH ROW BEGIN
  IF NEW.state = 'closed_no_action' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No-action closure requires an existing workflow';
  END IF;
END$$
-- The takeover triggers in 025 and 039 all write the same three fields. Keep their
-- behavior for every earlier state, and let staff continue editing the closed ticket.
DROP TRIGGER IF EXISTS trg_westy_no_action_final$$
CREATE TRIGGER trg_westy_no_action_final BEFORE UPDATE ON westy_workflows
FOR EACH ROW BEGIN
  IF OLD.state = 'closed_no_action' THEN
    IF NEW.state = 'human_owned' THEN
      SET NEW.state = OLD.state, NEW.version = OLD.version, NEW.updated_at = OLD.updated_at;
    END IF;
    IF NEW.state <> OLD.state OR NEW.version <> OLD.version OR NEW.updated_at <> OLD.updated_at
      OR NOT (BINARY NEW.summary <=> BINARY OLD.summary) OR NOT (NEW.evidence_sha256 <=> OLD.evidence_sha256)
      OR NOT (NEW.job_id <=> OLD.job_id) OR NOT (NEW.job_completed_at <=> OLD.job_completed_at)
      OR NOT (NEW.alert_resolved_at <=> OLD.alert_resolved_at) OR NOT (NEW.closed_at <=> OLD.closed_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy no-action closure is final';
    END IF;
  ELSEIF NEW.state = 'closed_no_action' THEN
    IF EXISTS (SELECT 1 FROM westy_billing_outbox WHERE tenant_id=OLD.tenant_id AND workflow_id=OLD.id FOR SHARE)
      OR EXISTS (SELECT 1 FROM time_entries WHERE tenant_id=OLD.tenant_id AND ticket_id=OLD.ticket_id FOR SHARE) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No-action closure requires a ticket without billing or time';
    END IF;
  END IF;
END$$

-- Lock the same workflow row as closure. A delayed insert must see the winning
-- state even if its transaction already has an older consistent-read snapshot.
DROP TRIGGER IF EXISTS trg_westy_no_action_outbox_insert$$
CREATE TRIGGER trg_westy_no_action_outbox_insert BEFORE INSERT ON westy_billing_outbox
FOR EACH ROW BEGIN
  IF (SELECT state FROM westy_workflows WHERE tenant_id=NEW.tenant_id AND id=NEW.workflow_id FOR SHARE) = 'closed_no_action' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No billing for a no-action closure';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_no_action_time_insert$$
CREATE TRIGGER trg_westy_no_action_time_insert BEFORE INSERT ON time_entries
FOR EACH ROW PRECEDES trg_time_entries_before_insert
BEGIN
  DECLARE time_tenant_id INT UNSIGNED;
  DECLARE time_ticket_id INT UNSIGNED;
  DECLARE ticket_scope INT UNSIGNED;
  -- The five-column writer omits tenant_id. Discover its scope with an ordinary
  -- SELECT. A ticket read inside a stored SET can take a record lock here.
  IF NEW.tenant_id IS NULL THEN
    SELECT tenant_id INTO ticket_scope FROM tickets WHERE id=NEW.ticket_id;
  END IF;
  SET time_tenant_id = (SELECT id FROM tenants WHERE id=COALESCE(NEW.tenant_id,ticket_scope) FOR SHARE);
  SET time_ticket_id = (SELECT id FROM tickets WHERE tenant_id=time_tenant_id AND id=NEW.ticket_id FOR UPDATE);
  IF time_ticket_id IS NULL THEN
    -- Preserve the scope error for a supplied tenant that does not own the ticket.
    SELECT tenant_id INTO ticket_scope FROM tickets WHERE id=NEW.ticket_id;
    IF NEW.tenant_id <> ticket_scope THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry tenant must match ticket';
    END IF;
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry ticket does not exist';
  END IF;
  IF (SELECT state FROM westy_workflows WHERE tenant_id=time_tenant_id AND ticket_id=time_ticket_id FOR UPDATE) = 'closed_no_action' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No time for a no-action closure';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_no_action_time_move$$
CREATE TRIGGER trg_westy_no_action_time_move BEFORE UPDATE ON time_entries
FOR EACH ROW BEGIN
  IF NOT (NEW.ticket_id <=> OLD.ticket_id) OR NOT (NEW.tenant_id <=> OLD.tenant_id) THEN
    IF (SELECT state FROM westy_workflows WHERE tenant_id=NEW.tenant_id AND ticket_id=NEW.ticket_id FOR UPDATE) = 'closed_no_action' THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No time for a no-action closure';
    END IF;
  END IF;
END$$

-- Publish the optional capability last. Legacy actions keep the original 025 readiness bit.
CREATE FUNCTION westy_close_no_action_schema_health() RETURNS TINYINT
READS SQL DATA SQL SECURITY DEFINER
BEGIN
  RETURN (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND
      ((table_name='westy_workflows' AND column_name='state' AND column_type='enum(''working'',''needs_human'',''resolved'',''human_owned'',''closed_no_action'')')
      OR (table_name='westy_workflow_receipts' AND column_name='action' AND column_type='enum(''claim'',''progress'',''escalate'',''resolve'',''resume'',''close_no_action'')'))) = 2
    AND EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND table_name='westy_workflows' AND constraint_name='ck_westy_no_action_evidence' AND enforced='YES')
    AND (NOT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ticket_work_log')
      OR EXISTS (SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND event_object_table='ticket_work_log'
        AND trigger_name='trg_westy_work_log_insert_takeover' AND action_timing='AFTER' AND event_manipulation='INSERT'
        AND action_statement LIKE '%human_owned%' AND action_statement LIKE '%NEW.source%'))
    AND (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND action_timing='BEFORE' AND
      ((trigger_name='trg_westy_no_action_start' AND event_object_table='westy_workflows' AND event_manipulation='INSERT'
        AND action_statement LIKE '%No-action closure requires an existing workflow%')
      OR (trigger_name='trg_westy_no_action_final' AND event_object_table='westy_workflows' AND event_manipulation='UPDATE'
        AND action_statement LIKE '%Westy no-action closure is final%')
      OR (trigger_name='trg_westy_no_action_outbox_insert' AND event_object_table='westy_billing_outbox' AND event_manipulation='INSERT'
        AND action_statement LIKE '%No billing for a no-action closure%')
      OR (trigger_name='trg_westy_no_action_time_insert' AND event_object_table='time_entries' AND event_manipulation='INSERT'
        AND action_order=1 AND action_statement LIKE CONCAT(
          '%IF NEW.tenant_id IS NULL THEN%SELECT tenant_id INTO ticket_scope FROM tickets WHERE id=NEW.ticket_id;%',
          'SET time_tenant_id = (SELECT id FROM tenants WHERE id=COALESCE(NEW.tenant_id,ticket_scope) FOR SHARE);%',
          'SET time_ticket_id = (SELECT id FROM tickets WHERE tenant_id=time_tenant_id AND id=NEW.ticket_id FOR UPDATE);%',
          'FROM westy_workflows WHERE tenant_id=time_tenant_id AND ticket_id=time_ticket_id FOR UPDATE) = ''closed_no_action'' THEN%',
          'SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT = ''No time for a no-action closure''%'))
      OR (trigger_name='trg_westy_no_action_time_move' AND event_object_table='time_entries' AND event_manipulation='UPDATE'
        AND action_statement LIKE '%No time for a no-action closure%'))) = 5;
END$$
DELIMITER ;

-- ticket_action_http_test.php splits here to exercise its 041 time-lock control before applying 042.
-- BEGIN WESTY SELF-RECOVERED CLOSURE (042)
-- 042: Terminal, non-billable closure when the original alert recovered before a repair.
-- Apply after 041 under the Safeharbor write freeze. Retain schema and receipts on code rollback.
SET SESSION lock_wait_timeout=60;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- DROP FUNCTION commits and removes routine grants. Keep the union of all captures
-- across connections until the final statement, including accounts already restored.
CREATE TABLE IF NOT EXISTS westy_042_execute_grantees (
  grantee_user CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  grantee_host CHAR(255) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  PRIMARY KEY (grantee_user,grantee_host)
) ENGINE=InnoDB;
INSERT IGNORE INTO westy_042_execute_grantees (grantee_user,grantee_host)
  SELECT User,Host FROM mysql.procs_priv
  WHERE Db=DATABASE() AND Routine_name='westy_close_no_action_schema_health'
    AND Routine_type='FUNCTION' AND FIND_IN_SET('Execute',Proc_priv)>0;

-- A disconnected attempt may have already dropped the old function. Supply a
-- zero-health target for its grant preflight only when the function is absent.
CREATE FUNCTION IF NOT EXISTS westy_close_no_action_schema_health() RETURNS TINYINT
DETERMINISTIC NO SQL SQL SECURITY INVOKER RETURN 0;

DELIMITER $$
DROP PROCEDURE IF EXISTS westy_042_restore_execute$$
CREATE PROCEDURE westy_042_restore_execute(IN restore_self_recovered BOOLEAN)
SQL SECURITY INVOKER
BEGIN
  DECLARE account_user CHAR(32) CHARACTER SET utf8mb4;
  DECLARE account_host CHAR(255) CHARACTER SET ascii;
  DECLARE quoted_account TEXT;
  DECLARE quoted_db TEXT;
  SET quoted_db = CONCAT('`',REPLACE(DATABASE(),'`','``'),'`');
  -- GRANT commits implicitly. Consume only a session copy of the durable capture.
  DROP TEMPORARY TABLE IF EXISTS westy_042_pending_grantees;
  CREATE TEMPORARY TABLE westy_042_pending_grantees LIKE westy_042_execute_grantees;
  INSERT INTO westy_042_pending_grantees (grantee_user,grantee_host)
    SELECT grantee_user,grantee_host FROM westy_042_execute_grantees;
  WHILE EXISTS (SELECT 1 FROM westy_042_pending_grantees) DO
    SELECT grantee_user,grantee_host INTO account_user,account_host FROM westy_042_pending_grantees
      ORDER BY grantee_user,grantee_host LIMIT 1;
    SET quoted_account = CONCAT(
      IF(account_user='',CHAR(39,39),CONCAT('`',REPLACE(account_user,'`','``'),'`')), '@',
      IF(account_host='',CHAR(39,39),CONCAT('`',REPLACE(account_host,'`','``'),'`')));
    SET @westy_042_grant = CONCAT('GRANT EXECUTE ON FUNCTION ',quoted_db,'.westy_close_no_action_schema_health TO ',quoted_account);
    PREPARE westy_042_stmt FROM @westy_042_grant;
    EXECUTE westy_042_stmt;
    DEALLOCATE PREPARE westy_042_stmt;
    IF restore_self_recovered THEN
      SET @westy_042_grant = CONCAT('GRANT EXECUTE ON FUNCTION ',quoted_db,'.westy_close_self_recovered_schema_health TO ',quoted_account);
      PREPARE westy_042_stmt FROM @westy_042_grant;
      EXECUTE westy_042_stmt;
      DEALLOCATE PREPARE westy_042_stmt;
    END IF;
    DELETE FROM westy_042_pending_grantees WHERE grantee_user=BINARY account_user AND grantee_host=account_host;
    IF ROW_COUNT() <> 1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '042 expected to consume exactly one pending grantee';
    END IF;
  END WHILE;
  DROP TEMPORARY TABLE westy_042_pending_grantees;
END$$
DELIMITER ;
-- Prove grant authority against every captured account while the old grants are intact.
CALL westy_042_restore_execute(FALSE);

-- A grant option scoped to the old function disappears on DROP. Prove the
-- invoker can grant on a freshly created routine as well. It can already call
-- this helper; its explicit EXECUTE is removed when the helper is dropped.
SET @westy_042_ddl = IF(EXISTS (SELECT 1 FROM westy_042_execute_grantees),
  'GRANT EXECUTE ON PROCEDURE westy_042_restore_execute TO CURRENT_USER()', 'DO 0');
PREPARE westy_042_stmt FROM @westy_042_ddl;
EXECUTE westy_042_stmt;
DEALLOCATE PREPARE westy_042_stmt;

DROP FUNCTION IF EXISTS westy_close_self_recovered_schema_health;
DROP FUNCTION IF EXISTS westy_close_no_action_schema_health;

ALTER TABLE westy_workflows
  MODIFY state ENUM('working','needs_human','resolved','human_owned','closed_no_action','closed_self_recovered') NOT NULL;

SET @westy_042_ddl = IF(EXISTS (SELECT 1 FROM information_schema.table_constraints
  WHERE constraint_schema=DATABASE() AND table_name='westy_workflows' AND constraint_name='ck_westy_self_recovered_evidence'),
  'DO 0', 'ALTER TABLE westy_workflows ADD CONSTRAINT ck_westy_self_recovered_evidence CHECK (
    state <> ''closed_self_recovered'' OR (evidence_sha256 IS NOT NULL AND evidence_sha256 REGEXP ''^[0-9a-f]{64}$''
      AND job_id IS NULL AND job_completed_at IS NULL AND alert_resolved_at IS NOT NULL
      AND closed_at IS NOT NULL AND alert_resolved_at < closed_at))');
PREPARE westy_042_stmt FROM @westy_042_ddl;
EXECUTE westy_042_stmt;
DEALLOCATE PREPARE westy_042_stmt;

DELIMITER $$
DROP TRIGGER IF EXISTS trg_westy_no_action_start$$
CREATE TRIGGER trg_westy_no_action_start BEFORE INSERT ON westy_workflows
FOR EACH ROW BEGIN
  IF NEW.state IN ('closed_no_action','closed_self_recovered') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No-action closure requires an existing workflow';
  END IF;
END$$
-- The takeover triggers in 025 and 039 all write the same three fields. Keep their
-- behavior for every earlier state, and let staff continue editing the closed ticket.
DROP TRIGGER IF EXISTS trg_westy_no_action_final$$
CREATE TRIGGER trg_westy_no_action_final BEFORE UPDATE ON westy_workflows
FOR EACH ROW BEGIN
  IF OLD.state IN ('closed_no_action','closed_self_recovered') THEN
    IF NEW.state = 'human_owned' THEN
      SET NEW.state = OLD.state, NEW.version = OLD.version, NEW.updated_at = OLD.updated_at;
    END IF;
    IF NEW.state <> OLD.state OR NEW.version <> OLD.version OR NEW.updated_at <> OLD.updated_at
      OR NOT (BINARY NEW.summary <=> BINARY OLD.summary) OR NOT (NEW.evidence_sha256 <=> OLD.evidence_sha256)
      OR NOT (NEW.job_id <=> OLD.job_id) OR NOT (NEW.job_completed_at <=> OLD.job_completed_at)
      OR NOT (NEW.alert_resolved_at <=> OLD.alert_resolved_at) OR NOT (NEW.closed_at <=> OLD.closed_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Westy no-action closure is final';
    END IF;
  ELSEIF NEW.state IN ('closed_no_action','closed_self_recovered') THEN
    IF EXISTS (SELECT 1 FROM westy_billing_outbox WHERE tenant_id=OLD.tenant_id AND workflow_id=OLD.id FOR SHARE)
      OR EXISTS (SELECT 1 FROM time_entries WHERE tenant_id=OLD.tenant_id AND ticket_id=OLD.ticket_id FOR SHARE) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No-action closure requires a ticket without billing or time';
    END IF;
  END IF;
END$$

-- Lock the same workflow row as closure. A delayed insert must see the winning
-- state even if its transaction already has an older consistent-read snapshot.
DROP TRIGGER IF EXISTS trg_westy_no_action_outbox_insert$$
CREATE TRIGGER trg_westy_no_action_outbox_insert BEFORE INSERT ON westy_billing_outbox
FOR EACH ROW BEGIN
  IF (SELECT state FROM westy_workflows WHERE tenant_id=NEW.tenant_id AND id=NEW.workflow_id FOR SHARE) IN ('closed_no_action','closed_self_recovered') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No billing for a no-action closure';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_no_action_time_insert$$
CREATE TRIGGER trg_westy_no_action_time_insert BEFORE INSERT ON time_entries
FOR EACH ROW PRECEDES trg_time_entries_before_insert
BEGIN
  DECLARE time_tenant_id INT UNSIGNED;
  DECLARE time_ticket_id INT UNSIGNED;
  DECLARE ticket_scope INT UNSIGNED;
  -- The five-column writer omits tenant_id. Discover its scope with an ordinary
  -- SELECT. A ticket read inside a stored SET can take a record lock here.
  IF NEW.tenant_id IS NULL THEN
    SELECT tenant_id INTO ticket_scope FROM tickets WHERE id=NEW.ticket_id;
  END IF;
  SET time_tenant_id = (SELECT id FROM tenants WHERE id=COALESCE(NEW.tenant_id,ticket_scope) FOR SHARE);
  SET time_ticket_id = (SELECT id FROM tickets WHERE tenant_id=time_tenant_id AND id=NEW.ticket_id FOR UPDATE);
  IF time_ticket_id IS NULL THEN
    -- Preserve the scope error for a supplied tenant that does not own the ticket.
    SELECT tenant_id INTO ticket_scope FROM tickets WHERE id=NEW.ticket_id;
    IF NEW.tenant_id <> ticket_scope THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry tenant must match ticket';
    END IF;
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Time entry ticket does not exist';
  END IF;
  IF (SELECT state FROM westy_workflows WHERE tenant_id=time_tenant_id AND ticket_id=time_ticket_id FOR UPDATE) IN ('closed_no_action','closed_self_recovered') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No time for a no-action closure';
  END IF;
END$$
DROP TRIGGER IF EXISTS trg_westy_no_action_time_move$$
CREATE TRIGGER trg_westy_no_action_time_move BEFORE UPDATE ON time_entries
FOR EACH ROW BEGIN
  IF NOT (NEW.ticket_id <=> OLD.ticket_id) OR NOT (NEW.tenant_id <=> OLD.tenant_id) THEN
    IF (SELECT state FROM westy_workflows WHERE tenant_id=NEW.tenant_id AND ticket_id=NEW.ticket_id FOR UPDATE) IN ('closed_no_action','closed_self_recovered') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No time for a no-action closure';
    END IF;
  END IF;
END$$

CREATE FUNCTION westy_close_no_action_schema_health() RETURNS TINYINT
READS SQL DATA SQL SECURITY DEFINER
BEGIN
  RETURN (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND
      ((table_name='westy_workflows' AND column_name='state' AND column_type='enum(''working'',''needs_human'',''resolved'',''human_owned'',''closed_no_action'',''closed_self_recovered'')')
      OR (table_name='westy_workflow_receipts' AND column_name='action' AND column_type='enum(''claim'',''progress'',''escalate'',''resolve'',''resume'',''close_no_action'')'))) = 2
    AND EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND table_name='westy_workflows' AND constraint_name='ck_westy_no_action_evidence' AND enforced='YES')
    AND (NOT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ticket_work_log')
      OR EXISTS (SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND event_object_table='ticket_work_log'
        AND trigger_name='trg_westy_work_log_insert_takeover' AND action_timing='AFTER' AND event_manipulation='INSERT'
        AND action_statement LIKE '%human_owned%' AND action_statement LIKE '%NEW.source%'))
    AND (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND action_timing='BEFORE' AND
      ((trigger_name='trg_westy_no_action_start' AND event_object_table='westy_workflows' AND event_manipulation='INSERT'
        AND action_statement LIKE '%No-action closure requires an existing workflow%')
      OR (trigger_name='trg_westy_no_action_final' AND event_object_table='westy_workflows' AND event_manipulation='UPDATE'
        AND action_statement LIKE '%Westy no-action closure is final%')
      OR (trigger_name='trg_westy_no_action_outbox_insert' AND event_object_table='westy_billing_outbox' AND event_manipulation='INSERT'
        AND action_statement LIKE '%No billing for a no-action closure%')
      OR (trigger_name='trg_westy_no_action_time_insert' AND event_object_table='time_entries' AND event_manipulation='INSERT'
        AND action_order=1 AND action_statement LIKE CONCAT(
          '%IF NEW.tenant_id IS NULL THEN%SELECT tenant_id INTO ticket_scope FROM tickets WHERE id=NEW.ticket_id;%',
          'SET time_tenant_id = (SELECT id FROM tenants WHERE id=COALESCE(NEW.tenant_id,ticket_scope) FOR SHARE);%',
          'SET time_ticket_id = (SELECT id FROM tickets WHERE tenant_id=time_tenant_id AND id=NEW.ticket_id FOR UPDATE);%',
          'FROM westy_workflows WHERE tenant_id=time_tenant_id AND ticket_id=time_ticket_id FOR UPDATE) IN (''closed_no_action'',''closed_self_recovered'') THEN%',
          'SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT = ''No time for a no-action closure''%'))
      OR (trigger_name='trg_westy_no_action_time_move' AND event_object_table='time_entries' AND event_manipulation='UPDATE'
        AND action_statement LIKE '%No time for a no-action closure%'))) = 5;
END$$

CREATE FUNCTION westy_close_self_recovered_schema_health() RETURNS TINYINT
READS SQL DATA SQL SECURITY DEFINER
BEGIN
  RETURN westy_close_no_action_schema_health() = 1
    AND EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE()
      AND table_name='westy_workflows' AND constraint_name='ck_westy_self_recovered_evidence' AND enforced='YES')
    AND (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema=DATABASE()
      AND trigger_name IN ('trg_westy_no_action_start','trg_westy_no_action_final','trg_westy_no_action_outbox_insert',
        'trg_westy_no_action_time_insert','trg_westy_no_action_time_move')
      AND action_statement LIKE '%closed_self_recovered%') = 5;
END$$

DELIMITER ;
CALL westy_042_restore_execute(TRUE);
DROP PROCEDURE westy_042_restore_execute;
DROP TABLE westy_042_execute_grantees;
