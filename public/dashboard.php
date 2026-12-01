<?php
require __DIR__ . '/../src/bootstrap.php';
$user  = require_permission('attendance.view');
$cid   = (int)$user['company_id'];
$admin = is_admin($user);
$pdo   = db();

$today = date('Y-m-d');

$st = $pdo->prepare('SELECT * FROM companies WHERE id = ?');
$st->execute([$cid]);
$company = $st->fetch();

// ---- Sites this person may see (supervisors: their own only) ----
$sites   = accessible_sites($user);
$siteMap = array_column($sites, null, 'id');
$siteIds = array_map('intval', array_keys($siteMap));

// ---- Today's roll call: every active guard at those sites, with today's status if marked ----
$guards = [];
if ($siteIds) {
    $in = implode(',', array_fill(0, count($siteIds), '?'));
    $st = $pdo->prepare(
        "SELECT g.id, g.name, g.site_id, a.status, a.note
         FROM guards g
         LEFT JOIN attendance a ON a.guard_id = g.id AND a.work_date = ?
         WHERE g.company_id = ? AND g.active = 1 AND g.site_id IN ($in)
         ORDER BY g.name"
    );
    $st->execute(array_merge([$today, $cid], $siteIds));
    $guards = $st->fetchAll();
}

$tally = ['present' => 0, 'late' => 0, 'absent' => 0, 'off' => 0, 'none' => 0];
$perSite = [];
foreach ($siteIds as $sid) {
    $perSite[$sid] = ['total' => 0, 'marked' => 0];
}
$attention = ['absent' => [], 'late' => []];
foreach ($guards as $g) {
    $sid = (int)$g['site_id'];
    $key = $g['status'] ?? 'none';
    $tally[$key]++;
    $perSite[$sid]['total']++;
    if ($g['status'] !== null) {
        $perSite[$sid]['marked']++;
    }
    if ($key === 'absent' || $key === 'late') {
        $attention[$key][] = $g;
    }
}
$total    = count($guards);
$marked   = $total - $tally['none'];
$unmarked = $tally['none'];

// ---- Money and month status: admins only (supervisors never see payroll) ----
$monthEarned = 0.0;
$monthGuards = 0;
$prevLabel = $prevPeriod = '';
$prevLock = null;
$prevHasData = false;
if ($admin) {
    $first = date('Y-m-01');
    $st = $pdo->prepare('SELECT COALESCE(SUM(earned),0) AS total, COUNT(DISTINCT guard_id) AS n FROM attendance WHERE company_id = ? AND work_date BETWEEN ? AND ?');
    $st->execute([$cid, $first, $today]);
    $row = $st->fetch();
    $monthEarned = (float)$row['total'];
    $monthGuards = (int)$row['n'];

    $prev = new DateTime('first day of this month');
    $prev->modify('-1 month');
    $prevPeriod = $prev->format('Y-m');
    $prevLabel  = $prev->format('F Y');
    [$pFrom, $pTo] = period_range($prevPeriod);

    $st = $pdo->prepare('SELECT pm.locked_at, u.name AS by_name FROM payroll_months pm JOIN users u ON u.id = pm.locked_by WHERE pm.company_id = ? AND pm.period = ?');
    $st->execute([$cid, $prevPeriod]);
    $prevLock = $st->fetch();

    $st = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE company_id = ? AND work_date BETWEEN ? AND ?');
    $st->execute([$cid, $pFrom, $pTo]);
    $prevHasData = (int)$st->fetchColumn() > 0;
}

// ---- Words for the banner ----
$hour  = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$first = explode(' ', trim((string)$user['name']))[0];

if (!$sites) {
    $line = $admin ? 'Add your first site to start the roll call.' : 'No sites are assigned to you yet. Ask your admin.';
} elseif ($total === 0) {
    $line = 'No guards at your sites yet.';
} elseif ($unmarked === $total) {
    $line = 'Nobody is marked for today yet.';
} elseif ($unmarked > 0) {
    $line = "$marked of $total guards are marked today. $unmarked still to go.";
} else {
    $line = 'Everyone is marked for today.';
}

page_header('Dashboard', $user);

// Replace the plain page title with the banner (the title still exists for screen readers).
echo '<style>main.container > h1:first-of-type{position:absolute;left:-9999px}</style>';

echo '<section class="hero" id="hero">';
echo '<div class="hero-art" aria-hidden="true">' . brand_mark() . '</div>';
echo '<div class="hero-gl" id="heroGL" aria-hidden="true"></div>';
echo '<div class="hero-body">';
echo '<div class="date">' . e(date('l j F Y')) . ' · ' . e($company['name'] ?? '') . '</div>';
echo '<h1>' . e($greet) . ', ' . e($first) . '</h1>';
echo '<p>' . e($line) . '</p>';
echo '<a class="btn accent" href="register_day.php?date=' . e($today) . '">Open today\'s register</a>';
echo '</div></section>';

// ---- Setup nudges (admins) ----
if ($admin) {
    if ((float)$company['default_daily_rate'] <= 0) {
        echo '<div class="flash info">The company default daily rate is 0. Set it under <a href="settings.php">Settings</a> (or give sites, roles, tasks or guards their own rates), otherwise earnings will be 0.</div>';
    }
    if (!$sites) {
        echo '<div class="flash info">Next step: <a href="sites.php">add your first site</a>.</div>';
    } elseif ($total === 0) {
        echo '<div class="flash info">Next step: <a href="guards.php">add your guards</a>.</div>';
    }
}

echo '<div class="dash"><div class="dash-col">';

// ---- Today's attendance ----
$labels = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'off' => 'Off day', 'none' => 'Not marked'];
echo '<section class="card"><div class="card-head"><h2>Today\'s attendance</h2><span class="muted">' . e(date('D j M')) . '</span></div>';
if ($total > 0) {
    $summary = [];
    foreach ($labels as $k => $l) {
        $summary[] = $tally[$k] . ' ' . strtolower($l);
    }
    echo '<div class="roll" role="img" aria-label="' . e(implode(', ', $summary)) . '">';
    foreach ($tally as $k => $n) {
        if ($n > 0) {
            echo '<i class="' . e($k) . '" style="flex:' . (int)$n . ' 1 0"></i>';
        }
    }
    echo '</div><div class="tally">';
    foreach ($labels as $k => $l) {
        echo '<div class="' . e($k) . '"><span class="n">' . (int)$tally[$k] . '</span><span class="l">' . e($l) . '</span></div>';
    }
    echo '</div>';
} else {
    echo '<div class="roll-empty"></div><p class="empty">Guards you add will show up here as they are marked.</p>';
}
echo '</section>';

// ---- Site progress ----
echo '<section class="card"><div class="card-head"><h2>' . ($admin ? 'Sites' : 'Your sites') . '</h2></div>';
if (!$sites) {
    echo '<p class="empty">' . ($admin ? 'No sites yet.' : 'None assigned yet. Ask your admin.') . '</p>';
} else {
    echo '<div class="site-list">';
    foreach ($sites as $s) {
        $sid = (int)$s['id'];
        $t = $perSite[$sid]['total'];
        $m = $perSite[$sid]['marked'];
        $pct = $t > 0 ? (int)round($m / $t * 100) : 0;
        $done = ($t > 0 && $m === $t);
        $url = 'register_day.php?site_id=' . $sid . '&date=' . e($today);
        echo '<div class="site-row' . ($done ? ' done' : '') . '">';
        echo '<div><div class="name">' . e($s['name']) . '</div><div class="count">'
           . ($t === 0 ? 'No guards yet' : $m . ' of ' . $t . ' marked') . '</div></div>';
        if ($t > 0) {
            echo '<a class="btn small' . ($done ? ' secondary' : '') . '" href="' . $url . '">' . ($done ? 'Review' : 'Mark now') . '</a>';
        }
        echo '<div class="bar" role="img" aria-label="' . $pct . ' percent marked"><i style="width:' . $pct . '%"></i></div>';
        echo '</div>';
    }
    echo '</div>';
}
echo '</section>';

echo '</div><div class="dash-col">';

// ---- Absent and late today ----
echo '<section class="card"><div class="card-head"><h2>Absent or late today</h2></div>';
$rows = array_merge($attention['absent'], $attention['late']);
if (!$rows) {
    echo '<p class="empty">' . ($marked === 0 ? 'Nobody is marked yet.' : 'No one is absent or late so far.') . '</p>';
} else {
    echo '<div class="people">';
    foreach (array_slice($rows, 0, 12) as $g) {
        $s = $siteMap[(int)$g['site_id']]['name'] ?? '';
        echo '<div class="person"><span class="avatar" aria-hidden="true">' . e(initials((string)$g['name'])) . '</span>';
        echo '<span class="who"><strong>' . e($g['name']) . '</strong><small>' . e($s)
           . ($g['note'] ? ' · ' . e(text_cut((string)$g['note'], 40)) : '') . '</small></span>';
        echo '<span class="pill ' . e($g['status']) . '">' . e(status_label((string)$g['status'])) . '</span></div>';
    }
    echo '</div>';
    if (count($rows) > 12) {
        echo '<p class="muted">and ' . (count($rows) - 12) . ' more.</p>';
    }
}
echo '</section>';

// ---- Money and month status (admins only) ----
if ($admin) {
    echo '<section class="card"><div class="card-head"><h2>This month</h2><span class="muted">' . e(date('F Y')) . '</span></div>';
    echo '<div class="big-number">' . e(money($monthEarned)) . '</div>';
    echo '<p class="muted" style="margin:.2rem 0 0">earned so far' . ($monthGuards ? ' by ' . $monthGuards . ' guard' . ($monthGuards === 1 ? '' : 's') : '') . '</p>';
    echo '</section>';

    echo '<section class="card"><div class="card-head"><h2>' . e($prevLabel) . '</h2>';
    if ($prevLock) {
        echo '<span class="pill closed">Closed</span></div>';
        echo '<p class="muted" style="margin:0">Closed on ' . e(date('j M Y', strtotime((string)$prevLock['locked_at']))) . ' by ' . e($prevLock['by_name']) . '.</p>';
    } elseif ($prevHasData) {
        echo '<span class="pill open">Still open</span></div>';
        echo '<p style="margin:0 0 .8rem">Check the numbers, then close the month so attendance can\'t change after pay.</p>';
        echo '<a class="btn small" href="payroll.php?m=' . e($prevPeriod) . '">Review and close</a>';
    } else {
        echo '<span class="pill off">No records</span></div>';
        echo '<p class="muted" style="margin:0">Nothing was recorded for this month.</p>';
    }
    echo '</section>';
}

echo '</div></div>';

// ---- Banner animation: three.js loads only when it can (no reduced-motion, no data-saver) ----
?>
<script>
(function () {
  var host = document.getElementById('heroGL');
  if (!host) return;
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var saver = navigator.connection && navigator.connection.saveData;
  if (reduce || saver) return;                       // the static shield stays

  var s = document.createElement('script');
  s.src = 'https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js';
  s.async = true;
  s.onload = function () { try { start(); } catch (e) { /* no WebGL: static shield stays */ } };
  document.head.appendChild(s);

  function start() {
    var T = window.THREE; if (!T) return;
    var hero = document.getElementById('hero');
    var renderer = new T.WebGLRenderer({ alpha: true, antialias: true });
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    host.appendChild(renderer.domElement);
    renderer.domElement.style.cssText = 'width:100%;height:100%;display:block';

    var scene = new T.Scene();
    var camera = new T.PerspectiveCamera(40, 2, 0.1, 50);
    camera.position.z = 7;

    // The shield from the logo, extruded, drawn as lime edges over a dim navy body.
    var sh = new T.Shape();
    sh.moveTo(0, 1.7); sh.lineTo(-1.5, 1.1); sh.lineTo(-1.5, 0.1);
    sh.bezierCurveTo(-1.5, -0.84, -0.88, -1.52, 0, -1.7);
    sh.bezierCurveTo(0.88, -1.52, 1.5, -0.84, 1.5, 0.1);
    sh.lineTo(1.5, 1.1); sh.lineTo(0, 1.7);
    var geo = new T.ExtrudeGeometry(sh, { depth: 0.5, bevelEnabled: false, curveSegments: 14 });
    geo.center();
    var group = new T.Group();
    group.add(new T.Mesh(geo, new T.MeshBasicMaterial({ color: 0x1d3a54, transparent: true, opacity: 0.55 })));
    group.add(new T.LineSegments(new T.EdgesGeometry(geo, 20), new T.LineBasicMaterial({ color: 0xd8f03c })));

    // The check mark: two bars.
    var lime = new T.MeshBasicMaterial({ color: 0xd8f03c });
    var b1 = new T.Mesh(new T.BoxGeometry(0.87, 0.16, 0.1), lime);
    b1.position.set(-0.45, -0.25, 0.3); b1.rotation.z = -Math.PI / 4;
    var b2 = new T.Mesh(new T.BoxGeometry(1.5, 0.16, 0.1), lime);
    b2.position.set(0.25, 0, 0.3); b2.rotation.z = 0.838;
    group.add(b1, b2);
    scene.add(group);

    // A few drifting points.
    var N = 70, pos = new Float32Array(N * 3), i;
    for (i = 0; i < N; i++) { pos[i*3] = (Math.random()-0.5)*14; pos[i*3+1] = (Math.random()-0.5)*6; pos[i*3+2] = (Math.random()-0.5)*4; }
    var pg = new T.BufferGeometry();
    pg.setAttribute('position', new T.BufferAttribute(pos, 3));
    var pts = new T.Points(pg, new T.PointsMaterial({ color: 0x9fd0ff, size: 2, sizeAttenuation: false, transparent: true, opacity: 0.5 }));
    scene.add(pts);

    function size() {
      var w = hero.clientWidth, h = hero.clientHeight;
      renderer.setSize(w, h, false);
      camera.aspect = w / h; camera.updateProjectionMatrix();
      var vh = 2 * Math.tan(camera.fov * Math.PI / 360) * camera.position.z, vw = vh * camera.aspect;
      group.position.x = vw * (w < 700 ? 0.30 : 0.27);
      var sc = Math.min(1, (h / 200)) * (w < 700 ? 0.8 : 1);
      group.scale.setScalar(sc);
    }
    size();
    if (window.ResizeObserver) new ResizeObserver(size).observe(hero); else window.addEventListener('resize', size);
    hero.classList.add('gl-on');

    var visible = true, t0 = performance.now();
    if (window.IntersectionObserver) new IntersectionObserver(function (e) { visible = e[0].isIntersecting; }).observe(hero);
    (function loop(now) {
      requestAnimationFrame(loop);
      if (!visible || document.hidden) return;
      var t = (now - t0) / 1000;
      group.rotation.y = Math.sin(t * 0.45) * 0.75;
      group.rotation.x = Math.sin(t * 0.3) * 0.08;
      var a = pg.attributes.position.array;
      for (var j = 0; j < N; j++) { a[j*3+1] += 0.003; if (a[j*3+1] > 3) a[j*3+1] = -3; }
      pg.attributes.position.needsUpdate = true;
      renderer.render(scene, camera);
    })(performance.now());
  }
})();
</script>
<?php
page_footer();
