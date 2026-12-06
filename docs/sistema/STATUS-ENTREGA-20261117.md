# Situação da entrega — atualização em 24/11/2026

Sistema publicado em https://vortexisclinic.com.br/sistema/; administração em https://vortexisclinic.com.br/admin/.

## Aplicação e banco

- PHP 8.3 em produção, HTTPS e banco `u187622719_vortexisclinic` configurados. Banco legado `u187622719_clinic` preservado.
- Conta principal `vortexistec@gmail.com` ativa como administradora da plataforma. Acesso ao próprio consultório pelo botão **Abrir sistema**, sem exigir token e sem mudar a sessão da aba administrativa.
- Clientes usam tokens de acesso, inclusive vitalícios. Pagamento da assinatura permanece desabilitado; os lançamentos financeiros internos do consultório funcionam.
- Token definitivo do cliente deve ser gerado pelo administrador na tela de tokens. O token de homologação não deve ser entregue ao cliente.
- Site anterior preservado em pasta privada e arquivo `backup-site-antes-clinic2-20261117.zip`.
- Preflight de produção concluído. Backup cifrado inicial `var/backups/clinic-inicial-20261118.vcb` criado e autenticado. Resultado confirmado no hPanel: “Entrega validada; homologação encerrada; backup cifrado autenticado em 2026-11-18T20:22:02Z.”
- Contas/tenants sintéticos da homologação foram desativados e o token sintético foi revogado pelo script de encerramento. A tarefa cron temporária desse script foi removida em 23/11/2026 após conferir o resultado.

## PWA publicado em 23/11/2026

- Botão **Instalar aplicativo** no login e no menu do consultório.
- Convite de instalação do Android quando disponibilizado pelo navegador; guia de instalação para iPhone/iPad e demais navegadores.
- Manifest com modo de aplicativo, atalhos de Agenda/Pacientes e logo original em 192, 512 e 180 pixels.
- Tela pública de reconexão quando não há internet. O cache do service worker contém somente essa tela, seu CSS e ícones; respostas clínicas, sessões e documentos não são armazenados nele.
- Publicação de somente 12 arquivos do PWA. Configuração, banco, servidor e módulos existentes foram preservados.
- Pacote: `release/pwa-20261123/pwa-update.zip`. Versões públicas anteriores de `index.html` e `app.js` guardadas na pasta `previous` da mesma entrega.

## Validações

- Mobile publicado em 24/11/2026: formulários em uma coluna, campos legíveis, botões maiores, menu acessível, listas em cartões, agenda diária inicial e logo no botão de instalação. Pacote incremental de cinco arquivos em `release/mobile-20261124/mobile-update.zip`; versões públicas anteriores preservadas em `previous/`. Servidor, configuração e banco não foram alterados nesta atualização.

- Base inicial: 87 testes locais de interface/contato, API real, assinaturas/tokens, backup/restore e instalação/persistência.
- Correção de acesso administrativo: testes de isolamento por área/tenant e revogação; regressão de 30 testes da API aprovada.
- Homologação em produção: 25 verificações com dados fictícios, incluindo login, ativação vitalícia, persistência, pacientes, agenda, prontuário, financeiro, relatórios, documentos e isolamento entre clientes.
- PWA/mobile: 45 testes automatizados de interface, faturamento e instalação aprovados, incluindo preservação das ações nas tabelas e foco/fechamento do menu. `node scripts/check.mjs` aprovado.
- Conferência HTTPS dos 14 recursos aprovada em `release/mobile-20261124/production-verification.json`. Textos correspondem aos hashes locais; PNGs têm dimensões e pixels idênticos apesar da recompressão na entrega. Manifest e service worker têm MIME e controle de cache adequados; `.htaccess` retorna 403.
- Prévia móvel local acessível e conferida em 24/11, somente com dados fictícios: larguras de 320, 390, 430, 768 e 1280 px sem transbordamento horizontal da página. Cadastro em 390 px com campos de 16 px e ações fixas, menu e agenda diária em 320 px conferidos visualmente. Evidências em `qa/mobile-preview-20261124.jpg` e `qa/mobile-published-20261124.jpg`.
- Login publicado com logo e botão de instalação conferido visualmente. O guia de instalação foi conferido na entrega do PWA. A instalação nativa em aparelhos Android/iPhone físicos ainda não foi testada.

Não reimportar o schema inicial. Futuras mudanças de banco devem usar somente migrations pendentes. Configurações, senhas e chaves nunca devem entrar no pacote público. O backup acima está no servidor; manter também cópia externa cifrada e a chave em local separado conforme o procedimento de entrega.
