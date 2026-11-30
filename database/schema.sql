-- GuardPay schema v1
-- Run once in phpMyAdmin (or the mysql CLI) against an EMPTY database.

CREATE TABLE companies (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name               VARCHAR(150) NOT NULL,
    default_daily_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    late_pay_percent   DECIMAL(5,2)  NOT NULL DEFAULT 100.00,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id    INT UNSIGNED NOT NULL,
    name          VARCHAR(120) NOT NULL,
    email         VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin','supervisor') NOT NULL,
    active        TINYINT(1) NOT NULL DEFAULT 1,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_company (company_id),
    CONSTRAINT fk_users_company FOREIGN KEY (company_id) REFERENCES companies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sites (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT UNSIGNED NOT NULL,
    name       VARCHAR(120) NOT NULL,
    daily_rate DECIMAL(10,2) NULL,
    active     TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sites_company_name (company_id, name),
    CONSTRAINT fk_sites_company FOREIGN KEY (company_id) REFERENCES companies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE supervisor_sites (
    user_id INT UNSIGNED NOT NULL,
    site_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, site_id),
    CONSTRAINT fk_ss_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_ss_site FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE roles (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT UNSIGNED NOT NULL,
    name       VARCHAR(120) NOT NULL,
    daily_rate DECIMAL(10,2) NULL,
    active     TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_company_name (company_id, name),
    CONSTRAINT fk_roles_company FOREIGN KEY (company_id) REFERENCES companies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tasks (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT UNSIGNED NOT NULL,
    name       VARCHAR(120) NOT NULL,
    daily_rate DECIMAL(10,2) NULL,
    active     TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tasks_company_name (company_id, name),
    CONSTRAINT fk_tasks_company FOREIGN KEY (company_id) REFERENCES companies (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE guards (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id          INT UNSIGNED NOT NULL,
    name                VARCHAR(120) NOT NULL,
    phone               VARCHAR(30) NULL,
    site_id             INT UNSIGNED NOT NULL,
    role_id             INT UNSIGNED NULL,
    daily_rate_override DECIMAL(10,2) NULL,
    active              TINYINT(1) NOT NULL DEFAULT 1,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_guards_company (company_id),
    KEY idx_guards_site (site_id),
    CONSTRAINT fk_guards_company FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT fk_guards_site    FOREIGN KEY (site_id)    REFERENCES sites (id),
    CONSTRAINT fk_guards_role    FOREIGN KEY (role_id)    REFERENCES roles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE attendance (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id    INT UNSIGNED NOT NULL,
    guard_id      INT UNSIGNED NOT NULL,
    site_id       INT UNSIGNED NOT NULL,
    task_id       INT UNSIGNED NULL,
    work_date     DATE NOT NULL,
    status        ENUM('present','late','absent','off') NOT NULL,
    rate_snapshot DECIMAL(10,2) NOT NULL,
    earned        DECIMAL(10,2) NOT NULL,
    marked_by     INT UNSIGNED NOT NULL,
    marked_method ENUM('manual','self') NOT NULL DEFAULT 'manual',
    marked_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by    INT UNSIGNED NULL,
    updated_at    TIMESTAMP NULL DEFAULT NULL,
    note          VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_attendance_guard_date (guard_id, work_date),
    KEY idx_attendance_company_date (company_id, work_date),
    CONSTRAINT fk_att_guard  FOREIGN KEY (guard_id)  REFERENCES guards (id),
    CONSTRAINT fk_att_site   FOREIGN KEY (site_id)   REFERENCES sites (id),
    CONSTRAINT fk_att_task   FOREIGN KEY (task_id)   REFERENCES tasks (id),
    CONSTRAINT fk_att_marker FOREIGN KEY (marked_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- period is 'YYYY-MM'. (YEAR_MONTH is a reserved word in MySQL, so it is not used.)
CREATE TABLE payroll_months (
    company_id INT UNSIGNED NOT NULL,
    period     CHAR(7) NOT NULL,
    locked_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_by  INT UNSIGNED NOT NULL,
    PRIMARY KEY (company_id, period),
    CONSTRAINT fk_pm_company FOREIGN KEY (company_id) REFERENCES companies (id),
    CONSTRAINT fk_pm_user    FOREIGN KEY (locked_by)  REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
