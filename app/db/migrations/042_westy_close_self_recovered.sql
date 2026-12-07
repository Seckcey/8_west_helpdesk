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
