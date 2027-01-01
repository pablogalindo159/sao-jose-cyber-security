<?php

return [
    // Portas conferidas de fora: gravidade e o que costuma responder nela.
    'portas' => [
        3389 => ['critica', 'Área de Trabalho Remota'], 445 => ['critica', 'compartilhamento de arquivos'], 139 => ['critica', 'compartilhamento de arquivos'],
        1433 => ['critica', 'SQL Server'], 3306 => ['critica', 'MySQL'], 5432 => ['critica', 'PostgreSQL'], 3050 => ['critica', 'Firebird'], 1521 => ['critica', 'Oracle'],
        27017 => ['critica', 'MongoDB'], 6379 => ['critica', 'Redis'], 5900 => ['critica', 'VNC'], 23 => ['critica', 'Telnet'],
        22 => ['alta', 'SSH'], 21 => ['alta', 'FTP'], 5985 => ['alta', 'administração remota do Windows'], 8291 => ['alta', 'Winbox do MikroTik'], 8728 => ['alta', 'API do MikroTik'],
        554 => ['alta', 'vídeo de câmera'], 37777 => ['alta', 'DVR Intelbras ou Dahua'], 8000 => ['alta', 'DVR Hikvision'], 34567 => ['alta', 'DVR'], 9100 => ['alta', 'impressora'], 10000 => ['alta', 'painel de administração'],
        1723 => ['media', 'VPN antiga (PPTP)'], 80 => ['media', 'página web'], 443 => ['media', 'página web segura'], 8080 => ['media', 'página web'], 8443 => ['media', 'página web segura'],
    ],
    // Nomes usados pelos serviços de e-mail mais comuns para a chave DKIM.
    'seletores' => ['google', 'selector1', 'selector2', 'default', 'mail', 'dkim', 'k1', 'k2', 's1', 's2', 'zoho', 'titan1', 'hostingermail-a', 'locaweb', 'x', 'smtp'],
    'registros' => ['lacnic', 'arin', 'ripencc', 'apnic', 'afrinic'],
    'paises' => null, // trocado só nos testes
];
