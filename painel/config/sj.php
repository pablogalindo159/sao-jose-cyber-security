<?php

return [
    'nome' => 'São José Cyber Security',
    'empresa' => 'Informática São José',
    'telefone' => '(41) 3283-0558',
    'versao' => '1.20.0',

    // Só quando o painel fica atrás de outro servidor web na mesma máquina.
    'proxies' => array_values(array_filter(explode(',', (string) env('SJ_PROXIES', '')))),

    // Segundos entre envios do app. O painel devolve este valor a cada contato.
    'intervalo_status' => (int) env('SJ_INTERVALO_STATUS', 60),
    'intervalo_inventario' => (int) env('SJ_INTERVALO_INVENTARIO', 21600),

    // Minutos sem contato até a máquina ser considerada offline.
    'minutos_offline' => (int) env('SJ_MINUTOS_OFFLINE', 5),

    'dias_metricas' => (int) env('SJ_DIAS_METRICAS', 40),
    'dias_auditoria' => (int) env('SJ_DIAS_AUDITORIA', 365),

    // Meta mensal exibida no painel, em %.
    'sla' => (float) env('SJ_SLA', 99.5),
    'dias_disponibilidade' => (int) env('SJ_DIAS_DISPONIBILIDADE', 90),

    // Gráficos de longo prazo, no Zabbix.
    'dias_historico' => max(30, (int) env('SJ_DIAS_HISTORICO', 90)),
    'dias_vpn' => (int) env('SJ_DIAS_VPN', 180),
    'dias_arquivos' => (int) env('SJ_DIAS_ARQUIVOS', 90),
    'dias_eventos' => (int) env('SJ_DIAS_EVENTOS', 180),

    // Senhas de equipamentos só são entregues ao app por HTTPS. Ligue apenas em teste local.
    'credenciais_sem_https' => (bool) env('SJ_CREDENCIAIS_SEM_HTTPS', false),

    // Tentativas de senha errada do mesmo IP, em 15 minutos, para abrir incidente.
    'tentativas_login' => (int) env('SJ_TENTATIVAS_LOGIN', 10),
    'dias_aviso_certificado' => 15,

    // Ligados pelo ./modulos.sh grafana.
    'graficos' => (bool) env('SJ_GRAFICOS', false),
    'graficos_longo' => (bool) env('SJ_GRAFICOS_LONGO', false),

    // Trocados só nos testes.
    'versoes' => null,
    'copias' => null,

    // Aviso que não sai é tentado por este tempo; depois de 3 falhas, o outro canal assume.
    'horas_aviso' => 24,

    'perda_alta' => 25,
    'temperatura' => ['abre' => 85, 'fecha' => 75],
    'copias_guardadas' => 30,

    // Uso do link, em % do contratado. Um dia conta como cheio a partir de "minutos"; com "dias" cheios em 7, recomenda contratar mais.
    'link' => ['cheio' => 85, 'alto' => 70, 'normal' => 75, 'minutos' => 60, 'dias' => 3],

    // Abre o incidente em "abre"; só resolve abaixo de "fecha", para não ficar oscilando.
    'limites' => [
        'cpu' => ['abre' => 95, 'fecha' => 85, 'leituras' => 10],
        'memoria' => ['abre' => 95, 'fecha' => 88, 'leituras' => 10],
        'disco' => ['abre' => 90, 'critico' => 96, 'fecha' => 87, 'leituras' => 3],
    ],
];
