<?php

require_once __DIR__ . '/Database.php';

class SteQuotaBlockedException extends DomainException
{
    public function __construct(string $message, private bool $waitingForBalance = false)
    {
        parent::__construct($message);
    }

    public function waitingForBalance(): bool
    {
        return $this->waitingForBalance;
    }
}

class SteQuotaService
{
    private const CUPS_ACCEPTANCE = ['accepted', 'accepted_unidentified', 'accepted_unverified', 'left_queue', 'completed'];
    private const CUPS_POST_ACCEPTANCE = ['timeout', 'printer_fault'];

    private SQLite3 $db;

    public function __construct(?SQLite3 $db = null)
    {
        $this->db = $db ?? Database::connect();
        $this->db->enableExceptions(true);
    }

    public static function enabled(?string $printer = null): bool
    {
        $configured = trim((string) ($_ENV['STE_QUOTA_PRINTER'] ?? ''));
        return $configured !== '' && hash_equals($configured, $printer ?? (string) ($_ENV['PRINTER_NAME'] ?? ''));
    }

    public static function integer($value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/', $value)) {
            $digits = ltrim($value, '0');
            if ($digits === '' || (string) (int) $digits === $digits) {
                return (int) $digits;
            }
        }
        throw new InvalidArgumentException('Informe um número inteiro não negativo dentro do intervalo aceito.');
    }

    public static function allocate(int $limit, array $lessons): array
    {
        self::integer($limit);
        $total = 0;
        foreach ($lessons as $count) {
            $count = self::integer($count);
            if ($count > PHP_INT_MAX - $total) {
                throw new InvalidArgumentException('O total de aulas excede o intervalo aceito.');
            }
            $total += $count;
        }
        $quotas = array_fill_keys(array_keys($lessons), 0);
        if ($total === 0 || $limit === 0) {
            return $quotas;
        }

        $remainders = [];
        $remaining = $limit;
        foreach ($lessons as $id => $count) {
            if ((int) $count === 0) {
                continue;
            }
            [$quotas[$id], $remainders[$id]] = self::proportionalShare($limit, (int) $count, $total);
            $remaining -= $quotas[$id];
        }
        $ranked = array_keys($remainders);
        usort($ranked, static fn ($a, $b) => ($remainders[$b] <=> $remainders[$a]) ?: ($a <=> $b));
        foreach (array_slice($ranked, 0, $remaining) as $id) {
            $quotas[$id]++;
        }
        return $quotas;
    }

    private static function proportionalShare(int $limit, int $count, int $total): array
    {
        if ($limit <= intdiv(PHP_INT_MAX, $count)) {
            $weighted = $limit * $count;
            return [intdiv($weighted, $total), $weighted % $total];
        }

        // Soma potências de dois como quociente e resto sem materializar o produto.
        $quotient = 0;
        $remainder = 0;
        $unitQuotient = intdiv($limit, $total);
        $unitRemainder = $limit % $total;
        while ($count > 0) {
            $complement = $total - $unitRemainder;
            if ($count % 2 === 1) {
                $quotient += $unitQuotient;
                if ($remainder >= $complement) {
                    $quotient++;
                    $remainder -= $complement;
                } else {
                    $remainder += $unitRemainder;
                }
            }
            $count = intdiv($count, 2);
            if ($count > 0) {
                $unitQuotient *= 2;
                if ($unitRemainder >= $complement) {
                    $unitQuotient++;
                    $unitRemainder -= $complement;
                } else {
                    $unitRemainder *= 2;
                }
            }
        }
        return [$quotient, $remainder];
    }

    public function administrator(string $cpf): int
    {
        $actor = $this->query("SELECT id FROM users WHERE cpf = :cpf AND role = 'admin'", ['cpf' => $cpf])->fetchArray(SQLITE3_ASSOC);
        if ($actor === false) {
            throw new DomainException('Acesso negado.');
        }
        return (int) $actor['id'];
    }

    public function months(): array
    {
        $months = array_column($this->all('SELECT month FROM ste_quota_periods ORDER BY month DESC'), 'month');
        return array_values(array_unique([date('Y-m'), ...$months]));
    }

    public function dashboard(string $month): array
    {
        self::validateMonth($month);
        return $this->transaction(fn () => $this->snapshot($month, $this->period($month)), false);
    }

    public function preview(string $month, $limit, array $lessons, ?int $expectedRevision = null): array
    {
        return $this->transaction(fn () => $this->calculatePreview($month, $limit, $lessons, $expectedRevision), false);
    }

    private function calculatePreview(string $month, $limit, array $lessons, ?int $expectedRevision = null): array
    {
        self::validateMonth($month, true);
        $limit = self::integer($limit);
        $period = $this->period($month);
        $revision = (int) ($period['revision'] ?? 0);
        if ($expectedRevision !== null && $expectedRevision !== $revision) {
            throw new DomainException('A distribuição mudou durante a edição. Confira os valores atuais e gere outra prévia.');
        }
        $teachers = $this->teachers();
        if (array_diff_key($teachers, $lessons) || array_diff_key($lessons, $teachers)) {
            throw new DomainException('O cadastro de professores mudou. Atualize a página antes de gerar a prévia.');
        }
        $lessons = array_map([self::class, 'integer'], $lessons);
        ksort($lessons);
        $quotas = self::allocate($limit, $lessons);
        $version = hash('sha256', json_encode([$month, $revision, $limit, $lessons], JSON_THROW_ON_ERROR));
        return $this->snapshot($month, $period, $limit, $lessons, $quotas, $teachers) + ['version' => $version];
    }

    public function confirm(string $month, $limit, array $lessons, string $version, int $actor): void
    {
        $this->transaction(function () use ($month, $limit, $lessons, $version, $actor) {
            $this->assertAdministrator($actor);
            $preview = $this->calculatePreview($month, $limit, $lessons);
            if (!hash_equals($preview['version'], $version)) {
                throw new DomainException('Outra redistribuição foi confirmada. Gere uma nova prévia.');
            }
            $previous = $preview['period'];
            $before = $this->allocationValues($month);
            $saved = [];
            $newRevision = (int) ($previous['revision'] ?? 0) + 1;
            $limit = $preview['totals']['limit'];
            $this->query('INSERT INTO ste_quota_periods (month, copy_limit, revision, confirmed_at)
                VALUES (:month, :limit, :revision, :now)
                ON CONFLICT(month) DO UPDATE SET copy_limit = excluded.copy_limit, revision = excluded.revision',
                ['month' => $month, 'limit' => $limit, 'revision' => $newRevision, 'now' => date('Y-m-d H:i:s')]);
            $this->query('UPDATE ste_quota_allocations SET lessons = 0, quota = 0 WHERE month = :month', ['month' => $month]);
            foreach ($preview['rows'] as $id => $row) {
                $this->query('INSERT INTO ste_quota_allocations (month, professor_id, professor_name, lessons, quota)
                    VALUES (:month, :id, :name, :lessons, :quota)
                    ON CONFLICT(month, professor_id) DO UPDATE SET professor_name = excluded.professor_name,
                        lessons = excluded.lessons, quota = excluded.quota',
                    ['month' => $month, 'id' => $id, 'name' => $row['name'], 'lessons' => $row['lessons'], 'quota' => $row['quota']]);
                $saved[$id] = ['lessons' => $row['lessons'], 'quota' => $row['quota']];
            }
            $this->audit($month, null, $actor, 'distribution',
                ['limit' => $previous === null ? null : (int) $previous['copy_limit'], 'allocations' => $before],
                ['limit' => $limit, 'allocations' => $saved]);
            $this->wakeDeferredJobs();
        });
    }

    public function track(int $jobId, ?int $originalJobId = null): void
    {
        // O ID histórico é preservado mesmo quando o cadastro é excluído.
        $this->query("INSERT INTO ste_quota_jobs (job_id, professor_id, professor_name, state, job_key)
            SELECT j.id, COALESCE(original.professor_id, u.id), COALESCE(u.name, original.professor_name), 'queued', :key
            FROM print_jobs j
            LEFT JOIN ste_quota_jobs original ON original.job_id = :original
            LEFT JOIN users u ON u.role = 'user' AND ((original.job_id IS NULL AND u.cpf = j.user AND u.name = j.nome_professor)
                OR u.id = original.professor_id)
            WHERE j.id = :id AND j.printer = :printer AND j.status IN ('queued', 'processing')
                AND (original.job_id IS NOT NULL OR u.id IS NOT NULL)
            ON CONFLICT(job_id) DO NOTHING",
            ['id' => $jobId, 'original' => $originalJobId, 'printer' => trim((string) ($_ENV['STE_QUOTA_PRINTER'] ?? '')),
                'key' => 'ste-quota-' . bin2hex(random_bytes(16))]);
    }

    public function originalTeacher(int $jobId): ?array
    {
        return $this->query("SELECT q.professor_id, u.cpf FROM ste_quota_jobs q
            LEFT JOIN users u ON u.id = q.professor_id WHERE q.job_id = :id", ['id' => $jobId])->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    public function jobKey(int $jobId): ?string
    {
        return $this->quotaJob($jobId)['job_key'] ?? null;
    }

    public function begin(int $jobId, int $faces, bool $facesVerified = true): void
    {
        $month = date('Y-m');
        $this->assertCanSend($jobId, $faces, $facesVerified, $month);
        $this->query("UPDATE ste_quota_jobs SET
            month = (SELECT month FROM ste_quota_periods WHERE month = :month),
            state = CASE WHEN EXISTS (SELECT 1 FROM ste_quota_periods WHERE month = :month) THEN 'pending' ELSE 'outside' END,
            expected_faces = :faces, started_at = :now, check_after = :now WHERE job_id = :id AND state = 'queued'",
            ['month' => $month, 'faces' => $faces, 'now' => date('Y-m-d H:i:s'), 'id' => $jobId]);
    }

    public function printBlocks(): array
    {
        $current = $this->all('SELECT b.scope_id, b.id AS revision, b.blocked FROM ste_quota_print_blocks b
            JOIN (SELECT MAX(id) AS id FROM ste_quota_print_blocks GROUP BY scope_id) latest ON latest.id = b.id');
        return array_column($current, null, 'scope_id');
    }

    public function printBlockHistory(): array
    {
        return $this->all('SELECT b.*, u.name AS actor_name FROM ste_quota_print_blocks b
            LEFT JOIN users u ON u.id = b.actor_id ORDER BY b.id DESC LIMIT 30');
    }

    public function setPrintBlock(int $scope, bool $blocked, int $revision, int $actor): void
    {
        $this->transaction(function () use ($scope, $blocked, $revision, $actor) {
            $this->assertAdministrator($actor);
            $previous = $this->printBlock($scope);
            if ($revision !== (int) ($previous['id'] ?? 0)) {
                throw new DomainException('O bloqueio mudou. Confira a situação atual antes de alterar.');
            }
            $name = null;
            if ($scope !== 0) {
                $teacher = $this->query("SELECT name FROM users WHERE id = :id AND role = 'user'", ['id' => $scope])->fetchArray(SQLITE3_ASSOC);
                if ($teacher === false && ($blocked || $previous === null)) {
                    throw new DomainException('Professor indisponível para esta alteração.');
                }
                $name = $teacher['name'] ?? $previous['professor_name'];
            }
            $before = (int) ($previous['blocked'] ?? 0);
            if ($before === (int) $blocked) {
                return;
            }
            $this->query('INSERT INTO ste_quota_print_blocks (scope_id, professor_name, previous_blocked, blocked, actor_id, created_at)
                VALUES (:scope, :name, :before, :blocked, :actor, :now)', [
                    'scope' => $scope, 'name' => $name, 'before' => $before, 'blocked' => (int) $blocked,
                    'actor' => $actor, 'now' => date('Y-m-d H:i:s'),
                ]);
            $this->wakeDeferredJobs($scope ?: null);
        });
    }

    private function printBlock(int $scope): ?array
    {
        return $this->query('SELECT id, blocked, professor_name FROM ste_quota_print_blocks WHERE scope_id = :scope ORDER BY id DESC LIMIT 1',
            ['scope' => $scope])->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    public function assertCanSend(int $jobId, int $faces, bool $facesVerified = true, ?string $month = null): void
    {
        $job = $this->quotaJob($jobId);
        if ($job === null) {
            $unlinked = $this->query("SELECT j.printer, u.role FROM print_jobs j
                LEFT JOIN users u ON u.cpf = j.user AND u.name = j.nome_professor WHERE j.id = :id",
                ['id' => $jobId])->fetchArray(SQLITE3_ASSOC);
            if ($unlinked && self::enabled($unlinked['printer'] ?? '') && $unlinked['role'] !== 'admin'
                && array_filter(array_column($this->printBlocks(), 'blocked'))) {
                throw new SteQuotaBlockedException('Cadastro do professor não identificado. Reenvie a impressão em nome do cadastro atual.');
            }
            return;
        }
        if (!self::enabled($job['printer'] ?? '')) {
            return;
        }
        $professorId = (int) $job['professor_id'];
        if (!empty($this->printBlock($professorId)['blocked'])) {
            throw new SteQuotaBlockedException('Impressões deste professor estão bloqueadas pela administração da STE.');
        }
        if (empty($this->printBlock(0)['blocked'])) {
            return;
        }
        $month ??= date('Y-m');
        if ($this->period($month) === null) {
            throw new SteQuotaBlockedException('A STE está com o bloqueio por cota ativo. Aguarde a confirmação da distribuição deste mês.');
        }
        if (!$facesVerified) {
            throw new SteQuotaBlockedException('Não foi possível verificar quantas faces seriam impressas. Confira o PDF e as opções de impressão.');
        }
        $bindings = ['month' => $month, 'professor' => $professorId];
        $allocation = $this->query('SELECT quota FROM ste_quota_allocations WHERE month = :month AND professor_id = :professor',
            $bindings)->fetchArray(SQLITE3_ASSOC);
        $used = (int) $this->query('SELECT COALESCE(SUM(used_faces), 0) FROM ste_quota_jobs WHERE month = :month AND professor_id = :professor',
            $bindings)->fetchArray(SQLITE3_NUM)[0];
        $reserved = $this->reservations($month, $professorId)[$professorId] ?? 0;
        $balance = max(0, (int) ($allocation['quota'] ?? 0) - $used);
        $available = max(0, $balance - $reserved);
        if ($faces > $available) {
            $awaiting = $faces <= $balance;
            $message = $awaiting ? "Aguardando o aceite de outras impressões. Disponíveis para envio: {$available}."
                : "Cota da STE insuficiente. Disponíveis para envio: {$available}. O trabalho exige {$faces} faces.";
            throw new SteQuotaBlockedException($message, $awaiting);
        }
    }

    public function deferUntilBalanceCheck(int $jobId): void
    {
        $this->query("UPDATE ste_quota_jobs SET check_after = :next WHERE job_id = :id AND state = 'queued'",
            ['next' => date('Y-m-d H:i:s', time() + 60), 'id' => $jobId]);
    }

    private function wakeDeferredJobs(?int $professorId = null): void
    {
        $sql = "UPDATE ste_quota_jobs SET check_after = NULL WHERE state = 'queued' AND check_after IS NOT NULL";
        if ($professorId === null) {
            $this->query($sql);
        } else {
            $this->query($sql . ' AND professor_id = :professor', ['professor' => $professorId]);
        }
    }

    private function reservations(string $month, ?int $professor = null): array
    {
        $bindings = ['month' => $month, 'printer' => trim((string) ($_ENV['STE_QUOTA_PRINTER'] ?? ''))];
        $accepted = self::cupsAcceptancePredicate();
        // Aceites gravados pela versão anterior comprometem o saldo mesmo antes da recuperação.
        $sql = "SELECT q.professor_id, q.expected_faces FROM ste_quota_jobs q JOIN print_jobs j ON j.id = q.job_id
            WHERE q.month = :month AND (q.state = 'pending' OR (q.state = 'review' AND j.printer = :printer
                AND j.status NOT IN ('queued', 'canceled') AND {$accepted}))";
        if ($professor !== null) {
            $sql .= ' AND q.professor_id = :professor';
            $bindings['professor'] = $professor;
        }
        $result = $this->query($sql, $bindings);
        $reservations = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $id = (int) $row['professor_id'];
            $existing = $reservations[$id] ?? 0;
            $reservations[$id] = $existing + min(PHP_INT_MAX - $existing, (int) $row['expected_faces']);
        }
        $result->finalize();
        return $reservations;
    }

    public function retry(int $jobId): void
    {
        $this->query("UPDATE ste_quota_jobs SET state = 'queued', month = NULL, check_after = NULL, started_at = NULL
            WHERE job_id = :id AND state IN ('pending', 'outside')", ['id' => $jobId]);
    }

    public function outcome(int $jobId, bool $knownNotPrinted, string $detail): void
    {
        // Um cancelamento no CUPS pode ocorrer após a saída de parte das faces.
        $job = $this->quotaJob($jobId);
        if ($job === null) {
            return;
        }
        if ($knownNotPrinted && $job['acceptance_debit']) {
            $this->setUsage($job, 'void', 0, null, $detail);
            return;
        }
        if (!in_array($job['state'], ['queued', 'pending'], true)) {
            return;
        }
        $state = $knownNotPrinted || $job['state'] === 'queued' ? 'void' : 'review';
        $this->setUsage($job, $state, 0, null, $detail);
    }

    public static function isCupsAcceptance($status): bool
    {
        return in_array($status, self::CUPS_ACCEPTANCE, true);
    }

    private static function cupsAcceptancePredicate(): string
    {
        $accepted = "'" . implode("', '", self::CUPS_ACCEPTANCE) . "'";
        $monitored = "'" . implode("', '", self::CUPS_POST_ACCEPTANCE) . "'";
        // A espera física pode sobrescrever o status do lp, preservando ID e código do envio.
        return "(j.status_cups IN ({$accepted}) OR (j.status_cups IN ({$monitored})
            AND j.return_code = 0 AND NULLIF(j.cups_job_id, '') IS NOT NULL))";
    }

    // Chamado na mesma transação que grava o retorno do CUPS.
    public function recordAcceptance(int $jobId): void
    {
        $job = $this->quotaJob($jobId);
        if ($job === null || $job['month'] === null || !self::enabled($job['printer'] ?? '')
            || !in_array($job['state'], ['pending', 'review'], true) || !$job['acceptance_recorded']
            || in_array($job['print_status'], ['canceled', 'queued'], true) || (int) $job['expected_faces'] <= 0) {
            return;
        }
        $this->setUsage($job, 'confirmed', (int) $job['expected_faces'], null, 'Débito automático no aceite do CUPS.', true);
    }

    public function recoverRecordedAcceptances(): void
    {
        if (!self::enabled()) {
            return;
        }
        $printer = trim((string) $_ENV['STE_QUOTA_PRINTER']);
        $accepted = self::cupsAcceptancePredicate();
        $after = 0;
        do {
            $jobs = $this->all("SELECT q.job_id FROM ste_quota_jobs q JOIN print_jobs j ON j.id = q.job_id
                WHERE q.job_id > :after AND q.month IS NOT NULL AND q.state IN ('pending', 'review')
                  AND q.expected_faces > 0 AND j.printer = :printer AND j.status NOT IN ('queued', 'canceled')
                  AND {$accepted} ORDER BY q.job_id LIMIT 50", ['after' => $after, 'printer' => $printer]);
            if ($jobs === []) {
                return;
            }
            $this->transaction(function () use ($jobs) {
                foreach ($jobs as $job) {
                    $this->recordAcceptance((int) $job['job_id']);
                }
            });
            $after = (int) $jobs[count($jobs) - 1]['job_id'];
        } while (count($jobs) === 50);
    }

    public function checkAcceptedCancellation(int $jobId): void
    {
        $this->query("UPDATE ste_quota_jobs SET check_after = :now, detail = :detail WHERE job_id = :id AND acceptance_debit = 1
            AND EXISTS (SELECT 1 FROM print_jobs j WHERE j.id = :id AND j.cups_job_id IS NOT NULL AND j.cups_job_id <> '')",
            ['now' => date('Y-m-d H:i:s'), 'id' => $jobId,
                'detail' => 'Cancelamento registrado. O débito do aceite permanece enquanto a saída física não for verificada.']);
    }

    public function recordEvidence(int $jobId, string $cupsId, array $evidence): void
    {
        $this->transaction(function () use ($jobId, $cupsId, $evidence) {
            $job = $this->quotaJob($jobId);
            if ($job === null || ($job['state'] !== 'pending' && !$job['acceptance_debit'])
                || $cupsId === '' || $job['cups_job_id'] !== $cupsId || $job['job_key'] !== ($evidence['key'] ?? null)) {
                return;
            }
            $state = $evidence['state'] ?? '';
            $reasons = array_map('trim', explode(',', $evidence['reason'] ?? ''));
            $faces = $evidence['faces'] ?? null;
            if ($state === 'completed' && $faces === (int) $job['expected_faces'] && $faces > 0
                && $reasons === ['job-completed-successfully']) {
                $this->setUsage($job, 'confirmed', $faces, null, 'Saída confirmada por IPP.');
            } elseif (in_array($state, ['canceled', 'aborted'], true) && $faces === 0 && !in_array('queued-in-device', $reasons, true)) {
                $this->setUsage($job, 'void', 0, null, 'Estorno automático. O IPP informou término sem faces impressas.');
            } elseif (in_array($state, ['completed', 'canceled', 'aborted'], true)) {
                if ($job['acceptance_debit']) {
                    $detail = in_array($state, ['canceled', 'aborted'], true)
                        ? 'Envio encerrado sem comprovação de zero faces. O débito do aceite foi mantido.' : null;
                    $this->stopAcceptanceCheck($jobId, $detail);
                } else {
                    $this->setUsage($job, 'review', 0, null, 'Sem aceite registrado ou número de faces verificado.');
                }
            }
        });
    }

    public function review(int $jobId, int $faces, string $reason, int $actor, ?string $month = null, ?int $revision = null): void
    {
        $reason = trim($reason);
        if ($faces < 0 || !preg_match('/\A.{1,1000}\z/su', $reason)) {
            throw new InvalidArgumentException('Informe a quantidade de faces e o motivo da correção em até 1.000 caracteres.');
        }
        $this->transaction(function () use ($jobId, $faces, $reason, $actor, $month, $revision) {
            $this->assertAdministrator($actor);
            $job = $this->quotaJob($jobId);
            if ($job === null || $job['month'] === null || ($month !== null && $month !== $job['month'])) {
                throw new DomainException('O trabalho não pertence a um período da STE.');
            }
            if ($revision !== null && (int) $job['revision'] !== $revision) {
                throw new DomainException('O resultado desta impressão mudou. Confira o consumo atual antes de corrigir.');
            }
            if ($job['print_status'] === 'processing' && strtotime($job['started_at']) > time() - 300) {
                throw new DomainException('Aguarde o resultado do envio antes de corrigir este trabalho.');
            }
            $this->setUsage($job, $faces > 0 ? 'confirmed' : 'void', $faces, $actor, $reason);
        });
    }

    public function reconcile(?callable $evidenceFor): void
    {
        $this->recoverRecordedAcceptances();
        $now = date('Y-m-d H:i:s');
        $jobs = $this->all("SELECT q.job_id, q.job_key, q.started_at, q.acceptance_debit, j.cups_job_id, j.printer FROM ste_quota_jobs q
            JOIN print_jobs j ON j.id = q.job_id
            WHERE (q.state = 'pending' OR (:check_accepted = 1 AND q.acceptance_debit = 1)) AND q.check_after <= :now
            AND (j.status NOT IN ('queued', 'processing') OR q.started_at <= :stale)
            ORDER BY q.check_after, q.job_id LIMIT 10", ['now' => $now, 'stale' => date('Y-m-d H:i:s', time() - 300),
                'check_accepted' => (int) ($evidenceFor !== null)]);
        foreach ($jobs as $job) {
            $this->query("UPDATE ste_quota_jobs SET check_after = :next WHERE job_id = :id AND (state = 'pending' OR acceptance_debit = 1)",
                ['next' => date('Y-m-d H:i:s', time() + 60), 'id' => (int) $job['job_id']]);
            $evidence = $job['cups_job_id'] && $evidenceFor !== null ? $evidenceFor($job) : null;
            if ($evidence !== null) {
                $this->recordEvidence((int) $job['job_id'], $job['cups_job_id'], $evidence);
            } elseif ($evidenceFor === null || !$job['cups_job_id'] || strtotime($job['started_at']) < time() - 86400) {
                if ($job['acceptance_debit']) {
                    $this->stopAcceptanceCheck((int) $job['job_id']);
                } else {
                    $this->transaction(fn () => $this->outcome((int) $job['job_id'], false, 'O envio terminou sem aceite registrado.'));
                }
            }
        }
    }

    private function stopAcceptanceCheck(int $jobId, ?string $detail = null): void
    {
        $this->query('UPDATE ste_quota_jobs SET check_after = NULL, detail = COALESCE(:detail, detail)
            WHERE job_id = :id AND acceptance_debit = 1', ['id' => $jobId, 'detail' => $detail]);
    }

    public function jobs(string $month, int $offset = 0, ?int $focus = null): array
    {
        return $this->all("SELECT q.*, j.original_name, j.created_at, j.cups_job_id, j.status AS print_status,
                CASE WHEN j.status = 'processing' AND q.started_at > :stale THEN 0 ELSE 1 END AS can_review
            FROM ste_quota_jobs q JOIN print_jobs j ON j.id = q.job_id WHERE q.month = :month
            ORDER BY CASE WHEN q.job_id = :focus THEN 0 ELSE 1 END, q.job_id DESC
            LIMIT 51 OFFSET :offset",
            ['month' => $month, 'offset' => $offset, 'focus' => $focus, 'stale' => date('Y-m-d H:i:s', time() - 300)]);
    }

    public function history(string $month, int $offset = 0): array
    {
        return $this->all('SELECT a.*, u.name AS actor_name FROM ste_quota_audit a LEFT JOIN users u ON u.id = a.actor_id
            WHERE a.month = :month ORDER BY a.id DESC LIMIT 51 OFFSET :offset', ['month' => $month, 'offset' => $offset]);
    }

    private function snapshot(string $month, ?array $period, ?int $draftLimit = null, array $lessons = [], array $quotas = [], ?array $teachers = null): array
    {
        $teachers ??= $month === date('Y-m') ? $this->teachers() : [];
        $rows = array_map(static fn ($name) => ['name' => $name, 'lessons' => 0, 'quota' => 0, 'used' => 0, 'eligible' => true], $teachers);
        foreach ($this->all('SELECT * FROM ste_quota_allocations WHERE month = :month', ['month' => $month]) as $allocation) {
            $id = (int) $allocation['professor_id'];
            $rows[$id] ??= ['name' => $allocation['professor_name'], 'used' => 0, 'eligible' => false];
            $rows[$id]['lessons'] = (int) $allocation['lessons'];
            $rows[$id]['quota'] = (int) $allocation['quota'];
        }
        foreach ($this->all('SELECT professor_id, MAX(professor_name) AS name, SUM(used_faces) AS used
            FROM ste_quota_jobs WHERE month = :month GROUP BY professor_id', ['month' => $month]) as $usage) {
            $id = (int) $usage['professor_id'];
            $rows[$id] ??= ['name' => $usage['name'], 'lessons' => 0, 'quota' => 0, 'eligible' => false];
            $rows[$id]['used'] = (int) $usage['used'];
        }
        if ($draftLimit !== null) {
            foreach ($rows as $id => &$row) {
                $row['lessons'] = $lessons[$id] ?? 0;
                $row['quota'] = $quotas[$id] ?? 0;
            }
            unset($row);
        }

        uasort($rows, static fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
        $totalLessons = array_sum(array_column($rows, 'lessons'));
        $distributed = array_sum(array_column($rows, 'quota'));
        $used = array_sum(array_column($rows, 'used'));
        $limit = $draftLimit ?? (int) ($period['copy_limit'] ?? 0);
        $participants = 0;
        $reservations = $this->reservations($month);
        foreach ($rows as $id => &$row) {
            $participants += (int) ($row['lessons'] > 0);
            $row['participation'] = $totalLessons > 0 ? 100 * ($row['lessons'] / $totalLessons) : 0;
            $row['balance'] = $row['quota'] - $row['used'];
            $row['available'] = max(0, max(0, $row['balance']) - ($reservations[$id] ?? 0));
            $row['percent'] = self::percent($row['used'], $row['quota']);
        }
        unset($row);

        return ['period' => $period, 'rows' => $rows, 'totals' => [
            'participants' => $participants, 'lessons' => $totalLessons, 'limit' => $limit,
            'distributed' => $distributed, 'used' => $used, 'balance' => $distributed - $used,
            'percent' => self::percent($used, $distributed), 'unassigned' => $limit - $distributed,
        ]];
    }

    private static function percent($used, $quota): ?float
    {
        return $quota > 0 ? 100 * ($used / $quota) : ($used > 0 ? null : 0.0);
    }

    private static function validateMonth(string $month, bool $currentOnly = false): void
    {
        if (!preg_match('/\A[0-9]{4}-(0[1-9]|1[0-2])\z/', $month) || ($currentOnly && $month !== date('Y-m'))) {
            throw new InvalidArgumentException('Selecione um período válido. Só o mês atual pode ser redistribuído.');
        }
    }

    private function assertAdministrator(int $actor): void
    {
        if (!$this->query("SELECT id FROM users WHERE id = :id AND role = 'admin'", ['id' => $actor])->fetchArray(SQLITE3_ASSOC)) {
            throw new DomainException('Acesso negado.');
        }
    }

    private function allocationValues(string $month): array
    {
        $values = [];
        foreach ($this->all('SELECT professor_id, lessons, quota FROM ste_quota_allocations WHERE month = :month', ['month' => $month]) as $row) {
            $values[(int) $row['professor_id']] = ['lessons' => (int) $row['lessons'], 'quota' => (int) $row['quota']];
        }
        return $values;
    }

    private function teachers(): array
    {
        $rows = $this->all("SELECT id, name FROM users WHERE role = 'user' ORDER BY id");
        return array_column($rows, 'name', 'id');
    }

    private function period(string $month): ?array
    {
        return $this->query('SELECT * FROM ste_quota_periods WHERE month = :month', ['month' => $month])->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    private function quotaJob(int $id): ?array
    {
        $accepted = self::cupsAcceptancePredicate();
        return $this->query("SELECT q.*, j.cups_job_id, j.printer, j.status AS print_status, {$accepted} AS acceptance_recorded
            FROM ste_quota_jobs q JOIN print_jobs j ON j.id = q.job_id WHERE q.job_id = :id",
            ['id' => $id])->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    private function setUsage(array $job, string $state, int $faces, ?int $actor, string $reason, bool $acceptanceDebit = false): void
    {
        $id = (int) $job['job_id'];
        if ($faces > 0) {
            $others = (int) $this->query('SELECT COALESCE(SUM(used_faces), 0) FROM ste_quota_jobs WHERE month = :month AND job_id <> :id',
                ['month' => $job['month'], 'id' => $id])->fetchArray(SQLITE3_NUM)[0];
            if ($faces > PHP_INT_MAX - $others) {
                if ($actor !== null) {
                    throw new InvalidArgumentException('O consumo total excede o intervalo aceito.');
                }
                $state = 'review';
                $faces = 0;
                $acceptanceDebit = false;
                $reason = 'Consumo total acima do intervalo aceito. Confira este trabalho.';
            }
        }
        $before = ['state' => $job['state'], 'faces' => (int) $job['used_faces'], 'acceptance_debit' => (int) $job['acceptance_debit']];
        $after = ['state' => $state, 'faces' => $faces, 'acceptance_debit' => (int) $acceptanceDebit];
        if ($before === $after) {
            return;
        }
        $checkAfter = $acceptanceDebit && $job['cups_job_id'] ? date('Y-m-d H:i:s') : null;
        $this->query('UPDATE ste_quota_jobs SET state = :state, used_faces = :faces, detail = :reason,
            acceptance_debit = :accepted, check_after = :check_after,
            revision = revision + 1 WHERE job_id = :id',
            ['id' => $id, 'state' => $state, 'faces' => $faces, 'reason' => $reason, 'accepted' => (int) $acceptanceDebit, 'check_after' => $checkAfter]);
        if ($job['month'] !== null) {
            $this->audit($job['month'], $id, $actor, 'accounting', $before, $after, $reason);
            if ($state !== 'pending') {
                $this->wakeDeferredJobs((int) $job['professor_id']);
            }
        }
    }

    private function audit(string $month, ?int $jobId, ?int $actor, string $action, array $before, array $after, ?string $reason = null): void
    {
        $this->query('INSERT INTO ste_quota_audit (month, job_id, actor_id, action, old_values, new_values, reason, created_at)
            VALUES (:month, :job, :actor, :action, :before, :after, :reason, :now)', [
                'month' => $month, 'job' => $jobId, 'actor' => $actor, 'action' => $action,
                'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR),
                'reason' => $reason, 'now' => date('Y-m-d H:i:s'),
            ]);
    }

    private function all(string $sql, array $bindings = []): array
    {
        $result = $this->query($sql, $bindings);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        $result->finalize();
        return $rows;
    }

    private function query(string $sql, array $bindings = []): SQLite3Result
    {
        $stmt = $this->db->prepare($sql);
        foreach ($bindings as $name => $value) {
            $stmt->bindValue(':' . $name, $value, is_int($value) ? SQLITE3_INTEGER : ($value === null ? SQLITE3_NULL : SQLITE3_TEXT));
        }
        return $stmt->execute();
    }

    public function transaction(callable $callback, bool $write = true)
    {
        $this->db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $result = $callback();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }
}
