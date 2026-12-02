<?php
/**
 * codes.php: site registration codes, for supervisors and managers (and admins).
 *
 * A code lets guards register themselves at one site. They open join.php, enter the code
 * and their details, and land as PENDING; you approve them on the Approvals page.
 *
 *   - Needs guards.create. Supervisors and managers only see and make codes for their own sites.
 *   - The code is shown ONCE, right after it is made, because only its hash is stored.
 *     Lost it? Make a new one and revoke the old one.
 *
 * Needs migrations 001, 002 and 003, src/auth.php and src/registration_codes.php.
 */
require __DIR__ . '/../src/bootstrap.php';

$user = require_permission('guards.create');
$cid  = (int)$user['company_id'];
$pdo  = db();
$app  = (string)config('app.name', 'GuardPay');

$sites    = accessible_sites($user);
$siteName = array_column($sites, 'name', 'id');
$siteIds  = array_map('intval', array_keys($siteName));

$HOURS = [24 => '1 day', 72 => '3 days', 168 => '7 days'];

/* ---------- Actions ---------- */

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $hours = (int)($_POST['hours'] ?? 0);
        $r = create_registration_code(
            $user,
            (int)($_POST['site_id'] ?? 0),
            (int)($_POST['max_uses'] ?? 0),
            isset($HOURS[$hours]) ? $hours : 0   // only the three choices on the form are accepted
        );
        if ($r['ok']) {
            $_SESSION['reg_code'] = [
                'code' => $r['code'], 'url' => $r['url'], 'expires_at' => $r['expires_at'],
                'max_uses' => $r['max_uses'], 'site' => (string)($siteName[(int)($_POST['site_id'] ?? 0)] ?? ''),
            ];
            flash('success', 'Code ready. Share it below.');
        } else {
            flash('error', $r['error']);
        }
        redirect('codes.php');
    }

    if ($action === 'revoke') {
        $r = revoke_registration_code($user, (int)($_POST['code_id'] ?? 0));
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Code revoked. It no longer works.' : $r['error']);
        redirect('codes.php');
    }

    redirect('codes.php');
}

/* ---------- Data ---------- */

// The one-time code, shown once.
$fresh = $_SESSION['reg_code'] ?? null;
unset($_SESSION['reg_code']);

$codes = [];
if ($siteIds) {
    $in = implode(',', array_fill(0, count($siteIds), '?'));
    $st = $pdo->prepare(
        "SELECT rc.id, rc.code_hint, rc.max_uses, rc.used_count, rc.created_at, s.name AS site_name,
                TIMESTAMPDIFF(MINUTE, NOW(), rc.expires_at) AS minutes_left,
                CASE WHEN rc.revoked_at IS NOT NULL THEN 'revoked'
                     WHEN rc.expires_at <= NOW() THEN 'expired'
                     WHEN rc.used_count >= rc.max_uses THEN 'used'
                     ELSE 'open' END AS state
         FROM registration_codes rc
         JOIN sites s ON s.id = rc.site_id
         WHERE rc.company_id = ? AND rc.site_id IN ({$in})
         ORDER BY rc.id DESC
         LIMIT 30"
    );
    $st->execute(array_merge([$cid], $siteIds));
    $codes = $st->fetchAll();
}

/** [label, pill class] for a code. */
function code_state(array $c): array
{
    return match ($c['state']) {
        'open'    => ['Open', 'present'],
        'used'    => ['All uses taken', 'off'],
        'expired' => ['Expired', 'absent'],
        default   => ['Revoked', 'absent'],
    };
}

function code_left(int $m): string
{
    if ($m < 60)   { return 'under an hour left'; }
    if ($m < 2880) { return floor($m / 60) . ' hours left'; }
    return floor($m / 1440) . ' days left';
}

/* ---------- Page ---------- */

page_header('Join codes', $user, ['subtitle' => 'Let guards register themselves at a site. You approve each one before they can sign in.']);

// ---- The one-time code ----
if ($fresh) {
    $text = "To join {$app} at {$fresh['site']}: open {$fresh['url']} and enter the code {$fresh['code']}.\n\n"
          . 'You can use it until ' . substr((string)$fresh['expires_at'], 0, 16) . '. '
          . 'Your supervisor must approve you before you can sign in.';
    $waUrl  = 'https://wa.me/?text=' . rawurlencode($text);
    $smsUrl = 'sms:?body=' . rawurlencode($text);

    echo '<div class="card" style="border-left:5px solid var(--hivis)">';
    echo '<div class="card-head"><h2 style="margin:0">Code for ' . e($fresh['site']) . '</h2></div>';
    echo '<p class="muted" style="margin:.2rem 0 .7rem">This code is shown only now. Anyone who has it can register at this site '
       . '(up to ' . (int)$fresh['max_uses'] . ' ' . ((int)$fresh['max_uses'] === 1 ? 'person' : 'people') . '), '
       . 'so share it only with the guards you expect. If you lose it, make a new code and revoke this one.</p>';
    echo '<p id="regcode" style="font:700 2rem/1.2 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:.12em;margin:.2rem 0 .3rem;user-select:all">'
       . e($fresh['code']) . '</p>';
    echo '<p class="muted" style="margin:0 0 .8rem">Guards open <strong>' . e($fresh['url']) . '</strong></p>';
    echo '<p style="margin:0;display:flex;flex-wrap:wrap;gap:.5rem">';
    echo '<button class="btn" type="button" id="copycode">Copy message</button>';
    echo '<a class="btn" style="background:#1f9d55" href="' . e($waUrl) . '" target="_blank" rel="noopener">Share on WhatsApp</a>';
    echo '<a class="btn link" href="' . e($smsUrl) . '">Share by SMS</a>';
    echo '</p>';
    echo '<textarea id="codemsg" readonly style="position:absolute;left:-9999px" aria-hidden="true" tabindex="-1">' . e($text) . '</textarea>';
    echo '</div>';
}

// ---- Make a code ----
if (!$sites) {
    echo '<div class="flash info">You have no sites assigned yet. Ask your administrator to assign you to a site.</div>';
} else {
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="create">';
    echo '<div class="card-head"><h2 style="margin:0">Make a code</h2></div><div class="grid-2">';
    echo '<div><label>Site</label><select name="site_id" required><option value="">Choose…</option>';
    foreach ($sites as $s) {
        echo '<option value="' . (int)$s['id'] . '">' . e($s['name']) . '</option>';
    }
    echo '</select></div>';
    echo '<div><label>How many guards may use it?</label>'
       . '<input name="max_uses" type="number" inputmode="numeric" min="1" max="' . REG_CODE_MAX_USES . '" value="5" required></div>';
    echo '<div><label>Valid for</label><select name="hours">';
    foreach ($HOURS as $h => $label) {
        echo '<option value="' . (int)$h . '"' . ($h === 24 ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    echo '</select></div></div>';
    echo '<p style="margin:.9rem 0 0"><button class="btn" type="submit">Make code</button></p></form>';
}

// ---- Existing codes ----
if ($codes) {
    echo '<div class="table-wrap"><table><thead><tr><th>Site</th><th>Code</th><th>Used</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($codes as $c) {
        [$label, $cls] = code_state($c);
        echo '<tr' . ($c['state'] === 'open' ? '' : ' class="inactive"') . '>';
        echo '<td>' . e($c['site_name']) . '</td>';
        echo '<td><code>' . e($c['code_hint']) . '······</code></td>';
        echo '<td>' . (int)$c['used_count'] . ' of ' . (int)$c['max_uses'] . '</td>';
        echo '<td><span class="pill ' . e($cls) . '">' . e($label) . '</span>'
           . ($c['state'] === 'open' ? '<small class="muted" style="display:block">' . e(code_left((int)$c['minutes_left'])) . '</small>' : '')
           . '</td>';
        echo '<td>';
        if ($c['state'] === 'open') {
            echo '<form method="post" class="inline" onsubmit="return confirm(\'Revoke this code? Nobody will be able to register with it.\')">'
               . csrf_field()
               . '<input type="hidden" name="action" value="revoke"><input type="hidden" name="code_id" value="' . (int)$c['id'] . '">'
               . '<button class="btn link" type="submit">Revoke</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted">Codes are shown only when made, so this list shows just the first two characters. Revoke one you no longer want guards to use.</p>';
} elseif ($sites) {
    echo '<div class="card"><p class="empty" style="margin:0">No codes yet.</p></div>';
}

// The copy button for the one-time code.
if ($fresh) {
    echo <<<'HTML'
<script>
(function () {
  var btn = document.getElementById('copycode'), box = document.getElementById('codemsg');
  if (!btn || !box) { return; }
  btn.addEventListener('click', function () {
    function done() { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy message'; }, 2000); }
    function fallback() { box.style.left = '0'; box.select(); document.execCommand('copy'); box.style.left = '-9999px'; done(); }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(box.value).then(done, fallback);
    } else { fallback(); }
  });
})();
</script>
HTML;
}

page_footer();
