<?php
/**
 * approvals.php: new guard registrations waiting for a decision.
 *
 * Needs guards.approve. A supervisor or manager only ever sees registrations from guards
 * at their own sites; an admin sees all of them.
 *
 *   Approve  the account becomes active and the guard can sign in.
 *   Reject   the pending account and its photo are deleted and the guard record is freed,
 *            so the guard can be invited again. The decision is kept in the audit log.
 *
 * Rules enforced on the server for every decision:
 *   - the registration must still be pending (a second click or a second reviewer cannot
 *     decide it twice),
 *   - the guard's site must be one of the reviewer's sites,
 *   - nobody can approve their own account,
 *   - a guard who has been deactivated since registering cannot be approved.
 *
 * Needs migrations 001 and 002.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = require_permission('guards.approve');
$cid  = (int)$user['company_id'];
$pdo  = db();

$sites   = accessible_sites($user);
$siteIds = array_map('intval', array_column($sites, 'id'));

/** The pending guard registration with this user id, if the reviewer is allowed to decide it. */
function approvals_find(PDO $pdo, array $user, int $userId): ?array
{
    $st = $pdo->prepare(
        "SELECT u.id, u.name, u.username, u.photo_path, g.id AS guard_id, g.site_id, g.active AS guard_active
         FROM users u
         JOIN guards g ON g.user_id = u.id
         WHERE u.id = ? AND u.company_id = ? AND u.role = 'guard' AND u.status = 'pending'
         LIMIT 1"
    );
    $st->execute([$userId, (int)$user['company_id']]);
    $row = $st->fetch();
    if (!$row || !can_access_site($user, (int)$row['site_id'])) {
        return null;
    }
    return $row;
}

function approvals_delete_photo(?string $path): void
{
    if ($path !== null && preg_match('#^photos/[a-f0-9]{32}\.jpg$#', $path) === 1) {
        @unlink(APP_ROOT . '/storage/photos/' . substr($path, 7));
    }
}

/* ---------- Decisions ---------- */

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $userId = (int)($_POST['user_id'] ?? 0);

    if ($action === 'approve' || $action === 'reject') {
        $reg = approvals_find($pdo, $user, $userId);

        if ($reg === null) {
            audit_log('access.denied', 'user', $userId, ['action' => 'registration.' . $action], $user);
            flash('error', 'That registration is no longer waiting, or it is not at one of your sites.');
        } elseif ((int)$reg['id'] === (int)$user['id']) {
            audit_log('access.denied', 'user', $userId, ['action' => 'registration.self_' . $action], $user);
            flash('error', 'You cannot decide your own registration.');
        } elseif ($action === 'approve') {
            if (!(int)$reg['guard_active']) {
                flash('error', 'This guard is inactive. Reactivate the guard first, or reject the registration.');
            } else {
                $st = $pdo->prepare(
                    "UPDATE users SET status = 'active', active = 1, approved_by = ?, approved_at = NOW()
                     WHERE id = ? AND status = 'pending'"
                );
                $st->execute([(int)$user['id'], $userId]);
                if ($st->rowCount() === 1) {
                    audit_log('registration.approved', 'user', $userId, [
                        'guard_id' => (int)$reg['guard_id'], 'username' => $reg['username'],
                    ], $user);
                    flash('success', $reg['name'] . ' is approved and can sign in now.');
                } else {
                    flash('error', 'Someone else already decided this registration.');
                }
            }
        } else { // reject
            $reason = trim((string)($_POST['reason'] ?? ''));
            $reason = text_cut($reason, 200);
            try {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE guards SET user_id = NULL WHERE id = ? AND user_id = ?')
                    ->execute([(int)$reg['guard_id'], $userId]);
                $del = $pdo->prepare("DELETE FROM users WHERE id = ? AND status = 'pending'");
                $del->execute([$userId]);
                if ($del->rowCount() !== 1) {
                    $pdo->rollBack();
                    flash('error', 'Someone else already decided this registration.');
                } else {
                    $pdo->commit();
                    approvals_delete_photo($reg['photo_path']);
                    audit_log('registration.rejected', 'user', $userId, [
                        'guard_id' => (int)$reg['guard_id'], 'username' => $reg['username'],
                        'reason'   => $reason !== '' ? $reason : null,
                    ], $user);
                    flash('success', 'Registration rejected. You can invite ' . $reg['name'] . ' again from the Team page.');
                }
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('approvals reject failed: ' . $ex->getMessage());
                flash('error', 'Could not reject that registration. Please try again.');
            }
        }
    }
    redirect('approvals.php');
}

/* ---------- Waiting list ---------- */

$pending = [];
if ($siteIds) {
    $in = implode(',', array_fill(0, count($siteIds), '?'));
    $st = $pdo->prepare(
        "SELECT u.id, u.name, u.username, u.phone, u.photo_path,
                TIMESTAMPDIFF(MINUTE, u.created_at, NOW()) AS minutes_ago,
                s.name AS site_name, g.active AS guard_active
         FROM users u
         JOIN guards g ON g.user_id = u.id
         JOIN sites s ON s.id = g.site_id
         WHERE u.company_id = ? AND u.role = 'guard' AND u.status = 'pending' AND g.site_id IN ({$in})
         ORDER BY u.created_at"
    );
    $st->execute(array_merge([$cid], $siteIds));
    $pending = $st->fetchAll();
}

function approvals_ago(int $m): string
{
    if ($m < 2)    { return 'just now'; }
    if ($m < 120)  { return $m . ' minutes ago'; }
    if ($m < 2880) { return floor($m / 60) . ' hours ago'; }
    return floor($m / 1440) . ' days ago';
}

/* ---------- Page ---------- */

page_header('Approvals', $user, ['subtitle' => 'Check the photo and details, then approve or reject. A guard can sign in only after you approve.']);

if (!$sites) {
    echo '<div class="flash info">You have no sites assigned yet, so there is nothing for you to approve.</div>';
} elseif (!$pending) {
    echo '<div class="card"><p class="empty" style="margin:0">Nobody is waiting for approval.</p></div>';
} else {
    foreach ($pending as $p) {
        echo '<div class="card"><div style="display:flex;gap:1rem;align-items:flex-start;flex-wrap:wrap">';

        // Photo: opens full size in a new tab. Served by photo.php, never as a plain file.
        if ($p['photo_path']) {
            $src = 'photo.php?u=' . (int)$p['id'];
            echo '<a href="' . e($src) . '" target="_blank" rel="noopener" title="Open the photo full size">'
               . '<img src="' . e($src) . '" alt="Photo of ' . e($p['name']) . '" width="110" height="110" '
               . 'style="width:110px;height:110px;object-fit:cover;border-radius:14px;border:1px solid var(--line);display:block"></a>';
        } else {
            echo '<span class="avatar" style="width:110px;height:110px;border-radius:14px;font-size:2rem">' . e(initials((string)$p['name'])) . '</span>';
        }

        echo '<div style="flex:1;min-width:200px">';
        echo '<h2 style="margin:0 0 .15rem">' . e($p['name']) . '</h2>';
        echo '<p class="muted" style="margin:0">@' . e($p['username']) . ($p['phone'] ? ' · ' . e($p['phone']) : '') . '</p>';
        echo '<p style="margin:.5rem 0 0">Site: <strong>' . e($p['site_name']) . '</strong></p>';
        echo '<p class="muted" style="margin:.1rem 0 0">Registered ' . e(approvals_ago((int)$p['minutes_ago'])) . '</p>';
        if (!$p['photo_path']) {
            echo '<p class="muted" style="margin:.4rem 0 0">No photo was added.</p>';
        }
        if (!(int)$p['guard_active']) {
            echo '<p class="muted" style="margin:.4rem 0 0">This guard is inactive, so they cannot be approved.</p>';
        }
        echo '</div></div>';

        echo '<div style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:flex-end;margin-top:1rem">';
        if ((int)$p['guard_active']) {
            echo '<form method="post" class="inline">' . csrf_field()
               . '<input type="hidden" name="action" value="approve"><input type="hidden" name="user_id" value="' . (int)$p['id'] . '">'
               . '<button class="btn" type="submit" style="background:#1f9d55">Approve</button></form>';
        }
        echo '<form method="post" style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:flex-end;flex:1;min-width:220px" '
           . 'onsubmit="return confirm(\'Reject this registration? Their photo is deleted and they will need a new invitation.\')">'
           . csrf_field()
           . '<input type="hidden" name="action" value="reject"><input type="hidden" name="user_id" value="' . (int)$p['id'] . '">'
           . '<div style="flex:1;min-width:140px"><label style="margin:0 0 .2rem">Reason (optional)</label>'
           . '<input name="reason" maxlength="200" placeholder="e.g. Photo is not clear" autocomplete="off"></div>'
           . '<button class="btn link" type="submit">Reject</button></form>';
        echo '</div></div>';
    }
}

page_footer();
