<?php
/**
 * Session authentication, registration and role / approval guards.
 */
declare(strict_types=1);

namespace App;

use RuntimeException;

final class Auth
{
    private static ?array $user = null;
    private static bool $resolved = false;

    /* --------------------------------------------------------------- queries */

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        return Database::one(
            'SELECT u.*, d.specialty_id, d.qualifications, d.experience_years, d.consultation_fee,
                    d.bio, d.clinic_name, d.clinic_address, d.license_no, d.is_available,
                    d.rating_sum, d.rating_count, d.rejection_reason, s.name AS specialty, s.icon AS specialty_icon
             FROM users u
             LEFT JOIN doctor_profiles d ON d.user_id = u.id
             LEFT JOIN specialties s     ON s.id = d.specialty_id
             WHERE u.id = ?',
            [$id]
        );
    }

    /** @return array<string,mixed>|null */
    public static function findByEmail(string $email): ?array
    {
        return Database::one('SELECT * FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
    }

    public static function emailExists(string $email): bool
    {
        return (bool) Database::value('SELECT id FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
    }

    /* ------------------------------------------------------------- lifecycle */

    public static function register(array $data, string $role = 'patient', string $status = 'active'): int
    {
        $email = mb_strtolower(trim($data['email']));

        return Database::insert(
            'INSERT INTO users (name, email, password, phone, gender, date_of_birth, address, role, status)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [
                clean_str($data['name'], 120),
                $email,
                password_hash($data['password'], PASSWORD_DEFAULT),
                clean_str($data['phone'] ?? '', 30) ?: null,
                clean_str($data['gender'] ?? '', 12) ?: null,
                ($data['date_of_birth'] ?? '') ?: null,
                clean_str($data['address'] ?? '', 255) ?: null,
                $role,
                $status,
            ]
        );
    }

    public static function login(int $userId, bool $remember = false): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['uid']    = $userId;
        $_SESSION['since']  = time();
        self::$user          = null;
        self::$resolved      = false;

        if ($remember) {
            $token = bin2hex(random_bytes(32));
            Database::run('UPDATE users SET remember_token = ? WHERE id = ?', [$token, $userId]);
            setcookie(REMEMBER_COOKIE, $userId . '|' . $token, [
                'expires'  => time() + 60 * 60 * 24 * 30,
                'path'     => BASE_PATH === '' ? '/' : BASE_PATH,
                'httponly' => true,
                'samesite' => 'Lax',
                'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            ]);
        }
    }

    public static function logout(): void
    {
        $id = self::id();
        if ($id !== null) {
            Database::run('UPDATE users SET remember_token = NULL WHERE id = ?', [$id]);
        }
        setcookie(REMEMBER_COOKIE, '', ['expires' => time() - 3600, 'path' => BASE_PATH === '' ? '/' : BASE_PATH]);
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        self::$user     = null;
        self::$resolved = true;
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /* ------------------------------------------------------------- current  */

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;

        $id = $_SESSION['uid'] ?? null;

        if ($id === null) {
            $id = self::fromRememberCookie();
        }
        if ($id === null) {
            return null;
        }

        $user = self::find((int) $id);

        if ($user === null) {
            $_SESSION['uid'] = null;
            return null;
        }
        if ($user['status'] === 'suspended' && $user['role'] !== 'admin') {
            // Account removed by an administrator.
            self::logout();
            return null;
        }

        if (($_SESSION['uid'] ?? null) === null) {
            $_SESSION['uid']   = (int) $user['id'];
            $_SESSION['since'] = time();
        }

        self::$user = $user;
        return $user;
    }

    private static function fromRememberCookie(): ?int
    {
        $raw = (string) ($_COOKIE[REMEMBER_COOKIE] ?? '');
        if (!str_contains($raw, '|')) {
            return null;
        }
        [$id, $token] = explode('|', $raw, 2);
        if (!ctype_digit($id) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = Database::one('SELECT id FROM users WHERE id = ? AND remember_token = ?', [(int) $id, $token]);
        return $row ? (int) $row['id'] : null;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u === null ? null : (int) $u['id'];
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function role(): ?string
    {
        $u = self::user();
        return $u === null ? null : (string) $u['role'];
    }

    public static function isAdmin(): bool
    {
        return self::role() === 'admin';
    }

    public static function isDoctor(): bool
    {
        return self::role() === 'doctor';
    }

    public static function isPatient(): bool
    {
        return self::role() === 'patient';
    }

    /** A doctor can only use the doctor portal once an admin has approved them. */
    public static function isActiveDoctor(): bool
    {
        $u = self::user();
        return $u !== null && $u['role'] === 'doctor' && $u['status'] === 'active';
    }

    /** status of a logged-in doctor: active | pending | rejected */
    public static function doctorStatus(): ?string
    {
        $u = self::user();
        return $u !== null && $u['role'] === 'doctor' ? (string) $u['status'] : null;
    }

    public static function refresh(): void
    {
        self::$user     = null;
        self::$resolved = false;
    }

    /* ---------------------------------------------------------------- guards */

    public static function requireLogin(): array
    {
        $user = self::user();
        if ($user === null) {
            $_SESSION['_intended'] = (string) ($_SERVER['REQUEST_URI'] ?? url(''));
            flash('info', 'Please sign in to continue.');
            redirect('login');
        }
        return $user;
    }

    public static function requireRole(string ...$roles): array
    {
        $user = self::requireLogin();
        if (!in_array($user['role'], $roles, true)) {
            self::deny();
        }
        return $user;
    }

    /** Admins pass; doctors must be approved; everyone else is refused. */
    public static function requireDoctor(): array
    {
        $user = self::requireRole('doctor', 'admin');
        if ($user['role'] === 'admin') {
            return $user;
        }
        if ($user['status'] !== 'active') {
            redirect('doctor/pending');
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        return self::requireRole('admin');
    }

    public static function deny(string $message = 'You do not have permission to view that page.'): never
    {
        http_response_code(403);
        layout('site', 'errors/error', [
            'pageTitle'  => 'Access denied',
            'code'       => 403,
            'heading'    => 'Access denied',
            'message'    => $message,
            'activeNav'  => '',
        ]);
    }

    public static function homeFor(?array $user = null): string
    {
        $user ??= self::user();
        if ($user === null) {
            return '';
        }
        return match ($user['role']) {
            'admin'   => 'admin',
            'doctor'  => $user['status'] === 'active' ? 'doctor/dashboard' : 'doctor/pending',
            default   => 'patient/dashboard',
        };
    }
}
