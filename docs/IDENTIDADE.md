# Identidade e procedência

Análise feita em 3 de novembro de 2026 antes da implementação.

## Fontes consultadas

- `../Vortexisclinic/Sitevortexisclinic/assets/images/`: logo, símbolo e ícones originais.
- `../Vortexisclinic/Vortexisclinic paleta de cores.png`: paleta específica Clinic / Vortexis Health.
- `../Vortexisclinic/Sitevortexisclinic/assets/css/tokens.css`: tipografia Inter e tokens anteriores.
- `../Vortexisclinic/Sitevortexisclinic/assets/js/config/site.config.js` e `index.html`: nome, assinatura e vínculo com a VORTEXIS.
- `../Vortexis manual de marca.pdf`: manual da marca principal, com outra paleta e outro símbolo. Não é um manual completo da Clinic.
- `../Vortexisclinic/Vortexis_Clinic_Definicao_Produto.pdf`: contexto do segmento de saúde. Arquitetura, ofertas e planos desse documento não foram implementados.
- [Repositório anterior](https://github.com/Henrizinn1006/vortexisclinic): organização correspondente à cópia local; usado como referência, sem alterações.

Os caminhos acima são relativos à raiz `vortexisclinic2.0`.

## Decisão de identidade

A imagem de paleta contém um exemplo ilustrativo com um símbolo em V; os arquivos efetivamente usados no site anterior contêm o vórtice azul/verde. Foram preservados estes arquivos de logo, sem redesenho, recorte, recoloração ou compressão com perda. Círculos e linhas da composição são decoração externa ao símbolo.

| Aplicação | HEX original |
| --- | --- |
| Azul principal | #2463A8 |
| Azul escuro | #173B63 |
| Verde principal | #28A67A |
| Verde claro | #A8E0CF |
| Fundo | #F6FAF9 |
| Superfície | #FFFFFF |
| Texto | #1C2B33 |
| Borda | #DFEAE7 |

Os tons de apoio #5B6B77, #E8F0F9, #E6F6F0 e #1E8462 já existiam no código anterior. Verde escuro é usado em texto para melhorar o contraste. A paleta roxa da Vortexis principal e as paletas antigas sugeridas no documento de definição não substituem a paleta específica Clinic.

Inter é a fonte do site anterior. Mantivemos a família e a hierarquia título/subtítulo/corpo/legenda, com escala responsiva nova. Não existe, nos materiais encontrados, uma especificação formal de tamanhos/pesos da Clinic. A fonte da assinatura da logo é preservada na própria imagem. Nenhuma outra família foi inventada.

## Conteúdo e pendências

São verificáveis: nome, assinatura “Ciência a favor de uma vida mais plena”, vínculo com a VORTEXIS e foco em profissionais e clínicas de saúde. Os textos da apresentação foram reescritos a partir desse contexto sem promessas de funcionalidades, certificações, números ou resultados.

Os três cards traduzem conceitos da identidade e estão marcados no site como conteúdo provisório em validação. Não representam diferenciais comerciais comprovados.

Não encontrados: WhatsApp oficial, redes sociais, confirmação de e-mail comercial, manual completo específico da Clinic e domínio de produção confirmado. Não foram publicados dados presumidos. Depois da confirmação do domínio, adicionar canonical, URL absoluta do Open Graph e sitemap conforme `HOSTINGER.md`.

## Dependências distribuídas

- Inter: fonte variável em WOFF2, subconjunto latino servido localmente; licença OFL em `public_html/assets/fonts/OFL.txt`. Fonte oficial: [Google Fonts / Inter](https://github.com/google/fonts/tree/main/ofl/inter).
- PHPMailer 7.1.1: apenas Exception, PHPMailer e SMTP, com licença LGPL 2.1 em `server/vendor/phpmailer/LICENSE`. [Release oficial](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.1.1). Sem Composer no servidor.
- PHP portátil 8.4.27: usado só para QA local, download oficial e SHA-256 verificado. Não incluído na publicação.
