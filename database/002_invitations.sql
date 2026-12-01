-- GuardPay migration 002: invitations, registration codes, approval, OTP, password reset
--
-- Requires 001_foundation.sql. Back up the database first and run this file once.
-- Backward compatible: nothing is dropped or renamed, and `users.active` stays
-- the switch that decides who can sign in.
--
-- How the pieces fit:
--   * users.active   = may this account sign in right now (1/0). Existing code reads it.
--   * users.status   = why: pending (awaiting approval), active, rejected, suspended.
--                      Rule kept by the application: status <> 'active' means active = 0.
--   * Tokens and codes are never stored in the clear. Only a SHA-256 hash is kept,
--     so a leaked database cannot be used to accept an invitation.

-- ---------------------------------------------------------------------------
-- 1. Account status, approval trail, profile photo
-- ---------------------------------------------------------------------------
ALTER TABLE users
    ADD COLUMN status            ENUM('active','pending','rejected','suspended') NOT NULL DEFAULT 'active' AFTER active,
    ADD COLUMN photo_path        VARCHAR(255) NULL AFTER phone,
    ADD COLUMN email_verified_at TIMESTAMP    NULL DEFAULT NULL,
    ADD COLUMN approved_by       INT UNSIGNED NULL,
    ADD COLUMN approved_at       TIMESTAMP    NULL DEFAULT NULL,
    ADD KEY idx_users_status (company_id, status),
    ADD CONSTRAINT fk_users_approved_by FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL;

-- Existing accounts: signed-in-able ones are active, switched-off ones are suspended.
UPDATE users SET status = IF(active = 1, 'active', 'suspended');

-- ---------------------------------------------------------------------------
-- 2. Invitations (the primary way people join)
-- ---------------------------------------------------------------------------
-- A supervisor invites a guard (guard_id points at the record they already
-- created). An admin invites a supervisor or manager (email required).
CREATE TABLE user_invitations (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id      INT UNSIGNED NOT NULL,
    invited_by      INT UNSIGNED NOT NULL,
    role            ENUM('supervisor','manager','guard') NOT NULL,
    access_role_id  INT UNSIGNED NULL,
    guard_id        INT UNSIGNED NULL,
    name            VARCHAR(120) NOT NULL,
    email           VARCHAR(190) NULL,
    phone           VARCHAR(30)  NULL,
    token_hash      CHAR(64)     NOT NULL,
    expires_at      DATETIME     NOT NULL,
    accepted_at     DATETIME     NULL DEFAULT NULL,
    accepted_user_id INT UNSIGNED NULL,
    revoked_at      DATETIME     NULL DEFAULT NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invitations_token (token_hash),
    KEY idx_invitations_company (company_id, created_at),
    KEY idx_invitations_guard (guard_id),
    CONSTRAINT fk_inv_company FOREIGN KEY (company_id)       REFERENCES companies (id),
    CONSTRAINT fk_inv_by      FOREIGN KEY (invited_by)       REFERENCES users (id),
    CONSTRAINT fk_inv_role    FOREIGN KEY (access_role_id)   REFERENCES access_roles (id) ON DELETE SET NULL,
    CONSTRAINT fk_inv_guard   FOREIGN KEY (guard_id)         REFERENCES guards (id) ON DELETE CASCADE,
    CONSTRAINT fk_inv_user    FOREIGN KEY (accepted_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sites a supervisor or manager invitation grants. Copied to supervisor_sites on acceptance.
CREATE TABLE user_invitation_sites (
    invitation_id INT UNSIGNED NOT NULL,
    site_id       INT UNSIGNED NOT NULL,
    PRIMARY KEY (invitation_id, site_id),
    CONSTRAINT fk_invs_inv  FOREIGN KEY (invitation_id) REFERENCES user_invitations (id) ON DELETE CASCADE,
    CONSTRAINT fk_invs_site FOREIGN KEY (site_id)       REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 3. Site registration codes (the alternative way guards join)
-- ---------------------------------------------------------------------------
-- Bound to one company and site, expiring, use-limited and revocable. Anyone who
-- registers with a code lands as pending and needs approval before they can sign in.
CREATE TABLE registration_codes (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT UNSIGNED NOT NULL,
    site_id    INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    code_hash  CHAR(64)     NOT NULL,
    code_hint  VARCHAR(8)   NOT NULL,
    max_uses   SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    used_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME     NOT NULL,
    revoked_at DATETIME     NULL DEFAULT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_regcodes_hash (code_hash),
    KEY idx_regcodes_site (site_id),
    CONSTRAINT fk_rc_company FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT fk_rc_site    FOREIGN KEY (site_id)    REFERENCES sites (id) ON DELETE CASCADE,
    CONSTRAINT fk_rc_by      FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 4. Email OTP and password reset
-- ---------------------------------------------------------------------------
-- One row per code sent. attempts and last_sent_at back the attempt limit and the
-- resend cooldown. user_id is NULL while someone is still registering.
CREATE TABLE otp_verifications (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      INT UNSIGNED NULL,
    email        VARCHAR(190) NOT NULL,
    purpose      ENUM('registration','login','password_reset') NOT NULL,
    code_hash    VARCHAR(255) NOT NULL,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at   DATETIME     NOT NULL,
    verified_at  DATETIME     NULL DEFAULT NULL,
    last_sent_at DATETIME     NOT NULL,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_otp_lookup (email, purpose, created_at),
    CONSTRAINT fk_otp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE password_resets (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    INT UNSIGNED NOT NULL,
    token_hash CHAR(64)     NOT NULL,
    expires_at DATETIME     NOT NULL,
    used_at    DATETIME     NULL DEFAULT NULL,
    ip_address VARCHAR(45)  NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pwreset_token (token_hash),
    KEY idx_pwreset_user (user_id),
    CONSTRAINT fk_pwreset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 5. Supervisors can invite and approve guards (their own sites only, enforced in code)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO access_role_permissions (access_role_id, permission_code)
SELECT ar.id, p.code
FROM access_roles ar
JOIN permissions p ON p.code IN ('guards.view', 'guards.create', 'guards.approve')
WHERE ar.name = 'Supervisor' AND ar.is_system = 1;

-- ---------------------------------------------------------------------------
-- 6. Record it
-- ---------------------------------------------------------------------------
INSERT INTO schema_migrations (version) VALUES ('002_invitations');

-- ---------------------------------------------------------------------------
-- Rollback (comments on purpose; restoring the backup is the safer route)
-- ---------------------------------------------------------------------------
-- DROP TABLE password_resets, otp_verifications, registration_codes, user_invitation_sites, user_invitations;
-- ALTER TABLE users DROP FOREIGN KEY fk_users_approved_by, DROP INDEX idx_users_status,
--     DROP COLUMN status, DROP COLUMN photo_path, DROP COLUMN email_verified_at,
--     DROP COLUMN approved_by, DROP COLUMN approved_at;
-- DELETE FROM access_role_permissions WHERE permission_code IN ('guards.view','guards.create','guards.approve')
--     AND access_role_id IN (SELECT id FROM access_roles WHERE name = 'Supervisor' AND is_system = 1);
-- DELETE FROM schema_migrations WHERE version = '002_invitations';
