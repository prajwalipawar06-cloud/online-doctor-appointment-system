<?php
/**
 * Demo data seeder - runs from the installer page.
 */
declare(strict_types=1);

namespace App;

use PDO;

final class Seeder
{
    /** @return array<string,int> counts of everything created */
    public static function run(bool $withDemoData = true): array
    {
        $counts = [
            'specialties' => 0, 'admin' => 0, 'doctors' => 0,
            'patients' => 0, 'appointments' => 0, 'reviews' => 0,
        ];

        Database::transaction(static function () use (&$counts, $withDemoData): void {
            $counts['specialties'] = self::seedSpecialties();
            $counts['admin']       = self::seedAdmin();
            if ($withDemoData) {
                $counts              = array_merge($counts, self::seedPeople());
            }
        });

        return $counts;
    }

    private static function seedSpecialties(): int
    {
        $n = 0;
        foreach (Schema::specialties() as [$name, $slug, $icon, $description, $sort]) {
            $exists = Database::value('SELECT id FROM specialties WHERE slug = ?', [$slug]);
            if ($exists) {
                continue;
            }
            Database::run(
                'INSERT INTO specialties (name, slug, icon, description, sort_order) VALUES (?,?,?,?,?)',
                [$name, $slug, $icon, $description, $sort]
            );
            $n++;
        }
        return $n;
    }

    private static function seedAdmin(): int
    {
        $exists = Database::value('SELECT id FROM users WHERE role = ? LIMIT 1', ['admin']);
        if ($exists) {
            return 0;
        }
        Database::run(
            'INSERT INTO users (name, email, password, role, status, approved_at) VALUES (?,?,?,?,?,NOW())',
            ['System Administrator', ADMIN_EMAIL, password_hash(ADMIN_PASSWORD, PASSWORD_DEFAULT), 'admin', 'active']
        );
        return 1;
    }

    /** @return array<string,int> */
    private static function seedPeople(): array
    {
        $doctorIds   = self::seedDoctors();
        $patientIds  = self::seedPatients();
        $appointments = self::seedAppointments($doctorIds, $patientIds);
        $reviews      = self::seedReviews($appointments);

        return [
            'doctors'      => count($doctorIds),
            'patients'     => count($patientIds),
            'appointments' => count($appointments),
            'reviews'      => $reviews,
        ];
    }

    /** @return array<int,int> doctor user ids */
    private static function seedDoctors(): array
    {
        $ids  = [];
        $rows = Schema::doctor_seeds();

        foreach ($rows as $index => $row) {
            [$name, $email, $specialty, $quals, $exp, $fee, $icon, $approved, $bio, $clinic, $address, $license] = $row;

            if (Database::value('SELECT id FROM users WHERE email = ?', [$email])) {
                continue;
            }
            $specialtyId = (int) (Database::value('SELECT id FROM specialties WHERE name = ?', [$specialty]) ?: 0);
            $status      = $approved === 1 ? 'active' : 'pending';

            $userId = Database::insert(
                'INSERT INTO users (name, email, password, phone, role, status, approved_at, approved_by)
                 VALUES (?,?,?,?,?,?,?,?)',
                [
                    $name,
                    $email,
                    password_hash('Doctor@123', PASSWORD_DEFAULT),
                    '90000' . str_pad((string) (100000 + $index * 1234), 6, '0', STR_PAD_LEFT),
                    'doctor',
                    $status,
                    $approved === 1 ? date('Y-m-d H:i:s', strtotime('-' . (30 - $index) . ' days')) : null,
                    $approved === 1 ? 1 : null,
                ]
            );

            Database::run(
                'INSERT INTO doctor_profiles
                 (user_id, specialty_id, qualifications, experience_years, consultation_fee, bio,
                  clinic_name, clinic_address, license_no, is_available)
                 VALUES (?,?,?,?,?,?,?,?,?,1)',
                [$userId, $specialtyId ?: null, $quals, $exp, $fee, $bio, $clinic, $address, $license]
            );

            foreach (Schema::default_schedule() as $slot) {
                Database::run(
                    'INSERT INTO schedules (doctor_id, day_of_week, start_time, end_time, slot_minutes)
                     VALUES (?,?,?,?,?)',
                    [$userId, $slot['day_of_week'], $slot['start_time'], $slot['end_time'], $slot['slot_minutes']]
                );
            }

            $ids[] = $userId;
        }

        return $ids;
    }

    /** @return array<int,int> */
    private static function seedPatients(): array
    {
        $ids = [];
        foreach (Schema::patient_seeds() as $index => [$name, $email, $phone, $gender, $dob, $address]) {
            if (Database::value('SELECT id FROM users WHERE email = ?', [$email])) {
                continue;
            }
            $ids[] = Database::insert(
                'INSERT INTO users (name, email, password, phone, gender, date_of_birth, address, role, status)
                 VALUES (?,?,?,?,?,?,?,?,?)',
                [$name, $email, password_hash('Patient@123', PASSWORD_DEFAULT), $phone, $gender, $dob, $address, 'patient', 'active']
            );
        }
        return $ids;
    }

    /**
     * Spread appointments across the last 60 days (completed) and the next 14
     * days (pending / confirmed) so every dashboard has something to show.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function seedAppointments(array $doctorIds, array $patientIds): array
    {
        $created = [];
        if ($doctorIds === [] || $patientIds === []) {
            return $created;
        }

        $reasons = Schema::reasons();
        $notes   = ['Nothing special.', 'Fasting blood work done.', 'Carrying previous reports.', 'First visit.', ''];
        $ref     = 1000;

        foreach ($doctorIds as $d => $doctorId) {
            $fee = (float) (Database::value('SELECT consultation_fee FROM doctor_profiles WHERE user_id = ?', [$doctorId]) ?: 600);

            // Past: 10 completed appointments per doctor
            for ($i = 0; $i < 10; $i++) {
                $date = date('Y-m-d', strtotime('-' . (2 + $i * 5 + $d) . ' days'));
                $time = ['09:00', '09:30', '10:00', '10:30', '11:30', '17:00', '18:00'][($i + $d) % 7];
                $patientId = $patientIds[($i * 3 + $d) % count($patientIds)];

                $id = self::insertAppointment([
                    'doctor_id'  => $doctorId,
                    'patient_id' => $patientId,
                    'date'       => $date,
                    'time'       => $time,
                    'status'     => 'completed',
                    'reason'     => $reasons[($i + $d) % count($reasons)],
                    'note'       => $notes[($i + $d) % count($notes)],
                    'fee'        => $fee,
                    'created_at' => date('Y-m-d H:i:s', strtotime($date . ' -2 days')),
                ]);
                if ($id) {
                    $created[] = ['id' => $id, 'doctor_id' => $doctorId, 'patient_id' => $patientId, 'date' => $date];
                }
                $ref++;
            }

            // Upcoming: 4 confirmed + 2 pending, always inside the doctor's own hours
            for ($i = 0; $i < 6; $i++) {
                $date = self::nextWorkingDate($doctorId, 1 + $i * 2 + ($d % 3));
                if ($date === null) {
                    continue;
                }
                $time      = self::pickWorkingTime($doctorId, $date, $i);
                if ($time === null) {
                    continue;
                }
                $patientId = $patientIds[($i * 5 + $d + 1) % count($patientIds)];

                // Do not double-book the same doctor/date/time
                if (Database::value(
                    'SELECT id FROM appointments WHERE slot_key = ?',
                    [slot_key($doctorId, $date, $time)]
                )) {
                    continue;
                }

                $id = self::insertAppointment([
                    'doctor_id'  => $doctorId,
                    'patient_id' => $patientId,
                    'date'       => $date,
                    'time'       => $time,
                    'status'     => $i < 4 ? 'confirmed' : 'pending',
                    'reason'     => $reasons[($i * 2 + $d) % count($reasons)],
                    'note'       => $notes[($i + $d) % count($notes)],
                    'fee'        => $fee,
                    'created_at' => date('Y-m-d H:i:s', strtotime('-' . ($i + 1) . ' days')),
                ]);
                if ($id) {
                    $created[] = ['id' => $id, 'doctor_id' => $doctorId, 'patient_id' => $patientId, 'date' => $date];
                }
                $ref++;
            }
        }

        return $created;
    }

    /**
     * The first date at or after "today + $offsetDays" that the doctor actually
     * works, so demo appointments never land on a day with no clinic hours.
     */
    private static function nextWorkingDate(int $doctorId, int $offsetDays): ?string
    {
        for ($i = 0; $i < 30; $i++) {
            $date = date('Y-m-d', strtotime('+' . ($offsetDays + $i) . ' days'));
            $dow  = (int) date('w', strtotime($date));
            if (Database::value(
                'SELECT id FROM schedules WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1 LIMIT 1',
                [$doctorId, $dow]
            )) {
                return $date;
            }
        }
        return null;
    }

    /** A free start time inside the doctor's blocks on the given date. */
    private static function pickWorkingTime(int $doctorId, string $date, int $seed): ?string
    {
        $slots = build_slots(
            Database::all(
                'SELECT * FROM schedules WHERE doctor_id = ? AND is_active = 1',
                [$doctorId]
            ),
            $date
        );
        $free = array_values(array_filter($slots, static fn ($s) => !$s['past']));
        if ($free === []) {
            return null;
        }
        $pick = $free[$seed % count($free)];
        return Database::value(
            'SELECT id FROM appointments WHERE slot_key = ?',
            [slot_key($doctorId, $date, $pick['time'])]
        ) ? null : $pick['time'];
    }

    /** @param array<string,mixed> $data */
    private static function insertAppointment(array $data): ?int
    {
        $start = strtotime($data['date'] . ' ' . $data['time']);
        $end   = date('H:i', (int) $start + DEFAULT_SLOT_MINUTES * 60);
        $active = in_array($data['status'], ['pending', 'confirmed', 'completed'], true);
        $slotKey = $active ? slot_key((int) $data['doctor_id'], $data['date'], $data['time']) : null;

        if ($slotKey !== null && Database::value('SELECT id FROM appointments WHERE slot_key = ?', [$slotKey])) {
            return null;
        }

        return Database::insert(
            'INSERT INTO appointments
             (reference_no, doctor_id, patient_id, scheduled_date, start_time, end_time, status, visit_type,
              reason, patient_note, fee, slot_key, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                'MB' . str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT),
                $data['doctor_id'],
                $data['patient_id'],
                $data['date'],
                $data['time'],
                $end,
                $data['status'],
                'clinic',
                $data['reason'],
                $data['note'] ?: null,
                $data['fee'],
                $slotKey,
                $data['created_at'] ?? date('Y-m-d H:i:s'),
            ]
        );
    }

    /** @param array<int,array<string,mixed>> $appointments */
    private static function seedReviews(array $appointments): int
    {
        $comments = [
            'Very thorough and patient. Explained everything clearly.',
            'Short wait time and the staff was helpful.',
            'Great doctor, will definitely visit again.',
            'Consultation felt rushed but overall good.',
            'Prescription worked well, feeling much better.',
            'Friendly and professional. Highly recommended.',
        ];
        $ratings = [5, 5, 4, 5, 4, 3];
        $n = 0;

        foreach ($appointments as $a) {
            if (strtotime((string) $a['date']) > time() || ($n % 3) !== 0) {
                continue;
            }
            $i = $n % count($ratings);
            $id = Database::insert(
                'INSERT INTO reviews (appointment_id, doctor_id, patient_id, rating, comment) VALUES (?,?,?,?,?)',
                [$a['id'], $a['doctor_id'], $a['patient_id'], $ratings[$i], $comments[$i]]
            );
            if ($id) {
                self::recalcRating((int) $a['doctor_id']);
                $n++;
            }
        }
        return $n;
    }

    public static function recalcRating(int $doctorId): void
    {
        $row = Database::one(
            'SELECT COALESCE(SUM(rating),0) AS s, COUNT(*) AS c FROM reviews WHERE doctor_id = ?',
            [$doctorId]
        );
        Database::run(
            'UPDATE doctor_profiles SET rating_sum = ?, rating_count = ? WHERE user_id = ?',
            [(int) ($row['s'] ?? 0), (int) ($row['c'] ?? 0), $doctorId]
        );
    }
}
