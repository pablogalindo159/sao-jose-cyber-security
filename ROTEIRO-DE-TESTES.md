# Roteiro de testes

Teste nas suas lojas antes de instalar em cliente. Anote o que não bater e o texto do erro.

## 1. Painel
- [ ] Instalou na VPS e abriu com HTTPS
- [ ] Entrou com 2FA e guardou os códigos
- [ ] Criou um técnico e um "somente leitura" e conferiu que cada um vê só o permitido

## 2. App no Windows (em um PC seu)
- [ ] Instalou com o código e a máquina apareceu em até 1 minuto
- [ ] CPU, memória, disco, antivírus e firewall conferem
- [ ] Desligou o firewall: abriu alerta em até 15 minutos (5 em servidor). Religue em seguida
- [ ] Reiniciou o PC e o app voltou sozinho
- [ ] Desinstalou e a máquina ficou "Desvinculada"

- [ ] Ícone ao lado do relógio mostra a situação
- [ ] Atualizações pendentes conferem com o Windows Update
- [ ] Reiniciou um serviço vigiado pelo painel (use o Spooler)

## 3. App no Linux
- [ ] Instalou pelo comando da tela Instalação
- [ ] `systemctl status sj-cyber` mostra ativo

## 4. Rede
- [ ] MikroTik: interfaces, tráfego, DHCP e VPN conferem com o WinBox
- [ ] OPNsense ou SNMP: leitura sem erro
- [ ] Desconectou um equipamento: incidente em cerca de 3 minutos; ao voltar, fechou sozinho
- [ ] DVR: "Ver imagem agora" funcionou
- [ ] "Copiar agora" guardou a configuração; mudou um comentário, copiou de novo e apareceu a diferença
- [ ] Pôs um peer em "Vigiar também", desligou a VPN dele e o alerta abriu
- [ ] Canais do DVR conferem: tirou o cabo de uma câmera e o alerta abriu
- [ ] **Por último, no local e fora do horário:** desligar e ligar uma interface sem uso; criar um peer de teste, conectar pelo QR e remover

## 5. Avisos
- [ ] Teste de WhatsApp e de e-mail chegou
- [ ] Um alerta de verdade chegou, e a normalização também
- [ ] Plantonista recebeu no próprio número
- [ ] Ninguém assumiu: o escalonamento chamou

## 6. Segurança
- [ ] Errou a senha 10 vezes em um servidor de teste: abriu incidente

## 6.1 Uso da internet
- [ ] Velocidade contratada e interface da internet preenchidas; os números batem com o gráfico
- [ ] Baixou um arquivo grande por mais de 1 hora e o alerta de link cheio abriu; um teste curto não abriu

## 6.2 Bloqueio de sites (na sua loja, por umas duas semanas)
- [ ] Painel mostra "Funcionando" em alguns minutos, sem aviso do firewall do Windows
- [ ] Em um PC só: site de aposta não abre; banco, NF-e, maquininha, impressora e GestãoClick funcionam
- [ ] Liberou e bloqueou um site; valeu em cerca de 1 minuto
- [ ] Horário livre abriu e fechou na hora certa
- [ ] Fora do movimento: copiou a configuração do MikroTik e aplicou os comandos
- [ ] Atualizações do Windows em um PC da loja: instalou, avisou 10 minutos antes, reiniciou e apareceu como Pronta
- [ ] Links: botão "Usar este link" trocou e voltou, em cada marca que você usa
- [ ] Links: tirou o cabo do principal, chegou o aviso e a internet seguiu pelo reserva
- [ ] Balanceamento no MikroTik da loja: com um download grande, o desvio ligou em 2 minutos e o banco continuou aberto
- [ ] Em cada PC: Instagram bloqueado no Chrome e no Edge do PC escolhido, e aberto nos outros. Desligou no painel: voltou a abrir
- [ ] No roteador: a situação mudou para "Lista lida" e o site parou de abrir na rede
- [ ] Desligou a máquina do DNS: a internet continuou e o alerta chegou. Ligou: o bloqueio voltou
- [ ] PC com DNS 8.8.8.8 digitado na mão não navega
- [ ] Relatório de acesso mostra os aparelhos com o nome certo
- [ ] Comandos de desfazer funcionaram

## 6.3 Zabbix e Grafana
- [ ] `./modulos.sh zabbix` terminou com "Pronto" e a senha do Admin foi guardada
- [ ] Configurações mostra "Motor de análise: Funcionando"
- [ ] Depois de 1 hora, "Ver até 90 dias" mostra os gráficos
- [ ] `./modulos.sh grafana` criou o menu Gráficos; os três painéis abrem com dados e filtram por cliente
- [ ] Em janela anônima, sem login, `/motor-graficos/` leva para a tela de entrada
- [ ] Um switch ou nobreak pela VPN trouxe leituras avançadas

## 6.4 Proteção automática (em um PC de teste, nunca no servidor de um cliente)
- [ ] Ligou em "Só avisar", copiou e editou muitos arquivos por alguns dias: nenhum alarme falso
- [ ] Mudou para "Isolar". Na página da máquina, "Isolar da rede": sem internet, mas online no painel e com acesso remoto
- [ ] "Voltar ao estado anterior": a rede voltou, com as regras de firewall de antes
- [ ] Reiniciou o PC isolado: continuou isolado. `sjcyber liberar` como administrador soltou
- [ ] Renomeou o arquivo-isca oculto acrescentando `.teste`: isolou em segundos e o WhatsApp chegou
- [ ] Errou a senha do Windows 10 vezes de outro PC: o IP foi bloqueado e o painel mostrou
- [ ] MikroTik: a análise bate com a realidade; aplicou e desfez uma correção
- [ ] IP fixo da empresa está na lista "Nunca bloquear"

## 6.5 Quem mexeu nos arquivos (em um Windows de teste, com uma pasta compartilhada)
- [ ] Informou a pasta e o painel mostrou "Registrando" em alguns minutos
- [ ] De outro PC, com outro usuário: criou, alterou, renomeou e apagou um arquivo. Em 2 minutos apareceu com usuário e computador certos
- [ ] Editou e salvou no Word e no Excel pela rede: aparece como "Criou ou alterou", não como "Apagou"
- [ ] Apagou 60 arquivos de uma vez: o alerta chegou
- [ ] Reiniciou o servidor: o que foi feito logo antes apareceu depois
- [ ] Deixou ligado um dia no movimento normal: servidor sem lentidão
- [ ] Desligou no painel: a aba Auditoria da pasta voltou ao que era

## 6.6 Backup em nuvem
- [ ] Colou a chave do IDrive 360 em Configurações; "Testar" mostrou a quantidade certa de empresas
- [ ] Depois de rodar (`docker compose exec web php artisan sj:backups`), a lista bate com o console do IDrive
- [ ] Horário do último backup confere com o console
- [ ] Todos os computadores com cliente vinculado; nenhum "Sem alerta"
- [ ] Um backup de teste com falha abriu o alerta, e o seguinte com sucesso fechou
- [ ] Relatório do cliente mostra "Backup em nuvem", sem o nome do IDrive

## 6.7 pfSense e OpenVPN
- [ ] Copiou a configuração do pfSense antes de mexer
- [ ] Colou a linha no usuário admin; em alguns minutos apareceram processador, interfaces, gateways e serviços
- [ ] Os números batem com o Dashboard do pfSense
- [ ] Um usuário entrou no OpenVPN: apareceu em "Conectados agora" com o IP certo. Saiu: o histórico mostrou a saída
- [ ] Fora do movimento: parou o servidor OpenVPN e o alerta chegou; ligou e o alerta fechou
- [ ] "Copiar agora" guardou a cópia e a análise mostrou a nota
- [ ] OPNsense e MikroTik: usuários da VPN aparecem

## 6.8 Internet, acessos e nobreak
- [ ] Adicionou o IP da loja: as portas abertas batem com as regras do roteador
- [ ] Domínio da loja: site no ar, vencimentos e e-mail conferem
- [ ] Entrou na Área de Trabalho Remota fora do horário definido e o alerta chegou
- [ ] Nobreak aparece na tela, com a carga igual à do visor
- [ ] Em um PC de teste, regra de 1 minuto: tirou da tomada, o aviso apareceu; devolveu a energia e o desligamento foi cancelado
- [ ] Repetiu sem devolver: desligou sozinho, e ao ligar o aviso apareceu no painel

## 6.9 Envio direto do roteador
- [ ] Gerou o comando, colou no roteador e apareceu "Pronto"
- [ ] Em 2 minutos a página mostra processador, links e velocidade parecidos com os do roteador
- [ ] Parou o envio (ou tirou a internet): o alerta chegou em uns 5 minutos e fechou ao voltar
- [ ] Cópia completa: a página da cópia mostra o botão **Arquivo de restauração** e ele baixa
- [ ] Restaurou o arquivo em um MikroTik de bancada do mesmo modelo e a VPN voltou
- [ ] Com o servidor junto: desligou o app do servidor e o roteador continuou aparecendo

## 6.10 Escolha de empresa e TV
- [ ] Escolheu uma empresa no topo: Alertas, Servidores e Backup mostram só ela
- [ ] Escolheu uma filial: aparecem só os equipamentos dela
- [ ] Criou o link da TV, abriu na TV sem login e as duas telas se revezam
- [ ] Ligou o som na TV, desligou um equipamento de teste e o alerta crítico piscou e tocou
- [ ] Cancelou um link de teste e a TV parou de mostrar os dados

## 7. Atendimento
- [ ] Abriu chamado, registrou tempo e anexo, resolveu
- [ ] Acesso remoto: conectou, encerrou, lançou o tempo; a senha antiga não funciona mais
- [ ] Contrato mostra as horas usadas
- [ ] Relatório confere e salva em PDF
- [ ] IA analisou um incidente
- [ ] Relatório mensal: `docker compose exec web php artisan sj:relatorios` enviou o PDF
- [ ] Rack: cadastrou, imprimiu a etiqueta e o QR abriu no celular

## 8. Recuperação
- [ ] Rodou `./backup.sh --ligar`, guardou a senha e escolheu em Configurações o PC que recebe a cópia
- [ ] Marcou um PC da loja como computador de teste, para receber antes as versões do app
- [ ] Parou o painel por 3 minutos e o vigia avisou
