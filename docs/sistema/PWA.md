# Aplicativo instalável — Vortexis Clinic

Entrada: https://vortexisclinic.com.br/sistema/. A opção **Instalar aplicativo** aparece no login e no menu lateral do consultório. O app usa o mesmo banco e login do site.

Publicado na Hostinger em 23/11/2026 e atualizado para mobile em 24/11/2026. A entrega atual tem 14 recursos conferidos via HTTPS e 45 testes automatizados aprovados. O pacote incremental mais recente está em `release/mobile-20261124/mobile-update.zip`; evidência de publicação em `production-verification.json` na mesma pasta. O pacote inicial permanece em `release/pwa-20261123/`.

- Android/Chrome: o botão abre o convite nativo quando o navegador o disponibiliza. Caso contrário, apresenta os passos pelo menu do Chrome.
- iPhone/iPad: Compartilhar → Adicionar à Tela de Início → Adicionar. Em versões que exibem a opção, manter Abrir como App habilitado. Usar Safari quando o navegador atual não oferecer a instalação.
- Já instalado: o botão fica oculto no modo de aplicativo.

Manifest com identidade estável, início em `/sistema/`, modo standalone e atalhos de Agenda/Pacientes. Ícones 192/512 e Apple 180 exportados da logo original; o ícone maskable tem fundo opaco e margem segura. `scripts/build-pwa-icons.php` reproduz a exportação com GD.

Atualização mobile de 24/11: formulários em uma coluna, campos de 16 px, botões com área de toque mínima de 44 px, menu com fechamento e controle de foco, listas em cartões, agenda iniciando em Dia no celular e rodapé de formulário com ações acessíveis durante a rolagem. A logo original aparece também no botão de instalação e no favicon. Foram alterados somente `index.html`, `assets/app.js`, `assets/views.js`, `assets/pwa.js` e o novo `assets/mobile.css`.

Prévia visual com dados fictícios conferida em larguras de 320, 390, 430, 768 e 1280 px, sem transbordamento horizontal da página. Cadastro e menu conferidos em 390 px e agenda diária em 320 px. Evidências em `qa/mobile-preview-20261124.jpg` e `qa/mobile-published-20261124.jpg`. Ao atualizar uma aba ou aplicativo já aberto, fechar e abrir novamente ou recarregar para carregar os novos arquivos.

O aplicativo exige internet para operar. O service worker armazena apenas a página pública de reconexão, seu CSS e ícones. Não mantém cópias de respostas da API, sessões, pacientes, prontuários, documentos ou relatórios no Cache Storage. Não há fila offline nem reenvio automático de operações. O formulário aberto permanece na tela após falha de rede, conforme o tratamento da API.

Para publicar, preservar `sistema/.htaccess`, `manifest.webmanifest`, `sw.js`, `offline.html`, `icons/` e os módulos/CSS. `sw.js` não deve receber cache permanente no servidor. Atualizar a versão do cache ao alterar a página offline ou seus arquivos. Não instalar o service worker antigo do projeto legado.

Validação automatizada: `node --test tests/sistema/pwa.test.mjs tests/sistema/dom.test.mjs tests/sistema/billing.dom.test.mjs`. Verificar publicação HTTPS, MIME do manifest, arquivos de ícones e a abertura do guia no celular. A instalação nativa final deve ser confirmada em Android e iPhone reais.

Referências: [instalação PWA (MDN)](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Guides/Making_PWAs_installable), [apps na Tela de Início (WebKit)](https://webkit.org/blog/17333/webkit-features-in-safari-26-0/).
