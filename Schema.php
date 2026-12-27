<?php
/**
 * Database schema + first-run seeding. Targets MySQL 5.7+ / MariaDB 10.2+.
 */
declare(strict_types=1);

namespace App;

use RuntimeException;

final class Schema
{
    /** @return array<int,string> */
    public static function tables(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS users (
                id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name          VARCHAR(120) NOT NULL,
                email         VARCHAR(160) NOT NULL,
                password      VARCHAR(255) NOT NULL,
                phone         VARCHAR(30)  DEFAULT NULL,
                gender        VARCHAR(12)  DEFAULT NULL,
                date_of_birth DATE         DEFAULT NULL,
                address       VARCHAR(255) DEFAULT NULL,
                role          VARCHAR(20)  NOT NULL DEFAULT \'patient\',
                status        VARCHAR(20)  NOT NULL DEFAULT \'active\',
                remember_token CHAR(64)    DEFAULT NULL,
                created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                approved_at   DATETIME     DEFAULT NULL,
                approved_by   INT UNSIGNED DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_users_email (email),
                KEY idx_users_role_status (role, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS specialties (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name        VARCHAR(80)  NOT NULL,
                slug        VARCHAR(90)  NOT NULL,
                icon        VARCHAR(40)  NOT NULL DEFAULT \'stethoscope\',
                description VARCHAR(255) DEFAULT NULL,
                sort_order  SMALLINT     NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY uq_specialty_name (name),
                UNIQUE KEY uq_specialty_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS doctor_profiles (
                user_id          INT UNSIGNED NOT NULL,
                specialty_id     INT UNSIGNED DEFAULT NULL,
                qualifications   VARCHAR(255) DEFAULT NULL,
                experience_years SMALLINT     NOT NULL DEFAULT 0,
                consultation_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                bio              TEXT         DEFAULT NULL,
                clinic_name      VARCHAR(160) DEFAULT NULL,
                clinic_address   VARCHAR(255) DEFAULT NULL,
                license_no       VARCHAR(80)  DEFAULT NULL,
                is_available     TINYINT(1)   NOT NULL DEFAULT 1,
                rating_sum       INT UNSIGNED NOT NULL DEFAULT 0,
                rating_count     INT UNSIGNED NOT NULL DEFAULT 0,
                rejection_reason VARCHAR(255) DEFAULT NULL,
                created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id),
                KEY idx_dp_specialty (specialty_id),
                KEY idx_dp_fee (consultation_fee),
                CONSTRAINT fk_dp_user      FOREIGN KEY (user_id)      REFERENCES users(id)       ON DELETE CASCADE,
                CONSTRAINT fk_dp_specialty FOREIGN KEY (specialty_id) REFERENCES specialties(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS schedules (
                id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
                doctor_id    INT UNSIGNED  NOT NULL,
                day_of_week  TINYINT UNSIGNED NOT NULL COMMENT \'0=Sunday .. 6=Saturday\',
                start_time   VARCHAR(5)    NOT NULL,
                end_time     VARCHAR(5)    NOT NULL,
                slot_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
                is_active    TINYINT(1)    NOT NULL DEFAULT 1,
                PRIMARY KEY (id),
                UNIQUE KEY uq_schedule (doctor_id, day_of_week, start_time),
                CONSTRAINT fk_schedule_doctor FOREIGN KEY (doctor_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS appointments (
                id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
                reference_no  VARCHAR(20)   NOT NULL,
                doctor_id     INT UNSIGNED  NOT NULL,
                patient_id    INT UNSIGNED  NOT NULL,
                scheduled_date DATE          NOT NULL,
                start_time    VARCHAR(5)    NOT NULL,
                end_time      VARCHAR(5)    NOT NULL,
                status        VARCHAR(20)   NOT NULL DEFAULT \'pending\',
                visit_type    VARCHAR(20)   NOT NULL DEFAULT \'clinic\',
                reason        TEXT          DEFAULT NULL,
                patient_note  VARCHAR(255)  DEFAULT NULL,
                doctor_note   VARCHAR(255)  DEFAULT NULL,
                fee           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                slot_key      VARCHAR(32)   DEFAULT NULL COMMENT \'Blocks double booking per doctor; NULL once freed\',
                cancelled_by  VARCHAR(20)   DEFAULT NULL,
                cancel_reason VARCHAR(255)  DEFAULT NULL,
                created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_appt_reference (reference_no),
                UNIQUE KEY uq_appt_slot (slot_key),
                KEY idx_appt_doctor_date (doctor_id, scheduled_date),
                KEY idx_appt_patient (patient_id, scheduled_date),
                KEY idx_appt_status_date (status, scheduled_date),
                CONSTRAINT fk_appt_doctor  FOREIGN KEY (doctor_id)  REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_appt_patient FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS reviews (
                id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
                appointment_id INT UNSIGNED NOT NULL,
                doctor_id      INT UNSIGNED NOT NULL,
                patient_id     INT UNSIGNED NOT NULL,
                rating         TINYINT UNSIGNED NOT NULL,
                comment        VARCHAR(500) DEFAULT NULL,
                created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_review_appointment (appointment_id),
                KEY idx_review_doctor (doctor_id),
                CONSTRAINT fk_review_appt    FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
                CONSTRAINT fk_review_doctor  FOREIGN KEY (doctor_id)  REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_review_patient FOREIGN KEY (patient_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

            'CREATE TABLE IF NOT EXISTS password_resets (
                id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id    INT UNSIGNED NOT NULL,
                token_hash CHAR(64)    NOT NULL,
                expires_at DATETIME    NOT NULL,
                used_at    DATETIME    DEFAULT NULL,
                created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_reset_token (token_hash),
                KEY idx_reset_user (user_id),
                CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /** Create the database if it does not exist, then every table. */
    public static function install(): void
    {
        $server = Database::serverPdo();
        $name   = str_replace('`', '', DB_NAME);
        $server->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $pdo = Database::pdo();
        foreach (self::tables() as $sql) {
            $pdo->exec($sql);
        }
    }

    public static function drop(): void
    {
        $pdo    = Database::pdo();
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $table) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Plain-text SQL dump of the schema (for phpMyAdmin import). */
    public static function export(): string
    {
        $pdo    = Database::pdo();
        $out    = "-- MediBook schema export\n-- Generated " . date('Y-m-d H:i:s') . "\n\n";
        $out   .= "CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n";
        $out   .= "USE `" . DB_NAME . "`;\n\n";
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);

        foreach ($tables as $table) {
            $out .= 'DROP TABLE IF EXISTS `' . $table . "`;\n";
            $out .= self::showCreate($pdo, (string) $table) . ";\n\n";
        }
        return $out;
    }

    private static function showCreate(\PDO $pdo, string $table): string
    {
        $row = $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(\PDO::FETCH_NUM);
        return (string) ($row[1] ?? '');
    }

    /* ------------------------------------------------------------- seeding */

    public static function specialties(): array
    {
        return [
            ['Cardiology', 'cardiology', 'heart-pulse', 'Heart, blood pressure and cardiovascular care.', 1],
            ['Dermatology', 'dermatology', 'skin', 'Skin, hair, nail and allergy treatment.', 2],
            ['Neurology', 'neurology', 'brain', 'Brain, spine and nervous system disorders.', 3],
            ['Orthopaedics', 'orthopaedics', 'bone', 'Bones, joints, muscles and sports injuries.', 4],
            ['Paediatrics', 'paediatrics', 'baby', 'Healthcare for infants, children and adolescents.', 5],
            ['General Medicine', 'general-medicine', 'stethoscope', 'Everyday health and chronic conditions.', 6],
            ['Gynaecology', 'gynaecology', 'female', 'Women’s health, pregnancy and fertility care.', 7],
            ['Dentistry', 'dentistry', 'tooth', 'Teeth, gums and oral health.', 8],
            ['ENT', 'ent', 'ear', 'Ear, nose, throat and hearing care.', 9],
            ['Psychiatry', 'psychiatry', 'mind', 'Mental health, anxiety and therapy.', 10],
        ];
    }

    /** Reference weekly availability used when a doctor has no schedule yet. */
    public static function default_schedule(): array
    {
        return [
            ['day_of_week' => 1, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30],
            ['day_of_week' => 1, 'start_time' => '17:00', 'end_time' => '21:00', 'slot_minutes' => 30],
            ['day_of_week' => 2, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30],
            ['day_of_week' => 2, 'start_time' => '17:00', 'end_time' => '21:00', 'slot_minutes' => 30],
            ['day_of_week' => 3, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30],
            ['day_of_week' => 4, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30],
            ['day_of_week' => 4, 'start_time' => '17:00', 'end_time' => '21:00', 'slot_minutes' => 30],
            ['day_of_week' => 5, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30],
            ['day_of_week' => 5, 'start_time' => '17:00', 'end_time' => '21:00', 'slot_minutes' => 30],
            ['day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '14:00', 'slot_minutes' => 30],
        ];
    }

    public static function doctor_seeds(): array
    {
        return [
            ['Ananya Sharma', 'dr.ananya@medibook.test', 'Cardiology', 'MBBS, MD (Cardiology), DM', 14, 1200, 'heart-pulse', 1,
                'Senior interventional cardiologist with 14 years of experience in complex coronary and structural heart cases.',
                'Apollo Heart Centre', 'Banjara Hills, Hyderabad', 'MCI-48211'],
            ['Rohit Menon', 'dr.rohit@medibook.test', 'Neurology', 'MBBS, MD, DM (Neurology)', 11, 1000, 'brain', 1,
                'Consultant neurologist specialising in epilepsy, stroke and movement disorders.',
                'City Neuro Institute', 'Koramangala, Bengaluru', 'MCI-51774'],
            ['Priya Nair', 'dr.priya@medibook.test', 'Dermatology', 'MBBS, MD (Dermatology)', 8, 800, 'skin', 1,
                'Dermatologist and aesthetic specialist, focused on acne, eczema and pigmentation.',
                'Skin & Laser Clinic', 'Panampilly Nagar, Kochi', 'MCI-60345'],
            ['Vikram Desai', 'dr.vikram@medibook.test', 'Orthopaedics', 'MBBS, MS (Ortho), Fellowship in Arthroscopy', 16, 1500, 'bone', 1,
                'Joint replacement and sports injury surgeon with 16 years of surgical experience.',
                'Ortho Care Centre', 'Satellite, Ahmedabad', 'MCI-39201'],
            ['Meera Krishnan', 'dr.meera@medibook.test', 'Paediatrics', 'MBBS, MD (Paediatrics), Fellowship in Neonatology', 9, 700, 'baby', 1,
                'Paediatrician and neonatologist. Gentle, child-friendly care for infants and adolescents.',
                'Little Wings Children’s Hospital', 'Gandhipuram, Coimbatore', 'MCI-62890'],
            ['Sandeep Kulkarni', 'dr.sandeep@medibook.test', 'General Medicine', 'MBBS, MD (General Medicine)', 7, 600, 'stethoscope', 1,
                'Family physician handling diabetes, hypertension, fever and routine health check-ups.',
                'Kulkarni Clinic', 'Kothrud, Pune', 'MCI-44510'],
            ['Fatima Sheikh', 'dr.fatima@medibook.test', 'Gynaecology', 'MBBS, MS (Obstetrics & Gynaecology)', 12, 1100, 'female', 1,
                'Obstetrician and gynaecologist offering prenatal, fertility and women’s health services.',
                'Sheikh Women’s Care', 'Banjara Road, Hyderabad', 'MCI-71023'],
            ['Arjun Rao', 'dr.arjun@medibook.test', 'Dentistry', 'BDS, MDS (Orthodontics)', 10, 900, 'tooth', 1,
                'Orthodontist and cosmetic dentist — braces, aligners and smile makeovers.',
                'Rao Dental Studio', 'Jayanagar, Bengaluru', 'MCI-D-2214'],

            // Awaiting admin approval
            ['Neha Verma', 'dr.neha@medibook.test', 'Psychiatry', 'MBBS, MD (Psychiatry)', 6, 900, 'mind', 0,
                'Psychiatrist focusing on anxiety, depression and adolescent mental health.',
                'Mindful Care Centre', 'Sector 18, Noida', 'MCI-80556'],
            ['Karthik Iyer', 'dr.karthik@medibook.test', 'ENT', 'MBBS, MS (ENT)', 9, 850, 'ear', 0,
                'ENT surgeon treating sinus, hearing and throat disorders.',
                'ENT Specialists, Chennai', 'T. Nagar, Chennai', 'MCI-73108'],
        ];
    }

    public static function patient_seeds(): array
    {
        return [
            ['Ravi Sharma', 'ravi@patient.test', '9820011223', 'male', '1988-04-12', 'Flat 402, Sunshine Apartments, Pune'],
            ['Sneha Iyer', 'sneha@patient.test', '9820044556', 'female', '1992-09-25', '14 Palm Grove Road, Kochi'],
            ['Amit Patel', 'amit@patient.test', '9820077889', 'male', '1979-01-30', 'B-7 Green Park, Delhi'],
            ['Kavya Reddy', 'kavya@patient.test', '9820011220', 'female', '2000-11-02', '22 Jubilee Hills, Hyderabad'],
            ['Rahul Jain', 'rahul@patient.test', '9820033445', 'male', '1995-06-18', '56 MG Road, Bengaluru'],
            ['Pooja Mehta', 'pooja@patient.test', '9820055667', 'female', '1985-12-05', '9 Marine Drive, Mumbai'],
        ];
    }

    public static function reasons(): array
    {
        return [
            'General check-up', 'Fever and body ache', 'Chest pain', 'Skin problem', 'Headache / migraine',
            'Back or joint pain', 'Child vaccination', 'Diabetes follow-up', 'Pregnancy consultation',
            'Dental cleaning / filling', 'Ear pain / hearing issue', 'Anxiety or stress',
        ];
    }
}
