<?php
declare(strict_types=1);

/**
 * Shared admin page for the three "named thing with an optional rate" tables:
 * sites, roles and tasks. Handles add, rename/re-rate, and activate/deactivate.
 * Rows are deactivated, never deleted, so history stays intact.
 */
function named_rate_page(string $table, string $title, string $singular, string $help): void
{
    if (!in_array($table, ['sites', 'roles', 'tasks'], true)) {
        throw new InvalidArgumentException('Unsupported table.');
    }

    $user = require_admin();
    $cid  = (int)$user['company_id'];
    $pdo  = db();
    $self = basename($_SERVER['SCRIPT_NAME']);

    if (is_post()) {
        csrf_check();
        $action = $_POST['action'] ?? '';

        if ($action === 'add' || $action === 'update') {
            $name = trim((string)($_POST['name'] ?? ''));
            $rate = parse_rate($_POST['daily_rate'] ?? '');

            if ($name === '' || text_len($name) > 120) {
                flash('error', 'Enter a name (up to 120 characters).');
            } elseif ($rate === false) {
                flash('error', 'Rate must be a number of 0 or more, or blank.');
            } else {
                try {
                    if ($action === 'add') {
                        $st = $pdo->prepare("INSERT INTO {$table} (company_id, name, daily_rate) VALUES (?, ?, ?)");
                        $st->execute([$cid, $name, $rate]);
                        flash('success', ucfirst($singular) . ' added.');
                    } else {
                        $st = $pdo->prepare("UPDATE {$table} SET name = ?, daily_rate = ? WHERE id = ? AND company_id = ?");
                        $st->execute([$name, $rate, (int)($_POST['id'] ?? 0), $cid]);
                        flash('success', ucfirst($singular) . ' saved.');
                    }
                } catch (PDOException $ex) {
                    if ($ex->getCode() === '23000') {
                        flash('error', 'A ' . $singular . ' with that name already exists.');
                    } else {
                        throw $ex;
                    }
                }
            }
        } elseif ($action === 'toggle') {
            $st = $pdo->prepare("UPDATE {$table} SET active = 1 - active WHERE id = ? AND company_id = ?");
            $st->execute([(int)($_POST['id'] ?? 0), $cid]);
            flash('success', ucfirst($singular) . ' updated.');
        }

        redirect($self);
    }

    $st = $pdo->prepare("SELECT * FROM {$table} WHERE company_id = ? ORDER BY active DESC, name");
    $st->execute([$cid]);
    $rows = $st->fetchAll();

    page_header($title, $user);
    echo '<p class="muted">' . e($help) . '</p>';

    echo '<form method="post" class="card row-form">' . csrf_field();
    echo '<input type="hidden" name="action" value="add">';
    echo '<input name="name" placeholder="' . e(ucfirst($singular)) . ' name" required maxlength="120">';
    echo '<input name="daily_rate" placeholder="Daily rate (optional)" inputmode="decimal">';
    echo '<button class="btn" type="submit">Add</button></form>';

    if (!$rows) {
        echo '<p class="muted">Nothing here yet.</p>';
    }

    foreach ($rows as $r) {
        $cls = $r['active'] ? '' : ' inactive';
        echo '<div class="card' . $cls . '">';
        echo '<form method="post" class="row-form">' . csrf_field();
        echo '<input type="hidden" name="action" value="update">';
        echo '<input type="hidden" name="id" value="' . (int)$r['id'] . '">';
        echo '<input name="name" value="' . e($r['name']) . '" required maxlength="120">';
        echo '<input name="daily_rate" value="' . e($r['daily_rate'] ?? '') . '" placeholder="No rate" inputmode="decimal">';
        echo '<button class="btn secondary" type="submit">Save</button></form>';

        echo '<form method="post" class="inline">' . csrf_field();
        echo '<input type="hidden" name="action" value="toggle">';
        echo '<input type="hidden" name="id" value="' . (int)$r['id'] . '">';
        echo '<button class="btn link" type="submit">' . ($r['active'] ? 'Deactivate' : 'Activate') . '</button>';
        echo $r['active'] ? '' : ' <span class="muted">(inactive)</span>';
        echo '</form></div>';
    }

    page_footer();
}
