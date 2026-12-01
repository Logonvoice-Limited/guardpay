-- GuardPay migration 001: foundation (permissions, access roles, auth columns, audit)
--
-- BEFORE YOU RUN: export a full backup of the database from phpMyAdmin.
-- Run ONCE, against the existing production database (schema v1 already in place).
-- MySQL DDL is not transactional, so if a statement fails halfway, stop and
-- restore the backup rather than re-running the file.
--
-- Backward compatible: the current PHP code keeps working after this runs.
--   * users.role keeps 'admin' and 'supervisor'; new values are only appended.
--   * email stays unique but becomes optional (guards may not have one).
--   * No existing column or table is dropped or renamed.
--   * The pay-grade table `roles` is untouched. The new permission roles live in
--     `access_roles` so the two concepts never get mixed up.

-- ---------------------------------------------------------------------------
-- 1. Migration bookkeeping
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
    version    VARCHAR(60) NOT NULL,
    applied_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 2. Permissions
-- ---------------------------------------------------------------------------
-- Global catalogue of what the system can check. Code, not company data.
CREATE TABLE permissions (
    code        VARCHAR(60)  NOT NULL,
    label       VARCHAR(120) NOT NULL,
    module      VARCHAR(40)  NOT NULL,
    description VARCHAR(255) NULL,
    PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A named bundle of permissions, per company. is_system roles are the four
-- defaults (cannot be deleted); admins can create more.
CREATE TABLE access_roles (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id  INT UNSIGNED NOT NULL,
    name        VARCHAR(80)  NOT NULL,
    description VARCHAR(255) NULL,
    is_system   TINYINT(1)   NOT NULL DEFAULT 0,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_access_roles_company_name (company_id, name),
    CONSTRAINT fk_ar_company FOREIGN KEY (company_id) REFERENCES companies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE access_role_permissions (
    access_role_id  INT UNSIGNED NOT NULL,
    permission_code VARCHAR(60)  NOT NULL,
    PRIMARY KEY (access_role_id, permission_code),
    CONSTRAINT fk_arp_role FOREIGN KEY (access_role_id)  REFERENCES access_roles (id) ON DELETE CASCADE,
    CONSTRAINT fk_arp_perm FOREIGN KEY (permission_code) REFERENCES permissions (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO permissions (code, label, module, description) VALUES
 ('attendance.view',      'View attendance',            'attendance', 'See attendance records for permitted sites'),
 ('attendance.mark',      'Mark attendance',            'attendance', 'Mark attendance manually for guards at permitted sites'),
 ('attendance.correct',   'Correct attendance',         'attendance', 'Edit existing attendance records (always audited)'),
 ('attendance.exception', 'Record offline exceptions',  'attendance', 'Record a supervisor-assisted or offline clocking with a reason'),
 ('guards.view',          'View guards',                'people',     'See guard profiles at permitted sites'),
 ('guards.create',        'Create guards',              'people',     'Add guard records and send invitations'),
 ('guards.edit',          'Edit guards',                'people',     'Change guard details, sites and status'),
 ('guards.approve',       'Approve registrations',      'people',     'Approve or reject newly registered guards'),
 ('users.manage',         'Manage staff accounts',      'people',     'Create and manage managers and supervisors'),
 ('roles.manage',         'Manage access roles',        'people',     'Create custom roles and assign permissions'),
 ('sites.manage',         'Manage sites',               'sites',      'Create sites, geofence and QR settings'),
 ('shifts.manage',        'Manage shifts',              'shifts',     'Create shifts and assign guards'),
 ('leave.approve',        'Approve leave',              'leave',      'Approve or reject leave requests'),
 ('reports.view',         'View reports',               'reports',    'Open attendance and operational reports'),
 ('payroll.view',         'View payroll',               'payroll',    'See earnings and monthly summaries'),
 ('payroll.manage',       'Manage payroll',             'payroll',    'Lock months, export payroll, change rates'),
 ('settings.manage',      'Manage settings',            'settings',   'Change company-wide configuration'),
 ('audit.view',           'View audit log',             'settings',   'Read the audit trail'),
 ('self.attendance',      'Own attendance',             'self',       'Clock in/out and see own history'),
 ('self.leave',           'Own leave',                  'self',       'Request leave and see own requests');

-- ---------------------------------------------------------------------------
-- 3. Users: username login, optional email, PIN, access role
-- ---------------------------------------------------------------------------
ALTER TABLE users
    MODIFY role ENUM('admin','supervisor','manager','guard') NOT NULL,
    MODIFY email VARCHAR(190) NULL,
    ADD COLUMN username       VARCHAR(60)  NULL AFTER email,
    ADD COLUMN phone          VARCHAR(30)  NULL AFTER username,
    ADD COLUMN pin_hash       VARCHAR(255) NULL AFTER password_hash,
    ADD COLUMN access_role_id INT UNSIGNED NULL AFTER role,
    ADD COLUMN last_login_at  TIMESTAMP    NULL DEFAULT NULL,
    ADD UNIQUE KEY uq_users_username (username),
    ADD KEY idx_users_access_role (access_role_id),
    ADD CONSTRAINT fk_users_access_role FOREIGN KEY (access_role_id) REFERENCES access_roles (id) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- 4. Guards: link to a login account (a guard stays a record until invited)
-- ---------------------------------------------------------------------------
ALTER TABLE guards
    ADD COLUMN user_id       INT UNSIGNED NULL AFTER company_id,
    ADD COLUMN employee_code VARCHAR(40)  NULL AFTER name,
    ADD UNIQUE KEY uq_guards_user (user_id),
    ADD UNIQUE KEY uq_guards_company_code (company_id, employee_code),
    ADD CONSTRAINT fk_guards_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- 5. Audit trail and login throttling
-- ---------------------------------------------------------------------------
CREATE TABLE audit_logs (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id  INT UNSIGNED NULL,
    user_id     INT UNSIGNED NULL,
    action      VARCHAR(60)  NOT NULL,
    entity_type VARCHAR(40)  NULL,
    entity_id   BIGINT UNSIGNED NULL,
    details     TEXT         NULL,
    ip_address  VARCHAR(45)  NULL,
    user_agent  VARCHAR(255) NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_company_time (company_id, created_at),
    KEY idx_audit_user (user_id),
    KEY idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Failed and successful sign-ins, used to slow down password and PIN guessing.
CREATE TABLE login_attempts (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    identifier VARCHAR(190) NOT NULL,
    ip_address VARCHAR(45)  NOT NULL,
    success    TINYINT(1)   NOT NULL DEFAULT 0,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_la_identifier_time (identifier, created_at),
    KEY idx_la_ip_time (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 6. Default access roles for every existing company
-- ---------------------------------------------------------------------------
INSERT INTO access_roles (company_id, name, description, is_system)
SELECT c.id, r.name, r.description, 1
FROM companies c
CROSS JOIN (
    SELECT 'Admin'      AS name, 'Full company control'                          AS description UNION ALL
    SELECT 'Manager',            'Custom operational access set by the admin'                   UNION ALL
    SELECT 'Supervisor',         'Attendance and workers at assigned sites'                     UNION ALL
    SELECT 'Guard',              'Personal attendance, schedule and leave'
) r;

-- Admin: everything except the guard self-service permissions.
INSERT INTO access_role_permissions (access_role_id, permission_code)
SELECT ar.id, p.code
FROM access_roles ar
JOIN permissions p ON p.module <> 'self'
WHERE ar.name = 'Admin' AND ar.is_system = 1;

-- Manager: sensible starting point, no payroll. Admins adjust per company.
INSERT INTO access_role_permissions (access_role_id, permission_code)
SELECT ar.id, p.code
FROM access_roles ar
JOIN permissions p ON p.code IN (
    'attendance.view','attendance.mark','attendance.correct','attendance.exception',
    'guards.view','guards.create','guards.edit','guards.approve',
    'shifts.manage','leave.approve','reports.view'
)
WHERE ar.name = 'Manager' AND ar.is_system = 1;

-- Supervisor: exactly what supervisors can do today (dashboard + daily register).
-- Registration approval and leave approval are added in the invitations phase.
INSERT INTO access_role_permissions (access_role_id, permission_code)
SELECT ar.id, p.code
FROM access_roles ar
JOIN permissions p ON p.code IN ('attendance.view','attendance.mark')
WHERE ar.name = 'Supervisor' AND ar.is_system = 1;

INSERT INTO access_role_permissions (access_role_id, permission_code)
SELECT ar.id, p.code
FROM access_roles ar
JOIN permissions p ON p.module = 'self'
WHERE ar.name = 'Guard' AND ar.is_system = 1;

-- Point every existing user at the matching default role.
UPDATE users u
JOIN access_roles ar
  ON ar.company_id = u.company_id AND ar.is_system = 1
 AND ar.name = CASE u.role
        WHEN 'admin'      THEN 'Admin'
        WHEN 'supervisor' THEN 'Supervisor'
        WHEN 'manager'    THEN 'Manager'
        WHEN 'guard'      THEN 'Guard'
     END
SET u.access_role_id = ar.id;

-- ---------------------------------------------------------------------------
-- 7. Record it
-- ---------------------------------------------------------------------------
INSERT INTO schema_migrations (version) VALUES ('001_foundation');

-- ---------------------------------------------------------------------------
-- Rollback (only if nothing has used the new columns yet). Kept as a comment on
-- purpose; restoring the pre-migration backup is the safer route.
-- ---------------------------------------------------------------------------
-- ALTER TABLE guards DROP FOREIGN KEY fk_guards_user,
--     DROP INDEX uq_guards_user, DROP INDEX uq_guards_company_code,
--     DROP COLUMN user_id, DROP COLUMN employee_code;
-- ALTER TABLE users DROP FOREIGN KEY fk_users_access_role,
--     DROP INDEX uq_users_username, DROP INDEX idx_users_access_role,
--     DROP COLUMN username, DROP COLUMN phone, DROP COLUMN pin_hash,
--     DROP COLUMN access_role_id, DROP COLUMN last_login_at,
--     MODIFY email VARCHAR(190) NOT NULL,
--     MODIFY role ENUM('admin','supervisor') NOT NULL;
-- DROP TABLE login_attempts, audit_logs, access_role_permissions, access_roles, permissions, schema_migrations;
