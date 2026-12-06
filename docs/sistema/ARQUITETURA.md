# ADR-001: área privada modular em PHP e MySQL

Status: implementada progressivamente nesta entrega. Data: 04/11/2026.

## Contexto
Expandir o site existente, com hospedagem compartilhada, banco novo, isolamento entre contas e dados clínicos sensíveis. Sem VPS, processos permanentes, gateway, IA ou serviços externos de aplicação.

## Decisão
Frontend estático em `public_html/sistema`, página comercial em `sistema-para-terapeutas` e API JSON em `api/clinic.php?r=...`. Backend modular em `server/app`, fora da pasta pública. PDO com prepared statements nativos e MySQL/InnoDB. O servidor de prévia Node serve apenas o institucional; a área privada exige PHP e MySQL.

Contas usam `tenants`, usuários globais e vínculos `tenant_users`. Profissionais têm escopo próprio; assistentes recebem escopos explícitos. Toda consulta de recurso valida tenant, função e profissional. Chaves estrangeiras compostas impedem ligações entre contas. O administrador da plataforma não é membro automático de nenhuma conta e não pode consultar dados clínicos.

Datas da agenda são persistidas em UTC e interpretadas no fuso da conta. Dinheiro é inteiro em centavos. Atendimentos, faturas, recebimentos e alocações são entidades distintas. Um pagamento antecipado é receita recebida e crédito disponível; uma sessão concluída não é receita por si só.

Prontuários e registros restritos têm tabelas distintas. Conteúdo e versões são cifrados com XChaCha20-Poly1305 e contexto autenticado (tenant/tipo/id/versão). Chaves versionadas ficam fora da pasta pública. Finalizados só recebem adendos. Arquivos são cifrados fora da raiz web. Exportações clínicas exigem reautenticação recente e finalidade explícita.

As escritas de uma conta são serializadas por trava transacional no tenant. Essa escolha simplifica conflitos de horários, limites de pacotes, alocação financeira e cadeia de auditoria na carga esperada de pequenas contas. Futuramente pode evoluir para travas por profissional/recurso, com testes de concorrência equivalentes.

## Alternativas
Framework com servidor Node e banco externo: incompatível com as restrições de hospedagem. SPA persistida em localStorage: inadequada para isolamento e dados reais. PHP modular com arquivos privados e MySQL: menor infraestrutura, exige disciplina de testes e manutenção explícita das políticas de acesso.

## Consequências
Sem etapa de build, sem Node em produção. PHP 8.2+, PDO MySQL, Sodium, OpenSSL, Fileinfo, Mbstring e GD para PDF. Dompdf distribuído localmente; fontes e imagens locais. Migrations e utilitários de backup/restore são CLI, nunca endpoints públicos. Produção depende de domínio HTTPS, segredos e banco da Hostinger, além da revisão de segurança e responsabilidade profissional.
