<?php

return [
    // Bloqueio de IP feito pelo sistema vence sozinho se ninguém decidir. Isolamento não vence.
    'horas_bloqueio' => 24,
    // Freio: acima disto, só avisa. Evita parar a empresa inteira por um engano.
    'isolamentos_por_hora' => 3,
    'bloqueios_por_hora' => 50,
    // Certeza mínima da IA para agir sozinha.
    'ia_certeza' => 80,

    // "auto" = o sistema pode aplicar sozinho quando o cliente tem correção automática ligada.
    // As outras têm botão, porque podem atrapalhar algum uso legítimo.
    'correcoes' => [
        'telnet' => ['nome' => 'Desligar o Telnet', 'auto' => true, 'cuidado' => null],
        'ftp' => ['nome' => 'Desligar o FTP', 'auto' => true, 'cuidado' => null],
        'bandwidth' => ['nome' => 'Desligar o teste de banda', 'auto' => true, 'cuidado' => null],
        'socks' => ['nome' => 'Desligar o proxy SOCKS', 'auto' => true, 'cuidado' => null],
        'dns_aberto' => ['nome' => 'Fechar o DNS para a internet', 'auto' => true, 'cuidado' => null],
        'proxy' => ['nome' => 'Desligar o proxy web', 'auto' => false, 'cuidado' => 'Confirme que ninguém usa o proxy do roteador.'],
        'upnp' => ['nome' => 'Desligar o UPnP', 'auto' => false, 'cuidado' => 'Jogos, câmeras e alguns telefones podem depender dele.'],
        'gestao_aberta' => ['nome' => 'Fechar a administração para a internet', 'auto' => false, 'cuidado' => 'Depois disto, o acesso ao roteador só funciona pela rede interna ou pela VPN.'],
        'autorun' => ['nome' => 'Desligar a execução automática de pen drive', 'auto' => true, 'cuidado' => null],
        'llmnr' => ['nome' => 'Desligar o LLMNR', 'auto' => true, 'cuidado' => null],
        'smb1' => ['nome' => 'Desligar o SMBv1', 'auto' => false, 'cuidado' => 'Impressora ou sistema antigo que grava em pasta pode parar. Vale depois de reiniciar.'],
        'rdp_nla' => ['nome' => 'Exigir login antes da Área de Trabalho Remota', 'auto' => false, 'cuidado' => 'Computador muito antigo pode deixar de conectar.'],
    ],

    // Configurações fracas lidas pelo app: código => [severidade, título, risco].
    'fraquezas' => [
        'smb1' => ['alta', 'SMBv1 ligado', 'É a porta usada pelo WannaCry para se espalhar.'],
        'rdp_nla' => ['alta', 'Área de Trabalho Remota sem login prévio', 'Deixa a tela de entrada exposta a falhas e a ataques de senha.'],
        'llmnr' => ['media', 'LLMNR ligado', 'Permite capturar senhas de quem está na mesma rede.'],
        'autorun' => ['media', 'Execução automática de pen drive', 'Um pen drive infectado pode agir ao ser conectado.'],
        'uac' => ['alta', 'Controle de conta de usuário (UAC) desligado', 'Qualquer programa roda como administrador. Religue no Windows e reinicie.'],
        'ssh_root' => ['alta', 'SSH aceita root com senha', 'Use chave e PermitRootLogin prohibit-password.'],
        'ssh_senha' => ['baixa', 'SSH aceita senha', 'Prefira só chave.'],
    ],
];
