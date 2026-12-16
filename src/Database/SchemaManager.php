<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

final class SchemaManager
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createSchema(): void
    {
        $statements = [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id BIGSERIAL PRIMARY KEY,
                email TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                course_code TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at TIMESTAMPTZ NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_enrolments_email_course UNIQUE (email, course_code),
                CONSTRAINT chk_enrolments_dates CHECK (ends_at >= starts_at)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_enrolments_course_code ON enrolments (course_code)',
            'CREATE INDEX IF NOT EXISTS idx_enrolments_source_updated_at ON enrolments (source_updated_at)',
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS import_runs (
                id BIGSERIAL PRIMARY KEY,
                source_name TEXT NOT NULL,
                total_rows INTEGER NOT NULL,
                created_count INTEGER NOT NULL,
                updated_count INTEGER NOT NULL,
                unchanged_count INTEGER NOT NULL,
                skipped_count INTEGER NOT NULL,
                conflict_count INTEGER NOT NULL,
                applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            )
            SQL,
        ];

        $this->pdo->beginTransaction();
        try {
            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
