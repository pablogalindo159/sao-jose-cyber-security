<?php
// Agenda o envio pelo próprio pfSense, para ele continuar depois de atualizar ou reiniciar.
// Uso: cron.php sim|nao MINUTO|nao A-CADA
require_once 'config.inc';
require_once 'util.inc';
require_once 'services.inc';
$c = '/bin/sh /usr/local/sjcyber/enviar.sh ';
install_cron_job($c.'dados', $argv[1] === 'sim', $argv[1] === 'sim' ? $argv[3] : '*', '*', '*', '*', '*', 'root');
install_cron_job($c.'copia', $argv[2] !== 'nao', $argv[2] === 'nao' ? '0' : $argv[2], '3', '*', '*', '*', 'root');
