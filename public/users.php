<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

$st = $pdo->prepare('SELECT id, name FROM sites WHERE company_id = ? AND active = 1 ORDER BY name');
$st->execute([$cid]);
$sites = array_column($st->fetchAll(), 'name', 'id');

/** Keeps only site ids that are active sites of this company. */
$cleanSites = function ($raw) use ($sites): array {
    $out = [];
    foreach ((array)$raw as $sid) {
        if (isset($sites[(int)$sid])) {
            $out[(int)$sid] = true;
        }
    }
    return array_keys($out);
};

/** Loads a supervisor of this company, or null. */
$findSupervisor = function (int $id) use ($pdo, $cid): ?array {
    $st = $pdo->prepare("SELECT * FROM users WHERE id = ? AND company_id = ? AND role = 'supervisor'");
    $st->execute([$id, $cid]);
    return $st->fetch() ?: null;
};

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name  = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass  = (string)($_POST['password'] ?? '');

        if ($name === '') {
            flash('error', 'Enter the supervisor\'s name.');
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Enter a valid email.');
        } elseif (strlen($pass) < 8) {
            flash('error', 'Password must be at least 8 characters.');
        } else {
            $exists = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
            $exists->execute([$email]);
            if ($exists->fetchColumn()) {
                flash('error', 'That email is already in use.');
            } else {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare("INSERT INTO users (company_id, name, email, password_hash, role) VALUES (?, ?, ?, ?, 'supervisor')")
                        ->execute([$cid, $name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
                    $uid = (int)$pdo->lastInsertId();
                    $ins = $pdo->prepare('INSERT INTO supervisor_sites (user_id, site_id) VALUES (?, ?)');
                    foreach ($cleanSites($_POST['site_ids'] ?? []) as $sid) {
                        $ins->execute([$uid, $sid]);
                    }
                    $pdo->commit();
                    flash('success', 'Supervisor created.');
                } catch (Throwable $ex) {
                    $pdo->rollBack();
                    throw $ex;
                }
            }
        }
    } elseif ($action === 'sites') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($findSupervisor($uid)) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM supervisor_sites WHERE user_id = ?')->execute([$uid]);
                $ins = $pdo->prepare('INSERT INTO supervisor_sites (user_id, site_id) VALUES (?, ?)');
                foreach ($cleanSites($_POST['site_ids'] ?? []) as $sid) {
                    $ins->execute([$uid, $sid]);
                }
                $pdo->commit();
                flash('success', 'Sites updated.');
            } catch (Throwable $ex) {
                $pdo->rollBack();
                throw $ex;
            }
        }
    } elseif ($action === 'toggle') {
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($findSupervisor($uid)) {
            $pdo->prepare('UPDATE users SET active = 1 - active WHERE id = ?')->execute([$uid]);
            flash('success', 'Supervisor updated.');
        }
    } elseif ($action === 'password') {
        $uid  = (int)($_POST['user_id'] ?? 0);
        $pass = (string)($_POST['password'] ?? '');
        if (!$findSupervisor($uid)) {
            flash('error', 'Supervisor not found.');
        } elseif (strlen($pass) < 8) {
            flash('error', 'Password must be at least 8 characters.');
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($pass, PASSWORD_DEFAULT), $uid]);
            flash('success', 'Password changed.');
        }
    }
    redirect('users.php');
}

$st = $pdo->prepare("SELECT * FROM users WHERE company_id = ? AND role = 'supervisor' ORDER BY active DESC, name");
$st->execute([$cid]);
$supers = $st->fetchAll();

$assigned = [];
foreach ($pdo->query('SELECT user_id, site_id FROM supervisor_sites')->fetchAll() as $row) {
    $assigned[(int)$row['user_id']][(int)$row['site_id']] = true;
}

$siteBoxes = function (array $checked) use ($sites): string {
    $html = '';
    foreach ($sites as $sid => $sname) {
        $on = isset($checked[(int)$sid]) ? ' checked' : '';
        $html .= '<label style="font-weight:400"><input type="checkbox" name="site_ids[]" value="' . (int)$sid . '"' . $on . '> ' . e($sname) . '</label>';
    }
    return $html ?: '<span class="muted">No active sites yet.</span>';
};

page_header('Supervisors', $user, ['subtitle' => 'Supervisors mark attendance only for the sites assigned to them. They can\'t see payroll, rates or settings.']);

// ---- Create ----
echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="create">';
echo '<div class="card-head"><h2 style="margin:0">Add supervisor</h2></div>';
if (!$sites) {
    echo '<div class="flash info" style="margin:0 0 .6rem">Add at least one <a href="sites.php">site</a> first, then come back to assign it.</div>';
}
echo '<div class="grid-2">';
echo '<div><label>Name</label><input name="name" required></div>';
echo '<div><label>Email (used to log in)</label><input type="email" name="email" required></div>';
echo '<div><label>Password (8+ characters)</label><input type="password" name="password" required></div>';
echo '<div><label>Sites they can mark</label>' . $siteBoxes([]) . '</div></div>';
echo '<p style="margin:.9rem 0 0"><button class="btn" type="submit">Create supervisor</button></p></form>';

// ---- Existing supervisors ----
if (!$supers) {
    echo '<div class="card"><p class="empty" style="margin:0">No supervisors yet. Add one above, then share their email and password with them.</p></div>';
}

foreach ($supers as $s) {
    $uid = (int)$s['id'];
    $n = count($assigned[$uid] ?? []);
    echo '<div class="card' . ($s['active'] ? '' : ' inactive') . '">';
    echo '<div class="card-head"><h2 style="margin:0"><span class="person"><span class="avatar" aria-hidden="true">' . e(initials((string)$s['name'])) . '</span>'
       . '<span class="who"><strong>' . e($s['name']) . '</strong><small>' . e($s['email']) . '</small></span></span></h2>';
    echo '<span class="pill ' . ($s['active'] ? 'present' : 'off') . '">' . ($s['active'] ? 'Active' : 'Inactive') . '</span></div>';

    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="sites"><input type="hidden" name="user_id" value="' . $uid . '">';
    echo '<label style="margin-top:0">Assigned sites' . ($n ? ' <span class="muted">(' . $n . ')</span>' : '') . '</label>';
    echo $siteBoxes($assigned[$uid] ?? []);
    echo '<p style="margin:.6rem 0 0"><button class="btn small secondary" type="submit">Save sites</button></p></form>';

    echo '<div class="row-form" style="margin-top:.8rem"><form method="post" class="row-form" style="flex:1 1 300px">' . csrf_field()
       . '<input type="hidden" name="action" value="password"><input type="hidden" name="user_id" value="' . $uid . '">'
       . '<input type="password" name="password" placeholder="New password (8+ characters)" required>'
       . '<button class="btn small secondary" type="submit">Change password</button></form>';

    echo '<form method="post" class="inline">' . csrf_field()
       . '<input type="hidden" name="action" value="toggle"><input type="hidden" name="user_id" value="' . $uid . '">'
       . '<button class="btn link" type="submit">' . ($s['active'] ? 'Deactivate' : 'Activate') . '</button></form></div>';
    echo '</div>';
}
page_footer();
