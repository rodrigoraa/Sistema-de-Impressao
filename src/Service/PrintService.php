<?php

require_once __DIR__ . '/CupsService.php';

class PrintService
{
    private $printerName;
    private $isWindows;
    private $lastPrintCompleted = null;
    private $lastPrintResult = [];

    private $onCupsJobId;
    private $beforeSend;

    public function __construct($printerName = null, ?Closure $onCupsJobId = null, ?Closure $beforeCupsSend = null)
    {
        $this->printerName = $printerName ?? ($_ENV['PRINTER_NAME'] ?? '');
        $this->onCupsJobId = $onCupsJobId;
        $this->beforeSend = $beforeCupsSend;
        $this->isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    }

    /**
     * Prepara o arquivo, converte quando necessario, e envia para impressao.
     *
     * @return string Caminho do arquivo efetivamente enviado para a impressora.
     */
    public function print($filePath, $copies, $sides, $orientation, $quality, $numberUp, $extraOptions = [])
    {
        if (empty($this->printerName)) {
            throw new RuntimeException('PRINTER_NAME nao esta configurada');
        }

        $preparedFile = $this->prepareFile(
            $filePath,
            $orientation,
            $extraOptions['media'] ?? $extraOptions['paper'] ?? 'A4',
            $extraOptions
        );
        $sourceExt = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $this->printPrepared($preparedFile, $sourceExt, $copies, $sides, $orientation, $quality, $numberUp, $extraOptions);

        return $preparedFile;
    }

    public function printPrepared($preparedFile, $sourceExt, $copies, $sides, $orientation, $quality, $numberUp, $extraOptions = [])
    {
        if (empty($this->printerName)) {
            throw new RuntimeException('PRINTER_NAME nao esta configurada');
        }

        if (!is_file($preparedFile)) {
            throw new RuntimeException('Arquivo preparado nao encontrado para impressao');
        }

        $this->lastPrintCompleted = null;
        $this->lastPrintResult = [];
        $preparedExt = strtolower(pathinfo($preparedFile, PATHINFO_EXTENSION));
        $this->log('Arquivo preparado para impressao: ext_origem=' . $sourceExt . ' preparado=' . $preparedFile . ' ext_preparado=' . $preparedExt . ' tamanho=' . (@filesize($preparedFile) ?: 0));
        if (in_array($sourceExt, ['doc', 'docx', 'jpg', 'jpeg', 'png', 'webp', 'txt'], true)) {
            $debugCopy = $this->copyDebugFile($preparedFile, $sourceExt . '-preparado');
            if ($debugCopy !== null) {
                $this->log(strtoupper($sourceExt) . ' diagnostico: copia do arquivo preparado=' . $debugCopy);
            }
        }

        if ($this->isWindows) {
            $this->lastPrintCompleted = $this->printWindows($preparedFile, $copies, $sides, $orientation, $numberUp, $extraOptions);
        } else {
            $this->lastPrintCompleted = $this->printCups($preparedFile, $copies, $sides, $orientation, $quality, $numberUp, $extraOptions, $sourceExt);
        }

        return $this->lastPrintCompleted;
    }

    public function lastPrintCompleted()
    {
        return $this->lastPrintCompleted;
    }

    public function lastPrintResult()
    {
        return $this->lastPrintResult;
    }

    public function prepareFile($filePath, $orientation = 'portrait', $paper = 'A4', $extraOptions = [])
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Arquivo nao encontrado para impressao');
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            return $filePath;
        }

        if (in_array($ext, ['doc', 'docx'], true)) {
            return $this->convertOfficeToPdf($filePath, $extraOptions);
        }

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return $this->convertImageToPdf($filePath, $orientation, $paper);
        }

        if ($ext === 'txt') {
            return $this->convertTextToPdf($filePath, $orientation, $paper);
        }

        throw new RuntimeException('Tipo de arquivo nao suportado para impressao');
    }

    public function detectImageOrientation($filePath)
    {
        $info = @getimagesize($filePath);
        if ($info === false) {
            return null;
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if ($width < 1 || $height < 1) {
            return null;
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg'], true) && function_exists('exif_read_data')) {
            $exif = @exif_read_data($filePath);
            $exifOrientation = (int) ($exif['Orientation'] ?? 1);
            if (in_array($exifOrientation, [5, 6, 7, 8], true)) {
                [$width, $height] = [$height, $width];
            }
        }

        return $width > $height ? 'landscape' : 'portrait';
    }

    public function detectPdfOrientation($pdfFile)
    {
        if (!is_file($pdfFile) || strtolower(pathinfo($pdfFile, PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }

        $pdfinfo = $this->findExecutable([$_ENV['PDFINFO_PATH'] ?? null, 'pdfinfo', '/usr/bin/pdfinfo']);
        if ($pdfinfo !== null) {
            exec(escapeshellarg($pdfinfo) . ' -f 1 -l 1 ' . escapeshellarg($pdfFile) . ' 2>&1', $output, $status);
            if ($status === 0) {
                $text = implode("\n", $output);
                if (preg_match('/Page\s+1\s+size:\s*([0-9.]+)\s+x\s+([0-9.]+)/i', $text, $size)
                    || preg_match('/Page\s+size:\s*([0-9.]+)\s+x\s+([0-9.]+)/i', $text, $size)) {
                    return ((float) $size[1]) > ((float) $size[2]) ? 'landscape' : 'portrait';
                }
            }
        }

        $content = @file_get_contents($pdfFile, false, null, 0, 1048576);
        if ($content === false || $content === '') {
            return null;
        }

        if (!preg_match('/\/MediaBox\s*\[\s*(-?[0-9.]+)\s+(-?[0-9.]+)\s+(-?[0-9.]+)\s+(-?[0-9.]+)\s*\]/s', $content, $box)) {
            return null;
        }

        $width = abs((float) $box[3] - (float) $box[1]);
        $height = abs((float) $box[4] - (float) $box[2]);
        if ($width <= 0 || $height <= 0) {
            return null;
        }

        if (preg_match('/\/Rotate\s+(-?\d+)/', $content, $rotate)) {
            $degrees = ((int) $rotate[1]) % 360;
            if ($degrees < 0) {
                $degrees += 360;
            }
            if (in_array($degrees, [90, 270], true)) {
                [$width, $height] = [$height, $width];
            }
        }

        return $width > $height ? 'landscape' : 'portrait';
    }

    public function selectPdfPages($pdfFile, $totalPages, $extraOptions = [])
    {
        if (!is_file($pdfFile) || strtolower(pathinfo($pdfFile, PATHINFO_EXTENSION)) !== 'pdf') {
            return null;
        }

        $pages = $this->selectedPdfPages($totalPages, $extraOptions);
        if (empty($pages) || count($pages) >= max(1, (int) $totalPages)) {
            return null;
        }

        $ranges = $this->compactPageRanges($pages);
        $target = tempnam(sys_get_temp_dir(), 'print_pages_') . '.pdf';

        $qpdf = $this->findExecutable([$_ENV['QPDF_PATH'] ?? null, '/usr/bin/qpdf', 'qpdf']);
        if ($qpdf !== null) {
            $cmd = escapeshellarg($qpdf)
                . ' --empty --pages ' . escapeshellarg($pdfFile) . ' ' . escapeshellarg($ranges)
                . ' -- ' . escapeshellarg($target) . ' 2>&1';
            exec($cmd, $output, $status);
            if ($status === 0 && is_file($target) && $this->countPdfPages($target) === count($pages)) {
                $this->log('PDF selecionado via qpdf: paginas=' . $ranges . ' destino=' . $target);
                return $target;
            }
            $this->log('qpdf falhou ao selecionar paginas: status=' . $status . ' | ' . implode(' | ', $output));
            @unlink($target);
            $target = tempnam(sys_get_temp_dir(), 'print_pages_') . '.pdf';
        }

        $gs = $this->findExecutable([$_ENV['GHOSTSCRIPT_PATH'] ?? null, '/usr/bin/gs', 'gs']);
        if ($gs !== null) {
            $cmd = escapeshellarg($gs)
                . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite'
                . ' -sPageList=' . escapeshellarg($ranges)
                . ' -sOutputFile=' . escapeshellarg($target)
                . ' ' . escapeshellarg($pdfFile) . ' 2>&1';
            exec($cmd, $output, $status);
            if ($status === 0 && is_file($target) && $this->countPdfPages($target) === count($pages)) {
                $this->log('PDF selecionado via Ghostscript: paginas=' . $ranges . ' destino=' . $target);
                return $target;
            }
            $this->log('Ghostscript falhou ao selecionar paginas: status=' . $status . ' | ' . implode(' | ', $output));
            @unlink($target);
            $target = tempnam(sys_get_temp_dir(), 'print_pages_') . '.pdf';
        }

        $pdfseparate = $this->findExecutable([$_ENV['PDFSEPARATE_PATH'] ?? null, '/usr/bin/pdfseparate', 'pdfseparate']);
        $pdfunite = $this->findExecutable([$_ENV['PDFUNITE_PATH'] ?? null, '/usr/bin/pdfunite', 'pdfunite']);
        if ($pdfseparate !== null && $pdfunite !== null) {
            $dir = dirname($target) . DIRECTORY_SEPARATOR . 'print_pages_' . uniqid('', true);
            if (is_dir($dir) || mkdir($dir, 0775, true)) {
                $pattern = $dir . DIRECTORY_SEPARATOR . 'page-%d.pdf';
                $cmd = escapeshellarg($pdfseparate)
                    . ' ' . escapeshellarg($pdfFile)
                    . ' ' . escapeshellarg($pattern) . ' 2>&1';
                exec($cmd, $sepOutput, $sepStatus);

                $parts = [];
                foreach ($pages as $page) {
                    $part = $dir . DIRECTORY_SEPARATOR . 'page-' . $page . '.pdf';
                    if (is_file($part)) {
                        $parts[] = $part;
                    }
                }

                if ($sepStatus === 0 && count($parts) === count($pages)) {
                    $cmd = escapeshellarg($pdfunite) . ' '
                        . implode(' ', array_map('escapeshellarg', $parts))
                        . ' ' . escapeshellarg($target) . ' 2>&1';
                    exec($cmd, $uniteOutput, $uniteStatus);
                    if ($uniteStatus === 0 && is_file($target) && $this->countPdfPages($target) === count($pages)) {
                        $this->log('PDF selecionado via Poppler: paginas=' . $ranges . ' destino=' . $target);
                        return $target;
                    }
                    $this->log('pdfunite falhou ao selecionar paginas: status=' . $uniteStatus . ' | ' . implode(' | ', $uniteOutput));
                } else {
                    $this->log('pdfseparate falhou ao selecionar paginas: status=' . $sepStatus . ' | ' . implode(' | ', $sepOutput));
                }
            }
            @unlink($target);
        }

        $this->log('PDF nao teve paginas selecionadas antes da impressao: instale qpdf, Ghostscript ou poppler-utils.');
        return null;
    }

    public function previewPlan($totalPages, $numberUp, $maxSheets, $extraOptions = [])
    {
        $totalPages = max(1, (int) $totalPages);
        $numberUp = in_array((int) $numberUp, [1, 2, 4, 8], true) ? (int) $numberUp : 1;
        $maxSheets = max(1, min($totalPages, (int) $maxSheets));
        $selectedPages = $this->selectedPdfPages($totalPages, $extraOptions);
        if (empty($selectedPages)) {
            throw new RuntimeException('A seleção informada não contém páginas do documento.');
        }

        $previewPages = array_slice($selectedPages, 0, $maxSheets * $numberUp);
        $totalSheets = (int) ceil(count($selectedPages) / $numberUp);
        $previewSheets = (int) ceil(count($previewPages) / $numberUp);

        return [
            'document_pages' => $totalPages,
            'selected_pages' => $selectedPages,
            'selected_page_count' => count($selectedPages),
            'preview_pages' => $previewPages,
            'preview_page_count' => count($previewPages),
            'number_up' => $numberUp,
            'total_sheets' => $totalSheets,
            'preview_sheets' => $previewSheets,
            'additional_sheets' => max(0, $totalSheets - $previewSheets),
        ];
    }

    public function adaptivePreviewPlan($totalPages, $numberUp, $preparedBytes, $fullRequested = false, $extraOptions = [])
    {
        $plan = $this->previewPlan($totalPages, $numberUp, 1, $extraOptions);
        $autoSheets = max(1, (int) ($_ENV['PRINT_PREVIEW_AUTO_MAX_SHEETS'] ?? 20));
        $autoBytes = max(1, (int) ($_ENV['PRINT_PREVIEW_AUTO_MAX_BYTES'] ?? 10 * 1024 * 1024));
        $sampleSheets = max(1, min(10, (int) ($_ENV['PRINT_PREVIEW_MAX_SHEETS'] ?? 3)));
        $complete = $fullRequested || ($plan['total_sheets'] <= $autoSheets && (int) $preparedBytes <= $autoBytes);
        $maxSheets = $complete ? $plan['total_sheets'] : $sampleSheets;
        $plan['preview_pages'] = array_slice($plan['selected_pages'], 0, $maxSheets * $plan['number_up']);
        $plan['preview_page_count'] = count($plan['preview_pages']);
        $plan['preview_sheets'] = (int) ceil($plan['preview_page_count'] / $plan['number_up']);
        $plan['additional_sheets'] = max(0, $plan['total_sheets'] - $plan['preview_sheets']);
        return $plan;
    }

    public function generatePreviewPdf($pdfFile, $targetFile, $totalPages, $numberUp, $paper, $orientation, $extraOptions = [], $maxSheets = null)
    {
        if (!is_file($pdfFile) || strtolower(pathinfo($pdfFile, PATHINFO_EXTENSION)) !== 'pdf') {
            throw new RuntimeException('PDF de origem da pré-visualização não encontrado.');
        }

        $maxSheets = $maxSheets === null ? max(1, min(10, (int) ($_ENV['PRINT_PREVIEW_MAX_SHEETS'] ?? 3))) : max(1, (int) $maxSheets);
        $timeoutSeconds = max(5, (int) ($_ENV['PRINT_PREVIEW_TIMEOUT_SECONDS'] ?? 30));
        $deadline = microtime(true) + $timeoutSeconds;
        $plan = $this->previewPlan($totalPages, $numberUp, $maxSheets, $extraOptions);
        $workspace = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'print_preview_' . bin2hex(random_bytes(10));
        if (!mkdir($workspace, 0700, true)) {
            throw new RuntimeException('Não foi possível preparar a área temporária da pré-visualização.');
        }

        $samplePdf = $pdfFile;
        try {
            if (count($plan['preview_pages']) < (int) $totalPages
                || $plan['preview_pages'] !== range(1, (int) $totalPages)) {
                $samplePdf = $workspace . DIRECTORY_SEPARATOR . 'sample.pdf';
                $this->extractPreviewPages($pdfFile, $samplePdf, $plan['preview_pages'], $timeoutSeconds, $workspace);
            }

            $options = $this->previewCupsOptions($plan, $paper, $orientation, $extraOptions);
            $timedOut = false;

            // Chamar pdftopdf diretamente evita que filas driverless devolvam o
            // application/pdf original sem executar a composição number-up.
            $pdftopdf = $this->findExecutable([
                $_ENV['PDFTOPDF_PATH'] ?? null,
                '/usr/lib/cups/filter/pdftopdf',
                '/usr/libexec/cups/filter/pdftopdf',
                '/usr/local/libexec/cups/filter/pdftopdf',
                'pdftopdf',
            ]);
            if ($pdftopdf !== null) {
                $attempt = $this->runPreviewAttempt(
                    'pdftopdf',
                    [$pdftopdf, '1', 'www-data', 'preview', '1', implode(' ', $options), $samplePdf],
                    $targetFile,
                    (int) $plan['preview_sheets'],
                    $deadline,
                    true,
                    8
                );
                if ($attempt['success']) {
                    return $plan;
                }
                $timedOut = $timedOut || $attempt['timed_out'];
            }

            $cupsfilter = $this->findExecutable([
                $_ENV['CUPSFILTER_PATH'] ?? null,
                '/usr/sbin/cupsfilter',
                '/usr/bin/cupsfilter',
                'cupsfilter',
            ]);
            if ($cupsfilter !== null) {
                $command = [
                    $cupsfilter,
                    '-i', 'application/pdf',
                    '-m', 'application/vnd.cups-pdf',
                ];
                if ($this->printerName !== '') {
                    $command[] = '-d';
                    $command[] = $this->printerName;
                }
                foreach ($options as $option) {
                    $command[] = '-o';
                    $command[] = $option;
                }
                $command[] = $samplePdf;

                $attempt = $this->runPreviewAttempt(
                    'cupsfilter',
                    $command,
                    $targetFile,
                    (int) $plan['preview_sheets'],
                    $deadline,
                    true,
                    8
                );
                if ($attempt['success']) {
                    return $plan;
                }
                $timedOut = $timedOut || $attempt['timed_out'];
            }

            $ghostscript = $this->findExecutable([
                $_ENV['GHOSTSCRIPT_PATH'] ?? null,
                '/usr/bin/gs',
                'gs',
            ]);
            if ($ghostscript !== null) {
                $command = $this->ghostscriptPreviewCommand(
                    $ghostscript,
                    $samplePdf,
                    $targetFile,
                    (int) $plan['number_up'],
                    $paper,
                    $orientation
                );
                $attempt = $this->runPreviewAttempt(
                    'ghostscript-nup',
                    $command,
                    $targetFile,
                    (int) $plan['preview_sheets'],
                    $deadline,
                    false
                );
                if ($attempt['success']) {
                    return $plan;
                }
                $timedOut = $timedOut || $attempt['timed_out'];
            }

            if ($timedOut || microtime(true) >= $deadline) {
                throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
            }

            throw new RuntimeException('Não foi possível montar a pré-visualização da impressão.');
        } finally {
            $this->removePreviewDirectory($workspace);
        }
    }

    public function previewImagePageCount($pdfFile)
    {
        return $this->countPdfPages($pdfFile, 5);
    }

    public function renderPreviewPageImage($pdfFile, $targetFile, $page)
    {
        $page = (int) $page;
        if (!is_file($pdfFile) || $page < 1) {
            throw new RuntimeException('Página de prévia inválida.');
        }
        $deadline = microtime(true) + max(5, min(30, (int) ($_ENV['PRINT_PREVIEW_TIMEOUT_SECONDS'] ?? 30)));
        $commands = [];
        foreach (['pdftoppm', 'pdftocairo'] as $tool) {
            $binary = $this->findExecutable([$_ENV[strtoupper($tool) . '_PATH'] ?? null, '/usr/bin/' . $tool, $tool]);
            if ($binary !== null) {
                $commands[] = [$binary, '-f', (string) $page, '-l', (string) $page, '-singlefile',
                    '-scale-to', '1400', '-png', $pdfFile, substr($targetFile, 0, -4)];
            }
        }
        $ghostscript = $this->findExecutable([$_ENV['GHOSTSCRIPT_PATH'] ?? null, '/usr/bin/gs', 'gs']);
        if ($ghostscript !== null) {
            // The prepared PDF already carries the print paper size and rotation.
            // 110 dpi keeps A4/Letter below 1400px without changing its geometry.
            $commands[] = [$ghostscript, '-q', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-sDEVICE=png16m',
                '-dNumRenderingThreads=1', '-dFirstPage=' . $page, '-dLastPage=' . $page,
                '-r110', '-sOutputFile=' . $targetFile, $pdfFile];
        }
        foreach ($commands as $command) {
            $remaining = (int) floor($deadline - microtime(true));
            if ($remaining < 1) break;
            @unlink($targetFile);
            $result = $this->runCommandWithTimeout($command, $remaining);
            clearstatcache(true, $targetFile);
            $size = is_file($targetFile) ? @getimagesize($targetFile) : false;
            if ($result['exit_code'] === 0 && !$result['timed_out'] && $size !== false
                && $size[2] === IMAGETYPE_PNG && $size[0] <= 1500 && $size[1] <= 1500
                && filesize($targetFile) <= 8 * 1024 * 1024) {
                return;
            }
            @unlink($targetFile);
        }
        throw new RuntimeException('Não foi possível rasterizar a prévia. Verifique Poppler ou Ghostscript.');
    }

    private function previewCupsOptions($plan, $paper, $orientation, $extraOptions)
    {
        $options = [
            'number-up=' . (int) $plan['number_up'],
            'number-up-layout=lrtb',
            'media=' . ($paper === 'Letter' ? 'Letter' : 'A4'),
        ];
        if ($orientation === 'portrait' || $orientation === 'landscape') {
            $options[] = 'orientation-requested=' . ($orientation === 'landscape' ? '4' : '3');
        }
        foreach ($this->cupsExtraOptions($extraOptions) as $key => $value) {
            if (in_array($key, ['page-ranges', 'page-set', 'media'], true)) {
                continue;
            }
            $options[] = $key . '=' . $value;
        }

        return $options;
    }

    private function runPreviewAttempt($label, $command, $targetFile, $expectedPages, $deadline, $stdoutIsPdf, $attemptMaxSeconds = null)
    {
        @unlink($targetFile);
        $remaining = (int) ceil($deadline - microtime(true));
        if ($remaining < 1) {
            return ['success' => false, 'timed_out' => true];
        }
        if ($attemptMaxSeconds !== null) {
            $remaining = min($remaining, max(1, (int) $attemptMaxSeconds));
        }

        $result = $this->runCommandWithTimeout(
            $command,
            $remaining,
            $stdoutIsPdf ? $targetFile : null
        );
        if ($result['timed_out']) {
            @unlink($targetFile);
            $this->log($label . ' preview excedeu o tempo limite.');
            return ['success' => false, 'timed_out' => true];
        }
        if ($result['exit_code'] !== 0 || !is_file($targetFile) || filesize($targetFile) < 1) {
            @unlink($targetFile);
            $this->log($label . ' preview falhou: status=' . $result['exit_code'] . ' | ' . $result['stderr']);
            return ['success' => false, 'timed_out' => false];
        }

        $renderedPages = $this->countPdfPages($targetFile);
        if ($renderedPages !== (int) $expectedPages) {
            @unlink($targetFile);
            $this->log($label . ' preview retornou quantidade inesperada: esperado=' . (int) $expectedPages . ' obtido=' . $renderedPages);
            return ['success' => false, 'timed_out' => false];
        }

        return ['success' => true, 'timed_out' => false];
    }

    private function ghostscriptPreviewCommand($ghostscript, $source, $target, $numberUp, $paper, $orientation)
    {
        $sourceOrientation = $this->detectPdfOrientation($source) ?: 'portrait';
        if ($orientation === 'portrait' || $orientation === 'landscape') {
            $masterOrientation = $orientation;
        } elseif (in_array($numberUp, [2, 8], true)) {
            $masterOrientation = $sourceOrientation === 'landscape' ? 'portrait' : 'landscape';
        } else {
            $masterOrientation = $sourceOrientation;
        }

        if ($numberUp === 2) {
            $grid = $masterOrientation === 'landscape' ? '2x1' : '1x2';
        } elseif ($numberUp === 4) {
            $grid = '2x2';
        } elseif ($numberUp === 8) {
            $grid = $masterOrientation === 'landscape' ? '4x2' : '2x4';
        } else {
            $grid = '1x1';
        }

        [$width, $height] = $this->paperSize($paper);
        if ($masterOrientation === 'landscape') {
            [$width, $height] = [$height, $width];
        }

        return [
            $ghostscript,
            '-q',
            '-dSAFER',
            '-dBATCH',
            '-dNOPAUSE',
            '-dFIXEDMEDIA',
            '-dAutoRotatePages=/None',
            '-sDEVICE=pdfwrite',
            '-dDEVICEWIDTHPOINTS=' . round($width, 2),
            '-dDEVICEHEIGHTPOINTS=' . round($height, 2),
            '-sNupControl=' . $grid,
            '-sOutputFile=' . $target,
            $source,
        ];
    }

    private function extractPreviewPages($source, $target, $pages, $timeoutSeconds, $workspace)
    {
        $deadline = microtime(true) + max(1, (int) $timeoutSeconds);
        $ranges = $this->compactPageRanges($pages);
        $qpdf = $this->findExecutable([$_ENV['QPDF_PATH'] ?? null, '/usr/bin/qpdf', 'qpdf']);
        if ($qpdf !== null) {
            $remaining = max(1, (int) ceil($deadline - microtime(true)));
            $result = $this->runCommandWithTimeout([
                $qpdf, '--empty', '--pages', $source, $ranges, '--', $target,
            ], $remaining);
            if (!$result['timed_out'] && $result['exit_code'] === 0 && is_file($target)) {
                return;
            }
            if ($result['timed_out']) {
                throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
            }
            @unlink($target);
        }

        $gs = $this->findExecutable([$_ENV['GHOSTSCRIPT_PATH'] ?? null, '/usr/bin/gs', 'gs']);
        if ($gs !== null) {
            $remaining = (int) ceil($deadline - microtime(true));
            if ($remaining < 1) {
                throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
            }
            $result = $this->runCommandWithTimeout([
                $gs, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=pdfwrite',
                '-sPageList=' . $ranges, '-sOutputFile=' . $target, $source,
            ], $remaining);
            if (!$result['timed_out'] && $result['exit_code'] === 0 && is_file($target)) {
                return;
            }
            if ($result['timed_out']) {
                throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
            }
            @unlink($target);
        }

        $pdfseparate = $this->findExecutable([$_ENV['PDFSEPARATE_PATH'] ?? null, '/usr/bin/pdfseparate', 'pdfseparate']);
        $pdfunite = $this->findExecutable([$_ENV['PDFUNITE_PATH'] ?? null, '/usr/bin/pdfunite', 'pdfunite']);
        if ($pdfseparate !== null && $pdfunite !== null) {
            $parts = [];
            foreach (array_values($pages) as $index => $page) {
                $remaining = (int) ceil($deadline - microtime(true));
                if ($remaining < 1) {
                    throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
                }
                $pattern = $workspace . DIRECTORY_SEPARATOR . 'page-' . ($index + 1) . '-%d.pdf';
                $part = $workspace . DIRECTORY_SEPARATOR . 'page-' . ($index + 1) . '-' . $page . '.pdf';
                $result = $this->runCommandWithTimeout([
                    $pdfseparate, '-f', (string) $page, '-l', (string) $page, $source, $pattern,
                ], $remaining);
                if ($result['timed_out'] || $result['exit_code'] !== 0 || !is_file($part)) {
                    if ($result['timed_out']) {
                        throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
                    }
                    $parts = [];
                    break;
                }
                $parts[] = $part;
            }

            if (!empty($parts)) {
                $remaining = (int) ceil($deadline - microtime(true));
                if ($remaining < 1) {
                    throw new RuntimeException('A pré-visualização está demorando mais que o esperado.');
                }
                $result = $this->runCommandWithTimeout(array_merge([$pdfunite], $parts, [$target]), $remaining);
                if (!$result['timed_out'] && $result['exit_code'] === 0 && is_file($target)) {
                    return;
                }
            }
            @unlink($target);
        }

        throw new RuntimeException('Não foi possível separar as páginas da amostra. Instale qpdf, Ghostscript ou poppler-utils.');
    }

    private function runCommandWithTimeout($command, $timeoutSeconds, $stdoutFile = null)
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => $stdoutFile !== null ? ['file', $stdoutFile, 'wb'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['exit_code' => 127, 'timed_out' => false, 'stdout' => '', 'stderr' => 'processo não iniciado'];
        }

        fclose($pipes[0]);
        if ($stdoutFile === null) {
            stream_set_blocking($pipes[1], false);
        }
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(1, (int) $timeoutSeconds);
        $timedOut = false;
        $lastStatus = null;

        do {
            $lastStatus = proc_get_status($process);
            if ($stdoutFile === null) {
                $stdout .= (string) stream_get_contents($pipes[1]);
            }
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (!$lastStatus['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                break;
            }
            usleep(100000);
        } while (true);

        if ($stdoutFile === null) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $closedCode = proc_close($process);
        $exitCode = is_array($lastStatus) && isset($lastStatus['exitcode']) && $lastStatus['exitcode'] >= 0
            ? (int) $lastStatus['exitcode']
            : (int) $closedCode;

        return [
            'exit_code' => $timedOut ? 124 : $exitCode,
            'timed_out' => $timedOut,
            'stdout' => substr($stdout, 0, 4000),
            'stderr' => substr($stderr, 0, 4000),
        ];
    }

    private function removePreviewDirectory($dir)
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    private function printCups($filePath, $copies, $sides, $orientation, $quality, $numberUp, $extraOptions, $sourceExt = '')
    {
        if (in_array($sourceExt, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $this->log('CUPS imagem: enviando PDF preparado com opcoes de papel/orientacao.');
        }

        $cups = new CupsService($this->printerName);
        $preflight = $cups->preflight($filePath);
        if (!$preflight['ok']) {
            $diag = $preflight['diagnostics'] ?? [];
            $this->lastPrintResult = [
                'success' => false,
                'job_id' => null,
                'stdout' => '',
                'stderr' => $preflight['reason'],
                'return_code' => null,
                'status_cups' => 'preflight_failed',
                'error_category' => $preflight['reason'],
                'error_message' => $preflight['reason'],
                'diagnostics' => $diag,
            ];
            throw new RuntimeException($preflight['reason']);
        }

        $cupsOrientation = in_array($sourceExt, ['jpg', 'jpeg', 'png', 'webp'], true) ? '' : $orientation;
        if ($this->beforeSend !== null && !($this->beforeSend)()) {
            return false;
        }
        $send = $cups->runLp($filePath, $copies, $sides, $cupsOrientation, $quality, $numberUp, $extraOptions);
        $send['diagnostics'] = $preflight['diagnostics'] ?? [];
        $this->lastPrintResult = $send;
        if (!empty($send['job_id']) && $this->onCupsJobId !== null) {
            ($this->onCupsJobId)($send);
        }

        if (!$send['success']) {
            throw new RuntimeException($send['error_message'] ?: 'Falha ao enviar arquivo para a impressora');
        }

        $jobId = $send['job_id'] ?? null;
        if ($jobId === null) {
            $this->log('CUPS: nao foi possivel identificar job; contabilizacao permitida pelo aceite do lp');
            $this->lastPrintResult['status_cups'] = 'accepted_unidentified';
            return true;
        }

        if (!$this->shouldWaitForCupsCompletion()) {
            $this->log('CUPS: job aceito; liberando tela sem aguardar conclusao fisica=' . $jobId);
            $this->lastPrintResult['status_cups'] = 'accepted';
            return true;
        }

        $wait = $cups->waitForJob($jobId);
        $this->lastPrintResult['status_cups'] = $wait['status_cups'] ?? $this->lastPrintResult['status_cups'];
        if (!empty($wait['diagnostics']) && is_array($wait['diagnostics'])) {
            $this->lastPrintResult['diagnostics'] = $wait['diagnostics'];
        }
        if (!empty($wait['error_message'])) {
            $this->lastPrintResult['error_message'] = $wait['error_message'];
            $this->lastPrintResult['error_category'] = $wait['error_message'];
        }

        return (bool) ($wait['completed'] ?? false);
    }

    private function shouldWaitForCupsCompletion()
    {
        $value = strtolower(trim((string) ($_ENV['PRINT_JOB_WAIT_FOR_COMPLETION'] ?? '0')));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    private function printWindows($filePath, $copies, $sides, $orientation, $numberUp, $extraOptions)
    {
        $sumatra = $this->findSumatra();
        if ($sumatra === null) {
            throw new RuntimeException('SumatraPDF nao encontrado. Configure SUMATRA_PATH no .env para imprimir no Windows.');
        }

        $settings = [];
        $settings[] = max(1, intval($copies)) . 'x';
        $settings[] = $orientation === 'landscape' ? 'landscape' : 'portrait';
        $settings[] = $this->windowsSides($sides);

        $scale = $extraOptions['fit-to-page'] ?? $extraOptions['scale'] ?? 'fit';
        if ($scale === 'fit') {
            $settings[] = 'fit';
        } elseif ($scale === '90' || $scale === '100') {
            $settings[] = 'noscale';
        }

        $paper = $extraOptions['paper'] ?? $extraOptions['media'] ?? '';
        if ($paper !== '') {
            $settings[] = 'paper=' . $paper;
        }

        if ($numberUp > 1) {
            $this->log('Aviso: number-up=' . intval($numberUp) . ' solicitado no Windows. O SumatraPDF pode ignorar esta opcao se o driver nao oferecer suporte.');
            $settings[] = 'number-up=' . intval($numberUp);
        }

        $cmd = sprintf(
            '%s -silent -print-to %s -print-settings %s %s',
            escapeshellarg($sumatra),
            escapeshellarg($this->printerName),
            escapeshellarg(implode(',', array_filter($settings))),
            escapeshellarg($filePath)
        );

        if ($this->beforeSend !== null && !($this->beforeSend)()) {
            return false;
        }
        exec($cmd, $output, $status);
        $this->log('SumatraPDF: ' . $cmd . ' | status=' . $status . ' | ' . implode(' | ', $output));

        if ($status !== 0) {
            throw new RuntimeException('Falha ao enviar arquivo para a impressora no Windows');
        }

        return $this->waitForWindowsPrintJob($filePath);
    }

    private function waitForWindowsPrintJob($filePath)
    {
        $powershell = $this->findExecutable(['powershell', 'powershell.exe', 'pwsh', 'pwsh.exe']);
        if ($powershell === null) {
            $this->log('Windows: PowerShell nao encontrado; contabilizacao permitida pelo envio ao spooler');
            return true;
        }

        $document = basename($filePath);
        $waitSeconds = max(1, (int) ($_ENV['PRINT_JOB_WAIT_SECONDS'] ?? 60));
        $deadline = time() + $waitSeconds;
        $seen = false;

        while (time() <= $deadline) {
            $status = strtolower($this->windowsPrintJobStatus($powershell, $document));
            if ($status !== '') {
                $seen = true;
                if (str_contains($status, 'delet') || str_contains($status, 'cancel') || str_contains($status, 'error')) {
                    $this->log('Windows: job cancelado/falhou no spooler=' . $document . ' status=' . $status);
                    return false;
                }

                if (str_contains($status, 'complete') || str_contains($status, 'printed')) {
                    $this->log('Windows: job concluido=' . $document . ' status=' . $status);
                    return true;
                }

                sleep(1);
                continue;
            }

            if ($seen) {
                $this->log('Windows: job saiu da fila apos ser visto=' . $document);
                return true;
            }

            sleep(1);
        }

        $this->log('Windows: job nao localizado na fila; contabilizacao permitida pelo envio ao spooler=' . $document);
        return true;
    }

    private function windowsPrintJobStatus($powershell, $document)
    {
        $printer = $this->powershellSingleQuoted($this->printerName);
        $doc = $this->powershellSingleQuoted('*' . $document . '*');
        $script = '$job = Get-PrintJob -PrinterName ' . $printer . ' -ErrorAction SilentlyContinue | Where-Object { $_.DocumentName -like ' . $doc . ' -or $_.Name -like ' . $doc . ' } | Select-Object -First 1; if ($job) { [string]$job.JobStatus }';
        $cmd = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -Command ' . escapeshellarg($script) . ' 2>&1';
        exec($cmd, $output, $status);

        if ($status !== 0) {
            return '';
        }

        return trim(implode(' ', $output));
    }

    private function powershellSingleQuoted($value)
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function withOfficePdf(string $filePath, callable $usePdf): void
    {
        $workspace = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'office-preview-' . bin2hex(random_bytes(16));
        if (!mkdir($workspace, 0700)) {
            throw new RuntimeException('Não foi possível criar a pasta da visualização.');
        }

        try {
            $usePdf($this->convertOfficeToPdf($filePath, [], $workspace));
        } finally {
            $this->removeDirectoryRecursive($workspace);
        }
    }

    private function convertOfficeToPdf($filePath, $extraOptions = [], $workspace = null)
    {
        $sourceExt = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($this->isWindows && in_array($sourceExt, ['doc', 'docx'], true)) {
            $wordPdf = $this->convertOfficeToPdfWithWord($filePath, $workspace);
            if ($wordPdf !== null) {
                $this->logConvertedPdfDiagnostics($wordPdf, $sourceExt);
                return $wordPdf;
            }
        }

        $office = $this->findLibreOffice();
        if ($office === null) {
            throw new RuntimeException('Nao foi possivel converter DOC/DOCX. Instale o Microsoft Word no Windows ou configure LIBREOFFICE_PATH no .env.');
        }

        $outDir = $workspace ?? rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'print_' . uniqid('', true);
        if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
            throw new RuntimeException('Nao foi possivel criar pasta temporaria para conversao');
        }

        $profileDir = $outDir . DIRECTORY_SEPARATOR . 'lo-profile';
        $homeDir = $outDir . DIRECTORY_SEPARATOR . 'lo-home';
        foreach ([$profileDir, $homeDir] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
                throw new RuntimeException('Nao foi possivel criar ambiente temporario do LibreOffice');
            }
        }
        $fontConfigFile = $this->writeOfficeFontConfig($homeDir . DIRECTORY_SEPARATOR . '.config');

        if (in_array($sourceExt, ['doc', 'docx'], true)) {
            $this->logOfficeFontDiagnostics($filePath, $sourceExt, $homeDir, $fontConfigFile);
            $this->logOfficeLayoutDiagnostics($filePath, $sourceExt);
        }

        $envPrefix = '';
        if (!$this->isWindows) {
            $envPrefix = $this->officeConversionEnvPrefix($homeDir, $fontConfigFile);
        }

        $sourceForPdf = $this->prepareOfficeSourceForConversion($filePath, $sourceExt, $extraOptions, $office, $outDir, $envPrefix, $profileDir);
        $declaredPages = $sourceExt === 'docx' ? $this->countDocxDeclaredPages($filePath) : 0;
        $attempts = [
            [
                'label' => 'perfil-isolado-filtro-writer',
                'build' => function ($attemptDir) use ($envPrefix, $office, $profileDir, $sourceForPdf) {
                    return sprintf(
                        '%s%s %s --headless --invisible --nodefault --norestore --nofirststartwizard --nolockcheck --convert-to %s --outdir %s %s 2>&1',
                        $envPrefix,
                        escapeshellarg($office),
                        escapeshellarg('-env:UserInstallation=' . $this->pathToFileUri($profileDir)),
                        escapeshellarg('pdf:writer_pdf_Export'),
                        escapeshellarg($attemptDir),
                        escapeshellarg($sourceForPdf)
                    );
                },
            ],
            [
                'label' => 'perfil-isolado-pdf-simples',
                'build' => function ($attemptDir) use ($envPrefix, $office, $profileDir, $sourceForPdf) {
                    return sprintf(
                        '%s%s %s --headless --convert-to pdf --outdir %s %s 2>&1',
                        $envPrefix,
                        escapeshellarg($office),
                        escapeshellarg('-env:UserInstallation=' . $this->pathToFileUri($profileDir)),
                        escapeshellarg($attemptDir),
                        escapeshellarg($sourceForPdf)
                    );
                },
            ],
            [
                'label' => 'compatibilidade-comando-antigo',
                'build' => function ($attemptDir) use ($envPrefix, $office, $sourceForPdf) {
                    return sprintf(
                        '%s%s --headless --convert-to pdf --outdir %s %s 2>&1',
                        $envPrefix,
                        escapeshellarg($office),
                        escapeshellarg($attemptDir),
                        escapeshellarg($sourceForPdf)
                    );
                },
            ],
        ];

        $lastStatus = 1;
        $lastOutput = [];
        $bestPdf = null;
        $bestPages = 0;
        foreach ($attempts as $index => $attempt) {
            $attemptDir = $outDir . DIRECTORY_SEPARATOR . 'attempt-' . ($index + 1);
            if (!is_dir($attemptDir) && !mkdir($attemptDir, 0775, true)) {
                continue;
            }

            $cmd = $attempt['build']($attemptDir);
            $output = [];
            $status = 1;
            exec($cmd, $output, $status);
            $lastStatus = $status;
            $lastOutput = $output;

            $expected = $attemptDir . DIRECTORY_SEPARATOR . pathinfo($sourceForPdf, PATHINFO_FILENAME) . '.pdf';
            $candidate = null;
            if ($status === 0 && is_file($expected)) {
                $candidate = $expected;
            }
            if ($candidate === null) {
                $converted = glob($attemptDir . DIRECTORY_SEPARATOR . '*.pdf');
                if ($status === 0 && !empty($converted) && is_file($converted[0])) {
                    $candidate = $converted[0];
                }
            }

            if ($candidate !== null) {
                $candidatePages = $this->countPdfPages($candidate);
                $this->log('LibreOffice tentativa ' . ($index + 1) . ' ' . $attempt['label'] . ': ' . $cmd . ' | OK paginas=' . $candidatePages . ' | ' . implode(' | ', $output));

                if ($candidatePages > $bestPages) {
                    $bestPdf = $candidate;
                    $bestPages = $candidatePages > 0 ? $candidatePages : 0;
                } elseif ($bestPdf === null) {
                    $bestPdf = $candidate;
                    $bestPages = $candidatePages > 0 ? $candidatePages : 0;
                }

                continue;
            }

            $this->log('LibreOffice tentativa ' . ($index + 1) . ' falhou: ' . $cmd . ' | status=' . $status . ' | ' . implode(' | ', $output));
        }

        if ($bestPdf !== null) {
            if ($declaredPages > 0 && $bestPages > $declaredPages) {
                $this->log('LibreOffice: metadado DOCX declara menos paginas que o PDF convertido; preservando PDF convertido salvo paginas finais em branco. declarado=' . $declaredPages . ' convertido=' . $bestPages . ' pdf=' . $bestPdf);

                $blankTrimmed = $this->trimTrailingBlankPdfPages($bestPdf, $declaredPages, $bestPages, $sourceExt, $workspace);
                if ($blankTrimmed !== null) {
                    $this->log('DOCX paginas finais vazias removidas apos conversao. declarado=' . $declaredPages . ' convertido=' . $bestPages);
                    $this->logConvertedPdfDiagnostics($blankTrimmed, $sourceExt);
                    return $blankTrimmed;
                }

                $this->log('DOCX: paginas excedentes possuem conteudo ou nao puderam ser verificadas; usando PDF completo para evitar corte/compactacao. declarado=' . $declaredPages . ' convertido=' . $bestPages);
            }
            $this->logConvertedPdfDiagnostics($bestPdf, $sourceExt);
            return $bestPdf;
        }

        $detail = trim(implode(' | ', $lastOutput));
        throw new RuntimeException('Falha ao converter DOC/DOCX para PDF' . ($detail !== '' ? ': ' . substr($detail, 0, 180) : ''));
    }

    private function convertOfficeToPdfWithWord($filePath, $workspace = null)
    {
        $powershell = $this->findExecutable(['powershell', 'powershell.exe', 'pwsh', 'pwsh.exe']);
        if ($powershell === null) {
            $this->log('Word PDF: PowerShell nao encontrado; usando fallback LibreOffice.');
            return null;
        }

        $pdfFile = $workspace === null ? tempnam(sys_get_temp_dir(), 'wordpdf_') . '.pdf' : $workspace . DIRECTORY_SEPARATOR . 'document.pdf';
        @unlink($pdfFile);

        $script = '$ErrorActionPreference = "Stop"; '
            . '$word = $null; $doc = $null; '
            . 'try { '
            . '$word = New-Object -ComObject Word.Application; '
            . '$word.Visible = $false; '
            . '$word.DisplayAlerts = 0; '
            . '$doc = $word.Documents.Open(' . $this->powershellSingleQuoted($filePath) . ', $false, $true); '
            . '$doc.ExportAsFixedFormat(' . $this->powershellSingleQuoted($pdfFile) . ', 17); '
            . '$doc.Close($false); $doc = $null; '
            . '$word.Quit(); $word = $null; '
            . 'if (-not (Test-Path -LiteralPath ' . $this->powershellSingleQuoted($pdfFile) . ')) { throw "PDF nao foi gerado pelo Word" } '
            . '} catch { '
            . 'if ($doc -ne $null) { try { $doc.Close($false) } catch {} } '
            . 'if ($word -ne $null) { try { $word.Quit() } catch {} } '
            . 'Write-Error $_.Exception.Message; exit 1 '
            . '}';

        $cmd = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -Command ' . escapeshellarg($script) . ' 2>&1';
        exec($cmd, $output, $status);

        if ($status === 0 && is_file($pdfFile) && filesize($pdfFile) > 0) {
            $pages = $this->countPdfPages($pdfFile);
            $this->log('Word PDF: conversao concluida paginas=' . $pages . ' arquivo=' . $pdfFile);
            return $pdfFile;
        }

        @unlink($pdfFile);
        $this->log('Word PDF: falhou; usando fallback LibreOffice. status=' . $status . ' | ' . implode(' | ', $output));
        return null;
    }

    private function convertImageToPdf($filePath, $orientation, $paper)
    {
        $info = @getimagesize($filePath);
        if ($info === false) {
            throw new RuntimeException('Imagem invalida ou corrompida');
        }

        if ($orientation === 'auto') {
            $detectedOrientation = $this->detectImageOrientation($filePath);
            if ($detectedOrientation !== null) {
                $this->log('Imagem: orientacao automatica ' . $detectedOrientation . ' aplicada no lugar de auto arquivo=' . $filePath);
                $orientation = $detectedOrientation;
            } else {
                $orientation = 'portrait';
            }
        }

        $converted = $this->convertImageWithTool($filePath, $orientation, $paper);
        if ($converted !== null) {
            return $converted;
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext === 'png') {
            if (!function_exists('imagecreatefrompng')) {
                $this->log('PNG sem conversor disponivel: ImageMagick nao encontrado e PHP GD nao habilitado.');
                throw new RuntimeException('PNG nao pode ser convertido neste servidor. Instale ImageMagick ou habilite a extensao PHP GD.');
            }

            $this->assertCanConvertPngInMemory($info[0], $info[1], filesize($filePath));
            $pdfFile = tempnam(sys_get_temp_dir(), 'pngpdf_') . '.pdf';

            if ($this->writePngPdfWithGd($filePath, $pdfFile, $orientation, $paper)) {
                $this->log('PNG convertido para PDF via GD: ' . $pdfFile);
                return $pdfFile;
            }

            @unlink($pdfFile);
            throw new RuntimeException('Falha ao converter PNG usando PHP GD. Instale ImageMagick no servidor.');
        }

        if ($ext === 'webp') {
            if (!function_exists('imagecreatefromwebp')) {
                $this->log('WEBP sem conversor disponivel: ImageMagick nao encontrado e PHP GD nao possui suporte a WEBP.');
                throw new RuntimeException('WEBP nao pode ser convertido neste servidor. Instale ImageMagick ou habilite suporte WEBP no PHP GD.');
            }

            $pdfFile = tempnam(sys_get_temp_dir(), 'webppdf_') . '.pdf';
            if ($this->writeWebpPdfWithGd($filePath, $pdfFile, $orientation, $paper)) {
                $this->log('WEBP convertido para PDF via GD: ' . $pdfFile);
                return $pdfFile;
            }

            @unlink($pdfFile);
            throw new RuntimeException('Falha ao converter WEBP usando PHP GD. Instale ImageMagick no servidor.');
        }

        if (!in_array($ext, ['jpg', 'jpeg'], true)) {
            throw new RuntimeException('Formato de imagem nao suportado');
        }

        if (function_exists('imagecreatefromjpeg')) {
            $pdfFile = tempnam(sys_get_temp_dir(), 'jpgpdf_') . '.pdf';
            if ($this->writeJpegPdfWithGd($filePath, $pdfFile, $orientation, $paper)) {
                $this->log('JPEG convertido para PDF via GD: ' . $pdfFile);
                return $pdfFile;
            }
            @unlink($pdfFile);
        }

        $channels = (int) ($info['channels'] ?? 3);
        if ($channels !== 3) {
            $this->log('JPEG sem conversor confiavel: canais=' . $channels . ' ImageMagick indisponivel/falhou e GD nao converteu.');
            throw new RuntimeException('JPEG em formato de cor nao suportado neste servidor. Instale ImageMagick ou habilite PHP GD para normalizar imagens.');
        }

        $pdfFile = tempnam(sys_get_temp_dir(), 'imgpdf_') . '.pdf';
        $this->log('JPEG usando fallback direto sem normalizacao EXIF/RGB. Recomenda-se ImageMagick ou PHP GD no servidor.');
        $this->writeImagePdf(
            file_get_contents($filePath),
            $pdfFile,
            $info[0],
            $info[1],
            '/DCTDecode',
            $orientation,
            $paper
        );
        return $pdfFile;
    }

    private function convertImageWithTool($filePath, $orientation, $paper)
    {
        $tool = $this->findImageMagick();
        if ($tool === null) {
            $this->log('ImageMagick nao encontrado para converter imagem; tentando fallback interno.');
            return null;
        }

        $jpegFile = tempnam(sys_get_temp_dir(), 'img_') . '.jpg';
        $pdfFile = tempnam(sys_get_temp_dir(), 'imgpdf_') . '.pdf';
        [$pageWidth, $pageHeight] = $this->paperSize($paper);
        if ($orientation === 'landscape') {
            [$pageWidth, $pageHeight] = [$pageHeight, $pageWidth];
        }

        // 300 DPI target in pixels, bounded to the selected paper size.
        $maxPixels = max(1, (int) round($pageWidth / 72 * 300)) . 'x' . max(1, (int) round($pageHeight / 72 * 300)) . '>';

        $args = [
            escapeshellarg($tool),
            escapeshellarg($filePath),
            '-auto-orient',
            '-background white',
            '-alpha remove',
            '-alpha off',
            '-colorspace sRGB',
            '-type TrueColor',
            '-strip',
            '-interlace none',
            '-resize ' . escapeshellarg($maxPixels),
            '-quality 92',
            escapeshellarg('jpg:' . $jpegFile),
            '2>&1',
        ];

        $cmd = implode(' ', $args);
        $timeout = $this->findExecutable(['/usr/bin/timeout', 'timeout']);
        if (!$this->isWindows && $timeout !== null) {
            $cmd = escapeshellarg($timeout) . ' 60 ' . $cmd;
        }

        exec($cmd, $output, $status);
        if ($status === 0 && is_file($jpegFile) && filesize($jpegFile) > 0) {
            $jpegInfo = @getimagesize($jpegFile);
            if ($jpegInfo !== false) {
                $this->writeImagePdf(
                    file_get_contents($jpegFile),
                    $pdfFile,
                    $jpegInfo[0],
                    $jpegInfo[1],
                    '/DCTDecode',
                    $orientation,
                    $paper
                );
                if (strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'png') {
                    $jpegDebug = $this->copyDebugFile($jpegFile, 'png-intermediario');
                    if ($jpegDebug !== null) {
                        $this->log('PNG diagnostico: JPG intermediario=' . $jpegDebug . ' tamanho=' . (@filesize($jpegDebug) ?: 0));
                    }
                } elseif (strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'webp') {
                    $jpegDebug = $this->copyDebugFile($jpegFile, 'webp-intermediario');
                    if ($jpegDebug !== null) {
                        $this->log('WEBP diagnostico: JPG intermediario=' . $jpegDebug . ' tamanho=' . (@filesize($jpegDebug) ?: 0));
                    }
                } elseif (in_array(strtolower(pathinfo($filePath, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true)) {
                    $jpegDebug = $this->copyDebugFile($jpegFile, 'jpg-normalizado');
                    if ($jpegDebug !== null) {
                        $this->log('JPEG diagnostico: JPG normalizado=' . $jpegDebug . ' tamanho=' . (@filesize($jpegDebug) ?: 0));
                    }
                }
                @unlink($jpegFile);
                $this->log('ImageMagick JPG: ' . $cmd . ' | PDF=' . $pdfFile);
                return $pdfFile;
            }
        }

        @unlink($jpegFile);
        @unlink($pdfFile);
        $this->log('ImageMagick falhou: ' . $cmd . ' | status=' . $status . ' | ' . implode(' | ', $output));
        return null;
    }

    private function writePngPdf($imagePath, $pdfPath, $orientation, $paper)
    {
        $png = $this->decodePngToRgb($imagePath);
        $this->writeImagePdf(
            gzcompress($png['rgb']),
            $pdfPath,
            $png['width'],
            $png['height'],
            '/FlateDecode',
            $orientation,
            $paper
        );
    }

    private function writePngPdfWithGd($imagePath, $pdfPath, $orientation, $paper)
    {
        if (!function_exists('imagecreatefrompng')) {
            return false;
        }

        $image = @imagecreatefrompng($imagePath);
        if (!$image) {
            return false;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas) {
            imagedestroy($image);
            return false;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
        imagealphablending($canvas, true);
        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

        ob_start();
        $ok = imagejpeg($canvas, null, 92);
        $jpegData = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($image);

        if (!$ok || $jpegData === false || $jpegData === '') {
            return false;
        }

        $this->writeImagePdf(
            $jpegData,
            $pdfPath,
            $width,
            $height,
            '/DCTDecode',
            $orientation,
            $paper
        );

        return true;
    }

    private function writeWebpPdfWithGd($imagePath, $pdfPath, $orientation, $paper)
    {
        if (!function_exists('imagecreatefromwebp')) {
            return false;
        }

        $image = @imagecreatefromwebp($imagePath);
        if (!$image) {
            return false;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas) {
            imagedestroy($image);
            return false;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

        ob_start();
        $ok = imagejpeg($canvas, null, 92);
        $jpegData = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($image);

        if (!$ok || $jpegData === false || $jpegData === '') {
            return false;
        }

        $this->writeImagePdf(
            $jpegData,
            $pdfPath,
            $width,
            $height,
            '/DCTDecode',
            $orientation,
            $paper
        );

        return true;
    }

    private function writeJpegPdfWithGd($imagePath, $pdfPath, $orientation, $paper)
    {
        if (!function_exists('imagecreatefromjpeg')) {
            return false;
        }

        $image = @imagecreatefromjpeg($imagePath);
        if (!$image) {
            return false;
        }

        $image = $this->applyJpegExifOrientation($image, $imagePath);
        $width = imagesx($image);
        $height = imagesy($image);
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas) {
            imagedestroy($image);
            return false;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

        ob_start();
        $ok = imagejpeg($canvas, null, 92);
        $jpegData = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($image);

        if (!$ok || $jpegData === false || $jpegData === '') {
            return false;
        }

        $this->writeImagePdf(
            $jpegData,
            $pdfPath,
            $width,
            $height,
            '/DCTDecode',
            $orientation,
            $paper
        );

        return true;
    }

    private function applyJpegExifOrientation($image, $imagePath)
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($imagePath);
        $orientation = (int) ($exif['Orientation'] ?? 1);
        if ($orientation < 2 || $orientation > 8) {
            return $image;
        }

        if (function_exists('imageflip') && in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, in_array($orientation, [2, 5], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
        }

        if (in_array($orientation, [3, 4], true)) {
            $rotated = imagerotate($image, 180, 0);
        } elseif (in_array($orientation, [5, 6], true)) {
            $rotated = imagerotate($image, -90, 0);
        } elseif (in_array($orientation, [7, 8], true)) {
            $rotated = imagerotate($image, 90, 0);
        } else {
            $rotated = false;
        }

        if ($rotated !== false) {
            imagedestroy($image);
            return $rotated;
        }

        return $image;
    }

    private function convertTextToPdf($filePath, $orientation, $paper)
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            throw new RuntimeException('Nao foi possivel ler o arquivo TXT');
        }

        if ($orientation === 'auto') {
            $orientation = 'portrait';
        }

        $pdfFile = tempnam(sys_get_temp_dir(), 'txtpdf_') . '.pdf';
        $this->writeTextPdf($content, $pdfFile, $orientation, $paper);
        $this->log('TXT convertido para PDF: ' . $pdfFile);

        return $pdfFile;
    }

    private function writeTextPdf($text, $pdfPath, $orientation, $paper)
    {
        [$pageWidth, $pageHeight] = $this->paperSize($paper);
        if ($orientation === 'landscape') {
            [$pageWidth, $pageHeight] = [$pageHeight, $pageWidth];
        }

        $fontSize = 10;
        $leading = 13;
        $margin = 48;
        $usableWidth = max(120, $pageWidth - ($margin * 2));
        $usableHeight = max(120, $pageHeight - ($margin * 2));
        $maxChars = max(32, (int) floor($usableWidth / ($fontSize * 0.55)));
        $linesPerPage = max(1, (int) floor($usableHeight / $leading));
        $lines = $this->wrapTextForPdf($text, $maxChars);
        $pages = array_chunk($lines, $linesPerPage);
        if (empty($pages)) {
            $pages = [['']];
        }

        $objects = [];
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";

        $kids = [];
        $objectNumber = 4;
        foreach ($pages as $pageLines) {
            $pageObject = $objectNumber;
            $contentObject = $objectNumber + 1;
            $kids[] = $pageObject . ' 0 R';

            $objects[$pageObject] = sprintf(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R >> >> /Contents %d 0 R >>",
                $pageWidth,
                $pageHeight,
                $contentObject
            );

            $cursorY = $pageHeight - $margin - $fontSize;
            $content = sprintf("BT\n/F1 %d Tf\n%.2F %.2F Td\n%.2F TL\n", $fontSize, $margin, $cursorY, $leading);
            foreach ($pageLines as $index => $line) {
                if ($index > 0) {
                    $content .= "T*\n";
                }
                $content .= '(' . $this->pdfTextString($line) . ") Tj\n";
            }
            $content .= "ET";
            $objects[$contentObject] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";

            $objectNumber += 2;
        }

        $objects[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count " . count($kids) . " >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number . " 0 obj\n" . $object . "\nendobj\n";
        }

        $maxObject = max(array_keys($objects));
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($maxObject + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $maxObject; $i++) {
            $pdf .= isset($offsets[$i])
                ? sprintf("%010d 00000 n \n", $offsets[$i])
                : "0000000000 65535 f \n";
        }
        $pdf .= "trailer\n<< /Size " . ($maxObject + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xref}\n%%EOF\n";

        if (file_put_contents($pdfPath, $pdf) === false) {
            throw new RuntimeException('Nao foi possivel criar PDF do TXT');
        }
    }

    private function wrapTextForPdf($text, $maxChars)
    {
        $text = str_replace("\0", '', (string) $text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[^\x09\x0A\x20-\x7E\x80-\xFF]/', '', $text);
        $lines = [];

        foreach (explode("\n", $text) as $line) {
            $line = str_replace("\t", '    ', rtrim($line));
            if ($line === '') {
                $lines[] = '';
                continue;
            }

            foreach (explode("\n", wordwrap($line, $maxChars, "\n", true)) as $wrapped) {
                $lines[] = $wrapped;
            }
        }

        return $lines ?: [''];
    }

    private function pdfTextString($text)
    {
        $converted = false;
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', (string) $text);
            if ($converted === false) {
                $converted = @iconv('ISO-8859-1', 'Windows-1252//TRANSLIT', (string) $text);
            }
        }
        if ($converted === false) {
            $converted = (string) $text;
        }

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
    }

    private function writeImagePdf($imageData, $pdfPath, $imageWidth, $imageHeight, $filter, $orientation, $paper)
    {
        [$pageWidth, $pageHeight] = $this->paperSize($paper);
        if ($orientation === 'landscape') {
            [$pageWidth, $pageHeight] = [$pageHeight, $pageWidth];
        }

        $margin = 24;
        $maxWidth = $pageWidth - ($margin * 2);
        $maxHeight = $pageHeight - ($margin * 2);
        $ratio = min($maxWidth / $imageWidth, $maxHeight / $imageHeight);
        $drawWidth = $imageWidth * $ratio;
        $drawHeight = $imageHeight * $ratio;
        $x = ($pageWidth - $drawWidth) / 2;
        $y = ($pageHeight - $drawHeight) / 2;

        if ($imageData === false) {
            throw new RuntimeException('Nao foi possivel ler imagem para PDF');
        }

        $objects = [];
        $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        $objects[] = sprintf(
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im1 4 0 R >> >> /Contents 5 0 R >>",
            $pageWidth,
            $pageHeight
        );
        $objects[] = "<< /Type /XObject /Subtype /Image /Width {$imageWidth} /Height {$imageHeight} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter {$filter} /Length " . strlen($imageData) . " >>\nstream\n" . $imageData . "\nendstream";

        $content = sprintf("q\n%.4F 0 0 %.4F %.4F %.4F cm\n/Im1 Do\nQ", $drawWidth, $drawHeight, $x, $y);
        $objects[] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[$index + 1] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xref}\n%%EOF\n";

        if (file_put_contents($pdfPath, $pdf) === false) {
            throw new RuntimeException('Nao foi possivel criar PDF da imagem');
        }
    }

    private function decodePngToRgb($imagePath)
    {
        $data = file_get_contents($imagePath);
        if ($data === false || substr($data, 0, 8) !== "\x89PNG\x0D\x0A\x1A\x0A") {
            throw new RuntimeException('PNG invalido');
        }

        $offset = 8;
        $width = 0;
        $height = 0;
        $bitDepth = 0;
        $colorType = 0;
        $idat = '';
        $palette = null;
        $transparency = null;

        while ($offset + 8 <= strlen($data)) {
            $length = unpack('N', substr($data, $offset, 4))[1];
            $type = substr($data, $offset + 4, 4);
            $chunk = substr($data, $offset + 8, $length);
            $offset += 12 + $length;

            if ($type === 'IHDR') {
                $header = unpack('Nwidth/Nheight/CbitDepth/CcolorType/Ccompression/Cfilter/Cinterlace', $chunk);
                $width = $header['width'];
                $height = $header['height'];
                $bitDepth = $header['bitDepth'];
                $colorType = $header['colorType'];
                if ($header['interlace'] !== 0) {
                    throw new RuntimeException('PNG interlacado nao suportado');
                }
            } elseif ($type === 'PLTE') {
                $palette = $chunk;
            } elseif ($type === 'tRNS') {
                $transparency = $chunk;
            } elseif ($type === 'IDAT') {
                $idat .= $chunk;
            } elseif ($type === 'IEND') {
                break;
            }
        }

        if ($width < 1 || $height < 1 || $bitDepth !== 8) {
            throw new RuntimeException('PNG deve usar profundidade de 8 bits');
        }

        $channelsByType = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];
        if (!isset($channelsByType[$colorType])) {
            throw new RuntimeException('Tipo de cor PNG nao suportado');
        }

        $raw = gzuncompress($idat);
        if ($raw === false) {
            throw new RuntimeException('Nao foi possivel descompactar PNG');
        }

        $channels = $channelsByType[$colorType];
        $stride = $width * $channels;
        $pos = 0;
        $previous = str_repeat("\0", $stride);
        $rgb = '';

        for ($row = 0; $row < $height; $row++) {
            $filter = ord($raw[$pos]);
            $pos++;
            $scanline = substr($raw, $pos, $stride);
            $pos += $stride;
            $line = $this->unfilterPngScanline($scanline, $previous, $filter, $channels);
            $previous = $line;

            for ($x = 0; $x < $width; $x++) {
                $i = $x * $channels;
                if ($colorType === 0) {
                    $gray = ord($line[$i]);
                    $rgb .= chr($gray) . chr($gray) . chr($gray);
                } elseif ($colorType === 2) {
                    $rgb .= $line[$i] . $line[$i + 1] . $line[$i + 2];
                } elseif ($colorType === 3) {
                    if ($palette === null) {
                        throw new RuntimeException('PNG sem paleta');
                    }
                    $index = ord($line[$i]);
                    $p = $index * 3;
                    $alpha = ($transparency !== null && $index < strlen($transparency)) ? ord($transparency[$index]) : 255;
                    $rgb .= $this->compositeOnWhite(ord($palette[$p]), ord($palette[$p + 1]), ord($palette[$p + 2]), $alpha);
                } elseif ($colorType === 4) {
                    $gray = ord($line[$i]);
                    $alpha = ord($line[$i + 1]);
                    $rgb .= $this->compositeOnWhite($gray, $gray, $gray, $alpha);
                } elseif ($colorType === 6) {
                    $rgb .= $this->compositeOnWhite(ord($line[$i]), ord($line[$i + 1]), ord($line[$i + 2]), ord($line[$i + 3]));
                }
            }
        }

        return ['width' => $width, 'height' => $height, 'rgb' => $rgb];
    }

    private function assertCanConvertPngInMemory($width, $height, $fileSize)
    {
        // GD needs the decoded image, a white canvas and encoding buffers.
        // Compressed file size alone does not indicate decoded memory usage.
        $estimatedBytes = (float) $width * (float) $height * 12 + (float) $fileSize * 2;
        $limit = $this->memoryLimitBytes();
        if ($limit <= 0) {
            // An unlimited PHP setting does not mean unlimited server memory.
            $limit = 256 * 1024 * 1024;
        }
        $reserve = max(16 * 1024 * 1024, $limit * 0.2);
        $availableBytes = max(0, $limit - memory_get_usage(true) - $reserve);

        if ($estimatedBytes > $availableBytes) {
            throw new RuntimeException('Memoria disponivel insuficiente para converter este PNG com PHP GD. Reduza a resolucao da imagem, envie em JPG ou instale ImageMagick no servidor.');
        }
    }

    private function memoryLimitBytes()
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return -1;
        }

        $unit = strtolower(substr($value, -1));
        $number = (float) $value;

        if ($unit === 'g') {
            return (int) ($number * 1024 * 1024 * 1024);
        }
        if ($unit === 'm') {
            return (int) ($number * 1024 * 1024);
        }
        if ($unit === 'k') {
            return (int) ($number * 1024);
        }

        return (int) $number;
    }

    private function unfilterPngScanline($scanline, $previous, $filter, $bytesPerPixel)
    {
        $result = '';
        $length = strlen($scanline);

        for ($i = 0; $i < $length; $i++) {
            $x = ord($scanline[$i]);
            $left = $i >= $bytesPerPixel ? ord($result[$i - $bytesPerPixel]) : 0;
            $up = ord($previous[$i]);
            $upLeft = $i >= $bytesPerPixel ? ord($previous[$i - $bytesPerPixel]) : 0;

            if ($filter === 1) {
                $x += $left;
            } elseif ($filter === 2) {
                $x += $up;
            } elseif ($filter === 3) {
                $x += intdiv($left + $up, 2);
            } elseif ($filter === 4) {
                $x += $this->paeth($left, $up, $upLeft);
            } elseif ($filter !== 0) {
                throw new RuntimeException('Filtro PNG nao suportado');
            }

            $result .= chr($x & 0xff);
        }

        return $result;
    }

    private function paeth($a, $b, $c)
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }
        return $pb <= $pc ? $b : $c;
    }

    private function compositeOnWhite($r, $g, $b, $alpha)
    {
        if ($alpha >= 255) {
            return chr($r) . chr($g) . chr($b);
        }

        $factor = $alpha / 255;
        return chr((int) round(255 + (($r - 255) * $factor)))
            . chr((int) round(255 + (($g - 255) * $factor)))
            . chr((int) round(255 + (($b - 255) * $factor)));
    }

    private function paperSize($paper)
    {
        return strtolower((string) $paper) === 'letter'
            ? [612.0, 792.0]
            : [595.28, 841.89];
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
            'media',
            'scaling',
            'fit-to-page',
            'page-ranges',
            'page-set',
            'page-top',
            'page-right',
            'page-bottom',
            'page-left',
        ];
        $result = [];

        foreach ($extraOptions as $key => $val) {
            if ($val === '' || $val === null) {
                continue;
            }

            if (!in_array($key, $allowed, true) && !$this->isSafeCupsOption($key, $val)) {
                continue;
            }

            $result[$key] = $val;
        }

        return $result;
    }

    private function isSafeCupsOption($key, $val)
    {
        $key = (string) $key;
        $val = (string) $val;

        if (!preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $key)) {
            return false;
        }

        return preg_match('/^[A-Za-z0-9_.:,+\-\/]{1,160}$/', $val) === 1;
    }

    private function logOfficeFontDiagnostics($filePath, $sourceExt, $homeDir = null, $fontConfigFile = null)
    {
        if ($sourceExt === 'doc') {
            $this->log('DOC diagnostico: formato binario legado; se a formatacao mudar, confira fontes instaladas no Linux e salve como DOCX/PDF para comparar.');
            return;
        }

        if ($sourceExt !== 'docx' || !class_exists('ZipArchive')) {
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return;
        }

        $fonts = [];
        foreach (['word/document.xml', 'word/styles.xml', 'word/numbering.xml'] as $entry) {
            $xml = $zip->getFromName($entry);
            if ($xml === false) {
                continue;
            }

            if (preg_match_all('/w:(?:ascii|hAnsi|eastAsia|cs)="([^"]+)"/', $xml, $matches)) {
                foreach ($matches[1] as $font) {
                    $font = trim(html_entity_decode($font, ENT_QUOTES | ENT_XML1, 'UTF-8'));
                    if ($this->isDocxFontName($font)) {
                        $fonts[$font] = true;
                    }
                }
            }
        }
        $zip->close();

        $fonts = array_slice(array_keys($fonts), 0, 20);
        if (empty($fonts)) {
            return;
        }

        $resolved = [];
        $fcMatch = $this->isWindows ? null : $this->findExecutable(['/usr/bin/fc-match', 'fc-match']);
        foreach ($fonts as $font) {
            if ($fcMatch === null) {
                $resolved[] = $font;
                continue;
            }

            $output = [];
            $status = 1;
            $envPrefix = (!$this->isWindows && $homeDir !== null)
                ? $this->officeConversionEnvPrefix($homeDir, $fontConfigFile)
                : '';
            exec($envPrefix . escapeshellarg($fcMatch) . ' -f ' . escapeshellarg('%{file}:%{family}\n') . ' ' . escapeshellarg($font) . ' 2>/dev/null', $output, $status);
            $match = $status === 0 && !empty($output[0]) ? trim($output[0]) : '?';
            $resolved[] = $font . '=>' . $match;
        }

        $this->log('DOCX fontes solicitadas/resolvidas: ' . implode('; ', $resolved));
    }

    private function isDocxFontName($font)
    {
        if (!is_string($font)) {
            return false;
        }

        $font = trim($font);
        if ($font === '' || str_starts_with($font, '+')) {
            return false;
        }

        if (preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/', $font)) {
            return false;
        }

        if (preg_match('/^(major|minor|none)/i', $font)) {
            return false;
        }

        return true;
    }

    private function prepareOfficeSourceForConversion($filePath, $sourceExt, $extraOptions, $office, $outDir, $envPrefix, $profileDir)
    {
        $margins = $this->officeMarginsFromOptions($extraOptions);
        if (empty($margins)) {
            return $filePath;
        }

        if (!class_exists('ZipArchive')) {
            $this->log('Office margens: ZipArchive indisponivel; conversao seguira sem alterar margens do documento.');
            return $filePath;
        }

        $docxFile = $filePath;
        if ($sourceExt === 'doc') {
            $docxFile = $this->convertDocToDocx($filePath, $office, $outDir, $envPrefix, $profileDir);
            if ($docxFile === null) {
                $this->log('DOC margens: nao foi possivel criar DOCX intermediario; conversao seguira com o DOC original.');
                return $filePath;
            }
        }

        if ($sourceExt !== 'doc' && $sourceExt !== 'docx') {
            return $filePath;
        }

        $patched = $outDir . DIRECTORY_SEPARATOR . pathinfo($docxFile, PATHINFO_FILENAME) . '-margens.docx';
        if (!@copy($docxFile, $patched)) {
            $this->log('Office margens: nao foi possivel criar copia DOCX para ajuste.');
            return $docxFile;
        }

        $zip = new ZipArchive();
        if ($zip->open($patched) !== true) {
            $this->log('Office margens: nao foi possivel abrir DOCX intermediario.');
            return $docxFile;
        }

        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false) {
            $zip->close();
            return $docxFile;
        }

        $xml = $this->applyDocxMargins($xml, $margins);
        $zip->deleteName('word/document.xml');
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        $this->log('Office margens aplicadas antes da conversao PDF: ' . implode(', ', array_map(fn($k, $v) => $k . '=' . $v . 'twips', array_keys($margins), $margins)));
        return $patched;
    }

    private function convertDocToDocx($filePath, $office, $outDir, $envPrefix, $profileDir)
    {
        $docxDir = $outDir . DIRECTORY_SEPARATOR . 'docx-intermediario';
        if (!is_dir($docxDir) && !mkdir($docxDir, 0775, true)) {
            return null;
        }

        $cmd = sprintf(
            '%s%s %s --headless --convert-to docx --outdir %s %s 2>&1',
            $envPrefix,
            escapeshellarg($office),
            escapeshellarg('-env:UserInstallation=' . $this->pathToFileUri($profileDir)),
            escapeshellarg($docxDir),
            escapeshellarg($filePath)
        );
        exec($cmd, $output, $status);

        $expected = $docxDir . DIRECTORY_SEPARATOR . pathinfo($filePath, PATHINFO_FILENAME) . '.docx';
        if ($status === 0 && is_file($expected)) {
            $this->log('DOC convertido para DOCX intermediario para aplicar margens: ' . $expected);
            return $expected;
        }

        $converted = glob($docxDir . DIRECTORY_SEPARATOR . '*.docx');
        if ($status === 0 && !empty($converted) && is_file($converted[0])) {
            $this->log('DOC convertido para DOCX intermediario para aplicar margens: ' . $converted[0]);
            return $converted[0];
        }

        $this->log('DOC para DOCX falhou ao aplicar margens: ' . $cmd . ' | status=' . $status . ' | ' . implode(' | ', $output));
        return null;
    }

    private function officeMarginsFromOptions($extraOptions)
    {
        $map = [
            'page-top' => 'top',
            'page-right' => 'right',
            'page-bottom' => 'bottom',
            'page-left' => 'left',
        ];
        $margins = [];

        foreach ($map as $option => $docxName) {
            if (!isset($extraOptions[$option]) || !is_numeric($extraOptions[$option])) {
                continue;
            }

            $points = max(0, min(288, (float) $extraOptions[$option]));
            $margins[$docxName] = (int) round($points * 20);
        }

        return $margins;
    }

    private function applyDocxMargins($xml, $margins)
    {
        if (empty($margins)) {
            return $xml;
        }

        return preg_replace_callback('/<w:pgMar\b([^>]*)\/>/s', function ($match) use ($margins) {
            $attrs = $match[1];
            foreach ($margins as $name => $twips) {
                if (preg_match('/\bw:' . preg_quote($name, '/') . '="[^"]*"/', $attrs)) {
                    $attrs = preg_replace('/\bw:' . preg_quote($name, '/') . '="[^"]*"/', 'w:' . $name . '="' . $twips . '"', $attrs);
                } else {
                    $attrs .= ' w:' . $name . '="' . $twips . '"';
                }
            }

            return '<w:pgMar' . $attrs . '/>';
        }, $xml);
    }

    private function logOfficeLayoutDiagnostics($filePath, $sourceExt)
    {
        if ($sourceExt !== 'docx') {
            return;
        }

        $documentXml = $this->readDocxEntry($filePath, 'word/document.xml');
        if ($documentXml === null) {
            return;
        }

        $sections = [];
        if (preg_match_all('/<w:sectPr\b.*?<\/w:sectPr>/s', $documentXml, $matches)) {
            foreach ($matches[0] as $sectionXml) {
                $page = $this->parseDocxPageSection($sectionXml);
                if ($page !== null) {
                    $sections[] = $page;
                }
            }
        }

        if (!empty($sections)) {
            $labels = [];
            foreach (array_slice($sections, 0, 5) as $index => $section) {
                $labels[] = sprintf(
                    '#%d %s %.1Fx%.1Fmm margens T%.1F/R%.1F/B%.1F/L%.1Fmm',
                    $index + 1,
                    $section['orient'],
                    $section['width_mm'],
                    $section['height_mm'],
                    $section['top_mm'],
                    $section['right_mm'],
                    $section['bottom_mm'],
                    $section['left_mm']
                );
            }
            $this->log('DOCX layout: ' . implode('; ', $labels));
        }

        $settingsXml = $this->readDocxEntry($filePath, 'word/settings.xml');
        $compatFlags = [];
        if ($settingsXml !== null && preg_match('/<w:compat\b.*?<\/w:compat>/s', $settingsXml, $compat)) {
            if (preg_match_all('/<w:([A-Za-z0-9_]+)\b/', $compat[0], $flags)) {
                $compatFlags = array_slice(array_unique($flags[1]), 0, 20);
            }
        }
        if (!empty($compatFlags)) {
            $this->log('DOCX compatibilidade: ' . implode(', ', $compatFlags));
        }
    }

    private function parseDocxPageSection($sectionXml)
    {
        if (!preg_match('/<w:pgSz\b([^>]*)\/?>/s', $sectionXml, $sizeMatch)) {
            return null;
        }

        $sizeAttrs = $this->parseXmlAttributes($sizeMatch[1]);
        $marginAttrs = [];
        if (preg_match('/<w:pgMar\b([^>]*)\/?>/s', $sectionXml, $marginMatch)) {
            $marginAttrs = $this->parseXmlAttributes($marginMatch[1]);
        }

        $width = (int) ($sizeAttrs['w'] ?? 0);
        $height = (int) ($sizeAttrs['h'] ?? 0);
        if ($width < 1 || $height < 1) {
            return null;
        }

        return [
            'orient' => $sizeAttrs['orient'] ?? 'portrait',
            'width_mm' => $this->twipsToMm($width),
            'height_mm' => $this->twipsToMm($height),
            'top_mm' => $this->twipsToMm((int) ($marginAttrs['top'] ?? 0)),
            'right_mm' => $this->twipsToMm((int) ($marginAttrs['right'] ?? 0)),
            'bottom_mm' => $this->twipsToMm((int) ($marginAttrs['bottom'] ?? 0)),
            'left_mm' => $this->twipsToMm((int) ($marginAttrs['left'] ?? 0)),
        ];
    }

    private function parseXmlAttributes($text)
    {
        $attrs = [];
        if (preg_match_all('/(?:\w+:)?([A-Za-z0-9_]+)="([^"]*)"/', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $attrs[$match[1]] = html_entity_decode($match[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }

        return $attrs;
    }

    private function twipsToMm($twips)
    {
        return round(((float) $twips) / 1440 * 25.4, 1);
    }

    private function logConvertedPdfDiagnostics($pdfFile, $sourceExt)
    {
        $debugCopy = $this->copyDebugFile($pdfFile, $sourceExt . '-convertido');
        if ($debugCopy !== null) {
            $this->log(strtoupper($sourceExt) . ' diagnostico: copia do PDF convertido=' . $debugCopy);
        }

        $pdfinfo = $this->findExecutable([$_ENV['PDFINFO_PATH'] ?? null, '/usr/bin/pdfinfo', 'pdfinfo']);
        if ($pdfinfo === null) {
            return;
        }

        $output = [];
        $status = 1;
        exec(escapeshellarg($pdfinfo) . ' ' . escapeshellarg($pdfFile) . ' 2>&1', $output, $status);
        if ($status !== 0) {
            $this->log('PDF diagnostico: pdfinfo falhou status=' . $status . ' | ' . implode(' | ', $output));
            return;
        }

        $interesting = [];
        foreach ($output as $line) {
            if (preg_match('/^(Pages|Page size|Creator|Producer):/i', $line)) {
                $interesting[] = trim($line);
            }
        }
        if (!empty($interesting)) {
            $this->log('PDF diagnostico convertido: ' . implode(' | ', $interesting));
        }
    }

    private function readDocxEntry($filePath, $entry)
    {
        if (!class_exists('ZipArchive')) {
            return null;
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return null;
        }

        $content = $zip->getFromName($entry);
        $zip->close();

        return $content === false ? null : $content;
    }

    private function countDocxDeclaredPages($filePath)
    {
        $appXml = $this->readDocxEntry($filePath, 'docProps/app.xml');
        if ($appXml === null) {
            return 0;
        }

        if (preg_match('/<Pages>(\d+)<\/Pages>/', $appXml, $match)) {
            return (int) $match[1];
        }

        return 0;
    }

    private function countPdfPages($pdfFile, $timeoutSeconds = null)
    {
        $pdfinfo = $this->findExecutable([$_ENV['PDFINFO_PATH'] ?? null, '/usr/bin/pdfinfo', 'pdfinfo']);
        if ($pdfinfo !== null) {
            $output = [];
            $status = 1;
            if ($timeoutSeconds !== null) {
                $result = $this->runCommandWithTimeout([$pdfinfo, $pdfFile], $timeoutSeconds);
                $output = explode("\n", $result['stdout']);
                $status = $result['timed_out'] ? 1 : $result['exit_code'];
            } else {
                exec(escapeshellarg($pdfinfo) . ' ' . escapeshellarg($pdfFile) . ' 2>&1', $output, $status);
            }
            if ($status === 0) {
                foreach ($output as $line) {
                    if (stripos($line, 'Pages:') === 0) {
                        return (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT);
                    }
                }
            }
        }

        $content = @file_get_contents($pdfFile);
        if ($content === false) {
            return 0;
        }

        if (preg_match('/\/Type\s*\/Catalog\b.*?\/Pages\s+(\d+)\s+\d+\s+R/s', $content, $catalog)) {
            $object = $this->findPdfObject($content, (int) $catalog[1]);
            if ($object !== null && preg_match('/\/Type\s*\/Pages\b.*?\/Count\s+(\d+)/s', $object, $count)) {
                return (int) $count[1];
            }
        }

        if (preg_match_all('/\/Type\s*\/Page\b/', $content, $matches)) {
            return count($matches[0]);
        }

        return 0;
    }

    private function isSinglePageGraphicDocx($filePath)
    {
        $xml = $this->readDocxEntry($filePath, 'word/document.xml');
        if ($xml === null) {
            return false;
        }

        $paragraphs = 0;
        if (preg_match_all('/<w:p\b/', $xml, $matches)) {
            $paragraphs = count($matches[0]);
        }

        $graphics = 0;
        if (preg_match_all('/<(?:w:drawing|w:pict|wp:anchor|wp:inline)\b/', $xml, $matches)) {
            $graphics = count($matches[0]);
        }

        $text = '';
        if (preg_match_all('/<w:t\b[^>]*>(.*?)<\/w:t>/s', $xml, $matches)) {
            $text = html_entity_decode(strip_tags(implode(' ', $matches[1])), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $text = trim(preg_replace('/\s+/', ' ', $text));
        }

        $textLength = strlen($text);
        $isGraphic = $graphics > 0 && $paragraphs <= 5 && $textLength <= 160;
        if ($isGraphic) {
            $this->log('DOCX grafico de pagina unica detectado: paragrafos=' . $paragraphs . ' graficos=' . $graphics . ' texto_len=' . $textLength);
        }

        return $isGraphic;
    }

    private function trimPdfToPageCount($pdfFile, $pageCount, $sourceExt, $workspace = null)
    {
        $pageCount = (int) $pageCount;
        if ($pageCount < 1 || !is_file($pdfFile)) {
            return null;
        }

        $target = tempnam($workspace ?? sys_get_temp_dir(), 'docpdf_trim_') . '.pdf';

        $qpdf = $this->findExecutable([$_ENV['QPDF_PATH'] ?? null, '/usr/bin/qpdf', 'qpdf']);
        if ($qpdf !== null) {
            $range = '1-' . $pageCount;
            $cmd = escapeshellarg($qpdf)
                . ' --empty --pages ' . escapeshellarg($pdfFile) . ' ' . escapeshellarg($range)
                . ' -- ' . escapeshellarg($target) . ' 2>&1';
            exec($cmd, $output, $status);
            if ($status === 0 && is_file($target) && $this->countPdfPages($target) === $pageCount) {
                $this->log(strtoupper($sourceExt) . ' PDF ajustado para ' . $pageCount . ' pagina(s) via qpdf: ' . $cmd);
                return $target;
            }
            $this->log('qpdf falhou ao ajustar PDF: status=' . $status . ' | ' . implode(' | ', $output));
            @unlink($target);
            $target = tempnam($workspace ?? sys_get_temp_dir(), 'docpdf_trim_') . '.pdf';
        }

        $gs = $this->findExecutable([$_ENV['GHOSTSCRIPT_PATH'] ?? null, '/usr/bin/gs', 'gs']);
        if ($gs !== null) {
            $cmd = escapeshellarg($gs)
                . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite'
                . ' -dFirstPage=1 -dLastPage=' . $pageCount
                . ' -sOutputFile=' . escapeshellarg($target)
                . ' ' . escapeshellarg($pdfFile) . ' 2>&1';
            exec($cmd, $output, $status);
            if ($status === 0 && is_file($target) && $this->countPdfPages($target) === $pageCount) {
                $this->log(strtoupper($sourceExt) . ' PDF ajustado para ' . $pageCount . ' pagina(s) via Ghostscript: ' . $cmd);
                return $target;
            }
            $this->log('Ghostscript falhou ao ajustar PDF: status=' . $status . ' | ' . implode(' | ', $output));
            @unlink($target);
            $target = tempnam($workspace ?? sys_get_temp_dir(), 'docpdf_trim_') . '.pdf';
        }

        $pdfseparate = $this->findExecutable([$_ENV['PDFSEPARATE_PATH'] ?? null, '/usr/bin/pdfseparate', 'pdfseparate']);
        $pdfunite = $this->findExecutable([$_ENV['PDFUNITE_PATH'] ?? null, '/usr/bin/pdfunite', 'pdfunite']);
        if ($pdfseparate !== null && $pdfunite !== null) {
            $dir = dirname($target) . DIRECTORY_SEPARATOR . 'docpdf_pages_' . uniqid('', true);
            if (is_dir($dir) || mkdir($dir, 0775, true)) {
                $pattern = $dir . DIRECTORY_SEPARATOR . 'page-%d.pdf';
                $cmd = escapeshellarg($pdfseparate)
                    . ' -f 1 -l ' . $pageCount
                    . ' ' . escapeshellarg($pdfFile)
                    . ' ' . escapeshellarg($pattern) . ' 2>&1';
                exec($cmd, $sepOutput, $sepStatus);
                $parts = [];
                for ($i = 1; $i <= $pageCount; $i++) {
                    $part = $dir . DIRECTORY_SEPARATOR . 'page-' . $i . '.pdf';
                    if (is_file($part)) {
                        $parts[] = $part;
                    }
                }

                if ($sepStatus === 0 && count($parts) === $pageCount) {
                    $cmd = escapeshellarg($pdfunite) . ' '
                        . implode(' ', array_map('escapeshellarg', $parts))
                        . ' ' . escapeshellarg($target) . ' 2>&1';
                    exec($cmd, $uniteOutput, $uniteStatus);
                    if ($uniteStatus === 0 && is_file($target) && $this->countPdfPages($target) === $pageCount) {
                        $this->log(strtoupper($sourceExt) . ' PDF ajustado para ' . $pageCount . ' pagina(s) via Poppler');
                        return $target;
                    }
                    $this->log('pdfunite falhou ao ajustar PDF: status=' . $uniteStatus . ' | ' . implode(' | ', $uniteOutput));
                } else {
                    $this->log('pdfseparate falhou ao ajustar PDF: status=' . $sepStatus . ' | ' . implode(' | ', $sepOutput));
                }
            }
            @unlink($target);
        }

        $this->log(strtoupper($sourceExt) . ' PDF grafico nao foi ajustado: instale qpdf, ghostscript ou poppler-utils.');
        return null;
    }

    private function selectedPdfPages($totalPages, $extraOptions)
    {
        $totalPages = max(1, (int) $totalPages);
        $selected = [];

        if (!empty($extraOptions['page-ranges'])) {
            foreach (explode(',', preg_replace('/\s+/', '', (string) $extraOptions['page-ranges'])) as $part) {
                if ($part === '') {
                    continue;
                }
                if (str_contains($part, '-')) {
                    [$start, $end] = array_map('intval', explode('-', $part, 2));
                } else {
                    $start = $end = (int) $part;
                }

                for ($page = max(1, $start); $page <= min($totalPages, $end); $page++) {
                    $selected[$page] = true;
                }
            }
        } else {
            for ($page = 1; $page <= $totalPages; $page++) {
                $selected[$page] = true;
            }
        }

        if (($extraOptions['page-set'] ?? '') === 'odd') {
            $selected = array_filter($selected, fn($on, $page) => ((int) $page) % 2 === 1, ARRAY_FILTER_USE_BOTH);
        } elseif (($extraOptions['page-set'] ?? '') === 'even') {
            $selected = array_filter($selected, fn($on, $page) => ((int) $page) % 2 === 0, ARRAY_FILTER_USE_BOTH);
        }

        $pages = array_map('intval', array_keys($selected));
        sort($pages, SORT_NUMERIC);

        return $pages;
    }

    private function compactPageRanges($pages)
    {
        $pages = array_values(array_unique(array_map('intval', (array) $pages)));
        sort($pages, SORT_NUMERIC);

        $ranges = [];
        $start = null;
        $prev = null;
        foreach ($pages as $page) {
            if ($start === null) {
                $start = $prev = $page;
                continue;
            }

            if ($page === $prev + 1) {
                $prev = $page;
                continue;
            }

            $ranges[] = $start === $prev ? (string) $start : $start . '-' . $prev;
            $start = $prev = $page;
        }

        if ($start !== null) {
            $ranges[] = $start === $prev ? (string) $start : $start . '-' . $prev;
        }

        return implode(',', $ranges);
    }

    private function trimTrailingBlankPdfPages($pdfFile, $declaredPages, $actualPages, $sourceExt, $workspace = null)
    {
        $declaredPages = (int) $declaredPages;
        $actualPages = (int) $actualPages;
        if ($declaredPages < 1 || $actualPages <= $declaredPages || !is_file($pdfFile)) {
            return null;
        }

        for ($page = $declaredPages + 1; $page <= $actualPages; $page++) {
            if (!$this->isPdfPageBlankByBoundingBox($pdfFile, $page)) {
                $this->log('DOCX pagina excedente nao removida: pagina ' . $page . ' possui conteudo detectavel ou nao pode ser analisada.');
                return null;
            }
        }

        return $this->trimPdfToPageCount($pdfFile, $declaredPages, $sourceExt, $workspace);
    }

    private function isPdfPageBlankByBoundingBox($pdfFile, $page)
    {
        $gs = $this->findExecutable([$_ENV['GHOSTSCRIPT_PATH'] ?? null, '/usr/bin/gs', 'gs']);
        if ($gs === null) {
            $this->log('DOCX pagina excedente: Ghostscript nao encontrado para verificar pagina em branco.');
            return false;
        }

        $cmd = escapeshellarg($gs)
            . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=bbox'
            . ' -dFirstPage=' . (int) $page
            . ' -dLastPage=' . (int) $page
            . ' ' . escapeshellarg($pdfFile) . ' 2>&1';
        $output = [];
        $status = 1;
        exec($cmd, $output, $status);
        if ($status !== 0) {
            $this->log('DOCX pagina excedente: bbox falhou pagina=' . (int) $page . ' status=' . $status . ' | ' . implode(' | ', $output));
            return false;
        }

        $bbox = null;
        foreach ($output as $line) {
            if (preg_match('/%%HiResBoundingBox:\s+([0-9.\-]+)\s+([0-9.\-]+)\s+([0-9.\-]+)\s+([0-9.\-]+)/', $line, $match)) {
                $bbox = array_map('floatval', array_slice($match, 1));
            } elseif ($bbox === null && preg_match('/%%BoundingBox:\s+(-?\d+)\s+(-?\d+)\s+(-?\d+)\s+(-?\d+)/', $line, $match)) {
                $bbox = array_map('floatval', array_slice($match, 1));
            }
        }

        if ($bbox === null) {
            $this->log('DOCX pagina excedente: bbox nao retornou limites pagina=' . (int) $page . ' | ' . implode(' | ', $output));
            return false;
        }

        [$left, $bottom, $right, $top] = $bbox;
        $width = max(0.0, $right - $left);
        $height = max(0.0, $top - $bottom);
        $isBlank = $width <= 0.5 && $height <= 0.5;
        $this->log('DOCX pagina excedente bbox pagina=' . (int) $page . ' limites=' . implode(',', $bbox) . ' branco=' . ($isBlank ? 'sim' : 'nao'));

        return $isBlank;
    }

    private function tryFitDocxToDeclaredPages($docxFile, $declaredPages, $office, $outDir, $envPrefix, $profileDir)
    {
        $declaredPages = (int) $declaredPages;
        if ($declaredPages < 1 || !is_file($docxFile) || strtolower(pathinfo($docxFile, PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }

        $profiles = [
            ['name' => 'margens', 'margin_delta' => 240, 'font_scale' => 1.00, 'spacing_scale' => 0.92],
            ['name' => 'leve', 'margin_delta' => 360, 'font_scale' => 0.97, 'spacing_scale' => 0.88],
            ['name' => 'medio', 'margin_delta' => 480, 'font_scale' => 0.94, 'spacing_scale' => 0.82],
            ['name' => 'forte', 'margin_delta' => 600, 'font_scale' => 0.90, 'spacing_scale' => 0.72],
            ['name' => 'maximo', 'margin_delta' => 720, 'font_scale' => 0.86, 'spacing_scale' => 0.60],
            ['name' => 'emergencia', 'margin_delta' => 900, 'font_scale' => 0.80, 'spacing_scale' => 0.45],
            ['name' => 'critico', 'margin_delta' => 1080, 'font_scale' => 0.72, 'spacing_scale' => 0.30],
            ['name' => 'limite', 'margin_delta' => 1260, 'font_scale' => 0.66, 'spacing_scale' => 0.20],
        ];

        foreach ($profiles as $profile) {
            $patched = $outDir . DIRECTORY_SEPARATOR . 'docx-fit-' . $profile['name'] . '.docx';
            if (!$this->copyDocxWithFitProfile($docxFile, $patched, $profile)) {
                continue;
            }

            $attemptDir = $outDir . DIRECTORY_SEPARATOR . 'fit-' . $profile['name'];
            if (!is_dir($attemptDir) && !mkdir($attemptDir, 0775, true)) {
                continue;
            }

            $cmd = sprintf(
                '%s%s %s --headless --invisible --nodefault --norestore --nofirststartwizard --nolockcheck --convert-to %s --outdir %s %s 2>&1',
                $envPrefix,
                escapeshellarg($office),
                escapeshellarg('-env:UserInstallation=' . $this->pathToFileUri($profileDir)),
                escapeshellarg('pdf:writer_pdf_Export'),
                escapeshellarg($attemptDir),
                escapeshellarg($patched)
            );

            $output = [];
            $status = 1;
            exec($cmd, $output, $status);
            $candidate = $attemptDir . DIRECTORY_SEPARATOR . pathinfo($patched, PATHINFO_FILENAME) . '.pdf';
            if ($status !== 0 || !is_file($candidate)) {
                $converted = glob($attemptDir . DIRECTORY_SEPARATOR . '*.pdf');
                $candidate = !empty($converted) && is_file($converted[0]) ? $converted[0] : null;
            }

            if ($candidate === null) {
                $this->log('DOCX ajuste paginas falhou perfil=' . $profile['name'] . ' | status=' . $status . ' | ' . implode(' | ', $output));
                continue;
            }

            $pages = $this->countPdfPages($candidate);
            $this->log('DOCX ajuste paginas perfil=' . $profile['name'] . ' gerou paginas=' . $pages . ' esperado=' . $declaredPages);
            if ($pages > 0 && $pages <= $declaredPages) {
                return $candidate;
            }
        }

        $this->log('DOCX ajuste paginas: margens de seguranca nao reduziram o PDF para as paginas declaradas.');
        return null;
    }

    private function copyDocxWithFitProfile($source, $target, $profile)
    {
        if (!class_exists('ZipArchive')) {
            return $this->copyDocxWithFitProfileUsingShell($source, $target, $profile);
        }

        if (!@copy($source, $target)) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($target) !== true) {
            return false;
        }

        $changed = false;
        foreach (['word/document.xml', 'word/styles.xml'] as $entry) {
            $xml = $zip->getFromName($entry);
            if ($xml === false) {
                continue;
            }

            $patched = $this->applyDocxFitProfileXml($xml, $profile);
            if ($patched !== $xml) {
                $zip->deleteName($entry);
                $zip->addFromString($entry, $patched);
                $changed = true;
            }
        }

        if (!$changed) {
            $zip->close();
            @unlink($target);
            return false;
        }

        $zip->close();
        return true;
    }

    private function copyDocxWithFitProfileUsingShell($source, $target, $profile)
    {
        $workDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'docx_fit_' . uniqid('', true);
        if (!is_dir($workDir) && !@mkdir($workDir, 0775, true)) {
            return false;
        }

        try {
            if (!$this->extractDocxArchive($source, $workDir)) {
                return false;
            }

            $changed = false;
            foreach (['word/document.xml', 'word/styles.xml'] as $entry) {
                $path = $workDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry);
                if (!is_file($path)) {
                    continue;
                }

                $xml = @file_get_contents($path);
                if ($xml === false) {
                    continue;
                }

                $patched = $this->applyDocxFitProfileXml($xml, $profile);
                if ($patched !== $xml && @file_put_contents($path, $patched) !== false) {
                    $changed = true;
                }
            }

            if (!$changed) {
                return false;
            }

            return $this->createDocxArchive($workDir, $target);
        } finally {
            $this->removeDirectoryRecursive($workDir);
        }
    }

    private function extractDocxArchive($source, $destination)
    {
        if ($this->isWindows) {
            $powershell = $this->findExecutable(['powershell', 'powershell.exe', 'pwsh', 'pwsh.exe']);
            if ($powershell !== null) {
                $zipSource = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'docx_src_' . uniqid('', true) . '.zip';
                if (!@copy($source, $zipSource)) {
                    return false;
                }
                $script = 'Expand-Archive -LiteralPath ' . $this->powershellSingleQuoted($zipSource)
                    . ' -DestinationPath ' . $this->powershellSingleQuoted($destination) . ' -Force';
                $cmd = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -Command ' . escapeshellarg($script) . ' 2>&1';
                exec($cmd, $output, $status);
                @unlink($zipSource);
                if ($status === 0) {
                    return true;
                }
                $this->log('DOCX ajuste paginas: Expand-Archive falhou status=' . $status . ' | ' . implode(' | ', $output));
            }
        }

        $unzip = $this->findExecutable([$_ENV['UNZIP_PATH'] ?? null, '/usr/bin/unzip', 'unzip']);
        if ($unzip !== null) {
            $cmd = escapeshellarg($unzip) . ' -q ' . escapeshellarg($source) . ' -d ' . escapeshellarg($destination) . ' 2>&1';
            exec($cmd, $output, $status);
            if ($status === 0) {
                return true;
            }
            $this->log('DOCX ajuste paginas: unzip falhou status=' . $status . ' | ' . implode(' | ', $output));
        }

        $this->log('DOCX ajuste paginas: ZipArchive indisponivel e nenhum extrator ZIP encontrado.');
        return false;
    }

    private function createDocxArchive($sourceDir, $target)
    {
        @unlink($target);
        if ($this->isWindows) {
            $powershell = $this->findExecutable(['powershell', 'powershell.exe', 'pwsh', 'pwsh.exe']);
            if ($powershell !== null) {
                $zipTarget = $target . '.zip';
                @unlink($zipTarget);
                $script = '$items = Get-ChildItem -LiteralPath ' . $this->powershellSingleQuoted($sourceDir) . ' -Force; '
                    . 'Compress-Archive -LiteralPath $items.FullName -DestinationPath ' . $this->powershellSingleQuoted($zipTarget) . ' -Force';
                $cmd = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -Command ' . escapeshellarg($script) . ' 2>&1';
                exec($cmd, $output, $status);
                if ($status === 0 && is_file($zipTarget) && @rename($zipTarget, $target)) {
                    return true;
                }
                $this->log('DOCX ajuste paginas: Compress-Archive falhou status=' . $status . ' | ' . implode(' | ', $output));
                @unlink($zipTarget);
            }
        }

        $zip = $this->findExecutable([$_ENV['ZIP_PATH'] ?? null, '/usr/bin/zip', 'zip']);
        if ($zip !== null) {
            $cmd = 'cd ' . escapeshellarg($sourceDir) . ' && ' . escapeshellarg($zip) . ' -qr ' . escapeshellarg($target) . ' . 2>&1';
            exec($cmd, $output, $status);
            if ($status === 0 && is_file($target)) {
                return true;
            }
            $this->log('DOCX ajuste paginas: zip falhou status=' . $status . ' | ' . implode(' | ', $output));
        }

        $this->log('DOCX ajuste paginas: ZipArchive indisponivel e nenhum compactador ZIP encontrado.');
        return false;
    }

    private function removeDirectoryRecursive($dir)
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    private function applyDocxFitProfileXml($xml, $profile)
    {
        $marginDelta = (int) ($profile['margin_delta'] ?? 0);
        $fontScale = (float) ($profile['font_scale'] ?? 1.0);
        $spacingScale = (float) ($profile['spacing_scale'] ?? 1.0);

        if ($marginDelta > 0) {
            $xml = preg_replace_callback('/<w:pgMar\b([^>]*)\/>/s', function ($match) use ($marginDelta) {
                $attrs = $match[1];
                foreach (['top', 'right', 'bottom', 'left'] as $name) {
                    if (!preg_match('/\bw:' . $name . '="(\d+)"/', $attrs, $m)) {
                        continue;
                    }

                    $current = (int) $m[1];
                    $next = max(120, $current - $marginDelta);
                    $attrs = preg_replace('/\bw:' . $name . '="\d+"/', 'w:' . $name . '="' . $next . '"', $attrs);
                }

                return '<w:pgMar' . $attrs . '/>';
            }, $xml);
        }

        if ($fontScale > 0 && $fontScale < 1) {
            $xml = preg_replace_callback('/<w:sz(Cs)?\b([^>]*)\/>/s', function ($match) use ($fontScale) {
                $attrs = $match[2];
                if (!preg_match('/\bw:val="(\d+)"/', $attrs, $m)) {
                    return $match[0];
                }

                $current = (int) $m[1];
                $next = max(12, (int) round($current * $fontScale));
                $attrs = preg_replace('/\bw:val="\d+"/', 'w:val="' . $next . '"', $attrs);

                return '<w:sz' . $match[1] . $attrs . '/>';
            }, $xml);
        }

        if ($spacingScale > 0 && $spacingScale < 1) {
            $xml = preg_replace_callback('/<w:spacing\b([^>]*)\/>/s', function ($match) use ($spacingScale) {
                $attrs = $match[1];
                foreach (['before', 'after', 'line'] as $name) {
                    if (!preg_match('/\bw:' . $name . '="(\d+)"/', $attrs, $m)) {
                        continue;
                    }

                    $current = (int) $m[1];
                    $next = max(0, (int) round($current * $spacingScale));
                    $attrs = preg_replace('/\bw:' . $name . '="\d+"/', 'w:' . $name . '="' . $next . '"', $attrs);
                }

                return '<w:spacing' . $attrs . '/>';
            }, $xml);
        }

        $xml = preg_replace_callback('/<w:cols\b([^>]*)\/>/s', function ($match) {
            $attrs = $match[1];
            if (preg_match('/\bw:space="(\d+)"/', $attrs, $m)) {
                $next = max(120, (int) round(((int) $m[1]) * 0.6));
                $attrs = preg_replace('/\bw:space="\d+"/', 'w:space="' . $next . '"', $attrs);
            }

            return '<w:cols' . $attrs . '/>';
        }, $xml);

        return $xml;
    }

    private function findPdfObject($content, $objectNumber)
    {
        $pattern = '/\b' . preg_quote((string) $objectNumber, '/') . '\s+0\s+obj\b(.*?)\bendobj\b/s';
        if (!preg_match($pattern, $content, $match)) {
            return null;
        }

        return $match[1];
    }

    private function officeConversionEnvPrefix($homeDir, $fontConfigFile = null)
    {
        if ($this->isWindows) {
            return '';
        }

        $parts = [
            'HOME=' . escapeshellarg($homeDir),
            'XDG_CONFIG_HOME=' . escapeshellarg($homeDir . DIRECTORY_SEPARATOR . '.config'),
            'SAL_USE_VCLPLUGIN=svp',
        ];

        if (is_string($fontConfigFile) && $fontConfigFile !== '') {
            $parts[] = 'FONTCONFIG_FILE=' . escapeshellarg($fontConfigFile);
            $parts[] = 'FONTCONFIG_PATH=' . escapeshellarg(dirname($fontConfigFile));
        }

        return implode(' ', $parts) . ' ';
    }

    private function writeOfficeFontConfig($configDir)
    {
        if ($this->isWindows) {
            return null;
        }

        $fontConfigDir = $configDir . DIRECTORY_SEPARATOR . 'fontconfig';
        if (!is_dir($fontConfigDir) && !@mkdir($fontConfigDir, 0775, true)) {
            return null;
        }

        $fontCacheDir = $fontConfigDir . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($fontCacheDir)) {
            @mkdir($fontCacheDir, 0775, true);
        }

        $aliases = [
            'Aptos' => ['Carlito', 'Liberation Sans', 'DejaVu Sans'],
            'Aptos Display' => ['Carlito', 'Liberation Sans', 'DejaVu Sans'],
            'Aptos Narrow' => ['Arial Narrow', 'Liberation Sans Narrow', 'Liberation Sans', 'DejaVu Sans'],
            'Aptos Mono' => ['Liberation Mono', 'DejaVu Sans Mono'],
            'Aptos Serif' => ['Caladea', 'Liberation Serif', 'DejaVu Serif'],
            'Calibri' => ['Carlito', 'Liberation Sans', 'DejaVu Sans'],
            'Cambria' => ['Caladea', 'Liberation Serif', 'DejaVu Serif'],
            'Arial' => ['Liberation Sans', 'DejaVu Sans'],
            'Times New Roman' => ['Liberation Serif', 'DejaVu Serif'],
            'Courier New' => ['Liberation Mono', 'DejaVu Sans Mono'],
            'Verdana' => ['DejaVu Sans', 'Liberation Sans'],
            'Tahoma' => ['DejaVu Sans', 'Liberation Sans'],
        ];

        $xml = "<?xml version=\"1.0\"?>\n<!DOCTYPE fontconfig SYSTEM \"fonts.dtd\">\n<fontconfig>\n";
        $xml .= "  <cachedir>" . htmlspecialchars($fontCacheDir, ENT_XML1) . "</cachedir>\n";
        foreach ($this->officeFontDirectories() as $fontDir) {
            $xml .= "  <dir>" . htmlspecialchars($fontDir, ENT_XML1) . "</dir>\n";
        }
        foreach ($aliases as $source => $targets) {
            $xml .= "  <alias binding=\"same\">\n";
            $xml .= "    <family>" . htmlspecialchars($source, ENT_XML1) . "</family>\n";
            $xml .= "    <prefer>\n";
            foreach ($targets as $target) {
                $xml .= "      <family>" . htmlspecialchars($target, ENT_XML1) . "</family>\n";
            }
            $xml .= "    </prefer>\n";
            $xml .= "  </alias>\n";
        }
        $xml .= "</fontconfig>\n";

        $fontConfigFile = $fontConfigDir . DIRECTORY_SEPARATOR . 'fonts.conf';
        if (@file_put_contents($fontConfigFile, $xml) !== false) {
            $dirs = $this->officeFontDirectories();
            $this->log('LibreOffice: fontconfig temporario criado para fontes Office. arquivo=' . $fontConfigFile . ' dirs=' . implode(';', $dirs));
            return $fontConfigFile;
        }

        return null;
    }

    private function officeFontDirectories()
    {
        $paths = [];
        $configured = $_ENV['OFFICE_FONT_PATHS'] ?? '';
        if (is_string($configured) && trim($configured) !== '') {
            foreach (preg_split('/[;:]/', $configured) as $path) {
                $path = trim($path);
                if ($path !== '') {
                    $paths[] = $path;
                }
            }
        }

        $paths[] = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'fonts';

        $valid = [];
        foreach ($paths as $path) {
            $real = realpath($path);
            if ($real !== false && is_dir($real)) {
                $valid[] = $real;
            }
        }

        return array_values(array_unique($valid));
    }

    private function pathToFileUri($path)
    {
        $path = str_replace('\\', '/', realpath($path) ?: $path);
        $parts = array_map('rawurlencode', explode('/', $path));
        $uriPath = implode('/', $parts);

        if (preg_match('/^[A-Za-z]:\//', $path)) {
            return 'file:///' . $uriPath;
        }

        if (str_starts_with($path, '/')) {
            return 'file://' . $uriPath;
        }

        return 'file:///' . $uriPath;
    }

    private function detectMime($filePath)
    {
        if (function_exists('mime_content_type')) {
            return @mime_content_type($filePath) ?: null;
        }

        return null;
    }

    private function copyDebugFile($filePath, $prefix)
    {
        if (!is_file($filePath)) {
            return null;
        }

        $baseDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'print-debug';
        if (!is_dir($baseDir) && !@mkdir($baseDir, 0775, true)) {
            return null;
        }

        $ext = pathinfo($filePath, PATHINFO_EXTENSION) ?: 'bin';
        $target = $baseDir . DIRECTORY_SEPARATOR . $prefix . '-' . date('Ymd-His') . '-' . substr(sha1($filePath . microtime(true)), 0, 8) . '.' . $ext;

        return @copy($filePath, $target) ? $target : null;
    }

    private function windowsSides($sides)
    {
        if ($sides === 'two-sided-short-edge') {
            return 'duplexshort';
        }
        if ($sides === 'two-sided-long-edge') {
            return 'duplexlong';
        }
        return 'simplex';
    }

    private function findLibreOffice()
    {
        $candidates = array_filter([
            $_ENV['LIBREOFFICE_PATH'] ?? null,
            'soffice',
            'libreoffice',
            'C:\\Program Files\\LibreOffice\\program\\soffice.exe',
            'C:\\Program Files (x86)\\LibreOffice\\program\\soffice.exe',
            '/usr/bin/libreoffice',
            '/usr/bin/soffice',
        ]);

        return $this->findExecutable($candidates);
    }

    private function findSumatra()
    {
        $candidates = array_filter([
            $_ENV['SUMATRA_PATH'] ?? null,
            'SumatraPDF',
            'SumatraPDF.exe',
            'C:\\Program Files\\SumatraPDF\\SumatraPDF.exe',
            'C:\\Program Files (x86)\\SumatraPDF\\SumatraPDF.exe',
            getenv('LOCALAPPDATA') ? getenv('LOCALAPPDATA') . '\\SumatraPDF\\SumatraPDF.exe' : null,
        ]);

        return $this->findExecutable($candidates);
    }

    private function findImageMagick()
    {
        $candidates = array_filter([
            $_ENV['IMAGEMAGICK_PATH'] ?? null,
            'magick',
            $this->isWindows ? null : 'convert',
            'C:\\Program Files\\ImageMagick-7.1.1-Q16-HDRI\\magick.exe',
            '/usr/bin/magick',
            '/usr/bin/convert',
        ]);

        return $this->findExecutable($candidates);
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

            $command = $this->isWindows ? 'where ' : 'command -v ';
            $stderr = $this->isWindows ? ' 2>NUL' : ' 2>/dev/null';
            exec($command . escapeshellarg($candidate) . $stderr, $output, $status);
            if ($status === 0 && !empty($output[0]) && is_file($output[0])) {
                return $output[0];
            }
        }

        return null;
    }

    public function log($msg)
    {
        $logPath = $_ENV['LOG_PATH'] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'print_debug.log');
        if (is_dir($logPath)) {
            $logPath = rtrim($logPath, "\\/") . DIRECTORY_SEPARATOR . 'app.log';
        }

        $dir = dirname($logPath);
        if ($dir && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents(
            $logPath,
            date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL,
            FILE_APPEND
        );
    }
}
