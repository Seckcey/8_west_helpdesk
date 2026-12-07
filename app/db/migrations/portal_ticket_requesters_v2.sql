-- Apply with deploy.sh --migrate. Previous code names its INSERT columns and runs unchanged.
-- Only new portal requests can supply an email. Existing attribution stays immutable.
SET @portal_requester_email_ddl = IF(EXISTS (
  SELECT 1 FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'portal_ticket_requesters'
    AND column_name = 'requester_email' AND column_type = 'varchar(320)'
    AND character_set_name = 'utf8mb4' AND is_nullable = 'YES'
), 'DO 0', 'ALTER TABLE portal_ticket_requesters ADD COLUMN requester_email VARCHAR(320) CHARACTER SET utf8mb4 NULL AFTER identity_tenant_slug');
PREPARE portal_requester_email_stmt FROM @portal_requester_email_ddl;
EXECUTE portal_requester_email_stmt;
DEALLOCATE PREPARE portal_requester_email_stmt;
