# Publicação do Vortexis Clinic na Hostinger

O sistema completo usa PHP 8.2+ e MySQL 8.0.16+ ou MariaDB 10.6+. Exige PDO MySQL, Sodium, OpenSSL, Mbstring, Fileinfo, DOM e GD. Não precisa de Node ou Docker em produção. O frontend estático sozinho não é o sistema.

Para a entrega de 17/11, siga também `ENTREGA.md` (no repositório: `docs/sistema/ENTREGA.md`). O modo por token exige controle de acesso ativado e pagamentos desativados.

## Estrutura da hospedagem

Gere o pacote com `powershell -File scripts/package.ps1`. O pacote comum não contém credenciais, dados, testes ou runtimes. No diretório do domínio mantenha:

```text
diretório do domínio/
  public_html/          única pasta pública
    index.html
    .htaccess
    assets/
    sistema/
    admin/
    sistema-para-terapeutas/
    api/
  server/               código PHP e bibliotecas privadas
  config/               modelos e configurações privadas
  migrations/           schema SQL versionado
  scripts/              utilitários executados somente em CLI
  var/clinic/           sessões e documentos cifrados
```

O conteúdo de `public_html` vai na pasta pública do domínio; as outras pastas ficam ao lado dela. Não coloque banco, backup, configurações ou scripts dentro de `public_html`. Preserve o `.htaccess`.

Antes de substituir o site, guarde uma cópia dos arquivos atuais. Em atualizações, preserve `config/clinic.php`, `config/billing.php`, `config/contact.php` e `var`. Nunca regenere as chaves de uma instalação com dados.

## Banco e configuração

Crie um banco exclusivo pelo hPanel. O schema PHP 2.0 não é compatível com o antigo backend FastAPI. Use o nome completo e usuário fornecidos pela Hostinger.

Execute `scripts/configure.php` no servidor com JSON por entrada padrão, conforme `ENTREGA.md`. Ele gera chaves privadas únicas e impede sobrescrever configuração existente. A conexão PHP local usa o host informado no hPanel (normalmente localhost); a porta padrão é 3306.

Execute `php scripts/migrate.php` pelo SSH ou por uma tarefa CLI temporária no hPanel. Não crie um endpoint público para executar migrations. Confira o resultado e remova a tarefa temporária após a instalação. São cinco migrations, com checksum registrado em `schema_migrations`.

Crie o administrador via `scripts/manage-users.php` ou convite via `scripts/admin-invite.php`. Depois rode:

```sh
php scripts/preflight.php --production --token-only
```

O verificador detecta conexão indisponível, tabelas ausentes, migrations pendentes/divergentes, chaves inválidas, armazenamento público ou sem escrita, administrador ausente e configuração incompatível com entrega por token.

O PHP precisa escrever em `var/clinic`. Restrinja as configurações e chaves ao usuário da aplicação; não use permissões 0777. Confira também a versão e extensões do PHP web, pois podem diferir do PHP CLI.

## HTTPS e operação

Ative SSL e redirecionamento obrigatório para HTTPS. Em `clinic.php`, configure `environment=production` e a origem exata, por exemplo `https://vortexisclinic.com.br`. Se houver subpasta, use `base_path`. Não misture os domínios com e sem www.

Teste pelo domínio real: cadastro, login, resgate do token, gravação e reabertura de paciente, agenda, prontuário, documentos, financeiro interno e relatórios PDF. A API deve enviar `Cache-Control: no-store`; mantenha suas respostas fora de cache/CDN.

Faça backup cifrado com `scripts/backup.php`, valide o arquivo e teste restauração em outro banco vazio. Guarde a chave do backup separada do arquivo. As instruções estão em `ENTREGA.md`.

## Contato institucional e recuperação

O formulário institucional usa SMTP separado, configurado em `config/contact.php` a partir do exemplo. Informe destinatário, remetente do domínio, credenciais SMTP, origens HTTPS e segredo antiabuso. Sem configuração, o formulário informa indisponibilidade; não simula envio.

O contato SMTP não é requisito para usar o sistema por token. A recuperação de senha nesta versão é operacional: verificação de identidade e `scripts/manage-users.php reset-password`, com troca obrigatória no próximo login. Não existe recuperação automática por e-mail nesta versão.

## Diagnóstico

- 503: conferir configuração, conexão com MySQL, migrations, extensões e permissões privadas.
- 403: conferir origem exata, HTTPS e permissões da conta.
- 402: conta ainda sem token ou acesso válido.
- 429: aguardar o intervalo do limite de tentativas.
- Não publicar `qa`, `tests`, `.tools`, arquivos de entrada com senhas ou dumps.

Referências oficiais: [bancos suportados](https://www.hostinger.com/support/which-databases-and-data-tools-are-supported-at-hostinger/) e [acesso SSH](https://www.hostinger.com/support/1583245-how-to-connect-to-a-hosting-plan-via-ssh-in-hostinger/). O plano e as opções exibidas no hPanel prevalecem.

## Cron do Vortexis Management

hPanel › Avançado › Cron Jobs, a cada 15 minutos (ajuste o caminho):

```
php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/management-cron.php
```

Gera lembretes, despesas recorrentes e reprocessa notificações com falha. É seguro rodar em paralelo. Sem ele o Management funciona; só essas rotinas automáticas ficam paradas. Detalhes em [management/README.md](management/README.md).

## Cron do Vortexis Vet

hPanel › Avançado › Cron Jobs, de hora em hora (ajuste o caminho):

```
php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/vet-cron.php
```

Mantém a fila de lembretes de vacinas/preventivos e horários (envio continua manual) e marca orçamentos vencidos. As mesmas rotinas rodam quando a equipe abre as telas; sem o cron o Vet funciona normalmente. Detalhes em [vet/README.md](vet/README.md).

## Cron dos planos personalizados

De hora em hora: `php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/plans-cron.php`. Expira orçamentos, gera faturas de renovação (sem cobrar), aplica mudanças de plano no próximo ciclo e marca inadimplência e expiração. Configuração do provedor em `config/billing.php` (`plans_provider`). Detalhes em [planos/README.md](planos/README.md).
