<?php

class Database
{
    public static function connect()
    {
        if (!class_exists('SQLite3')) {
            throw new RuntimeException(
                'Extensão SQLite3 não está habilitada no PHP (instale/ative php-sqlite3).'
            );
        }

        $dbPath = __DIR__ . '/../../storage/usage.db';
        $dbDir = dirname($dbPath);

        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0775, true);
        }

        $db = new SQLite3($dbPath);
        $db->busyTimeout(5000);
        $db->exec('PRAGMA foreign_keys = ON');

        self::ensureSchema($db);

        return $db;
    }

    public static function ensureSchema(SQLite3 $db)
    {
        $timezone = $_ENV['APP_TIMEZONE'] ?? 'America/Cuiaba';
        if (is_string($timezone) && $timezone !== '') {
            @date_default_timezone_set($timezone);
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                cpf TEXT NOT NULL UNIQUE,
                password TEXT NULL,
                role TEXT NOT NULL DEFAULT 'user'
            )
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS usage (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user TEXT NOT NULL,
                pages INTEGER NOT NULL,
                file TEXT NULL,
                created_at TEXT NOT NULL
            )
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS print_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user TEXT NOT NULL,
                nome_professor TEXT NULL,
                original_name TEXT NOT NULL,
                stored_file TEXT NULL,
                prepared_file TEXT NULL,
                queue_payload TEXT NULL,
                source_ext TEXT NULL,
                mime_type TEXT NULL,
                file_size INTEGER NOT NULL DEFAULT 0,
                pages INTEGER NOT NULL DEFAULT 0,
                confirmed_pages INTEGER NOT NULL DEFAULT 0,
                copies INTEGER NOT NULL DEFAULT 1,
                number_up INTEGER NOT NULL DEFAULT 1,
                charged_pages INTEGER NOT NULL DEFAULT 0,
                selected_pages_label TEXT NULL,
                selected_pages_count INTEGER NOT NULL DEFAULT 0,
                sides TEXT NULL,
                orientation TEXT NULL,
                paper TEXT NULL,
                status TEXT NOT NULL DEFAULT 'queued',
                cups_job_id TEXT NULL,
                status_cups TEXT NULL,
                error_message TEXT NULL,
                cups_stdout TEXT NULL,
                cups_stderr TEXT NULL,
                return_code INTEGER NULL,
                printer TEXT NULL,
                printer_enabled INTEGER NULL,
                printer_accepting INTEGER NULL,
                printer_state TEXT NULL,
                printer_state_message TEXT NULL,
                error_category TEXT NULL,
                month_ref TEXT NULL,
                entered_accumulator INTEGER NOT NULL DEFAULT 0,
                observations TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                completed_at TEXT NULL
            )
        ");

        $columns = [
            'nome_professor' => 'TEXT NULL',
            'queue_payload' => 'TEXT NULL',
            'mime_type' => 'TEXT NULL',
            'file_size' => 'INTEGER NOT NULL DEFAULT 0',
            'confirmed_pages' => 'INTEGER NOT NULL DEFAULT 0',
            'selected_pages_label' => 'TEXT NULL',
            'selected_pages_count' => 'INTEGER NOT NULL DEFAULT 0',
            'cups_job_id' => 'TEXT NULL',
            'status_cups' => 'TEXT NULL',
            'cups_stdout' => 'TEXT NULL',
            'cups_stderr' => 'TEXT NULL',
            'return_code' => 'INTEGER NULL',
            'printer' => 'TEXT NULL',
            'printer_enabled' => 'INTEGER NULL',
            'printer_accepting' => 'INTEGER NULL',
            'printer_state' => 'TEXT NULL',
            'printer_state_message' => 'TEXT NULL',
            'error_category' => 'TEXT NULL',
            'month_ref' => 'TEXT NULL',
            'entered_accumulator' => 'INTEGER NOT NULL DEFAULT 0',
            'observations' => 'TEXT NULL',
        ];

        foreach ($columns as $name => $definition) {
            self::addColumnIfMissing($db, 'print_jobs', $name, $definition);
        }

        $db->exec("CREATE INDEX IF NOT EXISTS idx_usage_user ON usage(user)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_usage_created_at ON usage(created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_print_jobs_user ON print_jobs(user)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_print_jobs_status ON print_jobs(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_print_jobs_created_at ON print_jobs(created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_print_jobs_month_ref ON print_jobs(month_ref)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_print_jobs_cups_job_id ON print_jobs(cups_job_id)");

        self::ensureSteQuotaSchema($db);
        self::backfillPrintJobAuditFields($db);
    }

    private static function ensureSteQuotaSchema(SQLite3 $db): void
    {
        $sql = <<<'SQL'
            CREATE TABLE IF NOT EXISTS ste_quota_periods (
                month TEXT PRIMARY KEY NOT NULL,
                copy_limit INTEGER NOT NULL CHECK (typeof(copy_limit) = 'integer' AND copy_limit >= 0),
                revision INTEGER NOT NULL CHECK (revision > 0),
                confirmed_at TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS ste_quota_allocations (
                month TEXT NOT NULL REFERENCES ste_quota_periods(month),
                professor_id INTEGER NOT NULL,
                professor_name TEXT NOT NULL,
                lessons INTEGER NOT NULL CHECK (typeof(lessons) = 'integer' AND lessons >= 0),
                quota INTEGER NOT NULL CHECK (typeof(quota) = 'integer' AND quota >= 0),
                PRIMARY KEY (month, professor_id)
            );
            CREATE TABLE IF NOT EXISTS ste_quota_jobs (
                job_id INTEGER PRIMARY KEY REFERENCES print_jobs(id),
                professor_id INTEGER NOT NULL,
                professor_name TEXT NOT NULL,
                month TEXT REFERENCES ste_quota_periods(month),
                job_key TEXT NOT NULL UNIQUE,
                state TEXT NOT NULL CHECK (state IN ('queued', 'pending', 'review', 'confirmed', 'void', 'outside')),
                expected_faces INTEGER NOT NULL DEFAULT 0 CHECK (typeof(expected_faces) = 'integer' AND expected_faces >= 0),
                used_faces INTEGER NOT NULL DEFAULT 0 CHECK (typeof(used_faces) = 'integer' AND used_faces >= 0),
                acceptance_debit INTEGER NOT NULL DEFAULT 0 CHECK (acceptance_debit IN (0, 1)),
                revision INTEGER NOT NULL DEFAULT 0 CHECK (revision >= 0),
                started_at TEXT,
                check_after TEXT,
                detail TEXT
            );
            CREATE INDEX IF NOT EXISTS idx_ste_quota_jobs_month_professor ON ste_quota_jobs(month, professor_id);
            CREATE INDEX IF NOT EXISTS idx_ste_quota_jobs_poll ON ste_quota_jobs(state, check_after);
            CREATE TABLE IF NOT EXISTS ste_quota_audit (
                id INTEGER PRIMARY KEY,
                month TEXT NOT NULL REFERENCES ste_quota_periods(month),
                job_id INTEGER REFERENCES ste_quota_jobs(job_id),
                actor_id INTEGER,
                action TEXT NOT NULL,
                old_values TEXT NOT NULL,
                new_values TEXT NOT NULL,
                reason TEXT,
                created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_ste_quota_audit_month ON ste_quota_audit(month, id);
            CREATE TABLE IF NOT EXISTS ste_quota_print_blocks (
                id INTEGER PRIMARY KEY,
                scope_id INTEGER NOT NULL CHECK (scope_id >= 0),
                professor_name TEXT,
                previous_blocked INTEGER NOT NULL CHECK (previous_blocked IN (0, 1)),
                blocked INTEGER NOT NULL CHECK (blocked IN (0, 1)),
                actor_id INTEGER NOT NULL,
                created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_ste_quota_print_blocks_scope ON ste_quota_print_blocks(scope_id, id);
            SQL;
        if (!$db->exec('SAVEPOINT ste_quota_schema')) {
            throw new RuntimeException('Falha ao iniciar a migração de cotas da STE: ' . $db->lastErrorMsg());
        }
        try {
            if (!$db->exec($sql)) {
                throw new RuntimeException('Falha na migração de cotas da STE: ' . $db->lastErrorMsg());
            }
            self::addColumnIfMissing($db, 'ste_quota_jobs', 'acceptance_debit', 'INTEGER NOT NULL DEFAULT 0 CHECK (acceptance_debit IN (0, 1))');
            if (!$db->exec('RELEASE ste_quota_schema')) {
                throw new RuntimeException('Falha na migração de cotas da STE: ' . $db->lastErrorMsg());
            }
        } catch (Throwable $error) {
            $db->exec('ROLLBACK TO ste_quota_schema');
            $db->exec('RELEASE ste_quota_schema');
            throw $error;
        }
    }

    private static function addColumnIfMissing(SQLite3 $db, $table, $column, $definition)
    {
        $result = $db->query("PRAGMA table_info(" . $table . ")");
        if (!$result) {
            throw new RuntimeException('Falha ao verificar schema da tabela ' . $table . ': ' . $db->lastErrorMsg());
        }
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if (($row['name'] ?? '') === $column) {
                $result->finalize();
                return;
            }
        }

        $result->finalize();
        if (!$db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}")) {
            throw new RuntimeException("Falha ao incluir {$table}.{$column}: " . $db->lastErrorMsg());
        }
    }

    private static function backfillPrintJobAuditFields(SQLite3 $db)
    {
        $db->exec("
            UPDATE print_jobs
            SET month_ref = strftime('%Y-%m', created_at)
            WHERE (month_ref IS NULL OR month_ref = '')
              AND created_at IS NOT NULL
              AND created_at <> ''
        ");

        $db->exec("
            UPDATE print_jobs
            SET entered_accumulator = 1
            WHERE status = 'completed'
              AND charged_pages > 0
              AND entered_accumulator = 0
        ");

        $db->exec("
            UPDATE print_jobs
            SET confirmed_pages = pages
            WHERE status = 'completed'
              AND pages > 0
              AND (confirmed_pages IS NULL OR confirmed_pages = 0)
        ");

        $db->exec("
            UPDATE print_jobs
            SET nome_professor = (
                SELECT users.name FROM users WHERE users.cpf = print_jobs.user LIMIT 1
            )
            WHERE (nome_professor IS NULL OR nome_professor = '')
              AND EXISTS (SELECT 1 FROM users WHERE users.cpf = print_jobs.user)
        ");
    }

    public static function hasAnyUsers(SQLite3 $db)
    {
        return (int) $db->querySingle("SELECT COUNT(*) FROM users") > 0;
    }

    public static function hasAnyAdmin(SQLite3 $db)
    {
        return (int) $db->querySingle("SELECT COUNT(*) FROM users WHERE role = 'admin'") > 0;
    }
}

