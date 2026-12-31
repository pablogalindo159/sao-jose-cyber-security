# Chave de assinatura das atualizações

`chaves/assinatura.privada` assina as novas versões do app. Os apps instalados só aceitam atualização assinada por ela.

- Guarde uma cópia fora do servidor e não envie a ninguém nem ao GitHub.
- Se perder, os apps já instalados não se atualizam mais sozinhos: será preciso reinstalar em cada máquina.
- O código do app pode ficar no GitHub e na VPS. A chave, nunca: a pasta `client/chaves/` está fora do Git.
