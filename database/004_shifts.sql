-- GuardPay migration 004: multiple site assignments and shift scheduling (Phase 3)
--
-- Requires 001, 002 and 003. Back up the database first and run this file once.
-- MySQL DDL is not transactional: if a statement fails halfway, stop and restore the
-- backup rather than re-running the file.
--
-- Backward compatible: nothing is dropped or renamed, and no existing row changes
-- except two permission descriptions and the company default grace period.
--
-- How the pieces fit:
--   * guards.site_id stays the guard's HOME site. Payroll and the daily register still read it.
--   * guard_sites lists the ADDITIONAL sites a guard may be rostered at. A guard's full set of
--     sites is "home site + guard_sites", worked out in src/scheduling.php, so nothing has to
--     be kept in sync when a guard is added or moved by the older pages.
--   * shifts are definitions that belong to ONE site (Morning at Head Office, ...). A shift's
--     site never changes after it is created.
--   * shift_assignments is the roster: guard + shift + site + date. This is what authorises
--     a guard to clock in at a site (Phase 4). Being linked to a site is not enough.
--   * One assignment per guard per day (UNIQUE guard_id, work_date), because attendance and
--     payroll are still one record per guard per day. Overlap across midnight (a night shift
--     running into the next morning) is checked by the application using real timestamps.
--   * Assignments are cancelled, never deleted, so the roster history and the audit trail
--     stay intact. A cancelled row is reused if the same guard is rostered again that day.

-- ---------------------------------------------------------------------------
-- 1. Company default grace period (lateness = shift start + grace; used from Phase 5)
-- ---------------------------------------------------------------------------
ALTER TABLE companies
    ADD COLUMN grace_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 10 AFTER late_pay_percent;

-- ---------------------------------------------------------------------------
-- 2. Additional sites per guard
-- ---------------------------------------------------------------------------
CREATE TABLE guard_sites (
    guard_id    INT UNSIGNED NOT NULL,
    site_id     INT UNSIGNED NOT NULL,
    assigned_by INT UNSIGNED NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (guard_id, site_id),
    KEY idx_gs_site (site_id),
    CONSTRAINT fk_gs_guard FOREIGN KEY (guard_id)    REFERENCES guards (id) ON DELETE CASCADE,
    CONSTRAINT fk_gs_site  FOREIGN KEY (site_id)     REFERENCES sites (id)  ON DELETE CASCADE,
    CONSTRAINT fk_gs_by    FOREIGN KEY (assigned_by) REFERENCES users (id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 3. Shift definitions
-- ---------------------------------------------------------------------------
-- end_time earlier than start_time means the shift crosses midnight (22:00 to 06:00).
-- grace_minutes NULL means "use the company default". Shifts are deactivated, never deleted.
CREATE TABLE shifts (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id    INT UNSIGNED NOT NULL,
    site_id       INT UNSIGNED NOT NULL,
    name          VARCHAR(80)  NOT NULL,
    start_time    TIME         NOT NULL,
    end_time      TIME         NOT NULL,
    grace_minutes SMALLINT UNSIGNED NULL,
    break_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    active        TINYINT(1)   NOT NULL DEFAULT 1,
    created_by    INT UNSIGNED NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shifts_site_name (site_id, name),
    KEY idx_shifts_company (company_id, active),
    CONSTRAINT fk_shifts_company FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT fk_shifts_site    FOREIGN KEY (site_id)    REFERENCES sites (id),
    CONSTRAINT fk_shifts_by      FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 4. The roster: guard + shift + site + date
-- ---------------------------------------------------------------------------
-- work_date is the day the shift STARTS. A 22:00 to 06:00 shift on 2026-12-05 is one
-- assignment dated 2026-12-05, even though it ends on the 6th.
-- series_key groups the rows made by one "repeat" request so a supervisor can cancel
-- "this day and every later day" in one step.
CREATE TABLE shift_assignments (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id   INT UNSIGNED NOT NULL,
    guard_id     INT UNSIGNED NOT NULL,
    shift_id     INT UNSIGNED NOT NULL,
    site_id      INT UNSIGNED NOT NULL,
    work_date    DATE         NOT NULL,
    series_key   CHAR(16)     NULL,
    assigned_by  INT UNSIGNED NULL,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at DATETIME     NULL DEFAULT NULL,
    cancelled_by INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sa_guard_date (guard_id, work_date),
    KEY idx_sa_site_date (site_id, work_date),
    KEY idx_sa_shift_date (shift_id, work_date),
    KEY idx_sa_company_date (company_id, work_date),
    KEY idx_sa_series (series_key),
    CONSTRAINT fk_sa_company  FOREIGN KEY (company_id)   REFERENCES companies (id),
    CONSTRAINT fk_sa_guard    FOREIGN KEY (guard_id)     REFERENCES guards (id) ON DELETE CASCADE,
    CONSTRAINT fk_sa_shift    FOREIGN KEY (shift_id)     REFERENCES shifts (id),
    CONSTRAINT fk_sa_site     FOREIGN KEY (site_id)      REFERENCES sites (id),
    CONSTRAINT fk_sa_by       FOREIGN KEY (assigned_by)  REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_sa_cancelby FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 5. Permissions
-- ---------------------------------------------------------------------------
--   shifts.view    see shifts and the roster at your sites
--   shifts.manage  create and edit shift definitions (already existed)
--   shifts.assign  roster guards onto shifts at your sites, and cancel rostered days
-- Site assignment uses the existing guards.edit permission.
INSERT INTO permissions (code, label, module, description) VALUES
 ('shifts.view',   'View shifts and roster',  'shifts', 'See shift definitions and who is rostered at permitted sites'),
 ('shifts.assign', 'Roster guards on shifts', 'shifts', 'Assign guards to shifts and cancel rostered days at permitted sites');

UPDATE permissions
   SET label = 'Manage shift definitions',
       description = 'Create and edit shifts: times, grace period and break'
 WHERE code = 'shifts.manage';

-- Defaults, per company. Admins need no rows (they hold every permission), but the Admin
-- role is filled in for completeness.
--   Manager and Supervisor: see the roster and roster guards at their own sites.
--   Supervisors do not define shifts; admins and managers do.
-- Revoke shifts.assign from the Supervisor role if you want supervisors to view only.
INSERT IGNORE INTO access_role_permissions (access_role_id, permission_code)
SELECT ar.id, p.code
FROM access_roles ar
JOIN permissions p ON p.code IN ('shifts.view', 'shifts.assign')
WHERE ar.is_system = 1 AND ar.name IN ('Admin', 'Manager', 'Supervisor');

-- ---------------------------------------------------------------------------
-- 6. Record it
-- ---------------------------------------------------------------------------
INSERT INTO schema_migrations (version) VALUES ('004_shifts');

-- ---------------------------------------------------------------------------
-- Rollback (comments on purpose; restoring the backup is the safer route)
-- ---------------------------------------------------------------------------
-- DROP TABLE shift_assignments, shifts, guard_sites;
-- ALTER TABLE companies DROP COLUMN grace_minutes;
-- DELETE FROM permissions WHERE code IN ('shifts.view', 'shifts.assign');   -- cascades to role rows
-- UPDATE permissions SET label = 'Manage shifts', description = 'Create shifts and assign guards' WHERE code = 'shifts.manage';
-- DELETE FROM schema_migrations WHERE version = '004_shifts';
