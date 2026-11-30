<?php
declare(strict_types=1);

/** Config lookup with dot notation: config('app.timezone'). */
function config(?string $key = null, $default = null)
{
    static $cfg = null;

    if ($cfg === null) {
        $path = APP_ROOT . '/config.php';
        if (!is_file($path)) {
            throw new RuntimeException('config.php not found. Copy config.sample.php to config.php and fill it in.');
        }
        $cfg = require $path;
    }

    if ($key === null) {
        return $cfg;
    }

    $val = $cfg;
    foreach (explode('.', $key) as $part) {
        if (!is_array($val) || !array_key_exists($part, $val)) {
            return $default;
        }
        $val = $val[$part];
    }
    return $val;
}

/** HTML-escape. Use for every value printed into a page. */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function is_post(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Call at the top of every POST handler. */
function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(400);
        exit('Invalid or expired form. Go back, refresh the page and try again.');
    }
}

/* ---------- Flash messages ---------- */

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function flash_take(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

/* ---------- Money, dates, input parsing ---------- */

function money($amount): string
{
    return config('app.currency', 'GHS') . ' ' . number_format((float)$amount, 2);
}

/**
 * Parses an optional rate field.
 * Returns null for blank, a float >= 0 for valid input, false for invalid.
 *
 * @return float|null|false
 */
function parse_rate($raw)
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return null;
    }
    if (!is_numeric($raw)) {
        return false;
    }
    $v = (float)$raw;
    if ($v < 0 || $v > 99999999) {
        return false;
    }
    return round($v, 2);
}

/** Returns 'YYYY-MM-DD' if valid, otherwise null. */
function valid_date($raw): ?string
{
    $raw = (string)$raw;
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    return ($d && $d->format('Y-m-d') === $raw) ? $raw : null;
}

/** Returns 'YYYY-MM' if valid, otherwise null. */
function valid_period($raw): ?string
{
    $raw = (string)$raw;
    $d = DateTime::createFromFormat('Y-m-d', $raw . '-01');
    return ($d && $d->format('Y-m') === $raw) ? $raw : null;
}

/** First and last day of a 'YYYY-MM' period. */
function period_range(string $period): array
{
    $start = new DateTime($period . '-01');
    return [$start->format('Y-m-d'), $start->format('Y-m-t')];
}

function status_label(string $status): string
{
    $labels = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'off' => 'Off day'];
    return $labels[$status] ?? $status;
}

/** Stops spreadsheet formula injection when exporting text to CSV. */
function csv_safe($value): string
{
    $s = (string)$value;
    if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) {
        return "'" . $s;
    }
    return $s;
}

/* ---------- Text length helpers (work with or without the mbstring extension) ---------- */

function text_len(string $s): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($s, 'UTF-8');
    }
    return (int)preg_match_all('/./us', $s);
}

function text_cut(string $s, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    preg_match_all('/./us', $s, $m);
    return implode('', array_slice($m[0], 0, $max));
}
