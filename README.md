# Vortexis Clinic 2.0

Produtos: **Vortexis Therapy** (`/sistema/`, antigo Sistema para Terapeutas), **Vortexis Aesthetics** (`/aesthetics/`), **Vortexis Physio** (`/physio/`), **Vortexis Nutrition** (`/nutrition/`), **Vortexis Dental** (`/dental/`), **Vortexis Speech** (`/speech/`), **Vortexis Occupational** (`/occupational/`), **Vortexis Management** (`/management/`, gestão administrativa multiespecialidade, sem prontuário), **Vortexis Medical** (`/medical/`, clínicas médicas) e **Vortexis Vet** (`/vet/`, clínicas veterinárias). Contratação de um ou vários sistemas em `/planos/` ("Monte seu plano", [docs/planos](docs/planos/README.md)). Índice com pastas, prefixos e documentação de cada um: [docs/PRODUTOS.md](docs/PRODUTOS.md). Produtos integrados são registrados em `server/app/Products.php`.

Entrega com banco e acesso vitalício por token: [roteiro de instalação e validação](docs/sistema/ENTREGA.md). Para essa modalidade, o pagamento permanece desativado. A configuração inicial aceita `token_only=true` e `registration_enabled=true`; valide na hospedagem com `php scripts/preflight.php --production --token-only`.

Site institucional e sistema para terapeutas em PHP/MySQL, com área privada, administração da plataforma e assinaturas. A cobrança mensal (R$ 45) ou anual (R$ 400) está preparada para Mercado Pago, com Pix, cartão e tokens de acesso de um mês, um ano ou vitalício. Consulte [a configuração de pagamentos](docs/sistema/PAGAMENTOS.md). As cobranças permanecem desativadas até configurar e homologar as credenciais.

Para abrir o sistema completo no ambiente local, execute `INICIAR-SISTEMA.ps1` e acesse `http://127.0.0.1:4173/sistema/`. A prévia Node descrita abaixo atende apenas ao site estático.

## Abrir localmente

Com Node instalado, apenas para prévia:

```powershell
npm run preview
```

Abra `http://127.0.0.1:4173`. Não há instalação de dependências npm nem build. Esse servidor local não envia mensagens.

Para testar também o endpoint, com PHP 8.2 ou superior:

```powershell
php -S 127.0.0.1:4173 -t public_html
```

Neste ambiente, há um PHP portátil de testes em `.tools/php/php.exe`. Ele não faz parte da publicação. Em produção, os arquivos estáticos e o PHP são servidos pela Hostinger.

## Organização

```text
public_html/              Arquivos públicos prontos para hospedagem
  index.html              Conteúdo semântico disponível mesmo sem JS
  assets/css/             Tokens, base, componentes e seções
  assets/js/components/   Navegação, animações e formulário
  assets/js/config.js     Canais públicos e redes sociais
  assets/fonts/           Inter variável local e sua licença
  assets/images/          Arquivos originais da marca, sem alteração
  api/contact.php         Endpoint PHP com respostas JSON
config/                   Configuração privada SMTP, fora de public_html
server/                   Validação, envio e PHPMailer 7.1.1
docs/                     Identidade, publicação, verificação e docs/<produto>/ (índice: docs/PRODUTOS.md)
scripts/                  Prévia, verificação e pacote de publicação
tests/                    Testes por produto (tests/<produto>/) e base comum (tests/common/)
qa/                       Resultados locais de teste (não publicar)
release/                  Pacotes entregues por produto e data, com previous/ para voltar
```

## O que está pronto

- Header sticky, menu móvel com teclado/Escape e navegação suave.
- Hero, apresentação institucional, cards de princípios, contato e footer.
- Layouts adaptáveis, movimento reduzido, link para pular conteúdo, foco visível, rótulos e erros associados aos campos.
- Fonte Inter local, imagens com dimensões reservadas, carregamento adiado fora da primeira seção.
- Título, descrição, Open Graph, idioma, robots e hierarquia semântica.
- Formulário com validação de cliente e servidor; estado de sucesso apenas após aceite SMTP; preservação do texto em falhas; CSRF, origem permitida, honeypot e limite por IP com hash.

## Dados que faltam

O e-mail do código antigo não foi tratado como oficial porque estava acompanhado de uma instrução para definir os canais reais. WhatsApp e redes não estavam preenchidos. `assets/js/config.js` permanece vazio nesses campos e o site sinaliza isso.

Para ativar envio real, confirme o destinatário e a caixa remetente, configure SMTP e origens no arquivo privado `config/contact.php`. O formulário permanece explicitamente indisponível sem isso. Nenhum envio é simulado. A entrega na caixa de entrada depende do provedor e precisa ser validada após configurar DNS e SMTP.

Os cards de princípios estão identificados como texto institucional provisório. Faltam um manual completo específico da Clinic (sobretudo regras formais de tipografia/área de proteção), aprovação editorial, domínio final e contatos oficiais. Consulte `docs/IDENTIDADE.md`.

## Verificações

```powershell
npm test
npm run check
python tests/integration.py --php caminho/para/php.exe
```

O teste de integração usa somente um servidor SMTP TLS local e dados sintéticos; requer o pacote Python `cryptography`. Não envia e-mails externos. Confira `docs/VERIFICACAO.md` para resultados e limites.

## Hostinger

Veja `docs/HOSTINGER.md`. Gere um pacote sem credenciais:

```powershell
powershell -File scripts/package.ps1
```

O ZIP terá `public_html`, `config`, `server`, migrations, utilitários e instruções. Coloque as pastas privadas ao lado de `public_html`, nunca dentro dela. O sistema exige PHP e MySQL; Node e Docker não são necessários em produção. Os modelos de configuração vão no pacote, mas as credenciais devem ser preenchidas na hospedagem. Para assinaturas, siga também `docs/sistema/PAGAMENTOS.md`.
