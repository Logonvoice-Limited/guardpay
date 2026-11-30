# Guard Attendance & Payroll – v1 Documentation

A standalone web platform for security companies: attendance is marked each day, each present day earns a daily pay, and the days accumulate into a monthly salary per guard.

**Stack:** plain PHP 8, MySQL (PDO), mobile-friendly web UI, hosted on cPanel over HTTPS. No framework.

## 1. Scope of v1

**In scope**

- Company, site, guard and user management
- Attendance marked by an **admin or supervisor** (the default and only mode in v1)
- Pay rates that vary by site, role or task, with a flat company default
- Daily earning recorded per attendance row
- Monthly payroll summary per guard, with CSV export

**Deliberately out of scope for v1** (added later, one at a time, only when asked)

- Guard self-clock-in with GPS and selfie (planned toggle, see section 7)
- Deductions, advances, overtime
- Statutory deductions such as SSNIT or PAYE (must be verified against current Ghana rules before building)
- Daily payout and Logon Pay (MoMo) integration
- Leave, half-day and notifications

## 2. Users and roles

| Role | Can do |
| --- | --- |
| **Admin** | Everything in the company: sites, guards, rates, mark and correct attendance for anyone, run and lock payroll, export |
| **Supervisor** | Mark attendance for guards at their own site(s) only. View their site's records. Cannot change rates or payroll |
| **Guard** | No login in v1. A guard is a record, not a user |

Guards having no login in v1 keeps the first version small and fits guards without smartphones.

## 3. Core concepts

- **Site:** a place guards are posted (name, optional location).
- **Guard:** a person with a name, phone, role, assigned site, and active flag.
- **Role:** a job grade or rank, for example Guard, Senior Guard, Night Guard.
- **Task (post/duty type):** what the guard does that day, for example Gate, Patrol, Escort. *Assumption: "task" means the duty type. Confirm with the client.*
- **Attendance row:** one guard, one date, with a status and the pay earned that day.

## 4. Pay rate rules

Pay can differ by task, role or site, otherwise it is flat. When a guard is marked present, the system picks **one** daily rate using the most specific rule that matches:

1. **Guard-specific override** (if set)
2. **Task rate** (if the attendance row has a task with a rate)
3. **Site rate** (if the site has a rate)
4. **Role rate** (if the guard's role has a rate)
5. **Company flat default rate**

The order above is a proposed default. If the client wants different precedence (for example role above site), only this ordering changes. Confirm it before building.

**Rate snapshot.** The rate that was picked is copied onto the attendance row at the moment of marking (`rate_snapshot`). Changing a rate later never rewrites past earnings.

## 5. Attendance statuses and earnings

| Status | Earning (default rule) |
| --- | --- |
| Present | 100% of the rate snapshot |
| Late | 100% by default (a company setting can later reduce it) |
| Absent | 0 |
| Off day | 0, not counted as absent |

The percentages are configurable settings, not hard-coded. Half-day, leave and overtime are not in v1.

Every attendance row also stores `marked_by` (the user) and `marked_at`, so any pay dispute can be traced to who recorded the day. Corrections update the row and keep a note of who changed it and when.

## 6. Monthly accumulation

- Monthly salary for a guard = the **sum of `earned` across that guard's attendance rows in the month**.
- The payroll view shows, per guard: days present, late, absent, and total earned. Admin can drill into the daily rows.
- **Closing a month** locks that month's attendance, so edits after payment need an explicit admin unlock. This prevents silent changes after salaries are paid.
- CSV export of the monthly summary, plus the per-day detail.

## 7. Planned toggle: guard self-logging (after v1)

A company or site setting, **off by default**. When on, a guard can clock in on their own phone with GPS geofence and a selfie, and the supervisor can still override. It reuses the same attendance table; the only difference is `marked_by` and `marked_method` (`supervisor` or `self`). Browser GPS is easier to spoof than a native app, and fingerprint is not available in a browser, so selfie plus PIN would be the verification.

## 8. Data model (minimal)

- `companies` (id, name, default\_daily\_rate, settings)
- `users` (id, company\_id, name, email, password\_hash, role: admin or supervisor, active)
- `sites` (id, company\_id, name, daily\_rate nullable, active)
- `supervisor_sites` (user\_id, site\_id)
- `roles` (id, company\_id, name, daily\_rate nullable)
- `tasks` (id, company\_id, name, daily\_rate nullable)
- `guards` (id, company\_id, name, phone, site\_id, role\_id, daily\_rate\_override nullable, active)
- `attendance` (id, guard\_id, site\_id, task\_id nullable, date, status, rate\_snapshot, earned, marked\_by, marked\_method, marked\_at, note; unique on guard\_id + date)
- `payroll_months` (company\_id, year\_month, locked\_at, locked\_by)

Guards and sites are deactivated, never deleted, so history stays intact.

## 9. Build order

Each step is tested with real data before the next begins.

1. Login, roles, company setup
2. Sites, roles, tasks, guards (CRUD, deactivate)
3. Rate resolution function, tested on its own with each precedence case
4. Supervisor marking screen (mobile-friendly daily register), with site scoping tested so a supervisor cannot touch another site
5. Earning calculation and rate snapshot, verified by changing a rate mid-month and confirming past rows do not change
6. Monthly payroll view, CSV export, month lock
7. Later: self-logging toggle, then deductions and advances, then Logon Pay payout

## 10. Open questions for the client

- Is "task" the duty type (Gate, Patrol)? Which of task, role or site should win when rates conflict?
- Does a late guard get paid in full or reduced?
- Is there a supervisor at every site?
- How many guards and sites, and do night shifts that cross midnight exist? (Daily register logic must handle a shift that starts on one date and ends on the next.)
- Is a monthly accrual enough, or does the client also want daily payouts later?
