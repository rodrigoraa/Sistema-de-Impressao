<?php

require_once __DIR__ . '/../Service/AuthService.php';
require_once __DIR__ . '/../Service/SteQuotaService.php';

class SteQuotaController
{
    public function index(): void
    {
        if (!SteQuotaService::enabled()) {
            http_response_code(404);
            exit('Página não encontrada.');
        }
        if (!isset($_SESSION['user'])) {
            header('Location: /login');
            return;
        }
        if (!AuthService::isAdmin()) {
            http_response_code(403);
            exit('Acesso negado.');
        }

        $service = new SteQuotaService();
        try {
            $actor = $service->administrator($_SESSION['user']);
        } catch (DomainException $error) {
            http_response_code(403);
            exit($error->getMessage());
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'POST') {
            $this->post($service, $actor);
            return;
        }
        if ($method !== 'GET') {
            http_response_code(405);
            header('Allow: GET, POST');
            return;
        }

        $months = $service->months();
        $month = $_GET['month'] ?? $months[0];
        if (!in_array($month, $months, true)) {
            http_response_code(404);
            exit('Período não encontrado.');
        }
        $current = $month === date('Y-m');
        $service->recoverRecordedAcceptances();
        $dashboard = $service->dashboard($month);
        $preview = null;
        $previewToken = $_GET['preview'] ?? '';
        $editing = ($_GET['edit'] ?? '') === '1';
        $message = $_SESSION['ste_quota_message'] ?? null;
        unset($_SESSION['ste_quota_message']);
        if (is_string($previewToken) && $previewToken !== '' && $current) {
            try {
                $draft = $this->draft($previewToken, $month);
                $preview = $service->preview($month, $draft['limit'], $draft['lessons']);
                if (!hash_equals($draft['version'], $preview['version'])) {
                    throw new DomainException('A distribuição foi atualizada. Gere uma nova prévia.');
                }
            } catch (DomainException | InvalidArgumentException $error) {
                $preview = null;
                $message = ['text' => $error->getMessage(), 'success' => false];
            }
        }

        $jobPage = $this->page($_GET['jobs_page'] ?? '1');
        $auditPage = $this->page($_GET['audit_page'] ?? '1');
        $jobFocus = filter_var($_GET['job'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $jobs = $service->jobs($month, ($jobPage - 1) * 50, $jobFocus);
        $audit = $service->history($month, ($auditPage - 1) * 50);
        $printBlocks = $current ? $service->printBlocks() : [];
        $blockHistory = $current ? $service->printBlockHistory() : [];
        require __DIR__ . '/../../views/ste_quotas.php';
    }

    private function post(SteQuotaService $service, int $actor): void
    {
        $token = $_POST['csrf_token'] ?? '';
        $expected = $_SESSION['csrf_token'] ?? '';
        if (!is_string($token) || $expected === '' || !hash_equals($expected, $token)) {
            http_response_code(419);
            exit('Token CSRF inválido.');
        }
        $action = $_POST['action'] ?? '';
        $month = $_POST['month'] ?? '';
        if (!is_string($month) || !in_array($month, $service->months(), true)) {
            http_response_code(404);
            exit('Período não encontrado.');
        }
        $url = '/admin/ste-quotas?month=' . rawurlencode($month);
        try {
            switch ($action) {
                case 'preview':
                    $lessons = $_POST['lessons'] ?? [];
                    if (!is_array($lessons)) {
                        throw new InvalidArgumentException('Informe as aulas de cada professor.');
                    }
                    $limit = SteQuotaService::integer($_POST['copy_limit'] ?? null);
                    $revision = SteQuotaService::integer($_POST['revision'] ?? null);
                    $result = $service->preview($month, $limit, $lessons, $revision);
                    $previewToken = bin2hex(random_bytes(24));
                    $_SESSION['ste_quota_previews'][$previewToken] = [
                        'month' => $month, 'limit' => $limit, 'lessons' => $lessons, 'version' => $result['version'],
                    ];
                    $_SESSION['ste_quota_previews'] = array_slice($_SESSION['ste_quota_previews'], -10, null, true);
                    $url .= '&preview=' . $previewToken;
                    break;
                case 'confirm':
                    $previewToken = $_POST['preview_token'] ?? '';
                    $draft = $this->draft($previewToken, $month);
                    $service->confirm($month, $draft['limit'], $draft['lessons'], $draft['version'], $actor);
                    unset($_SESSION['ste_quota_previews'][$previewToken]);
                    $_SESSION['ste_quota_message'] = ['text' => 'Distribuição confirmada.', 'success' => true];
                    break;
                case 'review':
                    $reason = $_POST['reason'] ?? '';
                    if (!is_string($reason)) {
                        throw new InvalidArgumentException('Informe o motivo da correção.');
                    }
                    $jobId = SteQuotaService::integer($_POST['job_id'] ?? null);
                    $url .= '&job=' . $jobId;
                    $service->review($jobId, SteQuotaService::integer($_POST['used_faces'] ?? null), $reason, $actor, $month,
                        SteQuotaService::integer($_POST['job_revision'] ?? null));
                    $_SESSION['ste_quota_message'] = ['text' => 'Consumo corrigido no período da impressão.', 'success' => true];
                    break;
                case 'print-block':
                    $value = $_POST['blocked'] ?? '';
                    if ($month !== date('Y-m') || !in_array($value, ['0', '1'], true)) {
                        throw new InvalidArgumentException('Abra o mês atual e escolha uma ação de bloqueio válida.');
                    }
                    $scope = SteQuotaService::integer($_POST['scope_id'] ?? null);
                    $service->setPrintBlock($scope, $value === '1', SteQuotaService::integer($_POST['block_revision'] ?? null), $actor);
                    $feedback = $scope === 0
                        ? ($value === '1' ? 'Bloqueio por cota ativado.' : 'Bloqueio por cota desativado.')
                        : ($value === '1' ? 'Bloqueio manual do professor ativado.' : 'Bloqueio manual do professor removido.');
                    $_SESSION['ste_quota_message'] = ['text' => $feedback, 'success' => true];
                    break;
                default:
                    http_response_code(400);
                    return;
            }
        } catch (DomainException | InvalidArgumentException $error) {
            $_SESSION['ste_quota_message'] = ['text' => $error->getMessage(), 'success' => false];
        }
        header('Location: ' . $url, true, 303);
    }

    private function draft($token, string $month): array
    {
        $draft = is_string($token) ? ($_SESSION['ste_quota_previews'][$token] ?? null) : null;
        if ($draft === null || $draft['month'] !== $month) {
            throw new DomainException('Esta prévia não está disponível. Gere uma nova prévia.');
        }
        return $draft;
    }

    private function page($value): int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,7}\z/', $value) ? (int) $value : 1;
    }
}
