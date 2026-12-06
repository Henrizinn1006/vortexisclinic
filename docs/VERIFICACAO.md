# Verificação da entrega

Executada em 3 de novembro de 2026. Site não publicado; configuração SMTP real não fornecida.

## Resultados

| Verificação | Resultado |
| --- | --- |
| Validação JavaScript, Node test runner | 7 testes passaram |
| Integração PHP + SMTP TLS em loopback | 12 testes passaram |
| PHP lint (endpoint, serviço, configuração e biblioteca) | Sem erros de sintaxe |
| Requisição HTTP à página via servidor PHP | 200 |
| Assets, âncoras, referências ARIA e estrutura HTML | Passaram |
| Logos e ícones versus originais | SHA-256 idêntico |
| Produtos/carrinho/checkout no HTML | Ausentes |
| Dependências npm de produção | Nenhuma |

A integração executa o endpoint PHP real com certificados de teste válidos para loopback, verificação TLS ativa e um servidor SMTP local. Nenhuma mensagem externa é enviada. Dados são sintéticos. Verificamos: ausência de configuração, CSRF, origem, validação de todos os campos, honeypot, tentativa de injeção de cabeçalho, tamanho máximo, JSON e tipo de conteúdo inválidos, método HTTP, envio aceito por SMTP com UTF-8, falha SMTP, bloqueio de token repetido, limite de tentativas e ausência de dados pessoais nos contadores.

## Limites conhecidos

- A ferramenta de navegador bloqueou a inspeção da prévia local por política do ambiente. Não foram realizados screenshots, inspeção visual desktop/celular ou testes de interação completos no navegador. Nenhum mecanismo alternativo foi usado para contornar esse bloqueio.
- A responsividade foi implementada com breakpoints em 1100, 900, 760 e 480 px. Ainda precisa de revisão visual em dispositivos reais, teclado, leitores de tela e zoom. Não há declaração de conformidade WCAG auditada.
- O servidor de desenvolvimento PHP não interpreta `.htaccess`. CSP, compressão, cache, SSL e configuração do Apache/LiteSpeed precisam ser conferidos na Hostinger.
- SMTP com a conta oficial e recebimento real não foram testados porque faltam credenciais e contatos confirmados.
- Domínio, URLs canônicas, sitemap, redes e textos provisórios aguardam confirmação.

## Reproduzir

```powershell
node --test tests/contact.test.mjs
node scripts/check.mjs
php -l public_html/api/contact.php
php -l server/contact-service.php
python tests/integration.py --php caminho/para/php.exe
```

Para a integração, instale `cryptography` no Python de desenvolvimento se necessário. A pasta temporária de testes é criada em `qa/test-runtime` e removida após concluir, com verificação de que o caminho permanece dentro dessa pasta. O PHP portátil e as ferramentas locais não entram no ZIP de publicação.
