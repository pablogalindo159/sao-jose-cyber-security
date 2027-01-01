<?php

// Balanceamento no MikroTik: o que pode ir para o outro link e o que nunca vai.
$dns = (require __DIR__.'/dns.php')['categorias'];

return [
    'versao_app' => '1.15.0',
    'liga' => 90,
    'volta' => 70,

    'pesados' => [
        'video' => ['nome' => 'Vídeo e música (YouTube, Netflix, Spotify)', 'sites' => $dns['video']['dominios']],
        'social' => ['nome' => 'Redes sociais (Instagram, Facebook, TikTok)', 'sites' => $dns['social']['dominios']],
        'atualizacoes' => ['nome' => 'Atualizações do Windows', 'sites' => ['windowsupdate.com', 'update.microsoft.com', 'delivery.mp.microsoft.com', 'dl.delivery.mp.microsoft.com']],
        'jogos' => ['nome' => 'Jogos', 'sites' => $dns['jogos']['dominios']],
    ],

    // Derrubam o acesso se o IP mudar no meio: sempre no link principal. O que não for reconhecido também fica.
    'fixos' => ['bb.com.br', 'caixa.gov.br', 'itau.com.br', 'bradesco.com.br', 'santander.com.br', 'sicredi.com.br', 'sicoob.com.br', 'banrisul.com.br', 'nubank.com.br', 'inter.co', 'bancointer.com.br', 'c6bank.com.br', 'btgpactual.com', 'safra.com.br', 'mercadopago.com.br', 'mercadopago.com', 'pagseguro.com.br', 'pagbank.com.br', 'pagseguro.uol.com.br', 'stone.com.br', 'cielo.com.br', 'userede.com.br', 'getnet.com.br', 'picpay.com', 'asaas.com', 'gov.br', 'gestaoclick.com', 'gestaoclick.com.br', 'bling.com.br', 'totvs.com.br'],
];
