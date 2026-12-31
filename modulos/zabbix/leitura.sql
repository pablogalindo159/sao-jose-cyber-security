-- Usuário do Grafana no banco do Zabbix: só nomes e médias. Senhas e comunidades ficam fora.
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='leitura') THEN CREATE ROLE leitura LOGIN; END IF; END $$;
ALTER ROLE leitura PASSWORD :'senha';
ALTER ROLE leitura SET default_transaction_read_only = on;
GRANT USAGE ON SCHEMA public TO leitura;
GRANT SELECT ON trends TO leitura;
GRANT SELECT (itemid, hostid, key_, name, units) ON items TO leitura;
GRANT SELECT (hostid, host, name, status) ON hosts TO leitura;
GRANT SELECT (hostid, groupid) ON hosts_groups TO leitura;
GRANT SELECT (groupid, name) ON hstgrp TO leitura;
