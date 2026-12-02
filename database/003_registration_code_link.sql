-- GuardPay migration 003: link a pending account to the registration code it used
--
-- Requires 001 and 002. Back up the database first and run this file once.
--
-- Why: a guard who registers with a site code has no guard record yet (an invited guard
-- does: the supervisor created it first). The app creates one at registration time but
-- keeps it INACTIVE, so an unapproved stranger never shows up in the daily register or in
-- payroll. This column tells approvals.php which pending accounts came from a code:
--   approve -> the guard record is switched on
--   reject  -> the guard record is deleted along with the pending account
-- Backward compatible: nothing is dropped or renamed. Existing rows get NULL.

ALTER TABLE users
    ADD COLUMN registration_code_id INT UNSIGNED NULL AFTER approved_at,
    ADD CONSTRAINT fk_users_regcode FOREIGN KEY (registration_code_id)
        REFERENCES registration_codes (id) ON DELETE SET NULL;

INSERT INTO schema_migrations (version) VALUES ('003_registration_code_link');

-- Rollback (comments on purpose; restoring the backup is the safer route)
-- ALTER TABLE users DROP FOREIGN KEY fk_users_regcode, DROP COLUMN registration_code_id;
-- DELETE FROM schema_migrations WHERE version = '003_registration_code_link';
