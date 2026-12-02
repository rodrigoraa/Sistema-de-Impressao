<?php

require_once __DIR__ . '/PrinterHealthService.php';

class CupsService
{
    private $printerName;
    private $logPath;

    public function __construct($printerName = null)
    {
        $this->printerName = $printerName ?? ($_ENV['PRINTER_NAME'] ?? '');
        $this->logPath = $_ENV['LOG_PATH'] ?? (dirname(__DIR__, 2) . '/storage/logs/app.log');
    }

    public function printerName()
    {
        return $this->printerName;
    }

    public function diagnostics($attemptAutoEnable = false)
    {
        $status = [
            'printer' => $this->printerName,
            'cups_active' => null,
            'printer_exists' => false,
            'enabled' => null,
            'accepting' => null,
            'printer_state' => '',
            'printer_state_message' => '',
            'reason' => '',
            'last_error' => '',
            'pending_jobs' => 0,
            'completed_jobs' => 0,
            'canceled_jobs' => 0,
            'failed_jobs' => 0,
            'queue_verified' => false,
            'availability_unknown' => false,
            'physical_verified' => false,
            'physical_reachable' => null,
            'can_print' => false,
            'notice_type' => 'success',
            'notice' => '',
            'auto_enable_result' => null,
            'raw' => [],
        ];

        if ($this->printerName === '') {
            $status['reason'] = 'PRINTER_NAME nao configurada';
            $status['last_error'] = $status['reason'];
            $this->applyUserNotice($status);
            return $status;
        }

        if ($this->isWindows()) {
            $status['reason'] = 'Diagnostico CUPS indisponivel no Windows';
            $this->applyUserNotice($status);
            return $status;
        }

        $lpstat = $this->findExecutable(['/usr/bin/lpstat', '/bin/lpstat', 'lpstat']);
        if ($lpstat === null) {
            $status['cups_active'] = false;
            $status['reason'] = 'lpstat nao encontrado';
            $status['last_error'] = $status['reason'];
            $this->applyUserNotice($status);
            return $status;
        }

        $printer = escapeshellarg($this->printerName);
        $statusCommand = 'env LC_ALL=C ' . escapeshellarg($lpstat);
        $printerStatus = $this->run($statusCommand . ' -p ' . $printer . ' 2>&1');
        $statusTimedOut = $printerStatus['return_code'] === 124;
        if ($printerStatus['return_code'] !== 0 && ($statusTimedOut
            || $this->looksLikeCupsDown($printerStatus['stdout'] . "\n" . $printerStatus['stderr']))) {
            $status['cups_active'] = $statusTimedOut ? null : false;
            $status['printer_exists'] = $statusTimedOut ? null : false;
            $status['reason'] = $statusTimedOut ? 'tempo esgotado' : 'CUPS parado ou erro de comunicação';
            $status['raw']['printer'] = $printerStatus;
            $this->applyUserNotice($status);
            return $status;
        }
        $acceptStatus = $this->run($statusCommand . ' -a ' . $printer . ' 2>&1');
        $stateStatus = $this->run($statusCommand . ' -l -p ' . $printer . ' 2>&1');
        $pending = $this->run(escapeshellarg($lpstat) . ' -o ' . $printer . ' 2>&1');
        $completed = $this->run(escapeshellarg($lpstat) . ' -W completed -o ' . $printer . ' 2>&1');
        $ippStatus = $this->queryPrinterIppAttributes($lpstat);

        $status['raw'] = [
            'printer' => $printerStatus,
            'accepting' => $acceptStatus,
            'state' => $stateStatus,
            'pending' => $pending,
            'completed' => $completed,
        ];
        if ($ippStatus !== null) {
            $status['raw']['ipp'] = $ippStatus;
        }

        $status['cups_active'] = !($printerStatus['return_code'] !== 0 && $this->looksLikeCupsDown($printerStatus['stdout'] . "\n" . $printerStatus['stderr']));
        $printerText = trim($printerStatus['stdout'] . "\n" . $printerStatus['stderr']);
        $acceptText = trim($acceptStatus['stdout'] . "\n" . $acceptStatus['stderr']);
        $stateText = trim($stateStatus['stdout'] . "\n" . $stateStatus['stderr']);

        $printerKnownByAnyCommand = stripos($printerText . "\n" . $acceptText . "\n" . $stateText, 'unknown') === false
            && (
                preg_match('/printer\s+' . preg_quote($this->printerName, '/') . '\b/i', $printerText . "\n" . $stateText)
                || preg_match('/\b' . preg_quote($this->printerName, '/') . '\s+(accepting|not accepting)\b/i', $acceptText)
                || $stateStatus['return_code'] === 0
            );
        $status['printer_exists'] = $printerStatus['return_code'] === 0
            ? stripos($printerText, 'unknown') === false
            : $printerKnownByAnyCommand;
        if (preg_match('/\bis\s+disabled\b/i', $printerText)) {
            $status['enabled'] = false;
        } elseif (preg_match('/\bis\s+(?:idle|printing|enabled)\b|\bnow\s+printing\b/i', $printerText)) {
            $status['enabled'] = true;
        }

        if (preg_match('/\bnot accepting requests\b/i', $acceptText)) {
            $status['accepting'] = false;
        } elseif (preg_match('/\baccepting requests\b/i', $acceptText)) {
            $status['accepting'] = true;
        }

        if (preg_match('/printer-state\s*=\s*([^\s]+)/i', $stateText, $match)) {
            $status['printer_state'] = trim($match[1]);
        } elseif (preg_match('/^printer\s+' . preg_quote($this->printerName, '/') . '\s+now\s+printing\b/im', $printerText)) {
            $status['printer_state'] = 'printing';
        } elseif (preg_match('/printer\s+' . preg_quote($this->printerName, '/') . '\s+is\s+([^\n]+)/i', $printerText, $match)) {
            $status['printer_state'] = trim($match[1]);
        }

        if (preg_match('/printer-state-message\s*=\s*(.+)/i', $stateText, $match)) {
            $status['printer_state_message'] = trim($match[1], " \t\r\n\"");
        }

        $status['queue_verified'] = $printerStatus['return_code'] === 0
            && $acceptStatus['return_code'] === 0 && $stateStatus['return_code'] === 0
            && $status['enabled'] !== null && $status['accepting'] !== null;
        $status['pending_jobs'] = $this->countJobLines($pending['stdout']);
        $status['completed_jobs'] = $this->countJobLines($completed['stdout']);
        $status['canceled_jobs'] = $this->countMatchingJobLines($completed['stdout'], '/cancel|abort/i');
        $status['failed_jobs'] = $this->countMatchingJobLines($completed['stdout'], '/fail|error|stopped/i');

        $combined = trim($printerText . "\n" . $acceptText . "\n" . $stateText);
        $ippText = $this->ippAttributesText($ippStatus);
        $health = new PrinterHealthService();
        $physical = $health->interpret($ippStatus['attributes'] ?? null);
        $queueCondition = $health->interpretQueueReasons($combined);
        $status['physical_verified'] = $physical['verified'];
        $status['physical_detail'] = $physical['detail'] ?? '';
        $status['physical_can_print'] = $physical['can_print'];
        $status['physical_reason'] = $physical['reason'];
        $status['physical_reachable'] = $ippStatus['reachable'] ?? null;
        $status['reason'] = $this->classifyReason($combined, $ippText);
        $genericPhysicalFault = in_array($physical['reason'], ['impressora parada', 'falha no equipamento'], true);
        $queueBlocks = ($queueCondition['can_print'] ?? true) === false;
        $queueReportsTray = $status['reason'] === 'bandeja de papel aberta' && $genericPhysicalFault;
        if ($status['physical_reachable'] === false) {
            $status['reason'] = 'offline';
        } elseif (!$queueReportsTray && $queueBlocks && ($genericPhysicalFault || !$physical['verified'] || $physical['can_print'])) {
            $status['reason'] = $queueCondition['reason'];
        } elseif (!$queueReportsTray && (($physical['verified'] && !$physical['can_print']) || $status['reason'] === '')) {
            $status['reason'] = $physical['reason'];
        }
        $status['condition_blocks'] = ($queueBlocks && $status['reason'] === $queueCondition['reason'])
            || ($status['physical_verified'] && !$physical['can_print'] && $status['reason'] === $physical['reason']
                && PrinterHealthService::noticeFor($physical['reason']) !== null);
        if ($printerStatus['return_code'] !== 0 || $acceptStatus['return_code'] !== 0 || $stateStatus['return_code'] !== 0) {
            $status['last_error'] = $this->truncate($combined, 1000);
        } elseif ($status['reason'] !== '') {
            $status['last_error'] = $status['reason'];
        }

        if ($attemptAutoEnable && $this->shouldAttemptAutoEnable($status)) {
            $autoEnable = $this->enablePrinter('auto');
            $freshStatus = $this->diagnostics(false);
            $freshStatus['auto_enable_result'] = $autoEnable;
            if (!empty($autoEnable['success']) && $freshStatus['can_print'] === true) {
                $freshStatus['notice_type'] = 'success';
                $freshStatus['notice'] = 'Impressora reativada automaticamente. Já é possível enviar impressões.';
                $freshStatus['can_print'] = true;
            }
            return $freshStatus;
        }

        $this->applyUserNotice($status);
        return $status;
    }

    public function preflight($filePath)
    {
        $checks = [
            'ok' => true,
            'reason' => '',
            'diagnostics' => $this->diagnostics(true),
        ];

        if (!is_file($filePath)) {
            return $this->failedPreflight($checks, 'Arquivo não encontrado');
        }
        if (@filesize($filePath) < 1) {
            return $this->failedPreflight($checks, 'Arquivo vazio');
        }

        $diag = $checks['diagnostics'];
        if (($diag['can_print'] ?? false) !== true) {
            return $this->failedPreflight($checks, $diag['notice'] ?? 'Não foi possível confirmar que a impressora está disponível.');
        }

        return $checks;
    }

    public function enablePrinter($source = 'manual')
    {
        if ($this->printerName === '') {
            $result = ['success' => false, 'message' => 'PRINTER_NAME não configurada', 'commands' => [], 'source' => $source, 'created_at' => date('Y-m-d H:i:s')];
            $this->writeEnableAttempt($source, $result);
            return $result;
        }
        if ($this->isWindows()) {
            $result = ['success' => false, 'message' => 'Reativação automática disponível apenas em servidor Linux com CUPS', 'commands' => [], 'source' => $source, 'created_at' => date('Y-m-d H:i:s')];
            $this->writeEnableAttempt($source, $result);
            return $result;
        }

        $commands = [];
        foreach ([
            'cupsenable' => ['/usr/sbin/cupsenable', '/usr/bin/cupsenable', 'cupsenable'],
            'cupsaccept' => ['/usr/sbin/cupsaccept', '/usr/bin/cupsaccept', 'cupsaccept'],
        ] as $name => $candidates) {
            $commands[$name] = $this->runCupsAdminCommand($name, $candidates);
        }

        $after = $this->diagnostics();
        $commandFailures = array_filter($commands, fn($cmd) => (int) ($cmd['return_code'] ?? 1) !== 0);
        $success = empty($commandFailures) && ($after['enabled'] !== false) && ($after['accepting'] !== false);

        $result = [
            'success' => $success,
            'message' => $success
                ? 'Comando de reativação enviado. Confira se há papel antes de imprimir.'
                : $this->enablePrinterFailureMessage($commands, $after),
            'commands' => $commands,
            'diagnostics' => $after,
            'source' => in_array($source, ['auto', 'manual'], true) ? $source : 'manual',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        $this->writeEnableAttempt($source, $result);

        return $result;
    }

    public function lastEnableAttempt()
    {
        $path = $this->enableAttemptPath();
        if (!is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    public function runLp($filePath, $copies, $sides, $orientation, $quality, $numberUp, $extraOptions)
    {
        $lp = $this->findExecutable(['/usr/bin/lp', '/bin/lp', 'lp']);
        if ($lp === null) {
            return [
                'success' => false,
                'job_id' => null,
                'stdout' => '',
                'stderr' => 'Comando lp/CUPS nao encontrado no servidor',
                'return_code' => 127,
                'status_cups' => 'lp_not_found',
                'error_category' => 'cups_indisponivel',
                'error_message' => 'Comando lp/CUPS nao encontrado no servidor',
            ];
        }

        $args = [
            escapeshellarg($lp),
            '-d ' . escapeshellarg($this->printerName),
        ];
        $jobName = $extraOptions['ste_quota_job_name'] ?? '';
        if (is_string($jobName) && preg_match('/\Aste-quota-[a-f0-9]{32}\z/', $jobName)) {
            $args[] = '-t ' . escapeshellarg($jobName);
        }
        if ((int) $copies > 1) {
            $args[] = '-n ' . (int) $copies;
        }
        if (in_array($orientation, ['portrait', 'landscape'], true)) {
            $args[] = '-o orientation-requested=' . ($orientation === 'landscape' ? '4' : '3');
        }
        $args[] = '-o print-quality=' . (int) $quality;
        $args[] = '-o sides=' . escapeshellarg($this->cupsSides($sides));
        if ((int) $numberUp > 1) {
            $args[] = '-o number-up=' . (int) $numberUp;
            $args[] = '-o number-up-layout=lrtb';
        }
        foreach ($this->cupsExtraOptions($extraOptions) as $key => $val) {
            $args[] = '-o ' . escapeshellarg($key . '=' . $val);
        }
        $args[] = escapeshellarg($filePath);

        $result = $this->run(implode(' ', $args));
        $text = trim($result['stdout'] . "\n" . $result['stderr']);
        $jobId = $this->extractCupsJobId($text);
        $errorCategory = $this->classifyReason($text);

        return [
            'success' => $result['return_code'] === 0,
            'job_id' => $jobId,
            'stdout' => $this->truncate($result['stdout'], 4000),
            'stderr' => $this->truncate($result['stderr'], 4000),
            'return_code' => $result['return_code'],
            'status_cups' => $result['return_code'] === 0 ? 'accepted' : 'lp_failed',
            'error_category' => $errorCategory,
            'error_message' => $result['return_code'] === 0 ? '' : ($errorCategory ?: 'Falha no comando lp/lpr'),
        ];
    }

    public function waitForJob($jobId)
    {
        $lpstat = $this->findExecutable(['/usr/bin/lpstat', '/bin/lpstat', 'lpstat']);
        if ($lpstat === null || $jobId === null || $jobId === '') {
            return [
                'completed' => true,
                'status_cups' => 'accepted_unverified',
                'error_message' => '',
            ];
        }

        $waitSeconds = max(1, (int) ($_ENV['PRINT_JOB_WAIT_SECONDS'] ?? 120));
        $deadline = time() + $waitSeconds;
        $seen = false;
        $lastDiagnostics = null;

        while (time() <= $deadline) {
            $completed = $this->run(escapeshellarg($lpstat) . ' -W completed -o ' . escapeshellarg($jobId) . ' 2>&1');
            $completedText = $completed['stdout'] . "\n" . $completed['stderr'];
            if ($completed['return_code'] === 0 && preg_match('/(^|\s)' . preg_quote($jobId, '/') . '\s/', $completedText)) {
                $failed = preg_match('/cancel|abort|fail|error/i', $completedText) === 1;
                return [
                    'completed' => !$failed,
                    'status_cups' => $failed ? 'failed_or_canceled' : 'completed',
                    'error_message' => $failed ? $this->classifyReason($completedText) : '',
                    'diagnostics' => $lastDiagnostics,
                ];
            }

            $active = $this->run(escapeshellarg($lpstat) . ' -W not-completed -o ' . escapeshellarg($jobId) . ' 2>&1');
            $activeText = $active['stdout'] . "\n" . $active['stderr'];
            if ($active['return_code'] === 0 && preg_match('/(^|\s)' . preg_quote($jobId, '/') . '\s/', $activeText)) {
                $seen = true;
                $activeReason = $this->classifyReason($activeText);
                if ($this->isBlockingPrinterReason($activeReason)) {
                    $lastDiagnostics = $this->diagnostics(false);
                    return [
                        'completed' => false,
                        'status_cups' => 'printer_fault',
                        'error_message' => $activeReason,
                        'diagnostics' => $lastDiagnostics,
                    ];
                }

                $lastDiagnostics = $this->diagnostics(false);
                $diagReason = $lastDiagnostics['reason'] ?? '';
                if ($this->isBlockingPrinterReason($diagReason) || !empty($lastDiagnostics['condition_blocks'])) {
                    return [
                        'completed' => false,
                        'status_cups' => 'printer_fault',
                        'error_message' => $diagReason,
                        'diagnostics' => $lastDiagnostics,
                    ];
                }

                sleep(2);
                continue;
            }

            return $this->monitorPrinterAfterJobLeavesQueue($seen);
        }

        return [
            'completed' => false,
            'status_cups' => 'timeout',
            'error_message' => 'Tempo esgotado aguardando conclusão do trabalho no CUPS',
            'diagnostics' => $lastDiagnostics,
        ];
    }

    public function quotaJobEvidence(string $uri, string $cupsId, string $jobKey): ?array
    {
        if (!$this->canQueryIppUri($uri) || !preg_match('/\A' . preg_quote($this->printerName, '/') . '-([1-9][0-9]{0,9})\z/', $cupsId, $match)) {
            return null;
        }
        $ipptool = $this->findExecutable(['/usr/bin/ipptool', '/bin/ipptool', 'ipptool']);
        if ($ipptool === null || ($path = @tempnam(sys_get_temp_dir(), 'cups-ste-')) === false) {
            return null;
        }
        $number = $match[1];
        $request = <<<IPP
            {
              OPERATION Get-Job-Attributes
              GROUP operation-attributes-tag
              ATTR charset attributes-charset utf-8
              ATTR language attributes-natural-language en
              ATTR uri printer-uri \$uri
              ATTR integer job-id {$number}
              ATTR name requesting-user-name \$user
              ATTR keyword requested-attributes job-id,job-name,job-state,job-state-reasons,job-impressions-completed
              STATUS successful-ok
              EXPECT job-id OF-TYPE integer WITH-VALUE {$number}
            }
            IPP;
        try {
            if (@file_put_contents($path, $request . "\n") === false) {
                return null;
            }
            $result = $this->run(escapeshellarg($ipptool) . ' -tv -T 3 ' . escapeshellarg($uri) . ' ' . escapeshellarg($path), 4);
            return $result['return_code'] === 0 ? self::parseQuotaJobEvidence($result['stdout'], $jobKey) : null;
        } finally {
            @unlink($path);
        }
    }

    public static function parseQuotaJobEvidence(string $output, string $jobKey): ?array
    {
        $attribute = static function (string $name) use ($output): ?string {
            $pattern = '/^\h*' . preg_quote($name, '/') . '\h+\([^\r\n]+\)\h*=\h*([^\r\n]+)\r?$/m';
            return preg_match($pattern, $output, $match) ? trim($match[1]) : null;
        };
        $key = $attribute('job-name');
        $state = $attribute('job-state');
        $faces = $attribute('job-impressions-completed');
        if ($key === null || !hash_equals($jobKey, $key) || $state === null) {
            return null;
        }
        return [
            'key' => $key,
            'state' => $state,
            'reason' => $attribute('job-state-reasons') ?? '',
            'faces' => $faces !== null && preg_match('/\A[0-9]{1,10}\z/', $faces) ? (int) $faces : null,
        ];
    }

    public function activeQueue()
    {
        if ($this->printerName === '') {
            return [
                'success' => false,
                'jobs' => [],
                'stdout' => '',
                'stderr' => 'PRINTER_NAME nao configurada',
                'return_code' => 1,
                'error_message' => 'PRINTER_NAME não configurada',
            ];
        }
        if ($this->isWindows()) {
            return [
                'success' => false,
                'jobs' => [],
                'stdout' => '',
                'stderr' => 'Fila CUPS indisponivel no Windows',
                'return_code' => 1,
                'error_message' => 'Fila CUPS indisponível no Windows',
            ];
        }

        $lpstat = $this->findExecutable(['/usr/bin/lpstat', '/bin/lpstat', 'lpstat']);
        if ($lpstat === null) {
            return [
                'success' => false,
                'jobs' => [],
                'stdout' => '',
                'stderr' => 'lpstat nao encontrado',
                'return_code' => 127,
                'error_message' => 'lpstat não encontrado',
            ];
        }

        $result = $this->run(escapeshellarg($lpstat) . ' -W not-completed -l -o ' . escapeshellarg($this->printerName) . ' 2>&1');
        $text = trim($result['stdout'] . "\n" . $result['stderr']);
        $noEntries = stripos($text, 'no entries') !== false || stripos($text, 'sem entradas') !== false;
        $success = (int) $result['return_code'] === 0 || $noEntries;

        return [
            'success' => $success,
            'jobs' => $success ? $this->parseActiveQueueOutput($result['stdout']) : [],
            'stdout' => $this->truncate($result['stdout'], 4000),
            'stderr' => $this->truncate($result['stderr'], 4000),
            'return_code' => (int) $result['return_code'],
            'error_message' => $success ? '' : ($text !== '' ? $this->truncate($text, 500) : 'Falha ao consultar fila do CUPS'),
        ];
    }

    public function cancelJob($jobId)
    {
        $jobId = trim((string) $jobId);
        if ($jobId === '' || !preg_match('/^[A-Za-z0-9_.:@-]+-\d+$/', $jobId)) {
            return [
                'success' => false,
                'job_id' => $jobId !== '' ? $jobId : null,
                'stdout' => '',
                'stderr' => 'ID de trabalho CUPS inválido',
                'return_code' => 1,
                'status_cups' => 'cancel_failed',
                'error_category' => 'cancelamento invalido',
                'error_message' => 'ID de trabalho CUPS inválido',
            ];
        }
        if ($this->isWindows()) {
            return [
                'success' => false,
                'job_id' => $jobId,
                'stdout' => '',
                'stderr' => 'Cancelamento CUPS indisponivel no Windows',
                'return_code' => 1,
                'status_cups' => 'cancel_failed',
                'error_category' => 'cancelamento indisponivel',
                'error_message' => 'Cancelamento CUPS indisponível no Windows',
            ];
        }

        $cancel = $this->findExecutable(['/usr/bin/cancel', '/bin/cancel', 'cancel']);
        if ($cancel === null) {
            return [
                'success' => false,
                'job_id' => $jobId,
                'stdout' => '',
                'stderr' => 'cancel nao encontrado',
                'return_code' => 127,
                'status_cups' => 'cancel_failed',
                'error_category' => 'cancel nao encontrado',
                'error_message' => 'Comando cancel não encontrado no servidor',
            ];
        }

        $result = $this->run(escapeshellarg($cancel) . ' ' . escapeshellarg($jobId) . ' 2>&1');
        $usedSudo = false;
        if ((int) $result['return_code'] !== 0 && $this->looksLikePermissionDenied($result['stdout'] . "\n" . $result['stderr'])) {
            $sudo = $this->findExecutable(['/usr/bin/sudo', '/bin/sudo', 'sudo']);
            if ($sudo !== null) {
                $direct = $result;
                $result = $this->run(escapeshellarg($sudo) . ' -n ' . escapeshellarg($cancel) . ' ' . escapeshellarg($jobId) . ' 2>&1');
                $result['direct_return_code'] = $direct['return_code'];
                $result['direct_stdout'] = $direct['stdout'];
                $result['direct_stderr'] = $direct['stderr'];
                $usedSudo = true;
            }
        }

        $text = trim($result['stdout'] . "\n" . $result['stderr']);
        $success = (int) $result['return_code'] === 0;

        return [
            'success' => $success,
            'job_id' => $jobId,
            'stdout' => $this->truncate($result['stdout'], 4000),
            'stderr' => $this->truncate($result['stderr'], 4000),
            'return_code' => (int) $result['return_code'],
            'status_cups' => $success ? 'failed_or_canceled' : 'cancel_failed',
            'error_category' => $success ? 'job cancelado' : ($this->classifyReason($text) ?: 'falha ao cancelar'),
            'error_message' => $success ? 'Trabalho cancelado' : ($text !== '' ? $this->truncate($text, 500) : 'Falha ao cancelar trabalho no CUPS'),
            'used_sudo' => $usedSudo,
        ];
    }

    private function parseActiveQueueOutput($output)
    {
        $jobs = [];
        $current = null;
        foreach (preg_split('/\R/', (string) $output) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/^(\S+-\d+)\s+(\S+)\s+(\d+)\s+(.+)$/', $trimmed, $match)) {
                if ($current !== null) {
                    $jobs[] = $current;
                }
                $current = [
                    'job_id' => $match[1],
                    'owner' => $match[2],
                    'size' => (int) $match[3],
                    'submitted_at' => trim($match[4]),
                    'title' => '',
                    'state' => '',
                    'raw' => $trimmed,
                ];
                continue;
            }

            if ($current === null) {
                continue;
            }
            $current['raw'] .= "\n" . $trimmed;
            if (preg_match('/^(title|document-name)\s*:\s*(.+)$/i', $trimmed, $match)) {
                $current['title'] = trim($match[2], " \t\r\n\"");
            } elseif (preg_match('/^(rank|status)\s*:\s*(.+)$/i', $trimmed, $match)) {
                $current['state'] = trim($match[2], " \t\r\n\"");
            } elseif ($current['state'] === '' && preg_match('/\b(active|held|pending|processing|printing|stopped|paused|queued)\b/i', $trimmed, $match)) {
                $current['state'] = $match[1];
            }
        }

        if ($current !== null) {
            $jobs[] = $current;
        }

        return $jobs;
    }

    private function monitorPrinterAfterJobLeavesQueue($seen)
    {
        $monitorSeconds = max(0, (int) ($_ENV['PRINT_JOB_AFTER_QUEUE_MONITOR_SECONDS'] ?? 45));
        if ($monitorSeconds < 1) {
            return [
                'completed' => true,
                'status_cups' => $seen ? 'left_queue' : 'accepted_unverified',
                'error_message' => '',
            ];
        }

        $deadline = time() + $monitorSeconds;
        $idleSeenAt = null;
        $idleConfirmSeconds = max(2, (int) ($_ENV['PRINT_JOB_IDLE_CONFIRM_SECONDS'] ?? 6));
        $lastDiagnostics = null;

        while (time() <= $deadline) {
            $lastDiagnostics = $this->diagnostics(false);
            $reason = $lastDiagnostics['reason'] ?? '';
            if ($this->isBlockingPrinterReason($reason) || !empty($lastDiagnostics['condition_blocks'])) {
                return [
                    'completed' => false,
                    'status_cups' => 'printer_fault',
                    'error_message' => $reason,
                    'diagnostics' => $lastDiagnostics,
                ];
            }

            $state = strtolower((string) ($lastDiagnostics['printer_state'] ?? ''));
            $message = strtolower((string) ($lastDiagnostics['printer_state_message'] ?? ''));
            $isPrinting = str_contains($state, 'printing') || str_contains($message, 'printing') || str_contains($message, 'imprimindo');
            $pendingJobs = (int) ($lastDiagnostics['pending_jobs'] ?? 0);

            if (!$isPrinting && $pendingJobs < 1) {
                if ($idleSeenAt === null) {
                    $idleSeenAt = time();
                }
                if ((time() - $idleSeenAt) >= $idleConfirmSeconds) {
                    return [
                        'completed' => true,
                        'status_cups' => $seen ? 'left_queue' : 'accepted_unverified',
                        'error_message' => '',
                        'diagnostics' => $lastDiagnostics,
                    ];
                }
            } else {
                $idleSeenAt = null;
            }

            sleep(2);
        }

        return [
            'completed' => true,
            'status_cups' => $seen ? 'left_queue' : 'accepted_unverified',
            'error_message' => '',
            'diagnostics' => $lastDiagnostics,
        ];
    }

    private function isBlockingPrinterReason($reason)
    {
        return in_array((string) $reason, [
            'falta de papel',
            'atolamento de papel',
            'tampa aberta',
            'bandeja de papel aberta',
            'toner ou suprimento',
            'offline',
            'erro de comunicação',
            'estado não confirmado',
            'falha no equipamento',
            'impressora parada',
            'impressora não aceita impressões',
            'falha no filtro do CUPS',
            'impressora desativada',
        ], true);
    }

    public function classifyReason($text, $ippAttributesText = null)
    {
        $text = strtolower((string) $text);
        if (PrinterHealthService::hasPaperTrayFault($text)) {
            return 'bandeja de papel aberta';
        }
        $paperAvailableByIpp = $ippAttributesText !== null
            && $this->ippShowsPaperAvailable((string) $ippAttributesText);
        $map = [
            'CUPS parado ou erro de comunicação' => ['connection refused', 'bad file descriptor', 'scheduler is not running', 'failed to connect', 'cups server', 'not running'],
            'permissão negada' => ['permission denied', 'forbidden', 'not authorized', 'unauthorized'],
            'falha no filtro do CUPS' => ['filter failed', 'filter error', 'unsupported document-format'],
            'trabalho cancelado' => ['canceled', 'cancelled', 'aborted'],
            'falta de papel' => ['media-empty', 'paper-empty', 'media-needed', 'out of paper', 'no paper', 'paper out', 'falta de papel', 'sem papel'],
            'atolamento de papel' => ['paper-jam', 'jammed', 'paper jam', 'atolamento', 'papel atolado'],
            'tampa aberta' => ['door-open', 'cover-open', 'tampa aberta', 'porta aberta'],
            'impressora desativada' => ['disabled', 'paused', 'stopped'],
            'impressora não aceita impressões' => ['not accepting', 'rejecting'],
            'toner ou suprimento' => ['toner-empty', 'marker-supply-empty', 'marker-waste-full', 'ink-empty', 'sem toner'],
            'suprimento baixo' => ['toner-low', 'marker-supply-low', 'ink-low', 'toner low', 'toner baixo'],
            'offline' => ['offline', 'not connected', 'unreachable', 'desconectada', 'fora da rede'],
            'formato não suportado' => ['unsupported format', 'unsupported document', 'unsupported document-format'],
            'arquivo inválido' => ['empty file', 'no file', 'cannot open file', 'not a pdf'],
            'tempo esgotado' => ['timeout', 'timed out'],
            'erro de comunicação' => ['backend failed', 'communication', 'network host', 'broken pipe'],
        ];

        foreach ($map as $label => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($text, $needle)) {
                    if ($label === 'falta de papel' && $paperAvailableByIpp) {
                        continue 2;
                    }
                    return $label;
                }
            }
        }

        return '';
    }

    private function queryPrinterIppAttributes($lpstat)
    {
        $device = $this->queryPrinterDeviceUri($lpstat);
        if ($device === null || ($device['uri'] ?? '') === '') {
            return $device;
        }

        $probe = (new PrinterHealthService())->probe($device['uri']);
        $device['reachable'] = $probe['reachable'];
        if ($probe['reachable'] === false) return $device;
        $uri = trim((string) ($_ENV['PRINTER_STATUS_URI'] ?? '')) ?: $probe['status_uri'];
        if (!$this->canQueryIppUri($uri)) {
            $device['attributes'] = [
                'stdout' => '',
                'stderr' => 'URI da impressora nao usa IPP/HTTP',
                'return_code' => 1,
            ];
            return $device;
        }

        $ipptool = $this->findExecutable(['/usr/bin/ipptool', '/bin/ipptool', 'ipptool']);
        if ($ipptool === null) {
            $device['attributes'] = [
                'stdout' => '',
                'stderr' => 'ipptool nao encontrado',
                'return_code' => 127,
            ];
            return $device;
        }

        $testFile = $this->ippToolGetPrinterAttributesTest();
        if ($testFile === null) {
            $device['attributes'] = [
                'stdout' => '',
                'stderr' => 'arquivo de teste do ipptool nao encontrado',
                'return_code' => 127,
            ];
            return $device;
        }

        $timeout = max(1, min(30, (int) ($_ENV['IPP_DIAGNOSTIC_TIMEOUT_SECONDS'] ?? 5)));
        $attributes = $this->run(
            escapeshellarg($ipptool) . ' -tv -T ' . $timeout . ' '
            . escapeshellarg($uri) . ' '
            . escapeshellarg($testFile['path'])
            . ' 2>&1'
        );
        if (!empty($testFile['temporary'])) {
            @unlink($testFile['path']);
        }

        $device['attributes'] = $attributes;
        return $device;
    }

    private function queryPrinterDeviceUri($lpstat)
    {
        $device = $this->run(escapeshellarg($lpstat) . ' -v ' . escapeshellarg($this->printerName) . ' 2>&1');
        $text = trim($device['stdout'] . "\n" . $device['stderr']);
        $uri = '';

        if ((int) ($device['return_code'] ?? 1) === 0) {
            if (preg_match('/\bdevice\s+for\s+[^:]+:\s*(\S+)/i', $text, $match)) {
                $uri = trim($match[1]);
            } elseif (preg_match('/\b(ipp|ipps|http|https):\/\/\S+/i', $text, $match)) {
                $uri = trim($match[0]);
            }
        }

        return [
            'uri' => $uri,
            'device' => $device,
        ];
    }

    private function canQueryIppUri($uri)
    {
        $scheme = parse_url((string) $uri, PHP_URL_SCHEME);
        return in_array(strtolower((string) $scheme), ['ipp', 'ipps', 'http', 'https'], true);
    }

    private function ippToolGetPrinterAttributesTest()
    {
        $path = @tempnam(sys_get_temp_dir(), 'cups-ipp-');
        if ($path === false) {
            return null;
        }

        $content = implode("\n", [
            '{',
            '  NAME "Get-Printer-Attributes"',
            '  OPERATION Get-Printer-Attributes',
            '  GROUP operation',
            '  ATTR charset attributes-charset utf-8',
            '  ATTR naturalLanguage attributes-natural-language en',
            '  ATTR uri printer-uri $uri',
            '  ATTR keyword requested-attributes printer-state,printer-state-reasons,printer-state-message,printer-is-accepting-jobs,media-ready,printer-input-tray,printer-alert,printer-alert-description',
            '}',
            '',
        ]);

        if (@file_put_contents($path, $content) === false) {
            @unlink($path);
            return null;
        }

        return ['path' => $path, 'temporary' => true];
    }

    private function ippAttributesText($ippStatus)
    {
        if (!is_array($ippStatus) || !isset($ippStatus['attributes']) || !is_array($ippStatus['attributes'])) {
            return null;
        }

        return trim(($ippStatus['attributes']['stdout'] ?? '') . "\n" . ($ippStatus['attributes']['stderr'] ?? ''));
    }

    private function ippShowsPaperAvailable($text)
    {
        $text = (string) $text;
        if ($text === '') {
            return false;
        }

        if (preg_match('/\bmedia-ready\b\s*(?:\([^)]+\))?\s*[:=]\s*([^\r\n]+)/i', $text, $match)
            && $this->ippAttributeHasUsefulValue($match[1])) {
            return true;
        }

        if (preg_match('/\bmedia-col-ready\b\s*(?:\([^)]+\))?\s*[:=]\s*([^\r\n{]+)/i', $text, $match)
            && $this->ippAttributeHasUsefulValue($match[1])) {
            return true;
        }

        if (preg_match('/\bmedia-col-ready\b[\s\S]{0,800}\bmedia-source\b\s*(?:\([^)]+\))?\s*[:=]\s*([^\r\n;]+)/i', $text, $match)
            && $this->ippAttributeHasUsefulValue($match[1])) {
            return true;
        }

        if (preg_match('/\bprinter-input-tray\b[\s\S]{0,800}\blevel\s*=\s*([1-9]\d*)\b/i', $text)) {
            return true;
        }

        return false;
    }

    private function ippAttributeHasUsefulValue($value)
    {
        $value = strtolower(trim((string) $value, " \t\r\n\"'"));
        if ($value === '') {
            return false;
        }

        return !in_array($value, ['none', 'unknown', 'no-value', 'not-settable', 'unsupported'], true);
    }

    private function applyUserNotice(&$status)
    {
        $reason = $status['reason'] ?? '';
        $enabled = $status['enabled'] ?? null;
        $accepting = $status['accepting'] ?? null;

        $status['can_print'] = true;
        $status['notice_type'] = 'success';
        $status['notice'] = 'Impressora pronta para receber impressões.';

        if ($reason === 'PRINTER_NAME nao configurada') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'A impressora do sistema ainda não foi configurada. Avise a equipe de TI.';
            return;
        }
        if ($reason === 'Diagnostico CUPS indisponivel no Windows') {
            $status['can_print'] = false;
            $status['notice_type'] = 'warning';
            $status['notice'] = 'O diagnóstico detalhado da impressora não está disponível neste servidor.';
            return;
        }
        if (($status['cups_active'] ?? null) === false) {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'O serviço de impressão do servidor está parado ou inacessível. Avise a equipe de TI.';
            return;
        }
        if ($reason === 'falta de papel') {
            $status['can_print'] = false;
            $status['notice_type'] = $enabled === false ? 'warning' : 'danger';
            $status['notice'] = $enabled === false
                ? 'A impressora está desativada porque ficou sem papel. Coloque papel e avise a equipe de TI para reativar.'
                : 'A impressora está sem papel. Coloque papel ou avise a equipe de TI.';
            return;
        }
        if ($reason === 'atolamento de papel') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'Há papel atolado na impressora. Não envie novas impressões; avise a equipe de TI.';
            return;
        }
        if ($reason === 'toner ou suprimento') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'A impressora está com problema de toner ou suprimento. Avise a equipe de TI.';
            return;
        }
        if ($reason === 'offline') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'Impressora desligada ou sem conexão. Ligue a impressora ou avise a equipe de TI.';
            return;
        }
        if ($reason === 'bandeja de papel aberta') {
            $status['can_print'] = false;
            $status['notice_type'] = 'warning';
            $status['notice'] = 'A bandeja de papel está aberta ou desencaixada. Feche e encaixe a bandeja até o fim. O envio será liberado quando a impressora estiver pronta.';
            return;
        }
        if ($reason === 'tampa aberta') {
            $status['can_print'] = false;
            $status['notice_type'] = 'warning';
            $status['notice'] = 'A tampa ou porta da impressora está aberta. Feche corretamente ou avise a equipe de TI.';
            return;
        }
        if ($reason === 'falha no filtro do CUPS') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'O servidor não conseguiu processar o arquivo para impressão. Avise a equipe de TI.';
            return;
        }
        if ($reason === 'erro de comunicação') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'O servidor perdeu comunicação com a impressora. Avise a equipe de TI.';
            return;
        }
        if (($status['printer_exists'] ?? true) === false) {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = 'A impressora configurada não foi encontrada pelo servidor. Avise a equipe de TI.';
            return;
        }
        $conditionNotice = PrinterHealthService::noticeFor($reason);
        if ($conditionNotice !== null && !empty($status['condition_blocks'])) {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $status['notice'] = $conditionNotice;
            return;
        }
        if ($reason === 'impressora parada' || $reason === 'falha no equipamento') {
            $status['can_print'] = false;
            $status['notice_type'] = 'danger';
            $detail = $status['physical_detail'] ?? '';
            $status['notice'] = $detail !== ''
                ? 'O equipamento bloqueou a impressão e informou “' . $detail . '”. Confira o painel da impressora ou avise a equipe de TI.'
                : 'A impressora informou uma falha sem detalhar a causa. Confira a mensagem no painel da impressora ou avise a equipe de TI.';
            return;
        }
        if ($enabled === false) {
            $status['can_print'] = false;
            $status['notice_type'] = 'warning';
            $status['notice'] = 'A impressora está desativada no servidor. Avise a equipe de TI para reativar.';
            return;
        }
        if ($accepting === false || $reason === 'impressora não aceita impressões') {
            $status['can_print'] = false;
            $status['notice_type'] = 'warning';
            $status['notice'] = 'A impressora não está aceitando novas impressões no servidor. Avise a equipe de TI.';
            return;
        }
        if (($status['queue_verified'] ?? false) !== true) {
            $status['can_print'] = false;
            $status['availability_unknown'] = true;
            $status['notice_type'] = 'info';
            $status['notice'] = match ($reason) {
                'permissão negada' => 'O serviço de impressão negou acesso à fila. Avise a equipe de TI para verificar as permissões.',
                'tempo esgotado' => 'A consulta à fila de impressão demorou demais. Aguarde uma nova consulta ou avise a equipe de TI.',
                default => 'A fila ainda não confirmou a disponibilidade para novos envios. Aguarde a próxima consulta ou avise a equipe de TI se o aviso continuar.',
            };
            return;
        }
        if (($status['physical_verified'] ?? false) !== true) {
            $status['can_print'] = false;
            $status['availability_unknown'] = true;
            $status['notice_type'] = 'info';
            $status['notice'] = 'A fila do servidor respondeu, mas o equipamento não forneceu um estado válido. Confira o painel da impressora ou avise a equipe de TI.';
            return;
        }
        if ($conditionNotice !== null) {
            $status['notice_type'] = 'warning';
            $status['notice'] = $conditionNotice . ' Ainda é possível imprimir.';
            return;
        }
        if ($reason === 'aviso do equipamento') {
            $status['notice_type'] = 'warning';
            $detail = $status['physical_detail'] ?? '';
            $status['notice'] = $detail !== ''
                ? 'A impressora informou “' . $detail . '”. Ainda é possível imprimir.'
                : 'A impressora emitiu um aviso. Confira o painel se o aviso persistir. Ainda é possível imprimir.';
            return;
        }
        if ($reason === 'suprimento baixo') {
            $status['notice_type'] = 'warning';
            $status['notice'] = 'Toner ou tinta em nível baixo. Ainda é possível imprimir; avise a equipe de TI.';
            return;
        }
        if ($reason !== '') {
            $status['notice_type'] = 'warning';
            $status['notice'] = 'Atenção na impressora: ' . $reason . '. Informe a equipe de TI.';
        }
    }

    private function enablePrinterFailureMessage($commands, $diagnostics)
    {
        $text = strtolower(json_encode($commands, JSON_UNESCAPED_UNICODE) ?: '');
        if (str_contains($text, 'a password is required') || str_contains($text, 'sudo: a password')) {
            return 'O servidor tentou reativar com sudo, mas o sudoers ainda não permite executar sem senha.';
        }
        if (str_contains($text, 'client-error-forbidden') || str_contains($text, 'forbidden') || str_contains($text, 'permission denied')) {
            return 'O servidor recebeu o comando, mas o CUPS negou permissão para reativar a impressora.';
        }
        if (str_contains($text, 'nao encontrado') || str_contains($text, 'not found')) {
            return 'O servidor recebeu o comando, mas não encontrou cupsenable/cupsaccept.';
        }
        if (($diagnostics['reason'] ?? '') === 'falta de papel') {
            return 'O servidor recebeu o comando, mas a impressora continua sem papel.';
        }

        return 'O servidor recebeu o comando, mas a impressora ainda não ficou pronta. Veja o retorno do CUPS abaixo.';
    }

    private function writeEnableAttempt($source, $result)
    {
        $payload = [
            'source' => in_array($source, ['auto', 'manual'], true) ? $source : 'manual',
            'printer' => $this->printerName,
            'created_at' => $result['created_at'] ?? date('Y-m-d H:i:s'),
            'success' => !empty($result['success']),
            'message' => $result['message'] ?? '',
            'commands' => $result['commands'] ?? [],
            'diagnostics' => $result['diagnostics'] ?? [],
        ];

        $path = $this->enableAttemptPath();
        $dir = dirname($path);
        if ($dir && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function enableAttemptPath()
    {
        $dir = dirname($this->logPath);
        if ($dir === '' || !is_dir($dir)) {
            $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        }

        return rtrim($dir, "\\/") . DIRECTORY_SEPARATOR . 'cups-enable-last-' . substr(sha1($this->printerName ?: 'printer'), 0, 12) . '.json';
    }

    private function shouldAttemptAutoEnable($status)
    {
        $autoEnable = strtolower(trim((string) ($_ENV['CUPS_AUTO_ENABLE'] ?? '1')));
        if (in_array($autoEnable, ['0', 'false', 'off', 'no'], true)) {
            return false;
        }
        if ($this->printerName === '' || $this->isWindows()) {
            return false;
        }
        if (($status['cups_active'] ?? null) === false || ($status['printer_exists'] ?? false) === false) {
            return false;
        }
        if (($status['enabled'] ?? null) !== false && ($status['accepting'] ?? null) !== false) {
            return false;
        }

        if (($status['physical_verified'] ?? false) !== true || ($status['queue_verified'] ?? false) !== true
            || ($status['physical_reachable'] ?? null) === false
            || !empty($status['condition_blocks'])
            || (($status['physical_can_print'] ?? true) === false
                && ($status['physical_reason'] ?? '') !== 'impressora não aceita impressões')
            || in_array($status['reason'] ?? '', ['falta de papel','atolamento de papel','toner ou suprimento','tampa aberta','bandeja de papel aberta','offline','falha no equipamento','impressora parada'], true)) return false;
        return $this->autoEnableThrottleAllows();
    }

    private function autoEnableThrottleAllows()
    {
        $seconds = max(10, (int) ($_ENV['CUPS_AUTO_ENABLE_INTERVAL_SECONDS'] ?? 60));
        $dir = dirname($this->logPath);
        if ($dir === '' || !is_dir($dir)) {
            $dir = sys_get_temp_dir();
        }
        $stamp = rtrim($dir, "\\/") . DIRECTORY_SEPARATOR . 'cups-auto-enable-' . substr(sha1($this->printerName), 0, 12) . '.stamp';
        $last = is_file($stamp) ? (int) @filemtime($stamp) : 0;
        if ($last > 0 && (time() - $last) < $seconds) {
            return false;
        }

        @touch($stamp);
        return true;
    }

    private function runCupsAdminCommand($name, $candidates)
    {
        $bin = $this->findExecutable($candidates);
        if ($bin === null) {
            return ['return_code' => 127, 'stdout' => '', 'stderr' => $name . ' nao encontrado', 'used_sudo' => false];
        }

        $direct = $this->run(escapeshellarg($bin) . ' ' . escapeshellarg($this->printerName) . ' 2>&1');
        $direct['used_sudo'] = false;
        if ((int) $direct['return_code'] === 0 || !$this->looksLikePermissionDenied($direct['stdout'] . "\n" . $direct['stderr'])) {
            return $direct;
        }

        $sudo = $this->findExecutable(['/usr/bin/sudo', '/bin/sudo', 'sudo']);
        if ($sudo === null) {
            $direct['stderr'] = trim($direct['stderr'] . "\nsudo nao encontrado para tentar reativacao com privilegio");
            return $direct;
        }

        $withSudo = $this->run(escapeshellarg($sudo) . ' -n ' . escapeshellarg($bin) . ' ' . escapeshellarg($this->printerName) . ' 2>&1');
        $withSudo['used_sudo'] = true;
        $withSudo['direct_return_code'] = $direct['return_code'];
        $withSudo['direct_stdout'] = $direct['stdout'];
        $withSudo['direct_stderr'] = $direct['stderr'];

        return $withSudo;
    }

    private function looksLikePermissionDenied($text)
    {
        $text = strtolower((string) $text);
        return str_contains($text, 'client-error-forbidden')
            || str_contains($text, 'forbidden')
            || str_contains($text, 'permission denied')
            || str_contains($text, 'not authorized')
            || str_contains($text, 'unauthorized');
    }

    public function run($command, $timeoutSeconds = 10)
    {
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($this->isWindows() ? $command : 'exec ' . $command, $descriptor, $pipes);
        if (!is_resource($process)) {
            return ['stdout' => '', 'stderr' => 'Falha ao iniciar comando', 'return_code' => 127];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = $stderr = '';
        $deadline = microtime(true) + max(1, min(30, (int) $timeoutSeconds));
        $timedOut = false;
        do {
            $state = proc_get_status($process);
            $stdout = substr($stdout . stream_get_contents($pipes[1]), 0, 1048576);
            $stderr = substr($stderr . stream_get_contents($pipes[2]), 0, 1048576);
            if (!$state['running']) break;
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
            usleep(50000);
        } while (true);
        $stdout = substr($stdout . stream_get_contents($pipes[1]), 0, 1048576);
        $stderr = substr($stderr . stream_get_contents($pipes[2]), 0, 1048576);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closedCode = proc_close($process);
        $code = $timedOut ? 124 : ($state['exitcode'] >= 0 ? $state['exitcode'] : $closedCode);
        if ($timedOut) $stderr .= '\nConsulta da impressora expirou (timeout).';

        $this->log(
            'CUPS CMD: ' . $this->truncate($command, 2000)
            . ' | code=' . $code
            . ' | stdout=' . $this->truncate(trim($stdout), 4000)
            . ' | stderr=' . $this->truncate(trim($stderr), 4000)
        );

        return [
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
            'return_code' => (int) $code,
        ];
    }

    private function failedPreflight($checks, $reason)
    {
        $checks['ok'] = false;
        $checks['reason'] = $reason;
        return $checks;
    }

    private function countJobLines($text)
    {
        $count = 0;
        foreach (preg_split('/\R/', trim((string) $text)) as $line) {
            if (preg_match('/^\S+-\d+\s+/', $line)) {
                $count++;
            }
        }

        return $count;
    }

    private function countMatchingJobLines($text, $pattern)
    {
        $count = 0;
        foreach (preg_split('/\R/', trim((string) $text)) as $line) {
            if (preg_match('/^\S+-\d+\s+/', $line) && preg_match($pattern, $line)) {
                $count++;
            }
        }

        return $count;
    }

    private function extractCupsJobId($output)
    {
        if (!preg_match('/\b([A-Za-z0-9_.:@-]+-\d+)\b/', (string) $output, $match)) {
            return null;
        }

        return $match[1];
    }

    private function cupsSides($sides)
    {
        if ($sides === 'two-sided-short-edge') {
            return 'two-sided-short-edge';
        }
        if ($sides === 'two-sided-long-edge') {
            return 'two-sided-long-edge';
        }
        return 'one-sided';
    }

    private function cupsExtraOptions($extraOptions)
    {
        $allowed = [
            'media', 'paper', 'fit-to-page', 'scaling', 'page-ranges', 'page-set',
            'page-top', 'page-right', 'page-bottom', 'page-left',
        ];

        $safe = [];
        foreach ((array) $extraOptions as $key => $value) {
            $key = (string) $key;
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $value = (string) $value;
            if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                continue;
            }
            $safe[$key === 'paper' ? 'media' : $key] = $value;
        }

        return $safe;
    }

    private function looksLikeCupsDown($text)
    {
        $text = strtolower((string) $text);
        return str_contains($text, 'scheduler is not running')
            || str_contains($text, 'failed to connect')
            || str_contains($text, 'connection refused');
    }

    private function findExecutable($candidates)
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }
            if (is_file($candidate)) {
                return $candidate;
            }
            if (strpos($candidate, DIRECTORY_SEPARATOR) !== false || preg_match('/^[A-Z]:\\\\/i', $candidate)) {
                continue;
            }
            $command = $this->isWindows() ? 'where ' : 'command -v ';
            $stderr = $this->isWindows() ? ' 2>NUL' : ' 2>/dev/null';
            exec($command . escapeshellarg($candidate) . $stderr, $output, $status);
            if ($status === 0 && !empty($output[0]) && is_file($output[0])) {
                return $output[0];
            }
        }

        return null;
    }

    private function truncate($value, $limit)
    {
        $value = (string) $value;
        return strlen($value) > $limit ? substr($value, 0, $limit) : $value;
    }

    private function isWindows()
    {
        return strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    }

    private function log($msg)
    {
        $path = $this->logPath;
        if (is_dir($path)) {
            $path = rtrim($path, "\\/") . DIRECTORY_SEPARATOR . 'app.log';
        }
        $dir = dirname($path);
        if ($dir && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($path, date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL, FILE_APPEND);
    }
}
