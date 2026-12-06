# Entrega com acesso vitalício — 17/11/2026

Domínio confirmado no hPanel: `https://vortexisclinic.com.br`.
O cliente acessa `/sistema/`; a administração fica em `/admin/`.

## Instalação

1. Faça backup da instalação existente antes de publicar. O banco antigo do projeto FastAPI não é compatível com as migrations PHP; use um banco exclusivo para o Clinic 2.0. Não importe dados demonstrativos.
2. Envie `public_html`, `server`, `config`, `migrations` e `scripts` conforme `HOSTINGER.md`. As quatro últimas pastas ficam fora da raiz pública.
3. No servidor, execute `scripts/configure.php` com JSON por entrada padrão. Use os dados do banco criado no hPanel, `origin=https://vortexisclinic.com.br`, `registration_enabled=true` e `token_only=true`. O utilitário gera chaves exclusivas e mantém pagamentos desligados.
4. Execute `php scripts/migrate.php`. São cinco migrations, registradas com SHA-256. Uma segunda execução não recria dados.
5. Crie o administrador com `scripts/manage-users.php create-admin` (JSON por entrada padrão contendo `name`, `email`, `password`). A senha inicial deve ter pelo menos 12 caracteres e será trocada no primeiro acesso. Alternativamente, crie um convite privado com `scripts/admin-invite.php` e aceite-o em até 48 horas.
6. Execute `php scripts/preflight.php --production --token-only`. O resultado precisa aprovar conexão, tabelas, migrations, armazenamento, chaves, administrador, cadastro e controle por token. Não use `billing-preflight.php` nesta entrega: ele é específico de Mercado Pago.

JSON de configuração, preenchido somente em arquivo privado temporário no servidor:

```json
{
  "origin": "https://vortexisclinic.com.br",
  "base_path": "",
  "registration_enabled": true,
  "token_only": true,
  "db": {
    "host": "localhost", "port": 3306,
    "name": "BANCO_DO_HPANEL", "user": "USUARIO_DO_HPANEL",
    "password": "PREENCHER_APENAS_NO_ARQUIVO_PRIVADO"
  }
}
```

```sh
php scripts/configure.php < /CAMINHO-PRIVADO/instalacao.json
php scripts/migrate.php
php scripts/manage-users.php create-admin < /CAMINHO-PRIVADO/admin.json
php scripts/preflight.php --production --token-only
```

Não sobrescreva `clinic.php`, `billing.php`, documentos ou chaves numa atualização. Apague os arquivos temporários de entrada depois de concluir a instalação. Controles salvos no painel administrativo prevalecem sobre os valores padrão dos arquivos; confira cadastro habilitado e exigência de acesso habilitada também no painel.

## Token e primeiro uso

Na administração, abra **Assinaturas e tokens → Gerar token**, escolha **Vitalício**, limite **1 conta** e uma identificação do cliente. Copie o código exibido uma única vez e envie pelo canal privado combinado. Não gere o token definitivo no banco de desenvolvimento: ele só funciona no banco em que foi criado.

O cliente cria sua conta em `/sistema/`, entra em **Minha assinatura**, cola o código e seleciona **Resgatar token**. O painel informa acesso vitalício, sem mensalidade. O token não expira por tempo e pode ser revogado pelo administrador. Não há cobrança externa nesta entrega.

## Conferência pelo domínio real

- Confirmar HTTPS e login em janela nova.
- Criar uma conta de homologação identificada como fictícia; antes do token, o acesso aos módulos deve estar bloqueado.
- Resgatar um token separado de homologação; confirmar que o token de uso único não funciona em outra conta.
- Cadastrar um paciente fictício, agendar, registrar atendimento, gravar prontuário e reabrir após sair/entrar.
- Subir e baixar um documento fictício, gerar PDF e conferir o financeiro interno.
- Confirmar no navegador que `/config/clinic.php`, `/server/`, `/scripts/` e `/var/` não estão disponíveis publicamente.
- Criar e verificar backup cifrado; guardar a chave separadamente do arquivo. Conferir restauração em banco vazio de homologação.
- Desativar contas e revogar tokens de homologação; emitir um token novo e exclusivo para o cliente.

## Backup

```sh
php scripts/backup.php keygen /CAMINHO-PRIVADO/backup-key.txt
php scripts/backup.php create /CAMINHO-PRIVADO/clinic-AAAA-MM-DD.vcb /CAMINHO-PRIVADO/backup-key.txt
php scripts/backup.php verify /CAMINHO-PRIVADO/clinic-AAAA-MM-DD.vcb /CAMINHO-PRIVADO/backup-key.txt
```

O snapshot inclui tabelas, documentos cifrados e chaves de aplicação, protegido por uma chave independente. Sessões não são restauradas. Agende cópias diárias em caminho privado com nomes distintos e retenção definida; mantenha uma cópia protegida fora da hospedagem. Nunca restaure sobre um banco em uso.

Recuperação de senha nesta versão é feita pelo administrador, com verificação de identidade e `scripts/manage-users.php reset-password`. Não há envio automático de recuperação por e-mail. Contato institucional depende de SMTP separado e não interfere no acesso por token.
