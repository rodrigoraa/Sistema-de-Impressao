<?php
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn ($value) => preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', (string) $value);
$percent = static fn (?float $value) => $value === null ? '—' : number_format($value, 1, ',', '.') . '%';
$monthLabel = static fn (string $value) => substr($value, 5, 2) . '/' . substr($value, 0, 4);
$view = $preview !== null && !$editing ? $preview : $dashboard;
$totals = $view['totals'];
$editing = $current && ($preview === null || $editing);
$editValues = $preview ?? $dashboard;
$csrf = $escape($_SESSION['csrf_token']);
$monthUrl = '/admin/ste-quotas?month=' . rawurlencode($month);
$automaticBlock = !empty($printBlocks[0]['blocked']);
$teacherColumns = $current ? 8 : 7;
$summary = [
    'participants' => 'Professores participantes', 'lessons' => 'Total de aulas', 'limit' => 'Limite geral',
    'distributed' => 'Cópias distribuídas', 'used' => 'Cópias utilizadas', 'balance' => 'Saldo geral',
    'percent' => 'Consumo geral',
];
$jobLabels = [
    'pending' => ['Aguardando aceite', 'text-bg-warning'], 'review' => ['Sem aceite verificado', 'text-bg-secondary'],
    'confirmed' => ['Contabilizada', 'text-bg-success'], 'void' => ['Sem débito', 'text-bg-secondary'],
];
$acceptanceLabel = ['Debitada no aceite', 'text-bg-primary'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cotas da STE</title>
    <link rel="icon" href="/favicon.ico?v=2">
    <link rel="stylesheet" href="/css/vendor/bootstrap.min.css">
    <link rel="stylesheet" href="/css/vendor/bootstrap-icons.css">
    <link rel="stylesheet" href="/css/base.css?v=20261117">
    <link rel="stylesheet" href="/css/admin.css?v=20260602">
    <script defer src="/js/ste-quotas.js"></script>
</head>
<body>
<div class="app-shell">
    <header class="app-header">
        <div class="container d-flex justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <img src="/image/logo_escola.png" class="logo" alt="">
                <strong>Painel Administrativo</strong>
            </div>
            <a href="/admin" class="btn btn-outline-secondary btn-sm">Voltar ao painel</a>
        </div>
    </header>

    <main class="container py-4">
        <section class="page-title">
            <div>
                <h1>Cotas da STE</h1>
                <p class="mb-0">Distribuição por quantidade de aulas. Cada face impressa conta como uma cópia.</p>
            </div>
            <form method="get" action="/admin/ste-quotas" class="d-flex align-items-end gap-2">
                <div>
                    <label for="ste-month" class="form-label mb-1">Período</label>
                    <select name="month" id="ste-month" class="form-select">
                        <?php foreach ($months as $value): ?>
                            <option value="<?= $escape($value) ?>" <?= $value === $month ? 'selected' : '' ?>><?= $monthLabel($value) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-outline-primary">Consultar</button>
            </form>
        </section>

        <?php if ($message !== null): ?>
            <div role="status" class="alert alert-<?= $message['success'] ? 'success' : 'danger' ?>"><?= $escape($message['text']) ?></div>
        <?php endif; ?>

        <?php if ($preview !== null && !$editing): ?>
            <div class="alert alert-info" role="status"><strong>Prévia da distribuição.</strong> Confira os novos valores antes de confirmar.</div>
        <?php elseif ($dashboard['period'] === null): ?>
            <div class="alert alert-info">Confirme a primeira distribuição para iniciar a apuração deste mês.</div>
        <?php endif; ?>

        <section aria-label="Indicadores da STE" class="metric-grid">
            <?php foreach ($summary as $key => $label): ?>
                <div class="metric" data-total="<?= $key ?>">
                    <span><?= $label ?></span>
                    <strong class="<?= $key === 'balance' && $totals['balance'] < 0 ? 'text-danger' : '' ?>"><?= $key === 'percent' ? $percent($totals[$key]) : $number($totals[$key]) ?></strong>
                </div>
            <?php endforeach; ?>
        </section>
        <?php if ($totals['unassigned'] > 0): ?>
            <p class="alert alert-warning"><?= $number($totals['unassigned']) ?> cópias aguardam distribuição. Informe aulas para distribuir o limite.</p>
        <?php endif; ?>

        <?php if ($current): ?>
            <section class="panel" aria-labelledby="ste-block-heading">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                    <div>
                        <h2 class="panel-title mb-1" id="ste-block-heading">Controle de impressão</h2>
                        <p class="mb-1">Bloqueio por cota <strong><?= $automaticBlock ? 'ativado' : 'desativado' ?></strong></p>
                        <small class="text-muted">Quando ativado, a STE barra trabalhos que excedem o saldo disponível. Os bloqueios manuais continuam valendo.</small>
                    </div>
                    <form method="post" action="/admin/ste-quotas">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="print-block">
                        <input type="hidden" name="month" value="<?= $escape($month) ?>">
                        <input type="hidden" name="scope_id" value="0">
                        <input type="hidden" name="block_revision" value="<?= (int) ($printBlocks[0]['revision'] ?? 0) ?>">
                        <input type="hidden" name="blocked" value="<?= $automaticBlock ? '0' : '1' ?>">
                        <button class="btn btn-outline-primary"><?= $automaticBlock ? 'Desativar bloqueio por cota' : 'Ativar bloqueio por cota' ?></button>
                    </form>
                </div>
                <?php if ($automaticBlock && $dashboard['period'] === null): ?>
                    <p class="alert alert-warning my-3">Os envios estão bloqueados até a confirmação da distribuição deste mês.</p>
                <?php endif; ?>
                <?php if ($blockHistory): ?>
                    <details class="mt-3">
                        <summary class="text-primary">Alterações recentes dos bloqueios</summary>
                        <ul class="small mt-2 mb-0">
                            <?php foreach ($blockHistory as $entry): ?>
                                <li><?= $escape($entry['professor_name'] ?? 'Bloqueio por cota') ?> · <?= $entry['blocked'] ? 'Ativado' : 'Desativado' ?> · <?= $escape($entry['actor_name'] ?? ('Usuário #' . $entry['actor_id'])) ?> · <?= $escape($entry['created_at']) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="panel">
            <div class="d-flex gap-3 flex-wrap align-items-end justify-content-between mb-3">
                <div>
                    <h2 class="panel-title mb-2">Distribuição por professor</h2>
                    <label for="ste-teacher-search" class="form-label mb-1">Pesquisar professor</label>
                    <input type="search" id="ste-teacher-search" class="form-control" placeholder="Nome do professor" aria-controls="ste-teachers">
                </div>
                <?php if ($editing): ?>
                    <form method="post" action="/admin/ste-quotas" id="ste-distribution" class="d-flex gap-2 flex-wrap align-items-end">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="preview">
                        <input type="hidden" name="month" value="<?= $escape($month) ?>">
                        <input type="hidden" name="revision" value="<?= (int) ($editValues['period']['revision'] ?? 0) ?>">
                        <div>
                            <label for="ste-limit" class="form-label mb-1">Limite geral de cópias</label>
                            <input type="number" name="copy_limit" id="ste-limit" class="form-control" required min="0" step="1" inputmode="numeric" value="<?= $editValues['totals']['limit'] ?>">
                        </div>
                        <button class="btn btn-primary">Visualizar distribuição</button>
                    </form>
                <?php elseif ($preview !== null): ?>
                    <form method="post" action="/admin/ste-quotas" class="d-flex gap-2 flex-wrap">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="confirm">
                        <input type="hidden" name="month" value="<?= $escape($month) ?>">
                        <input type="hidden" name="preview_token" value="<?= $escape($previewToken) ?>">
                        <a href="<?= $escape($monthUrl . '&preview=' . $previewToken . '&edit=1') ?>" class="btn btn-outline-secondary">Editar valores</a>
                        <button class="btn btn-primary">Confirmar distribuição</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table align-middle mb-0" id="ste-teachers">
                    <thead><tr>
                        <th scope="col">Professor</th><th scope="col">Aulas</th><th scope="col">Participação</th>
                        <th scope="col">Cota</th><th scope="col">Utilizadas</th><th scope="col">Saldo</th><th scope="col">Consumo</th>
                        <?php if ($current): ?><th scope="col">Bloqueio manual</th><?php endif; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($view['rows'] as $id => $row): ?>
                        <tr data-teacher="<?= $escape($row['name']) ?>">
                            <th scope="row"><?= $escape($row['name']) ?></th>
                            <td>
                                <?php if ($editing && $row['eligible']): ?>
                                    <input type="number" name="lessons[<?= $id ?>]" form="ste-distribution" required min="0" step="1" inputmode="numeric"
                                        class="form-control form-control-sm" style="min-width:5rem;width:7rem"
                                        aria-label="Aulas de <?= $escape($row['name']) ?>" value="<?= $editValues['rows'][$id]['lessons'] ?>">
                                <?php else: ?>
                                    <?= $number($row['lessons']) ?>
                                <?php endif; ?>
                            </td>
                            <td><?= $percent($row['participation']) ?></td>
                            <td><?= $number($row['quota']) ?></td>
                            <td><?= $number($row['used']) ?></td>
                            <td class="position-relative <?= $row['balance'] < 0 ? 'text-danger fw-bold' : '' ?>">
                                <?= $number($row['balance']) ?>
                                <?php if ($row['balance'] < 0): ?><span class="visually-hidden">Saldo negativo</span><?php endif; ?>
                                <?php if ($current && $automaticBlock && $row['available'] < max(0, $row['balance'])): ?>
                                    <small class="d-block text-muted text-nowrap" title="Os envios que aguardam aceite reservam faces temporariamente."><?= $number($row['available']) ?> para envio</small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $bar = min(100, $row['percent'] ?? 100); ?>
                                <div class="d-flex align-items-center gap-2 text-nowrap">
                                    <div class="progress flex-grow-1" style="width:4rem" aria-hidden="true">
                                        <div class="progress-bar <?= $row['balance'] < 0 ? 'bg-danger' : '' ?>" style="width:<?= (float) $bar ?>%"></div>
                                    </div>
                                    <?= $row['percent'] === null ? 'Sem cota' : $percent($row['percent']) ?>
                                </div>
                            </td>
                            <?php if ($current): ?>
                                <?php $manualBlock = !empty($printBlocks[$id]['blocked']); ?>
                                <td>
                                    <?php if ($row['eligible'] || $manualBlock): ?>
                                        <form method="post" action="/admin/ste-quotas" class="text-nowrap">
                                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                            <input type="hidden" name="action" value="print-block">
                                            <input type="hidden" name="month" value="<?= $escape($month) ?>">
                                            <input type="hidden" name="scope_id" value="<?= (int) $id ?>">
                                            <input type="hidden" name="block_revision" value="<?= (int) ($printBlocks[$id]['revision'] ?? 0) ?>">
                                            <input type="hidden" name="blocked" value="<?= $manualBlock ? '0' : '1' ?>">
                                            <?php if ($manualBlock): ?><span class="badge text-bg-danger me-1">Bloqueado</span><?php endif; ?>
                                            <button class="btn btn-sm <?= $manualBlock ? 'btn-outline-secondary' : 'btn-outline-danger' ?>"
                                                aria-label="<?= $manualBlock ? 'Desbloquear' : 'Bloquear' ?> <?= $escape($row['name']) ?>"><?= $manualBlock ? 'Desbloquear' : 'Bloquear' ?></button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$view['rows']): ?><tr><td colspan="<?= $teacherColumns ?>" class="text-muted">Nenhum professor neste período.</td></tr><?php endif; ?>
                    <tr id="ste-teacher-no-results" hidden><td colspan="<?= $teacherColumns ?>" class="text-muted">Nenhum professor encontrado.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel" id="impressoes">
            <h2 class="panel-title">Impressões da STE no período</h2>
            <p class="small text-muted mb-2">Os trabalhos aceitos pelo CUPS são debitados automaticamente.</p>
            <?php if (!$jobs): ?>
                <p class="text-muted mb-0">Nenhuma impressão registrada nesta página do período.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr><th scope="col">Trabalho</th><th scope="col">Professor</th><th scope="col">Situação</th>
                            <th scope="col">Previstas</th><th scope="col">Utilizadas</th><th scope="col">Conferência</th></tr></thead>
                        <tbody>
                        <?php foreach (array_slice($jobs, 0, 50) as $job): ?>
                            <?php [$label, $badge] = $job['acceptance_debit'] ? $acceptanceLabel : $jobLabels[$job['state']]; ?>
                            <tr id="ste-job-<?= (int) $job['job_id'] ?>">
                                <td>#<?= (int) $job['job_id'] ?> · <?= $escape($job['original_name']) ?><br><small class="text-muted"><?= $escape($job['created_at']) ?></small></td>
                                <td><?= $escape($job['professor_name']) ?></td>
                                <td><span class="badge <?= $badge ?>"><?= $label ?></span>
                                    <?php if ($job['detail']): ?><small class="d-block text-muted"><?= $escape($job['detail']) ?></small><?php endif; ?>
                                </td>
                                <td><?= $number($job['expected_faces']) ?></td>
                                <td><?= $number($job['used_faces']) ?></td>
                                <td>
                                    <?php if ($job['can_review']): ?>
                                        <details>
                                            <summary class="text-primary">Corrigir consumo</summary>
                                            <form action="/admin/ste-quotas" method="post" class="mt-2">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                <input type="hidden" name="action" value="review">
                                                <input type="hidden" name="month" value="<?= $escape($month) ?>">
                                                <input type="hidden" name="job_id" value="<?= (int) $job['job_id'] ?>">
                                                <input type="hidden" name="job_revision" value="<?= (int) $job['revision'] ?>">
                                                <label class="form-label mb-1">Faces impressas
                                                    <input name="used_faces" type="number" min="0" step="1" required class="form-control form-control-sm"
                                                        value="<?= in_array($job['state'], ['pending', 'review'], true) ? '' : (int) $job['used_faces'] ?>">
                                                </label>
                                                <label class="form-label d-block mb-2">Motivo
                                                    <input name="reason" type="text" required maxlength="1000" class="form-control form-control-sm">
                                                </label>
                                                <button class="btn btn-outline-primary btn-sm">Registrar</button>
                                            </form>
                                        </details>
                                    <?php else: ?>
                                        <span class="text-muted">Envio em andamento</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <div class="d-flex gap-3 mt-2">
                <?php if ($jobPage > 1): ?><a href="<?= $escape($monthUrl) ?>&amp;jobs_page=<?= $jobPage - 1 ?>#impressoes">Anterior</a><?php endif; ?>
                <?php if (count($jobs) > 50): ?><a href="<?= $escape($monthUrl) ?>&amp;jobs_page=<?= $jobPage + 1 ?>#impressoes">Próxima</a><?php endif; ?>
            </div>
        </section>

        <section class="panel" id="auditoria">
            <h2 class="panel-title">Histórico de alterações</h2>
            <?php if (!$audit): ?>
                <p class="text-muted mb-0">Nenhuma alteração registrada nesta página do período.</p>
            <?php endif; ?>
            <ul class="list-group list-group-flush">
                <?php foreach (array_slice($audit, 0, 50) as $entry): ?>
                    <?php
                    $before = json_decode($entry['old_values'], true);
                    $after = json_decode($entry['new_values'], true);
                    $distribution = $entry['action'] === 'distribution';
                    $actorName = $entry['actor_name'] ?? ($entry['actor_id'] === null ? 'Sistema' : 'Usuário #' . $entry['actor_id']);
                    ?>
                    <li class="list-group-item px-0">
                        <div class="d-flex flex-wrap gap-2 justify-content-between">
                            <strong><?= $distribution ? 'Distribuição confirmada' : 'Impressão #' . (int) $entry['job_id'] ?></strong>
                            <small class="text-muted"><?= $escape($actorName) ?> · <?= $escape($entry['created_at']) ?></small>
                        </div>
                        <?php if ($distribution): ?>
                            <div>Limite geral de <?= $before['limit'] === null ? '—' : $number($before['limit']) ?> para <?= $number($after['limit']) ?></div>
                            <details class="mt-1">
                                <summary class="text-primary">Aulas e cotas alteradas</summary>
                                <ul class="small mb-0">
                                <?php foreach ($after['allocations'] as $id => $values): ?>
                                    <?php $previous = $before['allocations'][$id] ?? ['lessons' => 0, 'quota' => 0]; ?>
                                    <?php if ($previous !== $values): ?>
                                        <li><?= $escape($dashboard['rows'][$id]['name'] ?? ('Professor #' . $id)) ?> · Aulas de <?= $number($previous['lessons']) ?> para <?= $number($values['lessons']) ?> · Cota de <?= $number($previous['quota']) ?> para <?= $number($values['quota']) ?></li>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                </ul>
                            </details>
                        <?php else: ?>
                            <?php $beforeLabel = !empty($before['acceptance_debit']) ? $acceptanceLabel[0] : ($jobLabels[$before['state']][0] ?? $before['state']); ?>
                            <?php $afterLabel = !empty($after['acceptance_debit']) ? $acceptanceLabel[0] : ($jobLabels[$after['state']][0] ?? $after['state']); ?>
                            <div><?= $escape($beforeLabel) ?> → <?= $escape($afterLabel) ?> · Faces de <?= $number($before['faces']) ?> para <?= $number($after['faces']) ?></div>
                            <small class="text-muted"><?= $escape($entry['reason']) ?></small>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="d-flex gap-3 mt-2">
                <?php if ($auditPage > 1): ?><a href="<?= $escape($monthUrl) ?>&amp;audit_page=<?= $auditPage - 1 ?>#auditoria">Anterior</a><?php endif; ?>
                <?php if (count($audit) > 50): ?><a href="<?= $escape($monthUrl) ?>&amp;audit_page=<?= $auditPage + 1 ?>#auditoria">Próxima</a><?php endif; ?>
            </div>
        </section>
    </main>
</div>
</body>
</html>
