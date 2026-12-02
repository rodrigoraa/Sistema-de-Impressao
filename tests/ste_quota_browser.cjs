// Run with Playwright installed and CHROMIUM_PATH set to a Chromium executable.
// This fixture creates its own SQLite database and never submits a print job.
const assert = require('node:assert/strict');
const { execFileSync, spawn } = require('node:child_process');
const fs = require('node:fs');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const { once } = require('node:events');
const { chromium } = require('playwright');

async function localPort() {
    const listener = net.createServer().listen(0, '127.0.0.1');
    await once(listener, 'listening');
    const { port } = listener.address();
    listener.close();
    await once(listener, 'close');
    return port;
}

async function run() {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ste-quota-browser-'));
    const php = (code) => execFileSync('php', ['-r', code], { cwd: root, encoding: 'utf8' });
    let server;
    let browser;
    try {
        for (const directory of ['config', 'src', 'views', 'public']) {
            fs.cpSync(path.join(__dirname, '..', directory), path.join(root, directory), { recursive: true });
        }
        fs.writeFileSync(path.join(root, '.env'), 'PRINTER_NAME=fixture\nSTE_QUOTA_PRINTER=fixture\n');
        php(`require 'src/Service/Database.php';
            $db = Database::connect();
            $stmt = $db->prepare("INSERT INTO users (name, cpf, role, password) VALUES ('Admin teste', '999', 'admin', :hash)");
            $stmt->bindValue(':hash', password_hash('fixture-password', PASSWORD_DEFAULT));
            $stmt->execute();
            $db->exec("INSERT INTO users (name, cpf, role) VALUES ('Álvaro', '111', 'user'), ('Beatriz', '222', 'user'), ('Segundo admin', '888', 'admin')");`);
        const port = await localPort();
        const base = `http://127.0.0.1:${port}`;
        const quotas = '/admin/ste-quotas';
        server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
            cwd: root,
            stdio: 'ignore',
        });
        for (let attempt = 0; attempt < 40; attempt++) {
            try {
                if ((await fetch(base + '/login')).ok) break;
            } catch {
                if (attempt === 39) throw new Error('O servidor da fixture não abriu.');
            }
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH || undefined });
        const session = await browser.newContext({ baseURL: base, serviceWorkers: 'block' });
        const page = await session.newPage();
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));

        const login = async (target, cpf, password = '') => {
            await target.goto('/login');
            await target.locator('#matricula').fill(cpf);
            if (password) await target.locator('#senha').fill(password);
            await Promise.all([target.waitForURL(base + '/'), target.getByRole('button', { name: 'Entrar' }).click()]);
        };
        const preview = async (target, limit, first, second) => {
            await target.goto(quotas);
            await target.getByLabel('Limite geral de cópias').fill(limit);
            await target.getByLabel('Aulas de Álvaro').fill(first);
            await target.getByLabel('Aulas de Beatriz').fill(second);
            await target.getByRole('button', { name: 'Visualizar distribuição' }).click();
            await target.getByRole('button', { name: 'Confirmar distribuição' }).waitFor();
        };

        const anonymous = await session.request.get(quotas, { maxRedirects: 0 });
        assert.equal(anonymous.status(), 302);
        assert.equal(anonymous.headers().location, '/login');
        const teacher = await (await browser.newContext({ baseURL: base })).newPage();
        await login(teacher, '111');
        assert.equal((await teacher.request.get(quotas)).status(), 403);
        assert.equal((await teacher.request.post(quotas, { form: { action: 'confirm' } })).status(), 403);

        await login(page, '999', 'fixture-password');
        assert.equal((await page.request.post(quotas, { form: { action: 'confirm' } })).status(), 419);
        await page.goto(quotas);
        const controlPanel = page.getByRole('region', { name: 'Controle de impressão' });
        await controlPanel.getByRole('button', { name: 'Ativar bloqueio por cota' }).click();
        await page.getByText('Os envios estão bloqueados até a confirmação da distribuição deste mês.').waitFor();
        await page.getByRole('button', { name: 'Bloquear Álvaro', exact: true }).click();
        await page.getByRole('button', { name: 'Desbloquear Álvaro', exact: true }).waitFor();
        await controlPanel.getByRole('button', { name: 'Desativar bloqueio por cota' }).click();
        await page.getByText('Bloqueio por cota desativado.', { exact: true }).waitFor();
        await page.getByRole('button', { name: 'Desbloquear Álvaro', exact: true }).click();
        await page.getByText('Bloqueio manual do professor removido.', { exact: true }).waitFor();
        await controlPanel.getByText('Alterações recentes dos bloqueios').click();
        assert.equal(await controlPanel.getByRole('listitem').count(), 4);
        await preview(page, '5', '1', '1');
        const staleTab = await session.newPage();
        await preview(staleTab, '99', '1', '1');
        const staleEditor = await session.newPage();
        await staleEditor.goto(quotas);
        await staleEditor.getByLabel('Limite geral de cópias').fill('80');
        assert.equal(php(`require 'src/Service/Database.php'; echo Database::connect()->querySingle('SELECT COUNT(*) FROM ste_quota_periods');`), '0');
        const find = page.getByRole('searchbox', { name: 'Pesquisar professor' });
        await find.fill('alvaro');
        assert(await page.getByRole('rowheader', { name: 'Álvaro' }).isVisible());
        assert.equal(await page.getByRole('rowheader', { name: 'Beatriz' }).isVisible(), false);
        await page.getByRole('button', { name: 'Confirmar distribuição' }).click();
        await page.getByText('Distribuição confirmada.', { exact: true }).waitFor();
        await staleTab.getByRole('button', { name: 'Confirmar distribuição' }).click();
        await staleTab.getByText('Outra redistribuição foi confirmada. Gere uma nova prévia.').waitFor();
        await staleEditor.getByRole('button', { name: 'Visualizar distribuição' }).click();
        await staleEditor.getByText('A distribuição mudou durante a edição. Confira os valores atuais e gere outra prévia.').waitFor();

        php(`require 'src/Service/PrintJobService.php';
            $_ENV['STE_QUOTA_PRINTER'] = $_ENV['PRINTER_NAME'] = 'fixture';
            $jobs = new PrintJobService();
            $id = $jobs->create('111', 'atividade.pdf', null, 'pdf', 1, 1, 'one-sided', 'portrait', 'A4');
            $jobs->markProcessing($id, null, 4, 4);
            $jobs->updateCupsResult($id, ['status_cups' => 'accepted_unverified']);
            $jobs->markCompleted($id, null, 4, 4);`);
        await page.goto('/prints?status=completed');
        await page.getByRole('link', { name: 'Conferir cota da STE' }).click();
        await page.getByRole('heading', { name: 'Cotas da STE' }).waitFor();
        assert.match(page.url(), /[&?]job=1#ste-job-1$/);
        assert.equal(await page.locator('[data-total="used"] strong').textContent(), '4');
        await page.locator('#ste-job-1').getByText('Debitada no aceite').waitFor();
        const staleReview = await session.newPage();
        await staleReview.goto(quotas);
        await staleReview.getByText('Corrigir consumo', { exact: true }).click();
        await staleReview.getByLabel('Faces impressas').fill('0');
        await staleReview.getByRole('textbox', { name: 'Motivo' }).fill('Conferência obsoleta');
        await page.getByText('Corrigir consumo', { exact: true }).click();
        await page.getByLabel('Faces impressas').fill('4');
        await page.getByRole('textbox', { name: 'Motivo' }).fill('Saída física conferida');
        await page.getByRole('button', { name: 'Registrar', exact: true }).click();
        await page.getByText('Consumo corrigido no período da impressão.').waitFor();
        assert.equal(await page.locator('[data-total="used"] strong').textContent(), '4');
        await staleReview.getByRole('button', { name: 'Registrar', exact: true }).click();
        await staleReview.getByText('O resultado desta impressão mudou. Confira o consumo atual antes de corrigir.').waitFor();
        assert.equal(await staleReview.locator('[data-total="used"] strong').textContent(), '4');
        assert.match(await page.locator('[data-teacher="Álvaro"]').textContent(), /Saldo negativo/);
        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForFunction(() => matchMedia('(max-width: 768px)').matches);
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        const layout = await page.evaluate(() => ({
            width: document.documentElement.scrollWidth,
            viewport: innerWidth,
            overflow: Array.from(document.querySelectorAll('.table-responsive, body, main, .panel')).map((element) =>
                [element.className, element.clientWidth, element.scrollWidth, getComputedStyle(element).overflowX]),
            absolute: Array.from(document.querySelectorAll('.visually-hidden')).map((element) =>
                [element.getBoundingClientRect().right, element.offsetParent?.tagName]),
        }));
        assert(layout.width <= layout.viewport, JSON.stringify(layout));

        php(`require 'src/Service/Database.php'; Database::connect()->exec("UPDATE users SET role = 'user' WHERE cpf = '999'");`);
        assert.equal((await page.request.get(quotas)).status(), 403);
        fs.writeFileSync(path.join(root, '.env'), 'PRINTER_NAME=outra-fila\nSTE_QUOTA_PRINTER=fixture\n');
        assert.equal((await page.request.get(quotas)).status(), 404);
        assert.deepEqual(errors, []);
        console.log('Cotas STE no navegador: permissões, CSRF, busca, prévia, concorrência, correção, bloqueios e responsividade: OK');
    } finally {
        if (browser) await browser.close();
        if (server?.exitCode === null) {
            const exited = once(server, 'exit');
            server.kill();
            await exited;
        }
        fs.rmSync(root, { recursive: true, force: true });
    }
}

run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
