-- 041: Terminal, non-billable read-only closure. Apply after 036.
-- Apply or replay under the Safeharbor write freeze. After 041, roll forward with the schema and rows intact.
-- The runtime needs EXECUTE only on the new health routine in addition to its existing grants.
SET SESSION lock_wait_timeout=60;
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
