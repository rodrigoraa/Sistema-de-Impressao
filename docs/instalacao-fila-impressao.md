# Instalação da fila persistente de impressão

Este procedimento usa Debian ou Ubuntu com systemd, PHP 8, SQLite e CUPS. Os exemplos usam a instalação em `/var/www/impressao`, com o PHP do site executado como `www-data` e o document root em `public/`. Ajuste o caminho e o usuário conforme a instalação, inclusive na unidade do systemd.

## 1. Atualizar a aplicação

Pause o uso do site durante a atualização e pare o timer e o serviço se já estiverem instalados. Faça um backup consistente de `.env` e de `storage/` com os processos de escrita parados. Se `UPLOAD_PATH` estiver fora do projeto, inclua-o no backup dos arquivos do histórico.

No checkout existente, use a conta responsável pelo deploy.

```bash
cd /var/www/impressao
git status --short
git switch main
git pull --ff-only origin main
```

## 2. Conferir as dependências e a fila do CUPS

```bash
sudo apt update
sudo apt install php-cli php-sqlite3 php-gd php-mbstring cups cups-client cups-ipp-utils cups-filters poppler-utils qpdf ghostscript libreoffice-writer
sudo systemctl enable --now cups.service
sudo -u www-data lpstat -p -a
```

No `.env` existente, ajuste `PRINTER_NAME` para o nome exato da fila exibida pelo CUPS. Mantenha o mesmo usuário do site no worker para que ambos acessem os mesmos arquivos e o mesmo banco. Use armazenamento local persistente para `storage/`, pois o banco SQLite e o bloqueio do worker precisam estar no mesmo servidor.

Crie o diretório privado de PDFs da fila e confira o acesso ao banco existente. O comando `--check` aplica a migração aditiva e verifica o acesso ao armazenamento sem enviar trabalhos.

```bash
sudo install -d -o www-data -g www-data -m 0700 /var/www/impressao/storage/print-queue
sudo -u www-data /usr/bin/php /var/www/impressao/scripts/print_queue_worker.php --check
```

## 3. Instalar e ativar o processamento automático

```bash
cd /var/www/impressao
sudo install -m 0644 docs/systemd/impressao-fila.service /etc/systemd/system/impressao-fila.service
sudo install -m 0644 docs/systemd/impressao-fila.timer /etc/systemd/system/impressao-fila.timer
sudo systemctl daemon-reload
sudo systemctl enable --now impressao-fila.timer
sudo systemctl start impressao-fila.service
systemctl list-timers --all impressao-fila.timer
sudo journalctl -u impressao-fila.service -n 30 --no-pager
```

O timer inicia após o boot e volta a chamar o worker cerca de 15 segundos após cada execução terminar. Um único worker por instalação pode enviar trabalhos. Ao fazer manutenção, pare o timer e acompanhe o serviço até ele terminar antes de pará-lo.

## 4. Validar no servidor

Retome o uso do site após ativar o timer.

1. Com a fila do CUPS temporariamente indisponível durante a manutenção, abra **Enviar impressão**, selecione um PDF de teste e clique em **Deixar na fila**. Abra **Meus envios** pelo link de confirmação.
2. Com a fila do CUPS ainda indisponível, pare o timer e aguarde qualquer leitura em andamento para testar o cancelamento. Enfileire outro PDF e use **Cancelar** em **Meus envios** antes de reativar o timer. O histórico deve mostrar **Cancelada**, com zero folhas contabilizadas.
3. Restabeleça a fila do CUPS e prepare a impressora. Confirme que **Deixar na fila** desaparece e que o primeiro PDF é processado com o timer ativo. Confira a situação em **Meus envios**, a saída física e a contabilização. A indicação **Aceito** significa que o CUPS aceitou o trabalho. O comportamento de acompanhamento físico continua respeitando `PRINT_JOB_WAIT_FOR_COMPLETION`.
4. Para validar o boot em uma janela de manutenção, deixe um trabalho de teste pendente, com a fila do CUPS indisponível, e reinicie o servidor. Confirme que o timer voltou e que o trabalho é processado quando a impressora estiver pronta.

## Trabalhos interrompidos

Enquanto a verificação do CUPS indica indisponibilidade, o PDF permanece na fila. Quando a submissão começa, o worker registra o estado **Enviando** antes de chamar o CUPS e grava o identificador do CUPS assim que ele aparece. Se o envio ficar ambíguo ou o servidor reiniciar nessa etapa, o histórico passa a mostrar **Envio interrompido**. O worker segue com os outros pendentes. Na cota da STE, o aceite já gravado contabiliza o trabalho mesmo se a requisição for interrompida depois.

Confira a saída física e o histórico do CUPS antes de decidir se ainda faltam páginas. Use a impressora e o identificador exibidos no histórico, quando disponível.

```bash
lpstat -W not-completed -o NOME_DA_FILA
lpstat -W completed -o NOME_DA_FILA
```

Se for necessário imprimir as páginas restantes, faça um novo envio com o intervalo conferido. Conclua ou cancele os trabalhos pendentes antes de aposentar ou renomear uma fila CUPS. Cada trabalho mantém a fila de destino original, e um trabalho pendente para uma fila desativada pode segurar os seguintes.

Os PDFs preparados da fila ficam em `storage/print-queue/` até o fim do trabalho. Inclua esse diretório junto com o SQLite ao mover ou restaurar a aplicação. Preserve o caminho absoluto da instalação em uma restauração com trabalhos pendentes.

## Habilitar cotas na STE

Faça o backup da instalação antes de atualizar. O comando `--check` aplica a migração aditiva e permite verificar o acesso ao banco sem imprimir. Defina `STE_QUOTA_PRINTER` no `.env` com o valor de `PRINTER_NAME` quando a fila for exclusiva da STE. Use o mesmo `.env` no site e no worker. No painel administrativo, publique a primeira distribuição para começar a apuração do mês.

O aceite do CUPS aciona o débito da cota sem configuração adicional. O worker e o painel recuperam aceites já registrados em trabalhos pendentes ou em conferência. Para acompanhar o resultado físico e estornar automaticamente quando houver zero faces, aponte `STE_QUOTA_CUPS_URI` para a fila no mesmo servidor CUPS usado pelo `lp`. Por exemplo, para uma fila local chamada `ste`, use `ipp://localhost:631/printers/ste`. O usuário do worker precisa conseguir consultar os atributos dos próprios trabalhos com `ipptool`.

Só deixe o acompanhamento IPP ativo depois de verificar na impressora da STE que o CUPS reporta o estado final e a quantidade física por trabalho. Teste uma impressão normal, frente e verso, páginas por lado, um cancelamento e uma saída parcial. Com o identificador do trabalho verificado, o IPP pode confirmar a saída física ou estornar um cancelamento ou aborto com zero faces. Em caso de resultado inconclusivo, vale o débito no aceite. O administrador pode corrigir a quantidade em situações excepcionais.
