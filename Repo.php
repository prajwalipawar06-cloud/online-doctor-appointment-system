<?php
/**
 * All data access for the application.
 */
declare(strict_types=1);

namespace App;

use DateTime;
use RuntimeException;

final class Repo
{
    /* ============================================================= specialties */

    /** @return array<int,array<string,mixed>> */
    public static function specialties(): array
    {
        return Database::all('SELECT * FROM specialties ORDER BY sort_order, name');
    }

    /** @return array<int,array<string,mixed>> */
    public static function specialtyOptions(): array
    {
        return Database::all(
            'SELECT s.id, s.name, s.slug, s.icon, s.description, COUNT(u.id) AS doctor_count
             FROM specialties s
             LEFT JOIN doctor_profiles d ON d.specialty_id = s.id
             LEFT JOIN users u ON u.id = d.user_id AND u.status = \'active\' AND u.role = \'doctor\'
             GROUP BY s.id, s.name, s.icon, s.description, s.sort_order
             ORDER BY s.sort_order, s.name'
        );
    }

    /** @return array<string,mixed>|null */
    public static function specialty(int $id): ?array
    {
        return Database::one('SELECT * FROM specialties WHERE id = ?', [$id]);
    }

    public static function createSpecialty(string $name, string $icon = 'stethoscope', string $description = ''): int
    {
        $slug = slugify($name);
        return Database::insert(
            'INSERT INTO specialties (name, slug, icon, description, sort_order) VALUES (?,?,?,?,0)',
            [clean_str($name, 80), $slug, $icon, clean_str($description, 255)]
        );
    }

    /* ================================================================= doctors */

    /**
     * Approved doctors with search / filter / sorting / pagination.
     *
     * @param array<string,mixed> $f
     * @return array<int,array<string,mixed>>
     */
    public static function approvedDoctors(array $f = []): array
    {
        [$where, $params] = self::doctorFilters($f);
        $sql = 'SELECT u.id, u.name, u.email, u.phone, d.specialty_id, d.qualifications, d.experience_years,
                       d.consultation_fee, d.bio, d.clinic_name, d.clinic_address, d.is_available,
                       d.rating_sum, d.rating_count, s.name AS specialty, s.icon AS specialty_icon,
                       (d.rating_sum / NULLIF(d.rating_count,0)) AS rating
                FROM users u
                JOIN doctor_profiles d ON d.user_id = u.id
                LEFT JOIN specialties s ON s.id = d.specialty_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY ' . self::doctorOrder((string) ($f['sort'] ?? 'rating')) . '
                LIMIT ' . max(1, (int) ($f['limit'] ?? 60)) . ' OFFSET ' . max(0, (int) ($f['offset'] ?? 0));

        return Database::all($sql, $params);
    }

    public static function countApprovedDoctors(array $f = []): int
    {
        [$where, $params] = self::doctorFilters($f);
        $sql = 'SELECT COUNT(DISTINCT u.id)
                FROM users u
                JOIN doctor_profiles d ON d.user_id = u.id
                LEFT JOIN specialties s ON s.id = d.specialty_id
                WHERE ' . implode(' AND ', $where);
        return (int) Database::value($sql, $params, 0);
    }

    /** @return array{0:array<int,string>,1:array<int,mixed>} */
    private static function doctorFilters(array $f): array
    {
        $where  = ["u.role = 'doctor'", "u.status = 'active'"];
        $params = [];

        if (!empty($f['q'])) {
            $like  = '%' . clean_str((string) $f['q'], 80) . '%';
            $where[] = '(u.name LIKE ? OR s.name LIKE ? OR d.clinic_name LIKE ? OR d.qualifications LIKE ? OR u.email LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if (!empty($f['specialty_id'])) {
            $where[]  = 'd.specialty_id = ?';
            $params[] = (int) $f['specialty_id'];
        }
        if (isset($f['max_fee']) && $f['max_fee'] !== '' && $f['max_fee'] !== null) {
            $where[]  = 'd.consultation_fee <= ?';
            $params[] = (float) $f['max_fee'];
        }
        if (!empty($f['min_exp'])) {
            $where[]  = 'd.experience_years >= ?';
            $params[] = (int) $f['min_exp'];
        }
        if (!empty($f['available'])) {
            $where[] = 'd.is_available = 1';
        }
        if (!empty($f['max_rating'])) {
            $where[]  = '(d.rating_sum / NULLIF(d.rating_count,0)) >= ?';
            $params[] = (float) $f['max_rating'];
        }
        return [$where, $params];
    }

    private static function doctorOrder(string $sort): string
    {
        return match ($sort) {
            'fee_asc'   => 'd.consultation_fee ASC, d.rating_count DESC',
            'fee_desc'  => 'd.consultation_fee DESC, d.rating_count DESC',
            'exp'       => 'd.experience_years DESC, d.rating_count DESC',
            'name'      => 'u.name ASC',
            'newest'    => 'u.id DESC',
            default     => '(d.rating_sum / NULLIF(d.rating_count,0)) DESC, d.rating_count DESC, d.experience_years DESC',
        };
    }

    /** Full public profile for an approved doctor. @return array<string,mixed>|null */
    public static function doctorProfile(int $id): ?array
    {
        $row = Database::one(
            'SELECT u.id, u.name, u.email, u.phone, u.created_at, d.specialty_id, d.qualifications,
                    d.experience_years, d.consultation_fee, d.bio, d.clinic_name, d.clinic_address,
                    d.license_no, d.is_available, d.rating_sum, d.rating_count,
                    s.name AS specialty, s.icon AS specialty_icon,
                    (d.rating_sum / NULLIF(d.rating_count,0)) AS rating
             FROM users u
             JOIN doctor_profiles d ON d.user_id = u.id
             LEFT JOIN specialties s ON s.id = d.specialty_id
             WHERE u.id = ? AND u.role = \'doctor\' AND u.status = \'active\'',
            [$id]
        );
        if ($row === null) {
            return null;
        }
        $row['rating'] = (float) ($row['rating'] ?? 0);
        return $row;
    }

    /** Any doctor row regardless of status - used by the doctor + admin portals. */
    public static function doctorRecord(int $id): ?array
    {
        return Database::one(
            'SELECT u.id, u.name, u.email, u.phone, u.status, u.created_at, u.approved_at, d.rejection_reason,
                    d.specialty_id, d.qualifications, d.experience_years, d.consultation_fee, d.bio,
                    d.clinic_name, d.clinic_address, d.license_no, d.is_available,
                    d.rating_sum, d.rating_count, s.name AS specialty, s.icon AS specialty_icon
             FROM users u
             LEFT JOIN doctor_profiles d ON d.user_id = u.id
             LEFT JOIN specialties s     ON s.id = d.specialty_id
             WHERE u.id = ? AND u.role = \'doctor\'',
            [$id]
        );
    }

    public static function doctorStatusCounts(): array
    {
        $row = Database::one(
            'SELECT
                COUNT(*) AS total,
                SUM(status = \'pending\')  AS pending,
                SUM(status = \'active\')   AS approved,
                SUM(status = \'rejected\') AS rejected,
                SUM(status = \'suspended\') AS removed
             FROM users WHERE role = \'doctor\''
        ) ?: [];
        return array_map(static fn ($v) => (int) $v, $row);
    }

    /**
     * Admin listing of every doctor, filterable by approval status.
     * @return array<int,array<string,mixed>>
     */
    public static function doctorsForAdmin(array $f = []): array
    {
        $where  = ["u.role = 'doctor'"];
        $params = [];
        if (!empty($f['status'])) {
            $where[]  = 'u.status = ?';
            $params[] = $f['status'];
        }
        if (!empty($f['q'])) {
            $like     = '%' . clean_str((string) $f['q'], 80) . '%';
            $where[]  = '(u.name LIKE ? OR u.email LIKE ? OR s.name LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $sql = 'SELECT u.id, u.name, u.email, u.phone, u.status, u.created_at, u.approved_at, d.rejection_reason,
                       d.specialty_id, d.qualifications, d.experience_years, d.consultation_fee, d.clinic_name,
                       d.rating_sum, d.rating_count, s.name AS specialty,
                       (SELECT COUNT(*) FROM appointments a
                         WHERE a.doctor_id = u.id AND a.status IN (\'pending\',\'confirmed\')) AS upcoming
                FROM users u
                LEFT JOIN doctor_profiles d ON d.user_id = u.id
                LEFT JOIN specialties s     ON s.id = d.specialty_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY FIELD(u.status, \'pending\',\'active\',\'rejected\',\'suspended\'), u.name
                LIMIT ' . max(1, (int) ($f['limit'] ?? 100)) . ' OFFSET ' . max(0, (int) ($f['offset'] ?? 0));
        return Database::all($sql, $params);
    }

    public static function countDoctorsForAdmin(array $f = []): int
    {
        $where  = ["u.role = 'doctor'"];
        $params = [];
        if (!empty($f['status'])) {
            $where[]  = 'u.status = ?';
            $params[] = $f['status'];
        }
        if (!empty($f['q'])) {
            $like     = '%' . clean_str((string) $f['q'], 80) . '%';
            $where[]  = '(u.name LIKE ? OR u.email LIKE ? OR s.name LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        return (int) Database::value(
            'SELECT COUNT(*) FROM users u
             LEFT JOIN doctor_profiles d ON d.user_id = u.id
             LEFT JOIN specialties s     ON s.id = d.specialty_id
             WHERE ' . implode(' AND ', $where),
            $params,
            0
        );
    }

    /** Approve a pending doctor application. */
    public static function approveDoctor(int $doctorId, int $adminId): bool
    {
        return Database::transaction(static function () use ($doctorId, $adminId): bool {
            $ok = Database::run(
                'UPDATE users SET status = \'active\', approved_at = NOW(), approved_by = ?
                 WHERE id = ? AND role = \'doctor\' AND status IN (\'pending\',\'rejected\')',
                [$adminId, $doctorId]
            )->rowCount() > 0;

            if ($ok) {
                Database::run(
                    'UPDATE doctor_profiles SET rejection_reason = NULL WHERE user_id = ?',
                    [$doctorId]
                );
            }
            if ($ok) {
                // Give them a default weekly schedule if none exists yet.
                $has = (int) Database::value('SELECT COUNT(*) FROM schedules WHERE doctor_id = ?', [$doctorId], 0);
                if ($has === 0) {
                    foreach (Schema::default_schedule() as $slot) {
                        Database::run(
                            'INSERT INTO schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes)
                             VALUES (?,?,?,?,?)',
                            [$doctorId, $slot['day_of_week'], $slot['start_time'], $slot['end_time'], $slot['slot_minutes']]
                        );
                    }
                }
            }
            return $ok;
        });
    }

    public static function rejectDoctor(int $doctorId, int $adminId, string $reason): bool
    {
        $ok = Database::run(
            'UPDATE users SET status = \'rejected\', approved_at = NULL, approved_by = ?
             WHERE id = ? AND role = \'doctor\'',
            [$adminId, $doctorId]
        )->rowCount() > 0;

        if ($ok) {
            Database::run(
                'UPDATE doctor_profiles SET rejection_reason = ? WHERE user_id = ?',
                [clean_str($reason, 255) ?: 'Not approved by administrator', $doctorId]
            );
        }
        return $ok;
    }

    /** Soft-remove a doctor: they vanish from search and cannot sign in. */
    public static function suspendDoctor(int $doctorId): bool
    {
        return Database::transaction(static function () use ($doctorId): bool {
            $ok = Database::run(
                'UPDATE users SET status = \'suspended\', remember_token = NULL WHERE id = ? AND role = \'doctor\'',
                [$doctorId]
            )->rowCount() > 0;

            if ($ok) {
                // Free up their future slots so patients can book again.
                Database::run(
                    'UPDATE appointments
                     SET status = \'cancelled\', slot_key = NULL, cancelled_by = \'admin\',
                         cancel_reason = \'Doctor removed by administrator\'
                     WHERE doctor_id = ? AND status IN (\'pending\',\'confirmed\') AND scheduled_date >= CURDATE()',
                    [$doctorId]
                );
            }
            return $ok;
        });
    }

    /** Permanently delete a doctor and all dependent rows. */
    public static function deleteDoctor(int $doctorId): bool
    {
        return Database::transaction(static function () use ($doctorId): bool {
            Database::run('DELETE FROM doctor_profiles WHERE user_id = ?', [$doctorId]);
            Database::run('DELETE FROM schedules WHERE doctor_id = ?', [$doctorId]);
            return Database::run('DELETE FROM users WHERE id = ? AND role = \'doctor\'', [$doctorId])->rowCount() > 0;
        });
    }

    /** Insert a doctor that the admin has already verified. */
    public static function createDoctorAsAdmin(array $d, int $adminId): int
    {
        return Database::transaction(static function () use ($d, $adminId): int {
            $userId = Database::insert(
                'INSERT INTO users (name, email, password, phone, role, status, approved_at, approved_by)
                 VALUES (?,?,?,?,?,?,NOW(),?)',
                [
                    clean_str($d['name'], 120),
                    mb_strtolower(trim($d['email'])),
                    password_hash($d['password'], PASSWORD_DEFAULT),
                    clean_str($d['phone'] ?? '', 30) ?: null,
                    'doctor',
                    'active',
                    $adminId,
                ]
            );

            Database::run(
                'INSERT INTO doctor_profiles
                 (user_id, specialty_id, qualifications, experience_years, consultation_fee, bio,
                  clinic_name, clinic_address, license_no, is_available)
                 VALUES (?,?,?,?,?,?,?,?,?,1)',
                [
                    $userId,
                    !empty($d['specialty_id']) ? (int) $d['specialty_id'] : null,
                    clean_str($d['qualifications'] ?? '', 255) ?: null,
                    (int) ($d['experience_years'] ?? 0),
                    (float) ($d['consultation_fee'] ?? 0),
                    clean_text($d['bio'] ?? ''),
                    clean_str($d['clinic_name'] ?? '', 160) ?: null,
                    clean_str($d['clinic_address'] ?? '', 255) ?: null,
                    clean_str($d['license_no'] ?? '', 80) ?: null,
                ]
            );

            $schedule = !empty($d['schedule']) && is_array($d['schedule']) ? $d['schedule'] : Schema::default_schedule();
            foreach ($schedule as $slot) {
                Database::run(
                    'INSERT INTO schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes)
                     VALUES (?,?,?,?,?)',
                    [$userId, (int) $slot['day_of_week'], $slot['start_time'], $slot['end_time'], (int) $slot['slot_minutes']]
                );
            }
            return $userId;
        });
    }

    public static function updateDoctorProfile(int $doctorId, array $d): void
    {
        Database::transaction(static function () use ($doctorId, $d): void {
            Database::run(
                'UPDATE users SET name = ?, phone = ? WHERE id = ? AND role = \'doctor\'',
                [clean_str($d['name'], 120), clean_str($d['phone'] ?? '', 30) ?: null, $doctorId]
            );
            Database::run(
                'UPDATE doctor_profiles
                 SET specialty_id = ?, qualifications = ?, experience_years = ?, consultation_fee = ?, bio = ?,
                     clinic_name = ?, clinic_address = ?, license_no = ?
                 WHERE user_id = ?',
                [
                    !empty($d['specialty_id']) ? (int) $d['specialty_id'] : null,
                    clean_str($d['qualifications'] ?? '', 255) ?: null,
                    (int) ($d['experience_years'] ?? 0),
                    (float) ($d['consultation_fee'] ?? 0),
                    clean_text($d['bio'] ?? ''),
                    clean_str($d['clinic_name'] ?? '', 160) ?: null,
                    clean_str($d['clinic_address'] ?? '', 255) ?: null,
                    clean_str($d['license_no'] ?? '', 80) ?: null,
                    $doctorId,
                ]
            );
        });
    }

    public static function setDoctorAvailability(int $doctorId, bool $available): bool
    {
        return Database::run(
            'UPDATE doctor_profiles SET is_available = ? WHERE user_id = ?',
            [$available ? 1 : 0, $doctorId]
        )->rowCount() >= 0;
    }

    /* ================================================================ schedules */

    /** @return array<int,array<string,mixed>> */
    public static function schedules(int $doctorId): array
    {
        return Database::all(
            'SELECT * FROM schedules WHERE doctor_id = ? ORDER BY day_of_week, start_time',
            [$doctorId]
        );
    }

    /** @param array<int,array<string,mixed>> $rows */
    public static function saveSchedules(int $doctorId, array $rows): void
    {
        Database::transaction(static function () use ($doctorId, $rows): void {
            Database::run('DELETE FROM schedules WHERE doctor_id = ?', [$doctorId]);
            foreach ($rows as $row) {
                if (empty($row['active'])) {
                    continue;
                }
                $start = (string) $row['start_time'];
                $end   = (string) $row['end_time'];
                if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
                    continue;
                }
                if (strtotime($start) >= strtotime($end)) {
                    continue;
                }
                Database::run(
                    'INSERT INTO schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes, is_active)
                     VALUES (?,?,?,?,?,1)',
                    [$doctorId, (int) $row['day_of_week'], $start, $end, max(5, (int) $row['slot_minutes'])]
                );
            }
        });
    }

    /** @return array<int,array<int,array<string,mixed>>> grouped by day of week */
    public static function scheduleByDay(int $doctorId): array
    {
        $grouped = array_fill(0, 7, []);
        foreach (self::schedules($doctorId) as $row) {
            $grouped[(int) $row['day_of_week']][] = $row;
        }
        return $grouped;
    }

    /** Upcoming available dates (next 21 days) with open-slot counts. */
    public static function availabilityPreview(int $doctorId, int $days = 21): array
    {
        $grouped  = self::scheduleByDay($doctorId);
        $takenMap = [];
        $start    = (new DateTime('today'))->modify('+' . PATIENT_CANCEL_LEAD_HOURS . ' hours');
        $from     = $start->format('Y-m-d');
        $to       = date('Y-m-d', strtotime("+$days days"));

        $taken = Database::column(
            'SELECT start_time FROM appointments
             WHERE doctor_id = ? AND scheduled_date BETWEEN ? AND ? AND slot_key IS NOT NULL',
            [$doctorId, $from, $to]
        );
        foreach ($taken as $t) {
            $takenMap[substr((string) $t, 0, 5)] = true;
        }

        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $date = date('Y-m-d', strtotime($from . " +$i days"));
            $dow  = (int) date('w', strtotime($date));
            if (empty($grouped[$dow])) {
                continue;
            }
            $slots = build_slots($grouped[$dow], $date, array_keys($takenMap));
            $free  = array_filter($slots, static fn ($s) => !$s['booked'] && !$s['past']);
            if ($free === []) {
                continue;
            }
            $out[] = [
                'date'    => $date,
                'dow'     => $dow,
                'total'   => count($free),
                'first'   => $free[array_key_first($free)]['time'],
            ];
            if (count($out) >= 14) {
                break;
            }
        }
        return $out;
    }

    /* ============================================================= appointments */

    /**
     * Book a slot. Throws when the slot has already gone.
     * @return array<string,mixed> the created appointment
     */
    public static function bookAppointment(array $d): array
    {
        $doctorId  = (int) $d['doctor_id'];
        $patientId = (int) $d['patient_id'];
        $date      = (string) $d['scheduled_date'];
        $time      = substr((string) $d['start_time'], 0, 5);
        $slotKey   = slot_key($doctorId, $date, $time);

        $startTs = strtotime($date . ' ' . $time);
        $endTs   = $startTs + (DEFAULT_SLOT_MINUTES * 60);

        return Database::transaction(static function () use ($doctorId, $patientId, $date, $time, $slotKey, $startTs, $endTs, $d): array {
            $existing = Database::value(
                'SELECT id FROM appointments WHERE slot_key = ? LIMIT 1',
                [$slotKey]
            );
            if ($existing) {
                throw new RuntimeException('Sorry, that time slot was just taken. Please pick another one.');
            }
            if ($startTs < time() + (PATIENT_CANCEL_LEAD_HOURS * 3600)) {
                throw new RuntimeException('That slot is too close to the current time. Please choose a later one.');
            }

            $fee = (float) Database::value(
                'SELECT consultation_fee FROM doctor_profiles WHERE user_id = ?',
                [$doctorId],
                0
            );

            $id = Database::insert(
                'INSERT INTO appointments
                 (reference_no, doctor_id, patient_id, scheduled_date, start_time, end_time, status, visit_type,
                  reason, patient_note, fee, slot_key)
                 VALUES (?,?,?,?,?,?,\'pending\',?,?,?,?,?)',
                [
                    self::nextReference(),
                    $doctorId,
                    $patientId,
                    $date,
                    $time,
                    date('H:i', $endTs),
                    $d['visit_type'] ?? 'clinic',
                    clean_text($d['reason'] ?? ''),
                    clean_str($d['patient_note'] ?? '', 255) ?: null,
                    $fee,
                    $slotKey,
                ]
            );

            $appt = self::appointment($id);
            if ($appt === null) {
                throw new RuntimeException('Could not create the appointment.');
            }
            return $appt;
        });
    }

    private static function nextReference(): string
    {
        for ($i = 0; $i < 6; $i++) {
            $ref = 'MB' . str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            if (!Database::value('SELECT id FROM appointments WHERE reference_no = ?', [$ref])) {
                return $ref;
            }
        }
        return 'MB' . date('ymd') . strtoupper(bin2hex(random_bytes(2)));
    }

    /** @return array<string,mixed>|null */
    public static function appointment(int $id): ?array
    {
        return Database::one(
            'SELECT a.*,
                    du.name AS doctor_name, du.email AS doctor_email, du.phone AS doctor_phone,
                    dd.clinic_name, dd.clinic_address, dd.license_no,
                    pu.name AS patient_name, pu.email AS patient_email, pu.phone AS patient_phone,
                    pu.address AS patient_address, pu.gender AS patient_gender,
                    s.name AS specialty, s.icon AS specialty_icon,
                    r.rating AS review_rating, r.comment AS review_comment, r.id AS review_id
             FROM appointments a
             JOIN users du ON du.id = a.doctor_id
             LEFT JOIN doctor_profiles dd ON dd.user_id = a.doctor_id
             LEFT JOIN specialties s ON s.id = dd.specialty_id
             JOIN users pu ON pu.id = a.patient_id
             LEFT JOIN reviews r ON r.appointment_id = a.id
             WHERE a.id = ?',
            [$id]
        );
    }

    /** @return array<int,string> start times already taken for a doctor/date */
    public static function takenSlots(int $doctorId, string $date): array
    {
        return array_map(
            static fn ($t) => substr((string) $t, 0, 5),
            Database::column(
                'SELECT start_time FROM appointments
                 WHERE doctor_id = ? AND scheduled_date = ? AND slot_key IS NOT NULL',
                [$doctorId, $date]
            )
        );
    }

    public static function slotConflict(int $doctorId, string $date, string $time, ?int $exceptId = null): bool
    {
        $key = slot_key($doctorId, $date, $time);
        if ($exceptId === null) {
            return (bool) Database::value('SELECT id FROM appointments WHERE slot_key = ?', [$key]);
        }
        return (bool) Database::value(
            'SELECT id FROM appointments WHERE slot_key = ? AND id <> ?',
            [$key, $exceptId]
        );
    }

    /**
     * @param array{f?:string,status?:string,date?:string,doctor_id?:int,patient_id?:int} $f
     * @return array<int,array<string,mixed>>
     */
    public static function appointments(array $f = []): array
    {
        [$where, $params] = self::appointmentFilters($f);
        $limit  = max(1, (int) ($f['limit'] ?? 25));
        $offset = max(0, (int) ($f['offset'] ?? 0));
        $order  = match ((string) ($f['sort'] ?? 'date_desc')) {
            'date_asc'  => 'a.scheduled_date ASC, a.start_time ASC',
            'status'    => 'a.status ASC, a.scheduled_date DESC',
            'created'   => 'a.created_at DESC',
            default     => 'a.scheduled_date DESC, a.start_time DESC',
        };

        return Database::all(
            'SELECT a.*, du.name AS doctor_name, s.name AS specialty, pu.name AS patient_name, pu.phone AS patient_phone
             FROM appointments a
             JOIN users du ON du.id = a.doctor_id
             JOIN users pu ON pu.id = a.patient_id
             LEFT JOIN doctor_profiles d ON d.user_id = a.doctor_id
             LEFT JOIN specialties s ON s.id = d.specialty_id
             WHERE ' . implode(' AND ', $where) . "
             ORDER BY $order
             LIMIT $limit OFFSET $offset",
            $params
        );
    }

    public static function countAppointments(array $f = []): int
    {
        [$where, $params] = self::appointmentFilters($f);
        return (int) Database::value(
            'SELECT COUNT(*) FROM appointments a
             JOIN users du ON du.id = a.doctor_id
             JOIN users pu ON pu.id = a.patient_id
             LEFT JOIN doctor_profiles d ON d.user_id = a.doctor_id
             LEFT JOIN specialties s ON s.id = d.specialty_id
             WHERE ' . implode(' AND ', $where),
            $params,
            0
        );
    }

    /** @return array{0:array<int,string>,1:array<int,mixed>} */
    private static function appointmentFilters(array $f): array
    {
        $where  = ['1 = 1'];
        $params = [];

        if (!empty($f['doctor_id'])) {
            $where[]  = 'a.doctor_id = ?';
            $params[] = (int) $f['doctor_id'];
        }
        if (!empty($f['patient_id'])) {
            $where[]  = 'a.patient_id = ?';
            $params[] = (int) $f['patient_id'];
        }
        if (!empty($f['status'])) {
            $where[]  = 'a.status = ?';
            $params[] = $f['status'];
        }
        if (!empty($f['date'])) {
            $where[]  = 'a.scheduled_date = ?';
            $params[] = $f['date'];
        }
        if (!empty($f['date_from'])) {
            $where[]  = 'a.scheduled_date >= ?';
            $params[] = $f['date_from'];
        }
        if (!empty($f['date_to'])) {
            $where[]  = 'a.scheduled_date <= ?';
            $params[] = $f['date_to'];
        }
        if (!empty($f['scope'])) {
            $where[] = match ($f['scope']) {
                'upcoming' => 'a.scheduled_date >= CURDATE()',
                'past'     => 'a.scheduled_date < CURDATE()',
                'today'    => 'a.scheduled_date = CURDATE()',
                default    => '1 = 1',
            };
        }
        if (!empty($f['q'])) {
            $like     = '%' . clean_str((string) $f['q'], 80) . '%';
            $where[]  = '(du.name LIKE ? OR pu.name LIKE ? OR a.reference_no LIKE ? OR a.reason LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        return [$where, $params];
    }

    /**
     * Change status. Freed slots always clear slot_key so they can be rebooked.
     */
    public static function setAppointmentStatus(
        int $id,
        string $status,
        string $actor,
        string $note = '',
        ?string $cancelReason = null
    ): bool {
        $valid = ['pending', 'confirmed', 'completed', 'cancelled', 'rejected'];
        if (!in_array($status, $valid, true)) {
            throw new RuntimeException('Invalid appointment status.');
        }

        $appointment = self::appointment($id);
        if ($appointment === null) {
            return false;
        }

        $keepsSlot = in_array($status, ['pending', 'confirmed', 'completed'], true);
        $slotKey   = $keepsSlot
            ? slot_key((int) $appointment['doctor_id'], (string) $appointment['scheduled_date'], (string) $appointment['start_time'])
            : null;

        $isCancellation = in_array($status, ['cancelled', 'rejected'], true);

        return Database::run(
            'UPDATE appointments
             SET status = ?,
                 slot_key = ?,
                 doctor_note = ?,
                 cancelled_by = ?,
                 cancel_reason = ?
             WHERE id = ?',
            [
                $status,
                $slotKey,
                clean_str($note, 255) ?: ($appointment['doctor_note'] ?? null),
                $isCancellation ? $actor : null,
                $isCancellation ? (clean_str($cancelReason, 255) ?: null) : null,
                $id,
            ]
        )->rowCount() >= 0;
    }

    public static function updateAppointmentNotes(int $id, ?string $note, ?string $reason = null): void
    {
        Database::run(
            'UPDATE appointments SET reason = ?, patient_note = ? WHERE id = ?',
            [clean_text($reason ?? '', 2000), clean_str($note ?? '', 255) ?: null, $id]
        );
    }

    public static function deleteAppointment(int $id): bool
    {
        return Database::run('DELETE FROM appointments WHERE id = ?', [$id])->rowCount() > 0;
    }

    /* ================================================================= reviews */

    public static function addReview(int $appointmentId, int $doctorId, int $patientId, int $rating, string $comment): int
    {
        $rating = max(1, min(5, $rating));
        $id = Database::insert(
            'INSERT INTO reviews (appointment_id, doctor_id, patient_id, rating, comment) VALUES (?,?,?,?,?)',
            [$appointmentId, $doctorId, $patientId, $rating, clean_str($comment, 500) ?: null]
        );
        Seeder::recalcRating($doctorId);
        return $id;
    }

    public static function canReview(array $appointment): bool
    {
        return $appointment['status'] === 'completed'
            && empty($appointment['review_id'])
            && (int) $appointment['patient_id'] === (int) Auth::id();
    }

    /** @return array<int,array<string,mixed>> */
    public static function reviewsForDoctor(int $doctorId, int $limit = 8): array
    {
        return Database::all(
            'SELECT r.*, u.name AS patient_name
             FROM reviews r
             JOIN users u ON u.id = r.patient_id
             WHERE r.doctor_id = ?
             ORDER BY r.created_at DESC
             LIMIT ' . max(1, $limit),
            [$doctorId]
        );
    }

    /** @return array<int,array{rating:int,count:int}> */
    public static function ratingBreakdown(int $doctorId): array
    {
        $rows = Database::all(
            'SELECT rating, COUNT(*) AS count FROM reviews WHERE doctor_id = ? GROUP BY rating',
            [$doctorId]
        );
        $out = [];
        foreach (range(5, 1) as $star) {
            $out[$star] = ['rating' => $star, 'count' => 0];
        }
        foreach ($rows as $r) {
            $out[(int) $r['rating']]['count'] = (int) $r['count'];
        }
        return $out;
    }

    /* ================================================================= patients */

    /** @return array<int,array<string,mixed>> */
    public static function patients(array $f = []): array
    {
        $where  = ["u.role = 'patient'"];
        $params = [];
        if (!empty($f['q'])) {
            $like     = '%' . clean_str((string) $f['q'], 80) . '%';
            $where[]  = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $limit  = max(1, (int) ($f['limit'] ?? 25));
        $offset = max(0, (int) ($f['offset'] ?? 0));
        return Database::all(
            'SELECT u.*,
                    (SELECT COUNT(*) FROM appointments a WHERE a.patient_id = u.id) AS total_appointments,
                    (SELECT COUNT(*) FROM appointments a WHERE a.patient_id = u.id
                       AND a.scheduled_date >= CURDATE() AND a.status IN (\'pending\',\'confirmed\')) AS upcoming
             FROM users u
             WHERE ' . implode(' AND ', $where) . "
             ORDER BY u.created_at DESC
             LIMIT $limit OFFSET $offset",
            $params
        );
    }

    public static function countPatients(array $f = []): int
    {
        $where  = ["role = 'patient'"];
        $params = [];
        if (!empty($f['q'])) {
            $like     = '%' . clean_str((string) $f['q'], 80) . '%';
            $where[]  = '(name LIKE ? OR email LIKE ? OR phone LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        return (int) Database::value(
            'SELECT COUNT(*) FROM users WHERE ' . implode(' AND ', $where),
            $params,
            0
        );
    }

    public static function patient(int $id): ?array
    {
        return Database::one('SELECT * FROM users WHERE id = ? AND role = \'patient\'', [$id]);
    }

    public static function setPatientStatus(int $id, string $status): bool
    {
        $status = in_array($status, ['active', 'suspended'], true) ? $status : 'active';
        return Database::run('UPDATE users SET status = ?, remember_token = NULL WHERE id = ? AND role = \'patient\'', [$status, $id])
            ->rowCount() >= 0;
    }

    public static function updatePatient(int $id, array $d): void
    {
        Database::run(
            'UPDATE users SET name = ?, phone = ?, gender = ?, date_of_birth = ?, address = ? WHERE id = ? AND role = \'patient\'',
            [
                clean_str($d['name'], 120),
                clean_str($d['phone'] ?? '', 30) ?: null,
                clean_str($d['gender'] ?? '', 12) ?: null,
                ($d['date_of_birth'] ?? '') ?: null,
                clean_str($d['address'] ?? '', 255) ?: null,
                $id,
            ]
        );
    }

    public static function changePassword(int $userId, string $newPassword): void
    {
        Database::run(
            'UPDATE users SET password = ?, remember_token = NULL WHERE id = ?',
            [password_hash($newPassword, PASSWORD_DEFAULT), $userId]
        );
    }

    /* ============================================================== dashboards */

    /** @return array<string,int|float> */
    public static function adminStats(): array
    {
        $row = Database::one(
            'SELECT
                (SELECT COUNT(*) FROM users WHERE role = \'doctor\' AND status = \'active\')   AS doctors,
                (SELECT COUNT(*) FROM users WHERE role = \'doctor\' AND status = \'pending\')  AS pending_doctors,
                (SELECT COUNT(*) FROM users WHERE role = \'patient\')                           AS patients,
                (SELECT COUNT(*) FROM appointments)                                             AS appointments,
                (SELECT COUNT(*) FROM appointments WHERE status = \'pending\')                 AS pending_appointments,
                (SELECT COUNT(*) FROM appointments WHERE scheduled_date = CURDATE())           AS today_appointments,
                (SELECT COUNT(*) FROM appointments
                    WHERE scheduled_date >= CURDATE() AND status IN (\'pending\',\'confirmed\')) AS upcoming,
                (SELECT COUNT(*) FROM appointments WHERE status = \'completed\')               AS completed,
                (SELECT COALESCE(SUM(fee),0) FROM appointments WHERE status = \'completed\')   AS revenue,
                (SELECT COALESCE(SUM(fee),0) FROM appointments
                    WHERE status = \'completed\' AND scheduled_date = CURDATE())               AS revenue_today'
        ) ?: [];
        return array_map(static fn ($v) => (float) $v, $row);
    }

    /** @return array<string,int|float> */
    public static function doctorStats(int $doctorId): array
    {
        $row = Database::one(
            'SELECT
                (SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND status = \'pending\')  AS pending,
                (SELECT COUNT(*) FROM appointments WHERE doctor_id = ?
                    AND status = \'confirmed\' AND scheduled_date >= CURDATE())                 AS confirmed,
                (SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND scheduled_date = CURDATE()) AS today,
                (SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND status = \'completed\') AS completed,
                (SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND status = \'cancelled\') AS cancelled,
                (SELECT COUNT(*) FROM appointments WHERE doctor_id = ?
                    AND scheduled_date >= CURDATE() AND status IN (\'pending\',\'confirmed\'))    AS upcoming,
                (SELECT COALESCE(SUM(fee),0) FROM appointments WHERE doctor_id = ? AND status = \'completed\') AS revenue,
                (SELECT COALESCE(SUM(fee),0) FROM appointments
                    WHERE doctor_id = ? AND status = \'completed\' AND MONTH(scheduled_date) = MONTH(CURDATE())) AS revenue_month',
            [$doctorId, $doctorId, $doctorId, $doctorId, $doctorId, $doctorId, $doctorId, $doctorId]
        ) ?: [];
        return array_map(static fn ($v) => (float) $v, $row);
    }

    /** @return array<string,int|float> */
    public static function patientStats(int $patientId): array
    {
        $row = Database::one(
            'SELECT
                (SELECT COUNT(*) FROM appointments WHERE patient_id = ?) AS total,
                (SELECT COUNT(*) FROM appointments WHERE patient_id = ?
                    AND scheduled_date >= CURDATE() AND status IN (\'pending\',\'confirmed\')) AS upcoming,
                (SELECT COUNT(*) FROM appointments WHERE patient_id = ? AND status = \'completed\') AS completed,
                (SELECT COALESCE(SUM(fee),0) FROM appointments WHERE patient_id = ? AND status = \'completed\') AS spent
             FROM DUAL',
            [$patientId, $patientId, $patientId, $patientId]
        ) ?: [];
        return array_map(static fn ($v) => (float) $v, $row);
    }

    /** Today's bookings for the admin overview. @return array<int,array<string,mixed>> */
    public static function todaySchedule(): array
    {
        return Database::all(
            'SELECT a.*, du.name AS doctor_name, s.name AS specialty, pu.name AS patient_name
             FROM appointments a
             JOIN users du ON du.id = a.doctor_id
             JOIN users pu ON pu.id = a.patient_id
             LEFT JOIN doctor_profiles d ON d.user_id = a.doctor_id
             LEFT JOIN specialties s ON s.id = d.specialty_id
             WHERE a.scheduled_date = CURDATE()
             ORDER BY a.start_time
             LIMIT 12'
        );
    }

    /** Last 7 days booking volume. @return array<int,array<string,mixed>> */
    public static function bookingTrend(int $days = 7): array
    {
        $rows = Database::all(
            'SELECT scheduled_date, COUNT(*) AS total,
                    SUM(status IN (\'completed\',\'confirmed\')) AS kept
             FROM appointments
             WHERE scheduled_date BETWEEN CURDATE() - INTERVAL ? DAY AND CURDATE()
             GROUP BY scheduled_date',
            [$days]
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['scheduled_date']] = $r;
        }
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = date('Y-m-d', strtotime("-$i days"));
            $out[] = [
                'date'  => $date,
                'label' => date('D', strtotime($date)),
                'total' => (int) ($map[$date]['total'] ?? 0),
                'kept'  => (int) ($map[$date]['kept'] ?? 0),
            ];
        }
        return $out;
    }

    /** Bookings per specialty. @return array<int,array<string,mixed>> */
    public static function specialtyBreakdown(int $limit = 6): array
    {
        return Database::all(
            'SELECT s.name, s.icon, COUNT(a.id) AS total
             FROM specialties s
             LEFT JOIN doctor_profiles d ON d.specialty_id = s.id
             LEFT JOIN users u ON u.id = d.user_id AND u.status = \'active\'
             LEFT JOIN appointments a ON a.doctor_id = u.id
             GROUP BY s.id, s.name, s.icon, s.sort_order
             HAVING total > 0
             ORDER BY total DESC
             LIMIT ' . max(1, $limit)
        );
    }

    /* ========================================================= password resets */

    public static function createPasswordReset(int $userId): string
    {
        Database::run('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$userId]);
        $token = bin2hex(random_bytes(32));
        Database::run(
            'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?,?,?)',
            [$userId, hash('sha256', $token), date('Y-m-d H:i:s', strtotime('+1 hour'))]
        );
        return $token;
    }

    public static function findUserByResetToken(string $token): ?array
    {
        return Database::one(
            'SELECT u.* FROM password_resets r
             JOIN users u ON u.id = r.user_id
             WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()
             LIMIT 1',
            [hash('sha256', $token)]
        );
    }

    public static function consumePasswordReset(string $token): bool
    {
        return Database::run(
            'UPDATE password_resets SET used_at = NOW() WHERE token_hash = ? AND used_at IS NULL',
            [hash('sha256', $token)]
        )->rowCount() > 0;
    }
}
