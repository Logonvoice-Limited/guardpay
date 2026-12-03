<?php
/**
 * guards.php: everyone on the books, as photo cards, with one form to add or edit a guard.
 *
 * Admin only. What a guard is paid is unchanged: the base rate shown on each card comes from
 * resolve_rate() exactly as before. Profile photos belong to the guard's sign-in account and
 * are served by photo.php, which checks who is asking; a guard with no photo (or no account)
 * shows initials instead.
 */
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

// Photo or initials. The image sits on top of the initials and removes itself if it cannot load.
if (!function_exists('avatar_html')) {
    function avatar_html(string $name, ?int $userId, bool $photo, string $size = ''): string
    {
        $img = ($photo && $userId)
            ? '<img src="photo.php?u=' . (int)$userId . '" alt="" loading="lazy" onerror="this.remove()">'
            : '';
        return '<span class="avatar' . ($size !== '' ? ' ' . e($size) : '') . '" aria-hidden="true">'
            . e(initials($name)) . $img . '</span>';
    }
}

// Active sites and roles for the dropdowns.
$st = $pdo->prepare('SELECT id, name FROM sites WHERE company_id = ? AND active = 1 ORDER BY name');
$st->execute([$cid]);
$sites = array_column($st->fetchAll(), 'name', 'id');

$st = $pdo->prepare('SELECT id, name FROM roles WHERE company_id = ? AND active = 1 ORDER BY name');
$st->execute([$cid]);
$roles = array_column($st->fetchAll(), 'name', 'id');

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id     = (int)($_POST['id'] ?? 0);
        $name   = trim((string)($_POST['name'] ?? ''));
        $phone  = trim((string)($_POST['phone'] ?? ''));
        $siteId = (int)($_POST['site_id'] ?? 0);
        $roleId = (int)($_POST['role_id'] ?? 0);
        $rate   = parse_rate($_POST['daily_rate_override'] ?? '');

        if ($name === '' || text_len($name) > 120) {
            flash('error', 'Enter the guard\'s name (up to 120 characters).');
        } elseif (text_len($phone) > 30) {
            flash('error', 'Phone number is too long.');
        } elseif (!isset($sites[$siteId])) {
            flash('error', 'Choose an active site.');
        } elseif ($roleId !== 0 && !isset($roles[$roleId])) {
            flash('error', 'Choose an active role, or leave it blank.');
        } elseif ($rate === false) {
            flash('error', 'Personal rate must be a number of 0 or more, or blank.');
        } else {
            $params = [$name, $phone === '' ? null : $phone, $siteId, $roleId ?: null, $rate];
            if ($id > 0) {
                $params[] = $id;
                $params[] = $cid;
                $pdo->prepare('UPDATE guards SET name = ?, phone = ?, site_id = ?, role_id = ?, daily_rate_override = ?
                               WHERE id = ? AND company_id = ?')->execute($params);
                flash('success', 'Guard saved.');
            } else {
                array_unshift($params, $cid);
                $pdo->prepare('INSERT INTO guards (company_id, name, phone, site_id, role_id, daily_rate_override)
                               VALUES (?, ?, ?, ?, ?, ?)')->execute($params);
                flash('success', 'Guard added.');
            }
            redirect('guards.php');
        }
        redirect('guards.php' . ($id > 0 ? '?id=' . $id : ''));
    }

    if ($action === 'toggle') {
        $pdo->prepare('UPDATE guards SET active = 1 - active WHERE id = ? AND company_id = ?')
            ->execute([(int)($_POST['id'] ?? 0), $cid]);
        flash('success', 'Guard updated.');
        redirect('guards.php');
    }
    redirect('guards.php');
}

// Company default (for showing each guard's base rate).
$st = $pdo->prepare('SELECT default_daily_rate FROM companies WHERE id = ?');
$st->execute([$cid]);
$companyDefault = (float)$st->fetchColumn();

$st = $pdo->prepare(
    'SELECT g.*, s.name AS site_name, s.daily_rate AS site_rate, r.name AS role_name, r.daily_rate AS role_rate,
            u.photo_path AS photo_path, u.status AS account_status
     FROM guards g
     JOIN sites s ON s.id = g.site_id
     LEFT JOIN roles r ON r.id = g.role_id
     LEFT JOIN users u ON u.id = g.user_id AND u.company_id = g.company_id
     WHERE g.company_id = ?
     ORDER BY g.active DESC, g.name'
);
$st->execute([$cid]);
$guards = $st->fetchAll();

// Extra sites a guard is linked to (the home site is implied, so it is not counted here).
$extraSites = [];
try {
    $st = $pdo->prepare(
        'SELECT gs.guard_id, COUNT(*) AS n
         FROM guard_sites gs JOIN guards g ON g.id = gs.guard_id
         WHERE g.company_id = ? GROUP BY gs.guard_id'
    );
    $st->execute([$cid]);
    foreach ($st->fetchAll() as $row) {
        $extraSites[(int)$row['guard_id']] = (int)$row['n'];
    }
} catch (Throwable $ex) {
    $extraSites = []; // migration 004 not applied yet: just leave the chip out
}

$edit = null;
if (isset($_GET['id'])) {
    foreach ($guards as $g) {
        if ((int)$g['id'] === (int)$_GET['id']) {
            $edit = $g;
        }
    }
}

$total = count($guards);
$activeCount = 0;
$photoCount  = 0;
foreach ($guards as $g) {
    $activeCount += (int)$g['active'] === 1 ? 1 : 0;
    $photoCount  += !empty($g['photo_path']) ? 1 : 0;
}

page_header('Guards', $user, ['subtitle' => 'Everyone on your books. Open a guard for their month calendar, or edit their details and pay rate.']);

// ---- Numbers ----
if ($total) {
    echo '<div class="stat-row">';
    echo '<div class="stat"><b>' . $total . '</b><span>On your books</span></div>';
    echo '<div class="stat"><b>' . $activeCount . '</b><span>Active</span></div>';
    echo '<div class="stat"><b>' . ($total - $activeCount) . '</b><span>Inactive</span></div>';
    echo '<div class="stat"><b>' . $photoCount . '</b><span>With a photo</span></div>';
    echo '</div>';
}

// ---- Add / edit form ----
$formOpen = $edit !== null || !$guards;
echo '<details class="panel" id="guard-form"' . ($formOpen ? ' open' : '') . '>';
echo '<summary><span class="plus" aria-hidden="true">' . icon('team') . '</span>'
   . ($edit ? 'Edit ' . e($edit['name']) : 'Add a guard') . '</summary>';
echo '<form method="post" class="panel-body">' . csrf_field();
echo '<input type="hidden" name="action" value="save">';
echo '<input type="hidden" name="id" value="' . ($edit ? (int)$edit['id'] : 0) . '">';

if ($edit) {
    echo '<div class="edit-who">' . avatar_html((string)$edit['name'], $edit['user_id'] !== null ? (int)$edit['user_id'] : null, !empty($edit['photo_path']), 'lg')
       . '<div><strong>' . e($edit['name']) . '</strong><span class="muted">'
       . (!empty($edit['photo_path']) ? 'Photo added by the guard when they registered.' : 'No photo yet.') . '</span></div></div>';
}

if (!$sites) {
    echo '<div class="flash info" style="margin:1rem 0 0">Add at least one <a href="sites.php">site</a> before adding guards.</div>';
}

echo '<div class="form-section"><h3>Who they are</h3><div class="form-grid">';
echo '<div><label for="g-name">Full name</label><input id="g-name" name="name" value="' . e($edit['name'] ?? '') . '" required maxlength="120" autocomplete="off"></div>';
echo '<div><label for="g-phone">Phone <span class="muted">(optional)</span></label><input id="g-phone" name="phone" value="' . e($edit['phone'] ?? '') . '" maxlength="30" inputmode="tel" autocomplete="off" placeholder="e.g. 024 123 4567"></div>';
echo '</div></div>';

echo '<div class="form-section"><h3>Where they work</h3><p class="hint">The home site is where they show on the daily register. Link extra sites from the Guard sites page.</p><div class="form-grid">';
echo '<div><label for="g-site">Home site</label><select id="g-site" name="site_id" required><option value="">Choose a site</option>';
foreach ($sites as $sid => $sname) {
    $sel = ($edit && (int)$edit['site_id'] === (int)$sid) ? ' selected' : '';
    echo '<option value="' . (int)$sid . '"' . $sel . '>' . e($sname) . '</option>';
}
echo '</select></div>';
echo '<div><label for="g-role">Role <span class="muted">(optional)</span></label><select id="g-role" name="role_id"><option value="0">No role</option>';
foreach ($roles as $rid => $rname) {
    $sel = ($edit && (int)$edit['role_id'] === (int)$rid) ? ' selected' : '';
    echo '<option value="' . (int)$rid . '"' . $sel . '>' . e($rname) . '</option>';
}
echo '</select></div>';
echo '</div></div>';

echo '<div class="form-section"><h3>Pay</h3><div class="form-grid"><div class="wide">';
echo '<label for="g-rate">Personal daily rate <span class="muted">(optional)</span></label>';
echo '<input id="g-rate" name="daily_rate_override" value="' . e($edit['daily_rate_override'] ?? '') . '" inputmode="decimal" autocomplete="off" placeholder="Leave blank to use the site, role or company rate">';
echo '<p class="hint">A personal rate overrides every other rate for this guard.</p>';
echo '</div></div></div>';

echo '<div class="form-actions"><button class="btn" type="submit">' . ($edit ? 'Save changes' : 'Add guard') . '</button>';
echo $edit ? '<a class="btn secondary" href="guards.php">Cancel</a>' : '';
echo '</div></form></details>';

// ---- The guards ----
if (!$guards) {
    echo '<div class="empty-state">' . icon('guards') . '<h2>No guards yet</h2>'
       . '<p>Add your first guard above, or invite them from the Team page and they can register with their own photo.</p></div>';
    page_footer();
    exit;
}

// Search and filters (shown only when JavaScript is on, because they need it).
echo '<div class="toolbar" id="gFilter" hidden>';
echo '<div class="grow"><input type="search" id="gSearch" placeholder="Search by name or phone" aria-label="Search guards" autocomplete="off"></div>';
echo '<select id="gSite" aria-label="Filter by home site"><option value="">All sites</option>';
foreach ($sites as $sid => $sname) {
    echo '<option value="' . (int)$sid . '">' . e($sname) . '</option>';
}
echo '</select>';
echo '<div class="tabs" role="group" aria-label="Show">'
   . '<button type="button" class="tab" data-f="all" aria-pressed="true">All</button>'
   . '<button type="button" class="tab" data-f="active" aria-pressed="false">Active</button>'
   . '<button type="button" class="tab" data-f="inactive" aria-pressed="false">Inactive</button></div>';
echo '</div>';

$sourceLabel = ['guard' => 'personal rate', 'task' => 'task', 'site' => 'site rate', 'role' => 'role rate', 'default' => 'company rate'];

echo '<div class="guard-grid">';
foreach ($guards as $g) {
    $r = resolve_rate(
        nullable_float($g['daily_rate_override']),
        null,
        nullable_float($g['site_rate']),
        nullable_float($g['role_rate']),
        $companyDefault
    );
    $gid      = (int)$g['id'];
    $uid      = $g['user_id'] !== null ? (int)$g['user_id'] : null;
    $isActive = (int)$g['active'] === 1;
    $search   = function_exists('mb_strtolower')
        ? mb_strtolower($g['name'] . ' ' . ($g['phone'] ?? ''), 'UTF-8')
        : strtolower($g['name'] . ' ' . ($g['phone'] ?? ''));

    echo '<article class="gcard' . ($isActive ? '' : ' inactive') . '" data-q="' . e($search) . '" data-site="' . (int)$g['site_id'] . '" data-active="' . ($isActive ? '1' : '0') . '">';
    echo '<div class="gcard-top">' . avatar_html((string)$g['name'], $uid, !empty($g['photo_path']), 'lg');
    echo '<div class="gcard-id"><h3><a href="guard_calendar.php?id=' . $gid . '">' . e($g['name']) . '</a></h3>';
    echo $g['phone']
        ? '<a class="contact" href="tel:' . e(preg_replace('/[^0-9+]/', '', (string)$g['phone'])) . '">' . e($g['phone']) . '</a>'
        : '<span class="contact">No phone added</span>';
    echo '</div></div>';

    echo '<div class="chips">';
    echo '<span class="chip site">' . e($g['site_name']) . '</span>';
    if (!empty($extraSites[$gid])) {
        echo '<span class="chip">+' . (int)$extraSites[$gid] . ' more site' . ($extraSites[$gid] === 1 ? '' : 's') . '</span>';
    }
    if (!empty($g['role_name'])) {
        echo '<span class="chip role">' . e($g['role_name']) . '</span>';
    }
    if (!$isActive) {
        echo '<span class="chip off">Inactive</span>';
    }
    if ($uid !== null) {
        $as = (string)($g['account_status'] ?? '');
        if ($as === 'active') {
            echo '<span class="chip ok">Can sign in</span>';
        } elseif ($as === 'pending') {
            echo '<span class="chip warn">Awaiting approval</span>';
        }
    }
    echo '</div>';

    echo '<div class="gcard-rate"><b>' . e(money($r['rate'])) . '</b><span class="muted">a day &middot; ' . e($sourceLabel[$r['source']] ?? $r['source']) . '</span></div>';

    echo '<div class="gcard-actions">';
    echo '<a class="btn small secondary" href="guard_calendar.php?id=' . $gid . '">Calendar</a>';
    echo '<a class="btn small secondary" href="guards.php?id=' . $gid . '#guard-form">Edit</a>';
    echo '<form method="post"' . ($isActive ? ' onsubmit="return confirm(\'Deactivate this guard? They leave the daily register but stay in history.\')"' : '') . '>' . csrf_field();
    echo '<input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="' . $gid . '">';
    echo '<button class="btn small ghost" type="submit">' . ($isActive ? 'Deactivate' : 'Activate') . '</button></form>';
    echo '</div>';
    echo '</article>';
}
echo '</div>';
echo '<p class="hint" id="gNone" hidden>No guards match your search.</p>';
echo '<p class="muted">The rate shown is before any task rate. A task chosen in the daily register can override it. Inactive guards stay in history but disappear from the register.</p>';

?>
<script>
(function () {
  var bar = document.getElementById('gFilter');
  if (!bar) { return; }
  bar.hidden = false;
  var q = document.getElementById('gSearch'), s = document.getElementById('gSite'), none = document.getElementById('gNone');
  var tabs = bar.querySelectorAll('.tab'), cards = document.querySelectorAll('.gcard'), f = 'all';
  function run() {
    var t = q.value.trim().toLowerCase(), n = 0;
    Array.prototype.forEach.call(cards, function (c) {
      var ok = (!t || c.getAttribute('data-q').indexOf(t) > -1)
            && (!s.value || c.getAttribute('data-site') === s.value)
            && (f === 'all' || c.getAttribute('data-active') === (f === 'active' ? '1' : '0'));
      c.hidden = !ok;
      if (ok) { n++; }
    });
    none.hidden = n > 0;
  }
  q.addEventListener('input', run);
  s.addEventListener('change', run);
  Array.prototype.forEach.call(tabs, function (b) {
    b.addEventListener('click', function () {
      f = b.getAttribute('data-f');
      Array.prototype.forEach.call(tabs, function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
      run();
    });
  });
})();
</script>
<?php
page_footer();
