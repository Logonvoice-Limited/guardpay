<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();   // the calendar shows money, so admins only (same rule as Payroll)
$cid  = (int)$user['company_id'];
$pdo  = db();

$guardId = (int)($_GET['id'] ?? 0);
$period  = valid_period($_GET['m'] ?? '') ?? date('Y-m');
[$from, $to] = period_range($period);
$today = date('Y-m-d');

$st = $pdo->prepare(
    'SELECT g.*, s.name AS site_name, r.name AS role_name
     FROM guards g
     LEFT JOIN sites s ON s.id = g.site_id
     LEFT JOIN roles r ON r.id = g.role_id
     WHERE g.id = ? AND g.company_id = ?'
);
$st->execute([$guardId, $cid]);
$guard = $st->fetch();
if (!$guard) {
    http_response_code(404);
    exit('Guard not found.');
}

$st = $pdo->prepare(
    'SELECT a.*, s.name AS site_name, t.name AS task_name, u.name AS marker, u2.name AS editor
     FROM attendance a
     JOIN sites s ON s.id = a.site_id
     LEFT JOIN tasks t ON t.id = a.task_id
     JOIN users u ON u.id = a.marked_by
     LEFT JOIN users u2 ON u2.id = a.updated_by
     WHERE a.guard_id = ? AND a.company_id = ? AND a.work_date BETWEEN ? AND ?
     ORDER BY a.work_date'
);
$st->execute([$guardId, $cid, $from, $to]);
$rows = $st->fetchAll();
$byDate = array_column($rows, null, 'work_date');

$st = $pdo->prepare('SELECT pm.locked_at, u.name AS by_name FROM payroll_months pm JOIN users u ON u.id = pm.locked_by WHERE pm.company_id = ? AND pm.period = ?');
$st->execute([$cid, $period]);
$lock = $st->fetch();

// ---- Totals ----
$count = ['present' => 0, 'late' => 0, 'absent' => 0, 'off' => 0];
$earnedTotal = 0.0;
foreach ($rows as $r) {
    $count[$r['status']]++;
    $earnedTotal += (float)$r['earned'];
}

// A day counts as "not marked" only if it has passed and the guard was already on the books.
$startDay = substr((string)$guard['created_at'], 0, 10);
$last     = min($to, $today);
$unmarked = 0;
for ($d = new DateTime($from); $d->format('Y-m-d') <= $last; $d->modify('+1 day')) {
    $ds = $d->format('Y-m-d');
    if ($ds >= $startDay && !isset($byDate[$ds])) {
        $unmarked++;
    }
}

// ---- Calendar grid (weeks start on Monday) ----
$firstDay = new DateTime($from);
$offset   = (int)$firstDay->format('N') - 1;
$daysIn   = (int)$firstDay->format('t');
$letters  = ['present' => 'P', 'late' => 'L', 'absent' => 'A', 'off' => 'O'];

$cells = [];
$detail = [];
for ($n = 1; $n <= $daysIn; $n++) {
    $ds  = $period . '-' . str_pad((string)$n, 2, '0', STR_PAD_LEFT);
    $row = $byDate[$ds] ?? null;
    $label = date('l j F Y', strtotime($ds));

    if ($row) {
        $state = $row['status'];
    } elseif ($ds > $today) {
        $state = 'future';
    } elseif ($ds < $startDay) {
        $state = 'before';
    } else {
        $state = 'unmarked';
    }
    $cells[] = ['n' => $n, 'ds' => $ds, 'state' => $state, 'row' => $row, 'label' => $label];

    if ($state !== 'future' && $state !== 'before') {
        $detail[$ds] = [
            'label'  => $label,
            'status' => $row ? status_label($row['status']) : 'Not marked',
            'state'  => $state,
            'site'   => $row ? $row['site_name'] : $guard['site_name'],
            'siteId' => $row ? (int)$row['site_id'] : (int)$guard['site_id'],
            'task'   => $row ? ($row['task_name'] ?? '') : '',
            'rate'   => $row ? money($row['rate_snapshot']) : '',
            'earned' => $row ? money($row['earned']) : '',
            'by'     => $row ? $row['marker'] : '',
            'edited' => ($row && $row['editor']) ? ($row['editor'] . ', ' . $row['updated_at']) : '',
            'note'   => $row ? ($row['note'] ?? '') : '',
        ];
    }
}

$prev = (new DateTime($from))->modify('-1 month')->format('Y-m');
$next = (new DateTime($from))->modify('+1 month')->format('Y-m');
$self = 'guard_calendar.php?id=' . $guardId . '&m=';
$monthName = date('F Y', strtotime($from));

page_header($guard['name'], $user, [
    'crumbs'   => [['Guards', 'guards.php'], [$guard['name']]],
    'subtitle' => trim(($guard['site_name'] ?? '') . ($guard['role_name'] ? ' · ' . $guard['role_name'] : '') . ' · ' . $monthName, ' ·'),
    'active'   => 'guards.php',
]);

echo '<form method="get" class="card row-form daynav">';
echo '<input type="hidden" name="id" value="' . $guardId . '">';
echo '<a class="btn secondary" href="' . e($self . $prev) . '" aria-label="Previous month">&larr;</a>';
echo '<input type="month" name="m" value="' . e($period) . '" aria-label="Month" data-auto>';
echo '<a class="btn secondary" href="' . e($self . $next) . '" aria-label="Next month">&rarr;</a>';
if ($period !== date('Y-m')) {
    echo '<a class="btn link" href="' . e($self . date('Y-m')) . '">This month</a>';
}
echo '<button class="btn secondary" type="button" onclick="window.print()">Print</button>';
echo '</form>';

if ($lock) {
    echo '<div class="flash info">This month was closed by ' . e($lock['by_name']) . ' on ' . e(date('j M Y', strtotime((string)$lock['locked_at']))) . '. Attendance can\'t be changed until an admin reopens it on the Payroll page.</div>';
}

// ---- Summary ----
echo '<div class="tally tally-month">';
echo '<div class="earned"><span class="n">' . e(money($earnedTotal)) . '</span><span class="l">Earned in ' . e($monthName) . '</span></div>';
foreach (['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'off' => 'Off day'] as $k => $l) {
    echo '<div class="' . $k . '"><span class="n">' . (int)$count[$k] . '</span><span class="l">' . e($l) . '</span></div>';
}
echo '<div class="none"><span class="n">' . $unmarked . '</span><span class="l">Not marked</span></div>';
echo '</div>';
if ($unmarked > 0) {
    echo '<p class="muted" style="margin:.6rem 0 0">Days left empty earn nothing. Open the day to mark it.</p>';
}

// ---- Calendar ----
echo '<section class="card" style="margin-top:1rem"><div class="cal" role="group" aria-label="' . e($monthName) . '">';
foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $h) {
    echo '<div class="cal-h">' . $h . '</div>';
}
for ($i = 0; $i < $offset; $i++) {
    echo '<div class="cal-blank"></div>';
}
foreach ($cells as $c) {
    $cls   = 'cal-day ' . $c['state'] . ($c['ds'] === $today ? ' today' : '');
    $state = $c['state'];
    if ($state === 'future' || $state === 'before') {
        echo '<div class="' . $cls . '" aria-hidden="true"><span class="d">' . $c['n'] . '</span></div>';
        continue;
    }
    $aria = $c['label'] . ': ' . $detail[$c['ds']]['status'] . ($c['row'] ? ', ' . money($c['row']['earned']) : '');
    echo '<button type="button" class="' . $cls . '" data-date="' . e($c['ds']) . '" aria-label="' . e($aria) . '" aria-pressed="false">';
    echo '<span class="d">' . $c['n'] . '</span>';
    echo '<span class="s">' . ($c['row'] ? $letters[$state] : '') . '</span>';
    echo '<span class="amt">' . ($c['row'] ? e(number_format((float)$c['row']['earned'], 2)) : '') . '</span>';
    echo '</button>';
}
echo '</div>';
echo '<div class="cal-legend"><span><i class="present"></i>P Present</span><span><i class="late"></i>L Late</span><span><i class="absent"></i>A Absent</span><span><i class="off"></i>O Off day</span><span><i class="unmarked"></i>Not marked</span></div>';
echo '</section>';

// ---- Day detail (filled by the script below) ----
echo '<section class="card day-detail" id="dayDetail" aria-live="polite">';
echo '<p class="empty" id="dayHint">Tap a day to see the task, rate, amount, who marked it and any note.</p>';
echo '<div id="dayBody" hidden>';
echo '<div class="card-head"><h2 id="dayTitle"></h2><span class="pill" id="dayStatus"></span></div>';
echo '<dl id="dayList"></dl>';
echo '<a class="btn" id="dayEdit" href="#">Edit this day</a>';
echo '</div></section>';

// ---- Payslip table ----
echo '<h2>Payslip</h2>';
if (!$rows) {
    echo '<p class="muted">No records this month.</p>';
} else {
    echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Site</th><th>Task</th><th>Status</th><th class="num">Rate</th><th class="num">Earned</th><th>Marked by</th><th>Note</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td>' . e(date('D j M', strtotime($r['work_date']))) . '</td><td>' . e($r['site_name']) . '</td><td>' . e($r['task_name'] ?? '-') . '</td>';
        echo '<td><span class="pill ' . e($r['status']) . '">' . e(status_label($r['status'])) . '</span></td>';
        echo '<td class="num">' . e(money($r['rate_snapshot'])) . '</td><td class="num">' . e(money($r['earned'])) . '</td>';
        echo '<td>' . e($r['marker']) . ($r['editor'] ? '<br><span class="muted">edited by ' . e($r['editor']) . ' ' . e($r['updated_at']) . '</span>' : '') . '</td>';
        echo '<td>' . e($r['note'] ?? '') . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><td colspan="5">Total</td><td class="num">' . e(money($earnedTotal)) . '</td><td colspan="2"></td></tr></tfoot></table></div>';
}

$json = json_encode($detail, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<script>
(function () {
  var data = <?= $json ?>;
  var locked = <?= $lock ? 'true' : 'false' ?>;
  var hint = document.getElementById('dayHint'), body = document.getElementById('dayBody');
  var title = document.getElementById('dayTitle'), status = document.getElementById('dayStatus');
  var list = document.getElementById('dayList'), edit = document.getElementById('dayEdit');
  var days = Array.prototype.slice.call(document.querySelectorAll('button.cal-day'));

  Array.prototype.forEach.call(document.querySelectorAll('[data-auto]'), function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });

  function row(k, v) {
    if (!v) return;
    var dt = document.createElement('dt'), dd = document.createElement('dd');
    dt.textContent = k; dd.textContent = v;
    list.appendChild(dt); list.appendChild(dd);
  }

  function show(ds) {
    var d = data[ds]; if (!d) return;
    days.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-date') === ds ? 'true' : 'false'); });
    title.textContent = d.label;
    status.textContent = d.status;
    status.className = 'pill' + (d.state === 'unmarked' ? '' : ' ' + d.state);
    list.textContent = '';
    row('Site', d.site); row('Task', d.task); row('Rate', d.rate); row('Earned', d.earned);
    row('Marked by', d.by); row('Edited by', d.edited); row('Note', d.note);
    if (d.state === 'unmarked') row('Pay', 'Nothing recorded, so nothing earned yet.');
    edit.href = 'register_day.php?site_id=' + d.siteId + '&date=' + encodeURIComponent(ds);
    edit.textContent = locked ? 'View in register' : 'Edit this day';
    hint.hidden = true; body.hidden = false;
  }

  days.forEach(function (b) {
    b.addEventListener('click', function () {
      show(b.getAttribute('data-date'));
      document.getElementById('dayDetail').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    });
  });

  var t = document.querySelector('button.cal-day.today');
  if (t) show(t.getAttribute('data-date'));
})();
</script>
<?php
page_footer();
