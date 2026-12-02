<?php

require_once __DIR__ . '/../src/Service/PrintJobService.php';
require_once __DIR__ . '/../src/Service/SteQuotaService.php';
require_once __DIR__ . '/../src/Service/CupsService.php';

function quotaExpect($actual, $expected, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($message . ': ' . var_export($actual, true));
    }
}

function quotaReject(Closure $operation, string $exception): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        quotaExpect(get_class($error), $exception, 'Tipo de erro inesperado');
        return;
    }
    throw new RuntimeException('A operação deveria falhar');
}

$db = new SQLite3(':memory:');
$db->enableExceptions(true);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE usage (id INTEGER PRIMARY KEY, user TEXT, pages INTEGER, file TEXT, created_at TEXT)');
$db->exec("INSERT INTO usage VALUES (1, '111', 999, 'legado.pdf', '2026-01-01')");
Database::ensureSchema($db);
Database::ensureSchema($db);
quotaExpect((int) $db->querySingle('SELECT SUM(pages) FROM usage'), 999, 'Migração deve preservar o legado');

quotaExpect(SteQuotaService::allocate(2, [3 => 1, 1 => 1, 2 => 1, 4 => 0]), [3 => 0, 1 => 1, 2 => 1, 4 => 0], 'Empates pelo ID');
quotaExpect(SteQuotaService::allocate(2000, [1 => 16, 2 => 300]), [1 => 101, 2 => 1899], 'Distribuição proporcional');
quotaExpect(SteQuotaService::allocate(2000, [1 => 0, 2 => 0]), [1 => 0, 2 => 0], 'Sem aulas');
quotaExpect(array_sum(SteQuotaService::allocate(1234567, [1 => 49, 2 => 70, 3 => 145])), 1234567, 'Soma exata');
quotaExpect(SteQuotaService::allocate(PHP_INT_MAX, [1 => 2, 2 => 2]), [1 => intdiv(PHP_INT_MAX, 2) + 1, 2 => intdiv(PHP_INT_MAX, 2)],
    'Restos exatos mesmo quando o produto intermediário ultrapassa o maior inteiro');
foreach ([-1, '1.5', '1e2', [], (string) PHP_INT_MAX . '0'] as $invalid) {
    quotaReject(fn () => SteQuotaService::integer($invalid), InvalidArgumentException::class);
}

$_ENV['STE_QUOTA_PRINTER'] = 'ste-fixture';
$_ENV['PRINTER_NAME'] = 'ste-fixture';
$db->exec("INSERT INTO users (name, cpf, role) VALUES ('Ana', '111', 'user'), ('Bia', '222', 'user'), ('Caio', '333', 'user'), ('Admin', '999', 'admin')");
$service = new SteQuotaService($db);
$month = date('Y-m');
quotaReject(fn () => $service->administrator('111'), DomainException::class);
$admin = $service->administrator('999');
$preview = $service->preview($month, '5', [1 => '1', 2 => '1', 3 => '0']);
quotaExpect($preview['totals']['distributed'], 5, 'A prévia calcula a distribuição');
quotaExpect($service->dashboard($month)['period'], null, 'Prévia não grava');
$service->confirm($month, '5', [1 => '1', 2 => '1', 3 => '0'], $preview['version'], $admin);
quotaReject(fn () => $service->confirm($month, '5', [1 => '1', 2 => '1', 3 => '0'], $preview['version'], $admin), DomainException::class);
quotaReject(fn () => $service->preview($month, 99, [1 => 1, 2 => 1, 3 => 0], 0), DomainException::class);

$jobs = new PrintJobService($db);
$create = fn ($cpf, $printer) => $jobs->create($cpf, 'atividade.pdf', null, 'pdf', 2, 1, 'one-sided', 'portrait', 'A4', ['printer' => $printer]);
$id = $create('111', 'ste-fixture');
$other = $create('111', 'outra-fila');
$adminJob = $create('999', 'ste-fixture');
$jobs->markProcessing($id, null, 2, 4);
$jobs->updateCupsResult($id, ['status_cups' => 'accepted', 'job_id' => 'ste-fixture-42']);
quotaExpect($service->dashboard($month)['totals']['used'], 4, 'O aceite debita antes da saída física');
$jobs->markCompleted($id, null, 2, 4);
$jobs->updateCupsResult($id, ['status_cups' => 'accepted', 'job_id' => 'ste-fixture-42']);
quotaExpect($service->dashboard($month)['totals']['used'], 4, 'Retorno repetido do CUPS não duplica o débito');
quotaExpect((int) $db->querySingle('SELECT COUNT(*) FROM ste_quota_jobs'), 1, 'Isolamento da fila e do beneficiário');
$evidence = ['state' => 'completed', 'faces' => 4, 'reason' => 'job-completed-successfully'];
$service->recordEvidence($id, 'ste-fixture-42', $evidence + ['key' => 'outro-trabalho']);
quotaExpect($service->jobs($month)[0]['acceptance_debit'], 1, 'ID de fila reutilizado não confirma outro trabalho');
$evidence['key'] = $service->jobKey($id);
$service->recordEvidence($id, 'ste-fixture-42', $evidence);
$service->recordEvidence($id, 'ste-fixture-42', $evidence);
quotaExpect($service->dashboard($month)['totals']['used'], 4, 'Cobrança idempotente');
quotaExpect($service->dashboard($month)['rows'][1]['balance'], -1, 'Saldo negativo individual');

$new = $service->preview($month, 6, [1 => 1, 2 => 3, 3 => 0]);
$service->confirm($month, 6, [1 => 1, 2 => 3, 3 => 0], $new['version'], $admin);
quotaExpect($service->dashboard($month)['rows'][1]['quota'], 2, 'Novo limite e novas aulas recalculam as cotas');
quotaExpect($service->dashboard($month)['totals']['used'], 4, 'Redistribuição preserva o consumo');
$jobs->adjustAccounting($id, 2, 'Saída parcial conferida', '999');
quotaExpect($service->dashboard($month)['totals']['used'], 4, 'Ajuste do relatório legado não confirma nem altera a cota STE');
$jobRevision = (int) $service->jobs($month)[0]['revision'];
$service->review($id, 2, 'Saída parcial conferida', $admin, $month, $jobRevision);
quotaExpect($service->dashboard($month)['totals']['used'], 2, 'Conferência explícita atualiza a cota');
quotaReject(fn () => $service->review($id, 0, 'Formulário desatualizado', $admin, $month, $jobRevision), DomainException::class);
$jobs->markCanceled($id, '999');
quotaExpect($service->dashboard($month)['totals']['used'], 2, 'Cancelamento posterior preserva saída já comprovada');
$service->review($id, 0, 'Estorno após verificar a saída', $admin);
quotaExpect($service->dashboard($month)['totals']['used'], 0, 'Correção motivada permite estorno');
quotaExpect((int) $db->querySingle('SELECT COUNT(*) FROM print_jobs'), 3, 'Histórico de impressões preservado');
quotaExpect($db->querySingle('PRAGMA foreign_key_check'), null, 'Integridade referencial');

$partial = $create('111', 'ste-fixture');
$jobs->markProcessing($partial, null, 2, 4);
$jobs->updateCupsResult($partial, ['status_cups' => 'accepted', 'job_id' => 'ste-fixture-43']);
$jobs->markCompleted($partial, null, 2, 4);
$key = $service->jobKey($partial);
$output = <<<IPP
    Received 123 bytes in response
        job-name (nameWithoutLanguage) = {$key}
        job-state (enum) = completed
        job-state-reasons (1setOf keyword) = job-completed-successfully,queued-in-device
        job-impressions-completed (integer) = 4
    IPP;
quotaExpect(CupsService::parseQuotaJobEvidence($output, 'wrong-key'), null, 'A resposta de outro trabalho deve ser ignorada');
$service->reconcile(fn (array $job) => CupsService::parseQuotaJobEvidence($output, $job['job_key']));
quotaExpect($service->jobs($month)[0]['acceptance_debit'], 1, 'Saída inconclusiva mantém o débito no aceite');
quotaExpect($service->dashboard($month)['totals']['used'], 4, 'Saída inconclusiva não exige confirmação para debitar');
quotaReject(fn () => $service->review($partial, 2, 'Parcial conferida', 1), DomainException::class);
$service->review($partial, 2, 'Parcial conferida', $admin);
$db->exec("UPDATE users SET cpf = '444' WHERE id = 1");
quotaExpect($service->dashboard($month)['rows'][1]['used'], 2, 'Alterar CPF não muda atribuição');
$db->exec("INSERT INTO users (name, cpf, role) VALUES ('Novo cadastro', '111', 'user')");
$original = $jobs->findVisible($partial, '999', true);
quotaExpect($jobs->findVisible($partial, '111'), null, 'O novo dono do CPF não herda acesso aos trabalhos rastreados');
quotaExpect($jobs->findVisible($partial, '444')['id'], $partial, 'O professor conserva acesso depois de atualizar o CPF');
quotaExpect(in_array($partial, array_column($jobs->listForUser('111'), 'id'), true), false, 'A lista respeita o vínculo original');
quotaExpect(in_array($partial, array_column($jobs->listForUser('444'), 'id'), true), true, 'O histórico acompanha o cadastro');
quotaReject(fn () => $jobs->reprintUser($original, '111', false), DomainException::class);
quotaExpect($jobs->reprintUser($original, '999', true), '444', 'A reimpressão resolve o CPF pelo ID original');
$reprint = $jobs->create('444', 'Reimpressão', null, 'pdf', 2, 1, 'one-sided', 'portrait', 'A4', ['reprint_of' => $partial]);
quotaExpect($service->originalTeacher($reprint)['professor_id'], 1, 'A reimpressão preserva o ID após mudança de CPF');
$db->exec('DELETE FROM users WHERE id = 1');
$afterDeletion = $service->preview($month, 6, [2 => 3, 3 => 0, 5 => 0]);
$service->confirm($month, 6, [2 => 3, 3 => 0, 5 => 0], $afterDeletion['version'], $admin);
quotaExpect($service->dashboard($month)['rows'][1]['used'], 2, 'Excluir cadastro preserva consumo e nome históricos');
quotaExpect($service->dashboard($month)['rows'][1]['quota'], 0, 'Redistribuição remove a cota do cadastro excluído');

$previousMonth = date('Y-m', strtotime('first day of last month'));
quotaExpect($service->dashboard($previousMonth)['totals']['used'], 0, 'O saldo e o consumo pertencem ao mês do trabalho');
quotaReject(fn () => $service->preview($previousMonth, 6, [2 => 3, 3 => 0]), InvalidArgumentException::class);
$audit = $service->history($month);
quotaExpect(json_decode($audit[0]['old_values'], true)['allocations'][1]['quota'], 2, 'Auditoria preserva a cota anterior');
quotaExpect(json_decode($audit[0]['new_values'], true)['allocations'][1]['quota'], 0, 'Auditoria registra a nova cota');
quotaExpect($audit[0]['actor_id'], $admin, 'Auditoria identifica autor');

quotaExpect($service->printBlocks(), [], 'Bloqueios começam desligados');
quotaReject(fn () => $service->setPrintBlock(0, true, 0, 2), DomainException::class);
$service->setPrintBlock(2, true, 0, $admin);
$manualRevision = $service->printBlocks()[2]['revision'];
$manual = $create('222', 'ste-fixture');
quotaReject(fn () => $jobs->markProcessing($manual, null, 1, 1), SteQuotaBlockedException::class);
quotaExpect($jobs->findVisible($manual, '222')['status'], 'queued', 'Bloqueio desfaz a transição antes do envio');
$elsewhere = $create('222', 'outra-fila');
$jobs->markProcessing($elsewhere, null, 99, 99);
quotaExpect($jobs->findVisible($elsewhere, '222')['status'], 'processing', 'Bloqueio é exclusivo da STE');
quotaReject(fn () => $service->setPrintBlock(2, false, 0, $admin), DomainException::class);
$service->setPrintBlock(0, true, 0, $admin);
$service->setPrintBlock(2, false, $manualRevision, $admin);
quotaReject(fn () => $service->assertCanSend($manual, 1, true, '2099-01'), SteQuotaBlockedException::class);
quotaReject(fn () => $jobs->markProcessing($manual, null, 1, PHP_INT_MAX * 3), InvalidArgumentException::class);
quotaReject(fn () => $jobs->markProcessing($manual, null, 1, 1, false), SteQuotaBlockedException::class);
$unlinked = $create('fora-do-cadastro', 'ste-fixture');
quotaReject(fn () => $jobs->markProcessing($unlinked, null, 100, 100), SteQuotaBlockedException::class);
$jobs->markProcessing($adminJob, null, 100, 100);
quotaExpect($jobs->findVisible($adminJob, '999')['status'], 'processing', 'Impressão do próprio administrador não usa cota de professor');

$firstSend = $create('222', 'ste-fixture');
$jobs->markProcessing($firstSend, null, 4, 4);
$secondSend = $create('222', 'ste-fixture');
quotaReject(fn () => $jobs->markProcessing($secondSend, null, 3, 3), SteQuotaBlockedException::class);
$jobs->markProcessing($secondSend, null, 2, 2);
quotaExpect($service->dashboard($month)['rows'][2]['available'], 0, 'Pendências reservam o saldo sem debitar consumo');
$jobs->updateCupsResult($firstSend, ['status_cups' => 'preflight_failed']);
$jobs->markFailed($firstSend, null, 4, 4, 'Sem envio');
quotaExpect($service->dashboard($month)['rows'][2]['available'], 4, 'Falha comprovada sem saída libera reserva');
$jobs->markCompleted($secondSend, null, 2, 2);
$service->review($secondSend, 1, 'Saída parcial', $admin);
quotaExpect($service->dashboard($month)['rows'][2]['available'], 5, 'Conferência substitui a reserva pelo consumo real');
quotaExpect(count($service->printBlockHistory()), 3, 'Alterações de bloqueio ficam auditadas');
$service->setPrintBlock(0, false, $service->printBlocks()[0]['revision'], $admin);
$overLimit = $create('222', 'ste-fixture');
$jobs->markProcessing($overLimit, null, 50, 50);
quotaExpect($jobs->findVisible($overLimit, '222')['status'], 'processing', 'Desativar a chave geral volta a permitir excedentes');
$jobs->updateCupsResult($overLimit, ['status_cups' => 'preflight_failed']);
$jobs->markFailed($overLimit, null, 50, 50, 'Não enviado');

$legacyJob = $create('222', 'ste-fixture');
$jobs->markProcessing($legacyJob, null, 3, 3);
$jobs->markCompleted($legacyJob, null, 3, 3);
$db->exec("UPDATE print_jobs SET status_cups = 'accepted', cups_job_id = 'ste-fixture-44' WHERE id = {$legacyJob}");
$service->transaction(fn () => $service->outcome($legacyJob, false, 'Legado em conferência'));
$timedOut = $create('222', 'ste-fixture');
$jobs->markProcessing($timedOut, null, 1, 1);
$jobs->markFailed($timedOut, null, 1, 1, 'Espera pela saída expirou');
$db->exec("UPDATE print_jobs SET status_cups = 'timeout', return_code = 0, cups_job_id = 'ste-fixture-45' WHERE id = {$timedOut}");
$service->setPrintBlock(0, true, $service->printBlocks()[0]['revision'], $admin);
$tooMany = $create('222', 'ste-fixture');
quotaReject(fn () => $jobs->markProcessing($tooMany, null, 2, 2), SteQuotaBlockedException::class);
$service->setPrintBlock(0, false, $service->printBlocks()[0]['revision'], $admin);
$manualLegacyJob = $create('222', 'ste-fixture');
$jobs->markProcessing($manualLegacyJob, null, 7, 7);
$jobs->markCompleted($manualLegacyJob, null, 7, 7);
$db->exec("UPDATE print_jobs SET status_cups = 'accepted' WHERE id = {$manualLegacyJob}");
$service->review($manualLegacyJob, 0, 'Estorno manual anterior', $admin);
$usedBeforeRecovery = $service->dashboard($month)['totals']['used'];
$service->reconcile(null);
$service->reconcile(null);
quotaExpect($service->dashboard($month)['totals']['used'], $usedBeforeRecovery + 4, 'Recupera aceite antigo, inclusive após timeout, e preserva estorno manual');
$jobs->markCanceled($legacyJob, '999');
$jobs->updateCupsResult($legacyJob, ['status_cups' => 'accepted']);
quotaExpect($jobs->findVisible($legacyJob, '222')['status_cups'], 'failed_or_canceled', 'Retorno atrasado não sobrescreve cancelamento confirmado');
quotaExpect($service->dashboard($month)['totals']['used'], $usedBeforeRecovery + 4, 'Cancelamento sem informação de saída preserva o débito');
$canceledEvidence = ['key' => $service->jobKey($legacyJob), 'state' => 'canceled', 'faces' => 0, 'reason' => 'job-canceled-by-user'];
$service->reconcile(fn (array $job) => $job['job_id'] === $legacyJob ? $canceledEvidence : null);
$service->recordEvidence($legacyJob, 'ste-fixture-44', $canceledEvidence);
quotaExpect($service->dashboard($month)['totals']['used'], $usedBeforeRecovery + 1, 'Estorno automático com zero faces é idempotente');

echo "Cotas STE: rateio, migração, concorrência, consumo, auditoria e bloqueios: OK\n";
