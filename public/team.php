<?php
/**
 * team.php: the people at your sites, and how they get an account.
 *
 * For anyone with guards.view (admin, manager, supervisor). Deliberately shows NO pay data:
 * rates live on guards.php, which stays admin-only.
 *
 *   - Supervisors and managers only ever see and touch guards at their own sites.
 *   - Adding a guard needs guards.create. "Add and invite" does both in one step.
 *   - An invitation link is shown ONCE, right after it is made, because only its hash is
 *     stored. Lost the link? Make a new one: the old link stops working.
 *
 * Needs migrations 001 and 002, src/auth.php and src/invitations.php.
 */
require __DIR__ . '/../src/bootstrap.php';

$user     = require_permission('guards.view');
$cid      = (int)$user['company_id'];
$pdo      = db();
$canAdd   = can('guards.create', $user);
$app      = (string)config('app.name', 'GuardPay');

$sites    = accessible_sites($user);                       // [ ['id'=>..,'name'=>..], ... ]
$siteName = array_column($sites, 'name', 'id');
$siteIds  = array_map('intval', array_keys($siteName));

/** Local Ghana-style numbers to the international digits WhatsApp wants, or null if unsure. */
function wa_number(string $phone): ?string
{
    $cc     = preg_replace('/\D/', '', (string)config('app.phone_country_code', '233'));
    $digits = preg_replace('/\D/', '', $phone);
    if ($phone !== '' && $phone[0] === '+') {
        return strlen($digits) >= 9 ? $digits : null;
    }
    if (strpos($digits, '00') === 0) {
        $digits = substr($digits, 2);
        return strlen($digits) >= 9 ? $digits : null;
    }
    if (strlen($digits) === 10 && $digits[0] === '0') {
        return $cc . substr($digits, 1);
    }
    if (strpos($digits, $cc) === 0 && strlen($digits) >= 11) {
        return $digits;
    }
    return null;
}

/* ---------- Actions ---------- */

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        if (!$canAdd) {
            deny_access();
        }
        $name   = trim((string)($_POST['name'] ?? ''));
        $phone  = trim((string)($_POST['phone'] ?? ''));
        $siteId = (int)($_POST['site_id'] ?? 0);

        if ($name === '' || text_len($name) > 120) {
            flash('error', 'Enter the guard\'s name (up to 120 characters).');
        } elseif (text_len($phone) > 30) {
            flash('error', 'Phone number is too long.');
        } elseif (!can_access_site($user, $siteId)) {
            flash('error', 'Choose one of your sites.');
        } else {
            $pdo->prepare('INSERT INTO guards (company_id, name, phone, site_id) VALUES (?, ?, ?, ?)')
                ->execute([$cid, $name, $phone === '' ? null : $phone, $siteId]);
            $gid = (int)$pdo->lastInsertId();
            audit_log('guard.created', 'guard', $gid, ['site_id' => $siteId], $user);

            if (($_POST['then'] ?? '') === 'invite') {
                $r = create_guard_invitation($user, $gid);
                if ($r['ok']) {
                    $_SESSION['invite_link'] = ['guard_id' => $gid, 'url' => $r['url'], 'name' => $name, 'phone' => $phone];
                    flash('success', 'Guard added. Send them the invitation link below.');
                } else {
                    flash('error', 'Guard added, but the invitation failed: ' . $r['error']);
                }
            } else {
                flash('success', 'Guard added.');
            }
        }
        redirect('team.php');
    }

    if ($action === 'invite') {
        $gid = (int)($_POST['guard_id'] ?? 0);
        $r   = create_guard_invitation($user, $gid);   // checks permission, site and state itself
        if ($r['ok']) {
            $st = $pdo->prepare('SELECT name, phone FROM guards WHERE id = ? AND company_id = ?');
            $st->execute([$gid, $cid]);
            $g = $st->fetch();
            $_SESSION['invite_link'] = ['guard_id' => $gid, 'url' => $r['url'], 'name' => (string)$g['name'], 'phone' => (string)($g['phone'] ?? '')];
            flash('success', 'Invitation ready. Send them the link below.');
        } else {
            flash('error', $r['error']);
        }
        redirect('team.php');
    }

    if ($action === 'revoke') {
        $r = revoke_invitation($user, (int)($_POST['invitation_id'] ?? 0));
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Invitation cancelled. The link no longer works.' : $r['error']);
        redirect('team.php');
    }

    redirect('team.php');
}

/* ---------- Data ---------- */

$filterSite   = (int)($_GET['site'] ?? 0);
$showInactive = ($_GET['inactive'] ?? '') === '1';
if ($filterSite && !in_array($filterSite, $siteIds, true)) {
    $filterSite = 0;
}
$scope = $filterSite ? [$filterSite] : $siteIds;

$guards = [];
if ($scope) {
    $in = implode(',', array_fill(0, count($scope), '?'));
    $st = $pdo->prepare(
        "SELECT g.id, g.name, g.phone, g.active, g.user_id, s.name AS site_name,
                u.status AS account_status, u.username,
                i.id AS inv_id, TIMESTAMPDIFF(MINUTE, NOW(), i.expires_at) AS inv_minutes
         FROM guards g
         JOIN sites s ON s.id = g.site_id
         LEFT JOIN users u ON u.id = g.user_id
         LEFT JOIN user_invitations i
                ON i.guard_id = g.id AND i.accepted_at IS NULL AND i.revoked_at IS NULL
         WHERE g.company_id = ? AND g.site_id IN ({$in})" . ($showInactive ? '' : ' AND g.active = 1') . '
         ORDER BY g.active DESC, g.name'
    );
    $st->execute(array_merge([$cid], $scope));
    foreach ($st->fetchAll() as $row) {
        $guards[(int)$row['id']] = $guards[(int)$row['id']] ?? $row;   // one row per guard
    }
}

// The one-time link, shown once.
$link = $_SESSION['invite_link'] ?? null;
unset($_SESSION['invite_link']);

/** Plain-English account state: [label, pill class]. */
function team_state(array $g): array
{
    if ($g['user_id'] !== null) {
        return match ($g['account_status']) {
            'pending'   => ['Waiting for approval', 'late'],
            'active'    => ['Has an account', 'present'],
            'rejected'  => ['Registration rejected', 'absent'],
            default     => ['Account switched off', 'off'],
        };
    }
    if ($g['inv_id'] !== null) {
        $m = (int)$g['inv_minutes'];
        if ($m <= 0) {
            return ['Invitation expired', 'absent'];
        }
        $left = $m >= 2880 ? floor($m / 1440) . ' days' : ($m >= 120 ? floor($m / 60) . ' hours' : 'under 2 hours');
        return ['Invited, ' . $left . ' left', 'late'];
    }
    return ['No account yet', 'off'];
}

/* ---------- Page ---------- */

page_header('Team', $user, ['subtitle' => 'The guards at your sites and how they sign in. Invite a guard, then approve their registration.']);

// ---- The one-time invitation link ----
if ($link) {
    $first = trim((string)strtok($link['name'], ' '));
    $text  = "Hello {$first}, you have been invited to join {$app}. Open this link to create your account: {$link['url']}\n\n"
           . 'The link works once and expires in ' . invitation_ttl_hours() . ' hours.';
    $wa    = wa_number((string)$link['phone']);
    $waUrl = 'https://wa.me/' . ($wa ?? '') . '?text=' . rawurlencode($text);
    $smsTo = preg_replace('/[^0-9+]/', '', (string)$link['phone']);
    $smsUrl = 'sms:' . $smsTo . '?body=' . rawurlencode($text);

    echo '<div class="card" style="border-left:5px solid var(--hivis)">';
    echo '<div class="card-head"><h2 style="margin:0">Invitation for ' . e($link['name']) . '</h2></div>';
    echo '<p class="muted" style="margin:.2rem 0 .7rem">This link is shown only now. Anyone who opens it can register as this guard, so send it only to them. '
       . 'If you lose it, make a new invitation and this one stops working.</p>';
    echo '<input id="invlink" type="text" readonly value="' . e($link['url']) . '" onfocus="this.select()" aria-label="Invitation link">';
    echo '<p style="margin:.8rem 0 0;display:flex;flex-wrap:wrap;gap:.5rem">';
    echo '<button class="btn" type="button" id="copylink">Copy link</button>';
    echo '<a class="btn" style="background:#1f9d55" href="' . e($waUrl) . '" target="_blank" rel="noopener">Send on WhatsApp</a>';
    echo '<a class="btn link" href="' . e($smsUrl) . '">Send by SMS</a>';
    echo '</p>';
    if ($wa === null && (string)$link['phone'] !== '') {
        echo '<p class="muted" style="margin:.6rem 0 0">The phone number is not in a format WhatsApp understands, so WhatsApp will ask you to pick the contact.</p>';
    }
    echo '</div>';
}

// ---- Add guard ----
if ($canAdd) {
    if (!$sites) {
        echo '<div class="flash info">You have no sites assigned yet. Ask your administrator to assign you to a site.</div>';
    } else {
        echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="add">';
        echo '<div class="card-head"><h2 style="margin:0">Add a guard</h2></div><div class="grid-2">';
        echo '<div><label>Name</label><input name="name" required maxlength="120" autocomplete="off"></div>';
        echo '<div><label>Phone (to send the invitation)</label><input name="phone" maxlength="30" inputmode="tel" placeholder="e.g. 024 123 4567" autocomplete="off"></div>';
        echo '<div><label>Site</label><select name="site_id" required><option value="">Choose…</option>';
        foreach ($sites as $s) {
            echo '<option value="' . (int)$s['id'] . '"' . ($filterSite === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . '</option>';
        }
        echo '</select></div></div>';
        echo '<p style="margin:.9rem 0 0;display:flex;flex-wrap:wrap;gap:.5rem">';
        echo '<button class="btn" type="submit" name="then" value="invite">Add and invite</button>';
        echo '<button class="btn link" type="submit" name="then" value="">Add only</button></p></form>';
    }
}

// ---- Filters ----
if (count($sites) > 1 || $showInactive) {
    echo '<form method="get" class="card" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:end">';
    echo '<div style="flex:1;min-width:180px"><label>Site</label><select name="site" onchange="this.form.submit()"><option value="0">All my sites</option>';
    foreach ($sites as $s) {
        echo '<option value="' . (int)$s['id'] . '"' . ($filterSite === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . '</option>';
    }
    echo '</select></div>';
    echo '<label style="display:flex;align-items:center;gap:.5rem;margin:0;min-height:var(--tap)"><input type="checkbox" name="inactive" value="1" style="width:auto;min-height:0"'
       . ($showInactive ? ' checked' : '') . ' onchange="this.form.submit()"> Show inactive guards</label>';
    echo '<noscript><button class="btn" type="submit">Apply</button></noscript></form>';
}

// ---- List ----
if (!$guards) {
    echo '<div class="card"><p class="empty" style="margin:0">'
       . ($sites ? 'No guards here yet.' . ($canAdd ? ' Add the first one above.' : '') : 'No sites assigned to you yet.')
       . '</p></div>';
} else {
    echo '<div class="table-wrap"><table><thead><tr><th>Guard</th><th>Site</th><th>Account</th><th></th></tr></thead><tbody>';
    foreach ($guards as $g) {
        [$label, $cls] = team_state($g);
        echo '<tr' . ($g['active'] ? '' : ' class="inactive"') . '>';
        echo '<td><span class="person" style="border:0;padding:0"><span class="avatar" aria-hidden="true">' . e(initials((string)$g['name'])) . '</span>';
        echo '<span class="who"><strong>' . e($g['name']) . '</strong>'
           . ($g['phone'] ? '<small>' . e($g['phone']) . '</small>' : '')
           . ($g['username'] ? '<small>@' . e($g['username']) . '</small>' : '') . '</span></span></td>';
        echo '<td>' . e($g['site_name']) . '</td>';
        echo '<td><span class="pill ' . e($cls) . '">' . e($label) . '</span></td>';
        echo '<td>';
        if ($canAdd && $g['active'] && $g['user_id'] === null) {
            $open = $g['inv_id'] !== null && (int)$g['inv_minutes'] > 0;
            echo '<form method="post" class="inline">' . csrf_field()
               . '<input type="hidden" name="action" value="invite"><input type="hidden" name="guard_id" value="' . (int)$g['id'] . '">'
               . '<button class="btn link" type="submit">' . ($open ? 'New link' : 'Invite') . '</button></form> ';
            if ($g['inv_id'] !== null) {
                echo '<form method="post" class="inline">' . csrf_field()
                   . '<input type="hidden" name="action" value="revoke"><input type="hidden" name="invitation_id" value="' . (int)$g['inv_id'] . '">'
                   . '<button class="btn link" type="submit">Cancel invite</button></form>';
            }
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted">New link replaces the old one. A guard can sign in only after their registration is approved.</p>';
}

// The "Copy link" button for the one-time invitation card.
if ($link) {
    echo <<<'HTML'
<script>
(function () {
  var btn = document.getElementById('copylink'), box = document.getElementById('invlink');
  if (!btn || !box) { return; }
  btn.addEventListener('click', function () {
    function done() { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy link'; }, 2000); }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(box.value).then(done, function () { box.select(); document.execCommand('copy'); done(); });
    } else { box.select(); document.execCommand('copy'); done(); }
  });
})();
</script>
HTML;
}

page_footer();
