# Sistema de Impressão

## Requisitos
- PHP 8+ com extensão `sqlite3` habilitada
- Linux: `lp`/CUPS com `cupsfilter`, `libreoffice`, fontes compatíveis com Microsoft Office e ImageMagick recomendado para imagens/PNG
- Windows: SumatraPDF para enviar PDFs à impressora e LibreOffice para DOC/DOCX
- Permissão de escrita em `storage/`

## Deploy (Apache)
1. Aponte o DocumentRoot para `public/` (recomendado) **ou** mantenha o DocumentRoot na raiz e use o `.htaccess` da raiz.
2. Garanta que `mod_rewrite` esteja habilitado.

## Primeira execução
- Acesse `/setup` para criar o primeiro usuário administrador.
- Depois faça login em `/login` e crie os demais usuários em `/admin/users`.

## Fila persistente de impressão

Quando a impressora está indisponível, **Deixar na fila** guarda o trabalho para envio automático pelo servidor Linux.
O professor pode cancelar em **Meus envios** enquanto o trabalho continua pendente.
Use o [passo a passo de instalação da fila](docs/instalacao-fila-impressao.md) para ativar o worker no systemd.

## Cotas de cópias da STE

O módulo administrativo é habilitado no `.env` da instalação da STE. Defina `STE_QUOTA_PRINTER` com o mesmo nome de `PRINTER_NAME` somente se a fila for de uso exclusivo da STE. Em **Painel administrativo → Cotas da STE**, informe o limite mensal e as aulas dos professores, visualize a distribuição e confirme. A apuração começa com a primeira confirmação do mês. O período é o mês do início do envio à impressora, inclusive para trabalhos que aguardaram na fila interna. Na virada do mês, confirme uma nova distribuição. O histórico dos meses anteriores continua disponível.

A cota usa faces impressas como unidade. Por exemplo, duas faces em uma folha frente e verso gastam duas cópias. O aceite do CUPS debita automaticamente a quantidade prevista, inclusive para trabalhos que ficaram em conferência com aceite registrado. O estado **Debitada no aceite** indica a origem do débito. Com acompanhamento IPP validado, cancelamentos e falhas com zero faces comprovadas são estornados automaticamente. Para exceções, **Corrigir consumo** permite ajustar a quantidade no painel, com motivo registrado na auditoria. **Corrigir acumulado do relatório** atualiza o relatório de impressão.

Em **Controle de impressão**, o administrador pode ativar ou desativar o bloqueio por cota a qualquer momento. Na coluna **Bloqueio manual**, use **Bloquear** para impedir os envios de um professor mesmo com saldo. Ao usar **Desbloquear**, a regra por cota continua valendo se estiver ativa. Os controles começam desativados e permanecem como você os deixou entre os meses. Com o bloqueio por cota ativo, confirme a distribuição do mês para liberar envios dentro do saldo. A tentativa de envio reserva faces até o aceite ou o encerramento da tentativa. Se faltarem apenas faces reservadas, um trabalho já na fila aguarda enquanto os demais podem seguir. Um trabalho barrado aparece no histórico com o motivo e pode ser reenviado quando estiver liberado.

Veja a [ativação e verificação do acompanhamento por IPP](docs/instalacao-fila-impressao.md#habilitar-cotas-na-ste). As regressões usam dados isolados. Execute `php tests/ste_quota_regression.php` e, com Playwright e Chromium disponíveis, `node tests/ste_quota_browser.cjs`.

## Configuração
Você pode configurar via `config/config.php` ou criando um arquivo `.env` na raiz do projeto:

```env
PRINTER_NAME=kyocera-escola
UPLOAD_PATH=/var/www/impressao/storage/uploads
SHARE_TARGET_PATH=/var/www/impressao/storage/share-target
PRINT_TEMP_PATH=/var/www/impressao/storage/print-temp
MAX_UPLOAD_BYTES=104857600
PRINT_PREVIEW_MAX_SHEETS=3
PRINT_PREVIEW_AUTO_MAX_SHEETS=20
PRINT_PREVIEW_AUTO_MAX_BYTES=10485760
PRINT_PREVIEW_MAX_BYTES=52428800
PRINT_PREVIEW_TTL_SECONDS=1800
PRINT_PREVIEW_TIMEOUT_SECONDS=30
CUPSFILTER_PATH=/usr/sbin/cupsfilter
PDFTOPDF_PATH=/usr/lib/cups/filter/pdftopdf
LOG_PATH=/var/www/impressao/storage/logs/app.log
APP_TIMEZONE=America/Cuiaba
LIBREOFFICE_PATH=C:\Program Files\LibreOffice\program\soffice.exe
SUMATRA_PATH=C:\Program Files\SumatraPDF\SumatraPDF.exe
IMAGEMAGICK_PATH=/usr/bin/convert
PRINT_JOB_WAIT_FOR_COMPLETION=0
PRINT_JOB_WAIT_SECONDS=120
PRINT_JOB_AFTER_QUEUE_MONITOR_SECONDS=45
PRINT_JOB_IDLE_CONFIRM_SECONDS=6
```

## Disponibilidade da impressora

O envio exige uma consulta saudável ao equipamento, além da fila CUPS. Impressora desligada ou sem comunicação, falta de papel, atolamento, toner vazio, tampa aberta, estado parado e falhas impeditivas desativam o botão e bloqueiam o envio no servidor. O aviso aparece no topo e junto ao botão. Toner/tinta baixos geram aviso sem impedir uma impressão ainda possível.

No Linux, instale `cups-ipp-utils` (comando `ipptool`). A URI IPP/IPPS/HTTP da fila é consultada diretamente. Para filas `socket://` ou `lpd://`, o sistema testa o transporte da fila e consulta `ipp://MESMO_HOST:631/ipp/print`. Se o equipamento tiver outro endpoint, configure `PRINTER_STATUS_URI=ipp://IP_DA_IMPRESSORA:631/ipp/print` (ou a URI IPPS correta). Essa URI deve consultar o equipamento físico. Dispositivos USB ou outras conexões precisam de uma URI de status configurada. A detecção dos motivos depende dos estados informados pelo equipamento; estado não confirmado bloqueia o envio e pede auxílio da TI.

A conexão de rede tem limite padrão de 2 segundos (`PRINTER_CONNECT_TIMEOUT_SECONDS`, 1–5), a consulta IPP tem limite padrão de 5 segundos (`IPP_DIAGNOSTIC_TIMEOUT_SECONDS`, 1–30) e os comandos têm limite de execução. A interface consulta a cada 10 segundos, ao voltar à página e antes do envio; erros e estado vencido bloqueiam até recuperação. Consultas não enviam trabalhos de impressão. Uma falha surgida depois do envio continua sujeita ao acompanhamento CUPS; o diagnóstico não garante saída física de cada folha.

## Pré-visualização fiel da impressão

O arquivo é enviado uma única vez para uma pasta temporária fora de `public/`. O navegador recebe somente um token aleatório associado ao usuário e à sessão; contagem de páginas, mudanças de configuração e prévias seguintes usam esse token, sem reenviar o arquivo completo. O token não contém caminho de arquivo e expira por padrão em 30 minutos.

A prévia é um PDF montado primeiro pelo filtro `pdftopdf`, com a mesma ordem `number-up-layout=lrtb` usada pela impressão. Se esse filtro não estiver disponível ou falhar, o sistema tenta `cupsfilter` e depois o N-up nativo do Ghostscript. Ela respeita 1, 2, 4 ou 8 páginas por lado. A prévia é completa automaticamente quando a seleção resulta em até 20 páginas do PDF de impressão e o PDF preparado tem até 10 MiB. Para documentos maiores, começa com uma amostra de 3 lados e mostra **Ver prévia completa**. Seleções como `1,3-5` são aplicadas antes do N-up e da decisão de amostrar. A interface indica se a prévia está completa ou quantas páginas da amostra estão visíveis.

DOC/DOCX, TXT e imagens reutilizam o PDF convertido enquanto papel, orientação e margens de conversão permanecerem iguais. Os arquivos ficam em `PRINT_TEMP_PATH`, possuem nomes imprevisíveis, são removidos após a impressão ou por TTL e também podem ser limpos no painel administrativo. Nenhum arquivo temporário fica em sessão ou em diretório público.

A completa solicitada pelo professor inclui todas as páginas selecionadas, com o mesmo N-up da impressão, e tem cache separado da amostra. O timeout de geração continua em 30 segundos; a transferência é limitada a 50 MiB. Se a completa falhar, a amostra permanece disponível. Os limites são configuráveis pelas variáveis `PRINT_PREVIEW_AUTO_MAX_SHEETS`, `PRINT_PREVIEW_AUTO_MAX_BYTES`, `PRINT_PREVIEW_MAX_SHEETS`, `PRINT_PREVIEW_MAX_BYTES` e `PRINT_PREVIEW_TIMEOUT_SECONDS`.

No navegador, PDF.js legacy 6.5.438 renderiza uma página por vez em canvas, ajustada à largura, com navegação e ícone de ampliar. Isso evita cortes do leitor PDF embutido no Safari. Os assets são locais, com licença e origem em `public/js/vendor/pdfjs-6.5.438/SOURCE.txt`; não há Node ou npm exigido no servidor de produção. Apache e o roteador PHP incluem MIME para `.mjs` e `.wasm`. Se o visualizador falhar, a página aparece automaticamente como PNG do mesmo PDF já preparado: Poppler (`pdftoppm`/`pdftocairo`) ou Ghostscript rasteriza somente a página solicitada, com limite de dimensão e timeout. As imagens ficam no cache temporário privado do upload, exigem sessão e CSRF e são removidas com o token. O link de abertura no navegador é usado apenas se os dois caminhos falharem.

A prévia é assíncrona e não altera o documento da impressão física. A impressão continua enviando o PDF preparado ao CUPS e aplicando `number-up` somente no comando `lp`; portanto não há dupla aplicação de N-up. Se a prévia falhar ou atingir o timeout, o usuário recebe um aviso amigável e ainda pode imprimir depois que upload e validações obrigatórias terminarem.

Não foi introduzida biblioteca ou framework novo. `cupsfilter` pertence ao pacote `cups`; `pdftopdf` é fornecido por `cups-filters`. Para limitar PDFs grandes às páginas da amostra, o sistema usa o primeiro mecanismo disponível entre `qpdf`, Ghostscript e `pdfseparate`/`pdfunite` do Poppler.

Verificação recomendada no Ubuntu:

```bash
command -v lp cupsfilter libreoffice pdfinfo pdfseparate pdfunite
test -x /usr/lib/cups/filter/pdftopdf && echo "pdftopdf disponível"
command -v qpdf || command -v gs
sudo apt update
sudo apt install cups cups-filters libreoffice poppler-utils qpdf ghostscript
sudo install -d -o www-data -g www-data -m 0700 /var/www/impressao/storage/print-temp
```

`qpdf` pode ser substituído por `ghostscript`; não é necessário instalar ambos. Depois do deploy, valide uma amostra sem enviar trabalho físico:

```bash
sudo -u www-data /usr/lib/cups/filter/pdftopdf 1 www-data preview 1 "number-up=2 number-up-layout=lrtb media=A4 fit-to-page=true" arquivo-teste.pdf > /tmp/preview-teste.pdf
pdfinfo /tmp/preview-teste.pdf
```

## Compartilhar arquivos direto do WhatsApp, iPhone e Android

O sistema também funciona como PWA e pode receber arquivos pelo menu "Compartilhar" de outros aplicativos, como WhatsApp, visualizador de PDF, galeria e gerenciadores de arquivo.

Para esse fluxo funcionar corretamente:

- O site precisa estar publicado com HTTPS.
- O usuário precisa instalar o sistema como PWA na tela inicial do celular.
- No iPhone, abra o site pelo Safari, toque em "Compartilhar" e depois em "Adicionar à Tela de Início".
- O compartilhamento direto só funciona corretamente quando o sistema está instalado como PWA.
- O suporte pode variar conforme a versão do iOS/Safari.
- Caso o PWA não apareça no menu de compartilhamento do iPhone, use o upload manual do sistema como alternativa.

Formatos aceitos no compartilhamento:

- PDF: `application/pdf`
- DOC: `application/msword`
- DOCX: `application/vnd.openxmlformats-officedocument.wordprocessingml.document`
- PNG: `image/png`
- JPG/JPEG: `image/jpeg`
- WEBP: `image/webp`
- TXT: `text/plain`

O arquivo compartilhado é salvo primeiro em `storage/share-target/`, fora da pasta pública. Ele abre uma tela de confirmação antes de imprimir. A impressão não é feita automaticamente ao receber o compartilhamento. Ao confirmar, o sistema move o arquivo para o fluxo normal de upload/impressão; ao cancelar, remove o arquivo temporário.

Teste manual no Android:

1. Abrir o site no Chrome.
2. Instalar o PWA.
3. Abrir um PDF ou imagem no WhatsApp.
4. Tocar em compartilhar.
5. Escolher o Sistema de Impressão.
6. Confirmar se a tela de confirmação abre com o arquivo anexado.

Teste manual no iPhone:

1. Abrir o site no Safari.
2. Tocar em compartilhar.
3. Escolher "Adicionar à Tela de Início".
4. Abrir um arquivo no WhatsApp.
5. Tocar em compartilhar.
6. Verificar se o PWA aparece como opção.
7. Caso apareça, enviar o arquivo para o sistema.
8. Caso não apareça, documentar que depende do suporte do iOS e usar upload manual.

## Auditoria e diagnóstico de impressão
- Cada tentativa fica registrada em `print_jobs`, inclusive falhas de pré-validação, envio inválido, erro no CUPS, tempo esgotado e falha no `lp`.
- Por padrão, `PRINT_JOB_WAIT_FOR_COMPLETION=0` libera a tela assim que o CUPS aceita o trabalho, sem esperar a impressão física terminar.
- Se `PRINT_JOB_WAIT_FOR_COMPLETION=1`, depois que um trabalho sai da fila do CUPS, o sistema ainda monitora a impressora por `PRINT_JOB_AFTER_QUEUE_MONITOR_SECONDS` segundos para capturar falta de papel, atolamento, tampa aberta, offline ou suprimento antes de marcar a impressão como concluída.
- O painel administrativo mostra impressora ativada/desativada, aceitando/recusando impressões, estado da impressora, mensagem atual, trabalhos pendentes/concluídos/cancelados/falhos e o último diagnóstico conhecido.
- O acumulado mensal considera somente trabalhos concluídos marcados para entrar no acumulado; falhas não entram no total.
- O relatório PDF mensal fica em `/admin/report/pdf` e aceita filtros por mês, CPF e inclusão/ocultação de falhas.

## Comandos Linux úteis
```bash
lpstat -p kyocera-escola
lpstat -a kyocera-escola
lpstat -l -p kyocera-escola
lpstat -o kyocera-escola
lpstat -W completed -o kyocera-escola
sudo cupsenable kyocera-escola
sudo cupsaccept kyocera-escola
sudo cupsdisable kyocera-escola
sudo cupsreject kyocera-escola
sudo systemctl status cups
```

## Monitoramento automático da impressora
O script `scripts/printer_health_check.php` pode rodar em segundo plano para consultar CUPS mesmo quando nenhum professor está usando a tela. Ele detecta sem papel, atolamento, impressora desativada/offline e também tenta `cupsenable`/`cupsaccept` quando a reativação automática estiver permitida.

Teste manual:

```bash
cd /var/www/impressao
php scripts/printer_health_check.php
```

Cron simples, a cada minuto:

```cron
* * * * * cd /var/www/impressao && /usr/bin/php scripts/printer_health_check.php >> storage/logs/printer-health-cron.log 2>&1
```

Se precisar verificar mais rápido que 1 minuto, use um timer systemd em vez de cron:

```ini
# /etc/systemd/system/impressao-printer-health.service
[Unit]
Description=Monitor da impressora do sistema de impressao

[Service]
Type=oneshot
WorkingDirectory=/var/www/impressao
ExecStart=/usr/bin/php /var/www/impressao/scripts/printer_health_check.php
```

```ini
# /etc/systemd/system/impressao-printer-health.timer
[Unit]
Description=Executa o monitor da impressora a cada 30 segundos

[Timer]
OnBootSec=30
OnUnitActiveSec=30
AccuracySec=1
Unit=impressao-printer-health.service

[Install]
WantedBy=timers.target
```

Ativar:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now impressao-printer-health.timer
systemctl list-timers impressao-printer-health.timer
```

## Simulações locais
```bash
php tests/print_diagnostics_simulation.php
php tests/security_regression.php
php tests/print_preview_regression.php
php tests/temporary_print_storage_regression.php
php tests/png_conversion_regression.php
php tests/png_preview_regression.php
```

## Limite de envio no nginx/PHP
Se aparecer `413 Request Entity Too Large`, o nginx bloqueou o arquivo antes de chegar ao PHP. Ajuste o site do nginx:

```nginx
server {
    client_max_body_size 110M;
}
```

Depois recarregue:

```bash
sudo nginx -t
sudo systemctl reload nginx
```

O PHP também precisa permitir tamanho maior que o limite interno do sistema. O projeto limita o envio a 100 MB em `MAX_UPLOAD_BYTES`, então deixe o PHP um pouco acima disso:

```ini
upload_max_filesize = 105M
post_max_size = 110M
max_input_time = 300
memory_limit = 256M
```

O arquivo `public/.user.ini` já traz esses valores para servidores com PHP-FPM/CGI que leem `.user.ini`. Em alguns servidores é preciso ajustar o `php.ini` ou o pool do PHP-FPM e reiniciar o serviço:

```bash
sudo systemctl restart php8.3-fpm
sudo systemctl reload nginx
```

Se o PWA abrir, mas aparecer "Arquivo não enviado" ou "o PHP descartou o arquivo", o POST chegou ao site, porém o PHP descartou o corpo antes de preencher `$_FILES`. Confira `upload_max_filesize`, `post_max_size`, `client_max_body_size` e o log configurado em `LOG_PATH`.

Se a mensagem informar um tamanho muito pequeno, por exemplo `502 B`, o limite do servidor provavelmente não é o problema. Nesse caso o Android abriu o PWA, mas o aplicativo de origem enviou apenas metadados/texto do compartilhamento, não o arquivo. No WhatsApp, abra o documento primeiro e use a opção de compartilhar/enviar o arquivo; se o anexo não vier, compartilhe o mesmo arquivo pelo app Arquivos/Downloads ou use o upload manual.

## Diagnóstico de DOC/DOCX no Linux
- DOC/DOCX são convertidos para PDF pelo LibreOffice antes de ir para o CUPS.
- O sistema salva uma cópia do PDF convertido em `storage/print-debug/` para comparar se o problema aconteceu na conversão ou só na impressão.
- Se texto, tabelas ou paginação mudarem, confira o log: ele registra fontes solicitadas no DOCX e a fonte que o Linux resolveu via `fc-match`. Fontes ausentes são a causa mais comum de quebra de formatação.
- Na conversão, o sistema cria aliases temporários para fontes comuns do Word, como Aptos→Carlito/Liberation Sans, Calibri→Carlito e Cambria→Caladea. Mesmo assim, essas fontes precisam estar instaladas no servidor para o resultado ficar mais fiel.
- Em Debian/Ubuntu, normalmente ajuda instalar pacotes como `fonts-liberation`, `fonts-crosextra-carlito`, `fonts-crosextra-caladea` e, quando licenciado/disponível, fontes Microsoft compatíveis.
- Para documentos do Word muito cheios, a paginação só fica fiel se o LibreOffice encontrar as mesmas fontes do DOCX. Você pode criar `storage/fonts/` e colocar ali arquivos `.ttf/.otf` como Aptos, Aptos Display, Times New Roman e Calibri. Também é possível apontar outras pastas com `OFFICE_FONT_PATHS=/caminho/fontes1:/caminho/fontes2` no `.env`.

## PNG no Linux
- Para imprimir PNG de forma confiável, instale ImageMagick (`imagemagick`) ou habilite a extensão PHP `gd`.
- Com GD, PNGs acima de 3 MB ou 8 milhões de pixels são aceitos quando a estimativa de memória da conversão cabe no limite do PHP, descontando a memória já ocupada e uma reserva. Com `memory_limit=-1`, a verificação adota um orçamento conservador de 256 MB. Imagens que excedem esse orçamento continuam sendo recusadas antes da decodificação.
- O teste `tests/png_conversion_regression.php` verifica a proteção de memória e, quando GD está habilitado, a conversão de PNGs grandes, incluindo transparência sobre fundo branco.
- Sem ImageMagick/GD, o sistema retorna erro claro em vez de tentar conversão lenta em PHP puro.


## Fluxo do professor

- A tela principal destaca arquivo, cópias, frente e verso e páginas por folha (1, 2, 4 ou 8). Papel, orientação, qualidade e escala ficam em **Mais opções de impressão**. O ajuste automático para 2 por folha é destacado junto das opções; avisos de conversão continuam visíveis mesmo após uma escolha manual.
- O resumo mostra uma **estimativa de folhas físicas**, com arredondamento por cópia para frente e verso. Isso não muda o acumulado contabilizado pelo sistema.
- **Salvar estas opções** guarda preferências somente neste navegador, sem arquivo, CPF, token, intervalo ou quantidade de cópias. Aplicá-las começa em 1 cópia.
- Em **Meus envios**, busque pelo nome do arquivo. **Usar arquivo novamente** abre revisão com 1 cópia; não imprime automaticamente. Intervalos parciais íntegros são recuperados. Registros antigos com seleção truncada/especial exigem nova seleção para evitar páginas incorretas.
- Após resultado incerto de rede, confira Meus envios antes de repetir. O envio fica bloqueado nessa tela; nenhuma repetição automática é executada.
- Bootstrap 5.3.0 e Bootstrap Icons 1.11.1 são servidos localmente, com licenças em `public/css/vendor/`.

Verificação adicional (PHP 8+, Node; Playwright e Chromium disponíveis para o teste de navegador):

```bash
for test in tests/*.php; do php "$test" || exit; done
node --test tests/print_estimate.test.js
node tests/teacher_workflow.cjs
```

O teste de navegador cria uma cópia temporária isolada, dados fictícios e intercepta envios de impressão. Não usa o banco da instalação nem envia trabalhos físicos. `CHROMIUM_PATH` pode apontar outro executável Chromium. Os caminhos de capturas e logs são informados no fim da execução.
