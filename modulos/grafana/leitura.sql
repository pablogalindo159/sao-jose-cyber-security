-- Usuário do Grafana: lê só o necessário. Senhas de equipamentos, usuários e cópias ficam fora.
DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='leitura') THEN CREATE ROLE leitura LOGIN; END IF; END $$;
ALTER ROLE leitura PASSWORD :'senha';
ALTER ROLE leitura SET default_transaction_read_only = on;
GRANT USAGE ON SCHEMA public TO leitura;
GRANT SELECT ON metricas, trafego, disponibilidade TO leitura;
GRANT SELECT (id, nome, ativo) ON clientes TO leitura;
GRANT SELECT (id, cliente_id, nome, apelido, tipo, visto_em, temperatura) ON maquinas TO leitura;
GRANT SELECT (id, cliente_id, nome, tipo, verificado_em, respondeu_em) ON dispositivos TO leitura;
GRANT SELECT (id, cliente_id, titulo, severidade, categoria, aberto_em, resolvido_em) ON incidentes TO leitura;
