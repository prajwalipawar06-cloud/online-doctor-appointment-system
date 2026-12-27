<?php
/**
 * View / URL / formatting / validation helpers.
 */
declare(strict_types=1);

/* ------------------------------------------------------------------- URLs */

function url(string $route = ''): string
{
    $route = trim($route, '/');
    $entry = BASE_PATH . '/index.php';
    return $route === '' ? $entry : $entry . '/' . $route;
}

function asset(string $path): string
{
    return BASE_PATH . '/' . ltrim($path, '/');
}

function current_route(): string
{
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $self = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $pos  = strpos($path, $self);
    if ($pos !== false) {
        $path = substr($path, $pos + strlen($self));
    }
    return trim($path, '/');
}

function redirect(string $route = ''): never
{
    header('Location: ' . url($route), true, 302);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function back(): never
{
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '' && str_starts_with($ref, (string) ($_SERVER['HTTP_HOST'] ?? ''))) {
        header('Location: ' . $ref, true, 302);
        exit;
    }
    redirect('');
}

/* ------------------------------------------------------------------ Escaping */

/** HTML-escape. Always use this when printing user supplied data. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ------------------------------------------------------------------- Flash */

function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function success(string $m): void
{
    flash('success', $m);
}

function error(string $m): void
{
    flash('error', $m);
}

function info(string $m): void
{
    flash('info', $m);
}

function warning(string $m): void
{
    flash('warning', $m);
}

/** Pull and clear all pending flash messages. */
function take_flashes(): array
{
    $items = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $items;
}

function flash_errors(array $errors): void
{
    foreach ($errors as $message) {
        flash('error', $message);
    }
}

/* -------------------------------------------------------------------- CSRF */

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $token = (string) ($_POST['_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($_SESSION['_csrf'] ?? null) || !hash_equals($_SESSION['_csrf'], $token)) {
        http_response_code(419);
        flash('error', 'Your session expired. Please try that again.');
        back();
    }
}

/* ------------------------------------------------------------ Old input     */

function remember_input(array $input): void
{
    unset($input['password'], $input['password_confirm'], $input['_token']);
    $_SESSION['_old'] = $input;
}

function restore_old(): array
{
    $old = $_SESSION['_old'] ?? [];
    unset($_SESSION['_old']);
    return $old;
}

function old(string $key, mixed $default = ''): mixed
{
    return $_SESSION['_old'][$key] ?? $default;
}

function clear_old(): void
{
    unset($_SESSION['_old']);
}

/* ------------------------------------------------------------------ Format */

function money(float|int|string|null $amount): string
{
    return CURRENCY . number_format((float) $amount, 0);
}

function fmt_date(?string $date, string $format = DATE_FORMAT): string
{
    if (!$date) {
        return '—';
    }
    $ts = strtotime($date);
    return $ts ? date($format, $ts) : '—';
}

function fmt_time(?string $time): string
{
    if (!$time) {
        return '—';
    }
    $ts = strtotime('2000-01-01 ' . $time);
    return $ts ? date(TIME_FORMAT, $ts) : (string) $time;
}

function fmt_datetime(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date('d M Y, g:i A', $ts) : '—';
}

/** "Today", "Tomorrow", "Yesterday" or a formatted date. */
function relative_day(string $date): string
{
    $ts   = strtotime($date);
    $diff = (int) floor(($ts - strtotime('today')) / 86400);
    return match ($diff) {
        0       => 'Today',
        1       => 'Tomorrow',
        -1      => 'Yesterday',
        default => date('D, ' . DATE_FORMAT, $ts),
    };
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = mb_substr((string) ($parts[0] ?? ''), 0, 1);
    $last  = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last) ?: '?';
}

function avatar_color(string $seed): string
{
    $palette = ['#0ea5a4', '#6366f1', '#ec4899', '#f59e0b', '#10b981', '#8b5cf6', '#ef4444', '#0ea5e9'];
    return $palette[abs(crc32($seed)) % count($palette)];
}

function str_excerpt(?string $text, int $limit = 160): string
{
    $text = trim(preg_replace('/\s+/', ' ', (string) $text) ?? '');
    return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
}

function age_from_dob(?string $dob): ?int
{
    if (!$dob) {
        return null;
    }
    $ts = strtotime($dob);
    return $ts ? (int) ((time() - $ts) / 31557600) : null;
}

/** Days of the week indexed by PHP's date('w') - 0 = Sunday. */
function day_names(): array
{
    return ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
}

function day_short(int $dow): string
{
    return substr(day_names()[$dow % 7], 0, 3);
}

/* ----------------------------------------------------------------- Ratings */

function stars_html(float $rating, int $reviews = 0): string
{
    $full  = (int) floor($rating);
    $half  = ($rating - $full) >= 0.5;
    $html  = '<span class="stars" aria-label="Rated ' . number_format($rating, 1) . ' out of 5">';
    for ($i = 1; $i <= 5; $i++) {
        if ($i <= $full) {
            $html .= '<span class="star on">&#9733;</span>';
        } elseif ($i === $full + 1 && $half) {
            $html .= '<span class="star half">&#9733;</span>';
        } else {
            $html .= '<span class="star">&#9734;</span>';
        }
    }
    $html .= '</span>';
    if ($reviews > 0) {
        $html .= '<span class="rating-num">' . number_format($rating, 1)
               . '<small> (' . $reviews . ')</small></span>';
    }
    return $html;
}

/* ----------------------------------------------------------------- Status  */

/** @return array{label:string,tone:string,icon:string} */
function appointment_status_meta(string $status): array
{
    return match ($status) {
        'pending'   => ['label' => 'Awaiting confirmation', 'tone' => 'warning', 'icon' => 'clock'],
        'confirmed' => ['label' => 'Confirmed', 'tone' => 'success', 'icon' => 'check'],
        'completed' => ['label' => 'Completed', 'tone' => 'info', 'icon' => 'check-double'],
        'cancelled' => ['label' => 'Cancelled', 'tone' => 'danger', 'icon' => 'x'],
        'rejected'  => ['label' => 'Declined', 'tone' => 'danger', 'icon' => 'x'],
        default     => ['label' => ucfirst($status), 'tone' => 'muted', 'icon' => 'dot'],
    };
}

function user_status_meta(string $status): array
{
    return match ($status) {
        'active'    => ['label' => 'Approved', 'tone' => 'success', 'icon' => 'check'],
        'pending'   => ['label' => 'Approval pending', 'tone' => 'warning', 'icon' => 'clock'],
        'rejected'  => ['label' => 'Rejected', 'tone' => 'danger', 'icon' => 'x'],
        'suspended' => ['label' => 'Removed', 'tone' => 'muted', 'icon' => 'ban'],
        default     => ['label' => ucfirst($status), 'tone' => 'muted', 'icon' => 'dot'],
    };
}

/* ------------------------------------------------------------------ Slots  */

/**
 * Expand a doctor's weekly schedule into concrete time slots for one date.
 *
 * @param array<int,array<string,mixed>> $schedules schedule rows for the doctor
 * @param array<int,string>              $taken     start times already booked
 * @return array<int,array{time:string,end:string,past:bool,booked:bool}>
 */
function build_slots(array $schedules, string $date, array $taken = []): array
{
    $dow      = (int) date('w', strtotime($date));
    $taken    = array_flip(array_map(static fn ($t) => substr((string) $t, 0, 5), $taken));
    $now      = time() + (PATIENT_CANCEL_LEAD_HOURS * 3600);
    $slots    = [];

    foreach ($schedules as $row) {
        if ((int) ($row['is_active'] ?? 1) !== 1 || (int) $row['day_of_week'] !== $dow) {
            continue;
        }
        $step = max(5, (int) ($row['slot_minutes'] ?: DEFAULT_SLOT_MINUTES)) * 60;
        $cur  = strtotime($date . ' ' . $row['start_time']);
        $stop = strtotime($date . ' ' . $row['end_time']);

        while ($cur !== false && $stop !== false && $cur + $step <= $stop) {
            $time = date('H:i', $cur);
            $slots[] = [
                'time'   => $time,
                'end'    => date('H:i', $cur + $step),
                'past'   => $cur <= $now,
                'booked' => isset($taken[$time]),
            ];
            $cur += $step;
        }
    }

    usort($slots, static fn ($a, $b) => strcmp($a['time'], $b['time']));
    return $slots;
}

/**
 * The unique key that stops a doctor being double booked.
 *
 * The doctor id has to be part of the key: two different doctors can perfectly
 * well be seeing different patients at 10:00 on the same day.
 */
function slot_key(int $doctorId, string $date, string $time): string
{
    return $doctorId . '|' . date('Y-m-d', strtotime($date)) . ' ' . substr($time, 0, 5);
}

/** The first bookable date within the booking window. */
function bookable_from(): string
{
    $from = date('Y-m-d', strtotime('today +' . PATIENT_CANCEL_LEAD_HOURS . ' hours'));
    return date('Y-m-d', max(strtotime($from), strtotime('today')));
}

function bookable_until(): string
{
    return date('Y-m-d', strtotime('today +' . BOOKING_WINDOW_DAYS . ' days'));
}

/* -------------------------------------------------------------- Validation */

function is_valid_email(string $email): bool
{
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}

function clean_str(mixed $value, int $max = 255): string
{
    $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    return mb_substr($value, 0, $max);
}

function slugify(string $value): string
{
    $slug = mb_strtolower(trim($value));
    $slug = preg_replace('/[^\p{L}\p{N}]+/u', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return $slug === '' ? 'item-' . substr(md5($value), 0, 6) : $slug;
}

function clean_text(mixed $value, int $max = 5000): string
{
    $value = trim((string) $value);
    return mb_substr($value, 0, $max);
}

function valid_password(string $password): ?string
{
    if (mb_strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        return 'Password must contain at least one letter and one number.';
    }
    return null;
}

/* ----------------------------------------------------------------- Views   */

/**
 * Render a view file into a string. The layout templates receive the same
 * variables, so pass the page metadata with every render call.
 */
function view(string $template, array $data = []): string
{
    $file = VIEWS_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $template) . '.php';
    if (!is_file($file)) {
        throw new RuntimeException('View not found: ' . $template);
    }
    extract($data, EXTR_SKIP);
    ob_start();
    require $file;
    return (string) ob_get_clean();
}

/** Render a page inside one of the layouts in views/layouts. */
function layout(string $layoutName, string $template, array $data = []): never
{
    $content   = view($template, $data);
    $data['__content'] = $content;
    echo view('layouts/' . $layoutName, $data);
    exit;
}

/* -------------------------------------------------------------- Misc bits  */

/** Deterministic pastel background for a hero/empty state. */
function hash_color(string $seed): string
{
    $palette = ['#e0f2f1', '#e8eaf6', '#fce4ec', '#fff3e0', '#e8f5e9', '#f3e5f5', '#e0f7fa', '#fff8e1'];
    return $palette[abs(crc32($seed)) % count($palette)];
}

function unique_code(string $prefix = 'MB'): string
{
    return $prefix . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function query_string(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
    $qs = http_build_query($params);
    return $qs === '' ? '' : '?' . $qs;
}

function with_query(array $overrides = []): string
{
    return (string) ($_SERVER['REQUEST_URI'] ?? url(''));
}

function page_link(string $route, array $params, int $page): string
{
    return url($route) . '?' . http_build_query(array_merge($params, ['page' => $page]));
}

function is_active_nav(string $key, array $data): bool
{
    $current = (string) ($data['activeNav'] ?? '');
    if ($current === $key) {
        return true;
    }
    return str_starts_with($current, $key . ':');
}

/* ------------------------------------------------------------------ Icons */

function icon_map(): array
{
    static $icons = null;

    if ($icons === null) {
        $p = [
            'stethoscope' => '<path d="M4.8 2.3v6.2a4.8 4.8 0 0 0 9.6 0V2.3"/><path d="M4.8 2.3H3a1 1 0 0 0-1 1v1.2a1 1 0 0 0 1 1h.8"/><path d="M14.4 2.3H16a1 1 0 0 1 1 1v1.2a1 1 0 0 1-1 1h-.8"/><path d="M9.6 13.3v1.4a4.6 4.6 0 0 0 9.2 0v-1.6"/><circle cx="18.8" cy="10.6" r="2.1"/>',
            'user'        => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
            'users'       => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'calendar'    => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
            'calendar-check' => '<path d="M8 2v4M16 2v4"/><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M9 15l2 2 4-4"/>',
            'clock'       => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.2 1.9"/>',
            'check'       => '<path d="M20 6L9 17l-5-5"/>',
            'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="M8.5 12.2l2.4 2.4 4.6-4.9"/>',
            'check-double' => '<path d="M2 12.5l4 4 7-7.5"/><path d="M11 15.5l2 2 7-7.5"/>',
            'x'           => '<path d="M18 6L6 18M6 6l12 12"/>',
            'x-circle'    => '<circle cx="12" cy="12" r="9"/><path d="M15 9l-6 6M9 9l6 6"/>',
            'ban'         => '<circle cx="12" cy="12" r="9"/><path d="M5.6 5.6l12.8 12.8"/>',
            'plus'        => '<path d="M12 5v14M5 12h14"/>',
            'minus'       => '<path d="M5 12h14"/>',
            'search'      => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.6-3.6"/>',
            'filter'      => '<path d="M22 3H2l8 9.5V19l4 2v-8.5L22 3z"/>',
            'star'        => '<path d="M12 2.5l2.9 6 6.6.9-4.8 4.6 1.2 6.5L12 17.4 6.1 20.5l1.2-6.5L2.5 9.4l6.6-.9 2.9-6z"/>',
            'map-pin'     => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/>',
            'phone'       => '<path d="M21.5 16.9v2.6a1.8 1.8 0 0 1-2 1.8 17.8 17.8 0 0 1-7.7-2.8 17.5 17.5 0 0 1-5.4-5.4A17.8 17.8 0 0 1 3.6 5.3a1.8 1.8 0 0 1 1.8-2h2.6a1.8 1.8 0 0 1 1.8 1.5c.1 1 .3 1.9.6 2.8a1.8 1.8 0 0 1-.4 1.9l-1.1 1.1a14.5 14.5 0 0 0 5.4 5.4l1.1-1.1a1.8 1.8 0 0 1 1.9-.4c.9.3 1.8.5 2.8.6a1.8 1.8 0 0 1 1.5 1.8z"/>',
            'mail'        => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 6.5l-10 6-10-6"/>',
            'lock'        => '<rect x="3.5" y="10.5" width="17" height="11" rx="2"/><path d="M7.5 10.5V7a4.5 4.5 0 0 1 9 0v3.5"/>',
            'logout'      => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
            'dashboard'   => '<rect x="3" y="3" width="7.5" height="9"/><rect x="13.5" y="3" width="7.5" height="5.5"/><rect x="13.5" y="12" width="7.5" height="9"/><rect x="3" y="15.5" width="7.5" height="5.5"/>',
            'settings'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.6 1.6 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.6 1.6 0 0 0-1.8-.3 1.6 1.6 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1A1.6 1.6 0 0 0 9 19.4a1.6 1.6 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.6 1.6 0 0 0 .3-1.8 1.6 1.6 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1A1.6 1.6 0 0 0 4.6 9a1.6 1.6 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.6 1.6 0 0 0 1.8.3H9a1.6 1.6 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.6 1.6 0 0 0 1 1.5 1.6 1.6 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.6 1.6 0 0 0-.3 1.8V9a1.6 1.6 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.6 1.6 0 0 0-1.5 1z"/>',
            'shield'      => '<path d="M12 22s8-4 8-10V5.5l-8-3-8 3V12c0 6 8 10 8 10z"/><path d="M9 12l2 2 4-4"/>',
            'home'        => '<path d="M3 9.5L12 3l9 6.5V20a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9.5z"/><path d="M9 22V12h6v10"/>',
            'chevron-right' => '<path d="M9 18l6-6-6-6"/>',
            'chevron-left'  => '<path d="M15 18l-6-6 6-6"/>',
            'chevron-down'  => '<path d="M6 9l6 6 6-6"/>',
            'arrow-right' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
            'arrow-left'  => '<path d="M19 12H5M11 18l-6-6 6-6"/>',
            'eye'         => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/>',
            'eye-off'     => '<path d="M17.9 17.9A10.4 10.4 0 0 1 12 19C5.6 19 2 12 2 12a18.5 18.5 0 0 1 5.1-5.9M9.9 4.2A10.4 10.4 0 0 1 12 4c6.4 0 10 7 10 7a18.5 18.5 0 0 1-2.2 3.2M1 1l22 22"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
            'edit'        => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.1 2.1 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>',
            'trash'       => '<path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/>',
            'download'    => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5M12 15V3"/>',
            'upload'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M17 8l-5-5-5 5M12 3v12"/>',
            'alert'       => '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5v.01"/>',
            'info'        => '<circle cx="12" cy="12" r="9"/><path d="M12 16v-5M12 8v.01"/>',
            'help'        => '<circle cx="12" cy="12" r="9"/><path d="M9.2 9.3a2.9 2.9 0 0 1 5.6 1c0 1.9-2.8 2.2-2.8 3.7M12 17.5v.01"/>',
            'sparkles'    => '<path d="M12 2.5l1.9 4.6 4.6 1.9-4.6 1.9L12 15.5l-1.9-4.6L5.5 9l4.6-1.9L12 2.5z"/><path d="M19 15l.9 2.1 2.1.9-2.1.9-.9 2.1-.9-2.1-2.1-.9 2.1-.9.9-2.1z"/>',
            'video'       => '<rect x="2" y="6" width="14" height="12" rx="2"/><path d="M22 8.5l-6 3.5 6 3.5v-7z"/>',
            'building'    => '<rect x="4" y="2" width="16" height="20" rx="2"/><path d="M9 22v-4h6v4M8 6h.01M12 6h.01M16 6h.01M8 10h.01M12 10h.01M16 10h.01M8 14h.01M12 14h.01M16 14h.01"/>',
            'award'       => '<circle cx="12" cy="8" r="6"/><path d="M15.5 13.2L17 22l-5-3-5 3 1.5-8.8"/>',
            'briefcase'   => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>',
            'file-text'   => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/>',
            'menu'        => '<path d="M3 6h18M3 12h18M3 18h18"/>',
            'close'       => '<path d="M18 6L6 18M6 6l12 12"/>',
            'sun'         => '<circle cx="12" cy="12" r="4.5"/><path d="M12 1.5v2.5M12 20v2.5M4.2 4.2l1.8 1.8M18 18l1.8 1.8M1.5 12H4M20 12h2.5M4.2 19.8L6 18M18 6l1.8-1.8"/>',
            'moon'        => '<path d="M21 13.2A9 9 0 1 1 10.8 3a7 7 0 0 0 10.2 10.2z"/>',
            'heart-pulse' => '<path d="M20.4 5.6a5.2 5.2 0 0 0-7.4 0L12 6.6l-1-1a5.2 5.2 0 1 0-7.4 7.4l1 1L12 21.4l7.4-7.4 1-1a5.2 5.2 0 0 0 0-7.4z"/><path d="M3.5 12.5h3.2l1.6-2.8 2.4 5 1.7-3 1 1.3h3.6"/>',
            'activity'    => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
            'chart'       => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
            'list'        => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
            'refresh'     => '<path d="M21 12a9 9 0 1 1-2.6-6.4M21 3v6h-6"/>',
            'heart'       => '<path d="M20.8 5.6a5.2 5.2 0 0 0-7.4 0L12 7l-1.4-1.4a5.2 5.2 0 1 0-7.4 7.4L12 21.4l8.8-8.4a5.2 5.2 0 0 0 0-7.4z"/>',
            'brain'       => '<path d="M12 4.5a3 3 0 0 0-5.7-1.3A3 3 0 0 0 3.5 8a3 3 0 0 0-.5 4.6A3 3 0 0 0 5 17.7 3 3 0 0 0 12 19.5z"/><path d="M12 4.5a3 3 0 0 1 5.7-1.3A3 3 0 0 1 20.5 8a3 3 0 0 1 .5 4.6A3 3 0 0 1 19 17.7 3 3 0 0 1 12 19.5z"/><path d="M12 4.5v15"/>',
            'baby'        => '<circle cx="12" cy="13" r="8"/><path d="M9 10h.01M15 10h.01M9.5 15.5a4 4 0 0 0 5 0M9 5c1-1.5 5-1.5 6 0"/>',
            'tooth'       => '<path d="M12 5.5C10.5 4 8 4 6.5 5.5 5 7 6 9.5 7 12.5c.6 1.8.6 6.5 2.2 6.5 1.4 0 1.2-4.5 2.8-4.5s1.4 4.5 2.8 4.5c1.6 0 1.6-4.7 2.2-6.5 1-3-.3-5.5-1.5-7-1.5-1.5-4-1.5-5.5 0z"/>',
            'ear'         => '<path d="M6 8.5a6 6 0 1 1 12 0c0 2.5-2 3.5-3 4.5s-1.5 2-1 3.5 1 3-1.5 3.5S8 18 8 16.5"/><path d="M9.5 9a2.5 2.5 0 0 1 5 .5"/>',
            'female'      => '<circle cx="12" cy="9" r="5.5"/><path d="M12 14.5V22M8.5 18h7"/>',
            'skin'        => '<path d="M12 3c4 0 7 3 7 7 0 5-4 11-7 11S5 15 5 10c0-4 3-7 7-7z"/><circle cx="12" cy="10" r="2.4"/>',
            'bone'        => '<path d="M6.5 4.5a2.2 2.2 0 0 1 3.9 1.2l5.2 5.2a2.2 2.2 0 1 1-1.3 1.3L9 7a2.2 2.2 0 1 1-2.5-2.5z"/>',
            'mind'        => '<path d="M9.5 4A3.5 3.5 0 0 0 6 7.5 3 3 0 0 0 4 10.5 3 3 0 0 0 5 13.5 3 3 0 0 0 7.5 16 3.5 3.5 0 0 0 11 19V5.5A3.5 3.5 0 0 0 9.5 4z"/><path d="M14.5 4A3.5 3.5 0 0 1 18 7.5a3 3 0 0 1 2 3 3 3 0 0 1-1 3 3 3 0 0 1-2.5 2.5A3.5 3.5 0 0 1 13 19V5.5A3.5 3.5 0 0 1 14.5 4z"/>',
            'graduation'  => '<path d="M22 9L12 4 2 9l10 5 10-5z"/><path d="M6 11.5V17c0 1.5 3 3 6 3s6-1.5 6-3v-5.5"/>',
            'ticket'      => '<path d="M3 9V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v3a3 3 0 0 0 0 6v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-3a3 3 0 0 0 0-6z"/><path d="M13 5v2M13 11v2M13 17v2"/>',
            'receipt'     => '<path d="M5 3v18l2.5-1.5L10 21l2-1.5L14 21l2.5-1.5L19 21V3z"/><path d="M9 8h6M9 12h6"/>',
            'sliders'     => '<path d="M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6"/>',
            'inbox'       => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5.1L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.7 4H7.3a2 2 0 0 0-1.8 1.1z"/>',
            'clipboard'   => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6M9 16h4"/>',
        ];
        $icons = $p;
    }
    return $icons;
}

/** Inline SVG icon. */
function icon(string $name, string $class = ''): string
{
    $icons = icon_map();
    $path  = $icons[$name] ?? $icons['dot'] ?? '<circle cx="12" cy="12" r="3"/>';
    $cls   = trim('ico ' . $class);
    return '<svg class="' . e($cls) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '
        . 'width="20" height="20">' . $path . '</svg>';
}

/** Status pill markup. */
function status_badge(string $status, string $kind = 'appointment'): string
{
    $meta = $kind === 'user' ? user_status_meta($status) : appointment_status_meta($status);
    return '<span class="badge badge-' . e($meta['tone']) . '">'
        . icon($meta['icon']) . e($meta['label']) . '</span>';
}
