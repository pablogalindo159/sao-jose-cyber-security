# São José Cyber Security

- `painel/`: painel e API (Laravel 13, PostgreSQL)
- `painel/instaladores/`: app já compilado e assinado, baixado pela tela **Instalação**
- `client/`: código do app (Go)
- A chave que assina o app **não** está aqui. Guarde a sua cópia fora do servidor e do GitHub: veja `client/LEIA-ME-CHAVE.md`.

## Baixar do GitHub na VPS

A chave abaixo só lê este repositório.

1. `ssh-keygen -t ed25519 -f /root/.ssh/sjcyber -N '' && cat /root/.ssh/sjcyber.pub`
2. No GitHub, em **Settings > Deploy keys > Add deploy key**, cole a linha. Não marque "Allow write access".
3. `git clone -c core.sshCommand="ssh -i /root/.ssh/sjcyber -o IdentitiesOnly=yes" git@github.com:pablogalindo159/sao-jose-cyber-security.git /opt/sao-jose-cyber-security`

**Atualizar:** `cd /opt/sao-jose-cyber-security && ./atualizar.sh`. Faz backup, baixa e troca a versão. Se a montagem falhar, o painel continua na anterior. Não altere arquivos à mão na VPS.

**Testes:** cada envio roda os testes na aba **Actions**, inclusive em Windows e com Docker. Atualize a VPS só com tudo verde.

## Instalar

1. VPS separada do infosjp-novo: Ubuntu 24.04, Docker, 4 GB de RAM ou mais (8 GB com Zabbix e Grafana).
2. Aponte o domínio para o IP da VPS.
3. `./instalar-servidor.sh cyber.seudominio.com.br`
   - **Já há um nginx com outros sites nesta máquina?** O script percebe e põe o painel atrás dele, com site e certificado próprios. Os outros arquivos do nginx não são alterados, e o site novo sai sozinho se o nginx recusar.
   - Se parar no meio, corrija o que ele mostrar e rode o mesmo comando de novo.
4. Crie o administrador quando o script pedir. O 2FA é configurado no primeiro acesso.

Já tinha a versão anterior? Use `./atualizar.sh`. O banco e os apps instalados se atualizam sozinhos. O ícone na bandeja só entra rodando o instalador novo no PC.

Para tirar o painel de trás do nginx: `rm /etc/nginx/sites-enabled/sjcyber.conf && nginx -t && systemctl reload nginx`. Para desligar o painel sem apagar os dados: `docker compose --profile '*' down`.

## Configurar (menu Configurações)

- **WhatsApp:** endereço, instância e chave da Evolution API, e os números ou grupos.
- **E-mail:** servidor SMTP.
- **Acesso remoto:** `docker compose --profile acesso up -d`, abra as portas 21115 a 21117 TCP e 21116 UDP e copie a chave pública do arquivo `id_ed25519.pub`, que fica no volume `sjcyber_rustdesk`.
- **IA:** chave da API da Anthropic (cobrada por uso).
- **Escalonamento:** quem é chamado se ninguém assumir um alerta crítico ou alto. O plantão fica em **Equipe**.
- **Integração com o infosjp-novo:** veja `INTEGRACAO-INFOSJP.md`.
- **Relatório mensal:** no cadastro do cliente, informe o e-mail. O PDF do mês anterior sai no dia 1º.
- **TV na parede:** menu **Gestão > Painel de TV** (só administrador). Veja [Painel de TV](#painel-de-tv).

- **Uso da internet:** no dispositivo (MikroTik, OPNsense ou SNMP), informe a interface da internet e a velocidade contratada. Pico curto não gera alerta:
  - **Link cheio agora:** 1 hora seguida acima de 85%. Entra como severidade média.
  - **Contratar mais:** link cheio por 1 hora ou mais em 3 dos últimos 7 dias. É conferido às 8h30 e sempre vai para o WhatsApp e o e-mail ligados.
  - Com dois links no mesmo roteador, cadastre o segundo como "Link de internet", por SNMP, com a interface dele.

## Escolher o que ver: todos, uma empresa ou uma filial

- **Seletor no topo:** a escolha vale em todas as telas até você trocar ou sair.
- **Não é permissão:** só filtra a tela. Toda a equipe continua podendo ver todos os clientes.
- **Alerta crítico fora da escolha** aparece em uma faixa vermelha, com o botão **Ver todos**.
- **Alertas da empresa inteira** aparecem também nas filiais dela.
- **Busca** procura sempre em todos os clientes.
- **Sem separação por filial:** domínios, contratos e Gráficos mostram a empresa inteira.
- **Computador comum desligado** conta como desligado, não como problema. Para contar, marque na página dele o aviso de sem contato.

## Painel de TV

- **Criar:** **Gestão > Painel de TV**, escolha o que mostrar e copie o link. Ele aparece uma vez só.
- **Duas telas** que se revezam a cada 20 segundos: Operação e Segurança. Com mais de um cliente ou roteador, o mapa e a internet também se revezam.
- **Atualização:** a tela busca dados a cada 10 segundos. Roteador em envio direto de 5 minutos muda a cada 5 minutos.
- **Som:** clique em **Ligar o som do alerta** na TV. O navegador não deixa tocar sem esse clique, que precisa ser repetido se a página recarregar.
- **Segurança:** o link só lê e não abre o resto do painel, mas mostra nomes de lojas, equipamentos e alertas a quem o tiver. Na TV de um cliente, escolha só a empresa ou a filial dele.
- **Cancelar:** na mesma página. A TV para em até 10 segundos.
- **Perdeu contato com o painel:** aparece uma faixa vermelha, para ninguém confiar em número parado.
- **Uso de cada link (Fibra, Starlink):** só no MikroTik. Para comparar com o contratado, preencha **Velocidade contratada de cada link** na página do roteador.
- **Varredura de portas:** hoje só vem do OPNsense lido pelo app.

## Bloqueio de sites

Menu **Bloqueio de sites**. Em cada cliente você escolhe como bloquear:

- **Em cada PC** (app 1.11, Windows): só nos computadores marcados. O Windows pergunta ao app apenas pelos sites bloqueados; o resto segue pelo DNS de sempre. Não altera a placa de rede.
- **MikroTik** (RouterOS 7.15+), **pfSense** (pfBlockerNG-devel) ou **OPNsense** (Unbound): o roteador lê a lista do painel, para a rede toda ou só alguns IPs. Sem relatório no painel.
- **PC porteiro**: o DNS roda no app de uma máquina do cliente e atende a rede toda, com relatório e grupos por IP. O que segue abaixo é deste modo.

1. **Escolha a máquina:** sempre ligada, no cabo, com IP fixo. Servidor com Active Directory já usa a porta 53: use outra máquina e preencha "Domínios internos" com o domínio e o IP do servidor.
2. **Ajuste os grupos:** categorias, sites a mais, liberados e horário livre. Grupo por IP ou rede.
3. **Teste em um PC só**, trocando o DNS da placa de rede.
4. **Ligue na rede:** a página mostra os comandos prontos para MikroTik com RouterOS 7, e os de desfazer. Copie a configuração do roteador antes.

- **Se a máquina parar:** no MikroTik com esses comandos, a internet continua por um DNS público, sem o bloqueio, e o painel alerta.
- **Se o painel cair:** o bloqueio continua com as últimas regras.
- **Registro de todos os sites:** só administrador liga, e só depois de informar a data do aviso por escrito aos funcionários. Apaga em 30 dias (`SJ_DIAS_DNS`). Cada consulta ao relatório fica na auditoria.
- **Listas:** StevenBlack (MIT) e Block List Project (domínio público), baixadas todo dia pelo painel. "Golpes e vírus" usa também o DNS 1.1.1.2 da Cloudflare. Redes sociais, vídeo, jogos, IA e VPN são listas nossas, em `painel/config/dns.php`.
- **Limites:** bloqueia o site inteiro, não uma página. Celular no 4G e quem digita um DNS criptografado pelo IP podem escapar. O navegador mostra "site não encontrado", sem página de aviso.
- **Linux:** se houver firewall na máquina, libere a porta 53 TCP e UDP só para a rede interna. No Windows o app faz isso sozinho.
- **Antes de desinstalar ou formatar a máquina**, desfaça os comandos no roteador.

## Proteção automática

Menu **Proteção**. Precisa do app 1.4, que se atualiza sozinho. Vem **desligada**: ligue por cliente.

| Situação | O que o sistema faz sozinho | Volta |
|---|---|---|
| Ransomware | Isola o computador em segundos, sem esperar o painel | Só quando você decidir |
| Muitas senhas erradas do mesmo IP | Bloqueia o IP na máquina e nos MikroTik do cliente com ações permitidas | Sozinho em 24 h, ou quando você decidir |
| Vulnerabilidade segura de corrigir | Telnet, FTP, SOCKS, teste de banda, DNS aberto, autorun, LLMNR | Quando você decidir |
| Outro incidente grave de segurança | A IA escolhe entre isolar, bloquear ou nada, e só age com 80% de certeza | Igual às de cima |

- **Voltar ou manter:** cada ação vai para o WhatsApp e o e-mail ligados. Técnico ou administrador decide na página Proteção. Ação mantida ainda pode ser desfeita depois.
- **Isolado:** o computador só fala com o painel e com o acesso remoto. Em servidor, todos perdem o acesso a ele. Marque "Nunca isolar" onde isso não puder acontecer.
- **Pastas compartilhadas:** coloque em cada servidor, em Ajustes da máquina, as pastas a proteger (`D:\Dados`). Exclua os arquivos `nao_apagar_protecao_sj` da limpeza e da sincronização.
- **Sem painel e sem internet:** na própria máquina, como administrador, rode `sjcyber liberar`.
- **Limites da IA:** ela não escreve comando nem escolhe o alvo, só uma das três ações. Teto de 3 isolamentos por hora em cada cliente, para as decisões da IA.
- **Nunca são bloqueados:** IPs do cliente, os de onde a equipe entrou no painel e os da lista em Configurações. Coloque lá o IP fixo da empresa.
- **Firewall:** a cada cópia da configuração, o painel dá uma nota e lista as falhas do MikroTik e do OPNsense. No OPNsense, a correção é manual.
- **Computador em domínio:** regra de firewall imposta por política do Active Directory pode impedir o isolamento. Teste antes.
- **Não substitui antivírus nem backup:** alguns arquivos são criptografados antes da detecção. Mantenha cópia fora do servidor.
- **Linux:** precisa do `nftables`. As iscas só funcionam em pastas dentro de `/srv`; para isso, rode de novo o instalador em máquinas antigas.

## Atualizações do Windows

Menu **Atualizações** (só administrador agenda). Precisa do app 1.13.

- **O que instala:** só segurança e críticas, ou todas. Drivers, opcionais e versões novas do Windows não entram.
- **Quando:** agora ou com hora marcada, uma vez ou toda semana. PC desligado espera até 4 horas e depois desiste.
- **Reinício:** só se marcado e se o Windows pedir, com aviso de 10 minutos na tela. Fecha o que estiver aberto.
- **Cancelar:** depois que a instalação começa, ela vai até o fim; o painel só cancela o reinício.
- **Alertas:** falha na instalação, e computador que não voltou 45 minutos depois de reiniciar.
- **Servidor com máquinas virtuais:** reiniciar derruba todas. Faça backup antes.

## Desligamento inesperado e tela azul

Só Windows, app 1.14. O app lê o registro do Windows cinco minutos depois de o computador ligar de novo.

- **Tela azul:** alerta alto, com o código e por onde começar.
- **Desligou sem aviso:** alto em servidor, médio em computador. Diz se seguraram o botão; energia, travamento e tomada o Windows não separa.
- **Dois ou mais do mesmo local em 5 minutos:** um alerta só, de queda de energia.
- **Três vezes em 7 dias** (sem contar queda de energia): alerta de provável defeito, alto em computador e crítico em servidor.
- Os alertas saem da lista depois de 7 dias sem repetir. O histórico de 90 dias fica na página da máquina.
- Computador que não liga mais não tem como contar o motivo: aparece só como sem contato.

## Quem mexeu nos arquivos

Menu **Arquivos** (só administrador). Mostra quem apagou, alterou ou renomeou, de qual computador e quando. Só Windows, app 1.5. Vem **desligado**.

- **Ligar:** escolha o servidor onde as pastas ficam guardadas e informe o caminho local (`D:\Dados`), não `\\SERVIDOR\Dados`.
- **Como funciona:** o app liga a auditoria do próprio Windows só nessas pastas, soma a marca às que já existirem e aumenta o registro de Segurança para 256 MB. Ao desligar ou desinstalar, tira a marca e a auditoria; o tamanho do registro fica.
- **Alerta:** abre incidente alto quando um usuário apaga ou move 50 arquivos em 5 minutos (ajustável). Não isola ninguém.
- **Usuário compartilhado:** se todos entram com a mesma senha, aparece só esse usuário e o computador. Crie um usuário por pessoa.
- **Limites:** mudança de nome mostra o nome antigo, não o novo. Lixeira, em quem apaga no próprio servidor, aparece como "Renomeou, moveu ou pôs na lixeira". Não vale para o que aconteceu antes de ligar e não recupera arquivo.
- **NAS, Linux e nuvem:** não são cobertos.
- **Domínio:** política do Active Directory pode desligar a auditoria. O painel alerta.
- **Prazo:** 90 dias (`SJ_DIAS_ARQUIVOS`). Cada consulta e exportação fica na auditoria do painel.
- **Privacidade:** avise os funcionários por escrito e inclua no contrato. Nome de arquivo pode conter dado pessoal.

## Backup em nuvem (IDrive 360)

Menu **Backup**. O painel consulta a API a cada hora. Só lê: não altera, não apaga e não restaura.

1. No console do IDrive 360, em **My Account > API Keys**, gere uma chave.
2. No painel, em **Configurações > Backup em nuvem**, cole a chave, marque "Acompanhar os backups", salve e clique em **Testar**.
3. Depois da primeira consulta, abra **Backup** e vincule os que aparecerem com "Sem alerta".

- **Vínculo automático:** quando a empresa e o computador têm o mesmo nome no IDrive e no painel. Na dúvida, o painel não adivinha.
- **Alertas:** backup que falhou, ou sem sucesso há mais de 2 dias (ajustável). Servidor abre incidente alto; estação, médio. Servidor sem backup de cliente que já usa o serviço abre médio.
- **WhatsApp:** segue a severidade mínima em Configurações. No padrão (alta), só chegam os de servidor.
- **Consulta parada:** se a chave vencer ou a API ficar um dia sem responder, abre incidente alto.
- **Relatório mensal:** mostra dias com backup, falhas e o último bom, sem citar o IDrive. Conta a partir do dia em que a integração foi ligada.
- **Horário:** o IDrive informa a hora sem fuso. Compare a primeira com o console deles; pode haver diferença de horas, sem efeito nos alertas.
- **Limite:** mostra que o backup rodou, não quais pastas ele cobre. Teste a restauração todo mês.

## Envio direto do roteador (sem computador na rede)

MikroTik, pfSense e OPNsense podem enviar a leitura sozinhos, a cada minuto. Nenhuma porta é aberta.

1. Cadastre o roteador e, em **Máquina que verifica**, escolha **Nenhuma: o roteador envia direto**. Se já houver um computador, deixe-o e use os dois.
2. Como administrador, abra **Envio direto** na página do roteador e clique em **Gerar o comando**.
3. Cole no roteador: MikroTik em **New Terminal**; pfSense em **Diagnostics > Command Prompt**; OPNsense por SSH, opção 8.

| | Computador com o app | Envio direto |
|---|---|---|
| Processador, links, tráfego, VPN, DHCP | Sim | Sim (OPNsense sem DHCP) |
| Cópia da configuração | Sim | Sim (MikroTik a partir do 7.13) |
| Trocar link, reiniciar, balancear | Sim | Não |
| Outros equipamentos e proteção dos PCs | Sim | Não |
| Latência e perda de pacotes do roteador | Sim | Não |

- **Intervalo:** 1 ou 5 minutos, no cadastro. Use 5 em roteador antigo ou que seja centro de VPN.
- **Cópia completa do MikroTik:** opção no cadastro, só para administrador. Guarda senhas e chaves e também o arquivo de restauração (`.backup`), tudo criptografado. Na tela as senhas aparecem escondidas, e cada download fica registrado. Ficam os 10 arquivos de restauração mais novos.
- **Voltar o mesmo roteador:** abra a cópia, baixe o **arquivo de restauração**, arraste para **Files** no Winbox e clique em **Restore**, com a senha em branco. Ele reinicia como estava. Para outro aparelho, use a configuração em texto.
- **Os dois juntos:** o computador manda na leitura e nas ações. Se ele ficar 3 minutos sem ler, o envio direto assume.
- **Parou de enviar:** sem computador, vira "sem contato" em uns 5 minutos. Pode ser internet, energia ou o envio parado.
- **Só envia:** o roteador não recebe ordens do painel e o script não se atualiza. Quando mudar o script ou a opção da cópia, gere e cole de novo.
- **A chave:** só grava dados daquele roteador. Gerar outra cancela a anterior.
- **MikroTik:** instala a raiz pública da Let's Encrypt para conferir o certificado do painel. Precisa da hora certa. Aparelho novo pode pedir `/system/device-mode/update mode=advanced` e o botão.
- **Remover:** o comando aparece na mesma página.

## pfSense e OpenVPN

Precisa do app 1.6, que se atualiza sozinho.

**Ligar o pfSense**

1. Cadastre o dispositivo com o tipo pfSense e a integração "pfSense (chave só de leitura)". Deixe a senha vazia.
2. Ao salvar como administrador, o painel mostra uma linha. No pfSense, cole-a em **System > User Manager > admin > Authorized SSH Keys**, sem apagar as existentes.
3. Ligue o SSH em **System > Advanced > Admin Access**, liberado só para a rede interna.

- **O que a chave faz:** lê a situação e copia a configuração. Não abre terminal, não altera nada e só vale a partir do IP da máquina que consulta. Fixe esse IP no DHCP.
- **Mudou o IP da máquina ou o do pfSense:** gere a linha de novo em "Chave de leitura" e cole outra vez.
- **Cópia e análise:** cópia toda noite, aviso quando a configuração muda e nota com as falhas. A correção é manual.
- **Cortar o acesso:** apague a linha no pfSense.

**OpenVPN**

| Equipamento | O que aparece |
|---|---|
| pfSense | Túneis, usuários, gateways e validade do certificado da VPN |
| OPNsense | Túneis, usuários e gateways. A chave da API precisa também dos privilégios de situação do OpenVPN e dos gateways |
| MikroTik | Usuários de OpenVPN, L2TP, PPTP e SSTP, e túneis OpenVPN |

- **Alertas automáticos:** gateway fora, servidor OpenVPN parado, túnel desconectado (depois de duas leituras) e certificado a 15 dias do fim.
- **Histórico:** menu **VPN > Histórico de acessos**, com entrada, saída, IP de origem e volume. Guarda 180 dias (`SJ_DIAS_VPN`). Só técnico e administrador veem.
- **Limites:** uma leitura por minuto; conexão mais curta pode não aparecer. IPsec aparece só como serviço rodando ou parado. Avise os funcionários de que o acesso à VPN é registrado.

## Links de internet

Precisa do app 1.15. Na página do MikroTik, OPNsense ou pfSense aparecem os links, qual está em uso e quais caíram. Há alerta quando a internet passa para o reserva.

**Trocar o link (administrador, com "ações" permitidas no equipamento)**

| Equipamento | Como troca | O que precisa |
|---|---|---|
| MikroTik | Conexões novas vão para o outro link; as abertas terminam onde estão | RouterOS 7.12 ou mais novo; usuário com read, write, test e api |
| OPNsense | Muda a prioridade do gateway | Privilégio "System: Gateways" na chave da API |
| pfSense | Cria um grupo `SJ_LINK` com o escolhido primeiro e os outros na reserva | Permitir ações e colar de novo a linha da chave |

- **Teste antes de confirmar:** o app abre uma conexão nova até o painel. Se falhar, volta ao link anterior.
- **MikroTik:** se o app sumir no meio, o próprio roteador desfaz em 4 minutos. Se o reserva ficar sem internet, tudo volta ao principal.
- **Regra de firewall com gateway próprio** (OPNsense e pfSense) não segue o botão.

**Balanceamento no MikroTik**

- Com o principal acima de 90% por 2 minutos, vídeo, redes sociais, atualizações do Windows e os PCs escolhidos vão para o outro link. Volta abaixo de 70% por 10 minutos.
- Bancos, maquininhas, governo, VPN, telefonia e tudo o que não for reconhecido ficam no principal. As listas estão em `painel/config/links.php`.
- Roda dentro do roteador, mesmo com o painel fora do ar. Tudo que é criado tem o comentário `SJ-LINK`; "Remover do roteador" apaga.
- Só reconhece os sites se os PCs usarem o MikroTik como DNS. Com servidor de domínio, escolha PCs ou redes.
- Não é montado se o roteador já tiver marcação própria de conexões, regras de rota ou divisão entre links.
- IPv6 não é desviado.

## Internet e sites (visto de fora)

Menu **Internet e sites**. Filtre o cliente e cadastre o endereço e o domínio. As consultas saem da VPS.

- **Portas:** testa todo dia, às 5h40, as portas TCP mais perigosas (Área de Trabalho Remota, banco de dados, câmera, MikroTik e outras). Porta aberta vira alerta de segurança. Se for necessária, clique em **É de propósito**.
- **Endereço:** IP fixo, DDNS ou "o IP que este computador estiver usando". Não escolha notebook. Em link com CGNAT o resultado é do provedor.
- **Só com autorização:** exige a data de autorização do cliente.
- **Limites:** não testa UDP nem portas fora da lista, e não procura falha no programa que responde.
- **Site:** aberto a cada 5 minutos; avisa na segunda falha seguida.
- **Vencimentos:** certificado avisa com 15 dias; domínio, com 30. Nem todo registro informa o vencimento.
- **E-mail:** confere SPF, DKIM e DMARC e mostra o que falta. Nada é alterado: o ajuste é no DNS do cliente. SPF errado faz e-mail bom cair no spam; comece o DMARC com `p=none`.

## Acesso fora do padrão

Em **Clientes > Editar**: horário normal, fim de semana e quem não gera aviso. Vale para Área de Trabalho Remota, SSH e VPN.

- **Outro país:** alerta crítico. O país é o do registro do IP nas listas públicas da internet; provedor de nuvem e VPN particular podem enganar. IPv6 não é conferido.
- **Fora do horário:** alto se vier da internet, médio se for de dentro da rede. Já vem ligado, das 6h às 22h, com fim de semana liberado.
- **Demora:** o app lê os registros a cada 5 minutos em servidor e 15 em computador.

## Nobreak

- **Na rede (SNMP):** cadastre o dispositivo do tipo **Nobreak** com a integração SNMP. Lê o padrão dos nobreaks (RFC 1628) e o da APC.
- **Por USB no Windows:** só os que o Windows reconhece como bateria. Muitos nacionais usam programa próprio e não aparecem; nesse caso a tela da máquina avisa. No Linux, usa o NUT já configurado.
- **Alertas:** falta de energia, bateria até 30% e pedido de troca da bateria.
- **Desligar com segurança:** em **Ajustes da máquina** (só administrador), por % da bateria ou minutos sem energia. Aviso na tela e 2 minutos de espera; se a energia voltar, cancela. A decisão é do app, sem depender da internet. Depois de reiniciar sem internet, a regra só volta quando ele falar com o painel.
- **Switch no nobreak:** com nobreak de rede, ligue o switch nele também.
- **Ligar de novo:** ative na BIOS a opção de ligar quando a energia voltar.

## Módulos opcionais

| Módulo | Como ligar | Onde abre |
|---|---|---|
| Zabbix (motor de análise) | `./modulos.sh zabbix` | Dentro do painel, em cada equipamento |
| Grafana (gráficos) | `./modulos.sh grafana` | Menu **Gráficos** do painel |
| Acesso remoto (RustDesk) | `./modulos.sh acesso` | Portas 21115 a 21117 |
| Wazuh | `sudo ./instalar-wazuh.sh IP-DA-VPN` | **Outro servidor**, com 8 GB livres |

### Zabbix e Grafana

Com os dois ligados, use uma VPS de 8 GB. Ligue primeiro o Zabbix, depois o Grafana. Nada muda no cliente.

- **Você não cadastra nada no Zabbix.** O painel cria os equipamentos, entrega as leituras do app a cada 10 minutos e recebe os alertas de volta.
- **O que ele avisa:** disco que enche em menos de 14 dias; processador, latência e envio de dados muito acima do normal para o horário; memória subindo há dias. A comparação com o normal precisa de 7 dias de histórico.
- **Histórico:** 90 dias (`SJ_DIAS_HISTORICO`), com previsão do disco, no link "Ver até 90 dias" de cada equipamento. Na primeira vez, o histórico que já existe no painel (até 40 dias) vai junto, aos poucos, em algumas horas.
- **Leituras avançadas por SNMP:** no cadastro do dispositivo, escolha um modelo pronto (switch, nobreak, servidor, storage). O **servidor do painel precisa alcançar o IP pela VPN**. Os nomes dessas leituras e alertas vêm em inglês.
- **Guarde a senha nova do Admin** que o script mostra. Ela só serve para abrir a tela própria do Zabbix.
- **Gráficos:** usam o login e o 2FA do painel. Administrador pode criar painéis novos; os outros só veem. O painel "Histórico longo" aparece com o Zabbix também ligado.
- **Backup:** `backup.sh` não inclui o histórico do Zabbix nem os painéis criados por você no Grafana.

### Wazuh

O app do cliente não depende de Zabbix nem de Wazuh. O Wazuh precisa do agente próprio dele nas máquinas, que aparece com o nome Wazuh: use só nos seus servidores ou quando o cliente souber.

## Preparar os equipamentos

Crie sempre um usuário próprio para o monitoramento.

| Equipamento | O que fazer |
|---|---|
| MikroTik (RouterOS 6.43+) | Ative `api-ssl` com certificado e crie um usuário só de leitura com permissão `api`. Limite o serviço ao IP da máquina que verifica. Ações exigem `write` e `reboot`. Para a cópia da configuração, some `ssh`, sem `sensitive`, para as senhas não irem no arquivo. |
| OPNsense | Crie um usuário com chave de API e permissões de painel, tráfego, serviços, WireGuard e registros do firewall. |
| pfSense | Integração "pfSense (chave só de leitura)". Veja abaixo. |
| Switch, impressora | Ative SNMP v2c só leitura, com comunidade própria e acesso restrito. |
| Intelbras, Dahua, Hikvision | Usuário com permissão de visualização, com HTTP Digest ou HTTPS. |

Sem HTTPS no painel, as senhas dos equipamentos não são entregues ao app e a leitura detalhada não funciona.

## Acesso remoto dentro do instalador

Use o `InfoSaoJoseRemoto.exe` (RustDesk gerado com esse nome exato) ou o `rustdesk.exe` (64 bits) do site oficial. Deixe na mesma pasta do `SJCyberSetup.exe`: ele instala junto. Para embutir em um arquivo só, coloque em `client/extras/` e recompile.

## Manter

- **Backup diário:** rode uma vez `./backup.sh --ligar`. Ele cifra tudo em um arquivo, agenda para as 2h e mostra a senha: guarde fora da VPS. Em **Configurações > Backup deste painel**, escolha um PC da sua loja para receber as últimas 14 cópias. Há alerta se o backup ou a cópia parar. O arquivo leva a `APP_KEY` e a chave do acesso remoto.
- **Restaurar:** `./restaurar.sh arquivo.tar.gpg`. Em VPS nova, instale o painel antes e crie o `.senha-backup` com a senha guardada.
- **Versões do app:** saem primeiro para os computadores de teste (marque em Ajustes da máquina) e, depois de 24 horas funcionando, para todos. Se uma versão não abre ou não fala com o painel, o app volta à anterior e a liberação para. Tudo em **Instalação**.
- **Manutenção:** em cliente, máquina ou dispositivo, "Silenciar alertas". Segurança nunca é silenciada.
- **Queda do local:** quando todas as máquinas de uma unidade somem juntas, abre um incidente só. Cadastre as unidades e coloque cada máquina na sua.
- **Saúde dos discos:** no Linux, instale `smartmontools`.
- Painel fora do ar: rode `vigia-painel.sh` em **outra** máquina (instruções no arquivo) ou use um vigia externo.
- Cópias das configurações ficam cifradas com a `APP_KEY` e só administradores abrem.
- 2FA perdido: `docker compose exec web php artisan sj:redefinir-2fa email@...`

## Limites conhecidos

- Não há vídeo ao vivo (só foto do canal), emissão de boleto nem portal do cliente.
- Programas com falhas conhecidas (CVE): só com o Wazuh. O painel mostra as atualizações pendentes.
- A conferência de gravação funciona em Intelbras e Dahua. Na Hikvision aparece só se o canal tem imagem.
- A detecção de ataques cobre senhas erradas, acesso após falhas, novos administradores, serviços instalados, registro apagado e alertas do Defender. Não substitui um SOC com equipe.
- Dispositivo desconhecido só é detectado na mesma rede da máquina que verifica.
