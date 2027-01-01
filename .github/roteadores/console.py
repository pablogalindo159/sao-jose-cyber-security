"""Conversa com o console serial do firewall virtual. Uso: console.py opnsense|pfsense"""
import sys, time, re, pexpect
qual = sys.argv[1]
cmd = open(f'/tmp/cmd-{qual}').read()
c = pexpect.spawn('socat -,raw,echo=0 UNIX-CONNECT:/tmp/serial.sock', encoding='utf-8', codec_errors='replace', timeout=60)
c.logfile_read = open('/tmp/console.txt', 'w')
def espera(p, t=60): return c.expect(p, timeout=t)
fim = time.time() + 900
while time.time() < fim:
    i = espera([r'login: ?$', r'Enter an option:', r'[Dd]o you want to (configure|proceed)|configure (LAGGs|VLANs)', r'Press any key to start the (manual )?(interface|config)', pexpect.TIMEOUT], 30)
    if i == 0:
        c.sendline('root' if qual == 'opnsense' else 'admin')
        espera('assword:'); c.sendline('opnsense' if qual == 'opnsense' else 'pfsense')
    elif i == 1: break
    elif i == 2: c.sendline('n')
    elif i == 4: c.sendline('')
c.sendline('8'); espera(r'[#$%>] ?$')
def roda(x, t=90):
    c.sendline(x + '; echo FIM""_$?'); espera(r'FIM_(\d+)', t); return c.match.group(1), c.before
c.sendline('/bin/sh'); espera(r'[#$] ?$')
c.sendline('stty cols 2000; export TERM=dumb'); espera(r'[#$] ?$')
for _ in range(20):
    if roda('curl -fsS -m 5 -o /dev/null http://10.0.2.2:8000/up')[0] == '0': break
    time.sleep(5)
r, s = roda(cmd, 180); print('INSTALACAO', r, s[-600:])
r2, s2 = roda('ls -la /usr/local/sjcyber /usr/local/etc/cron.d; grep sjcyber /etc/crontab /usr/local/etc/cron.d/* ; cat /etc/version /usr/local/opnsense/version/core; /usr/local/bin/php -v | head -1'); print(s2[-1500:])


time.sleep(135)   # dois envios agendados, sem ninguem mandar
if r != '0': sys.exit(1)
