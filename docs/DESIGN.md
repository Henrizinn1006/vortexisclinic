# Visual dos painéis e sistemas (tema claro e escuro)

- **Arquivos:** `public_html/sistema/assets/theme.css` e `theme.js`, carregados por último em todos os PWAs (Therapy, Aesthetics, Physio, Nutrition, Dental, Speech, Occupational, Management, Medical, Vet) e na administração. Só aparência; nenhuma regra de negócio depende deles.
- **Tema claro (padrão):** fundo verde-água suave com brilhos, barra lateral escura azul-petróleo com item ativo em pílula menta, cartões brancos arredondados com sombra leve, destaque em gradiente petróleo, botão principal azul-marinho, gráficos com barras em gradiente menta e linha suavizada com área.
- **Tema escuro:** fundo #061A24 com brilho turquesa, superfícies translúcidas, bordas turquesa sutis, botão principal turquesa (#3EE6C8) e destaque com contorno luminoso.
- **Alternância:** botão lua/sol no topo (e no canto da tela de login). A escolha fica só neste navegador (`localStorage: vortexis-theme`) e é aplicada antes da primeira pintura, sem piscar.
- As cores fixas antigas dos CSS de cada produto têm equivalentes escuros gerados no fim do `theme.css` (seção "cores fixas dos estilos de cada produto"). Se um produto ganhar uma cor fixa nova, acrescente o equivalente escuro ali ou use as variáveis do tema (`--surface`, `--text`, `--line`, `--accent`...).
- Administração › Sistemas agora é "Sistemas e valores": cartões com ícone, situação, preço mensal e anual (da política vigente dos Planos) e atalhos para "Catálogo e acesso" e "Configurar valores".
- Portais do paciente/tutor e o site público mantêm o visual atual.
