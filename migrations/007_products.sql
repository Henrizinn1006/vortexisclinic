-- Produtos no mesmo ecossistema: Therapy (existente) e Aesthetics.
-- Contas existentes permanecem como Therapy. Nenhum dado é removido.
ALTER TABLE tenants ADD product VARCHAR(30) NOT NULL DEFAULT 'therapy', ADD INDEX tenants_product (product,status);
ALTER TABLE billing_tokens ADD product VARCHAR(30) NOT NULL DEFAULT 'therapy', ADD INDEX billing_tokens_product (product);
UPDATE managed_systems SET name='Vortexis Therapy' WHERE slug='clinic' AND name='Sistema para Terapeutas';
UPDATE admin_content SET draft_json=REPLACE(draft_json,'Sistema para Terapeutas','Vortexis Therapy') WHERE page='therapists';
UPDATE admin_content SET published_json=REPLACE(published_json,'Sistema para Terapeutas','Vortexis Therapy') WHERE page='therapists' AND published_json IS NOT NULL;
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('aesthetics','Vortexis Aesthetics','Clientes, procedimentos, agenda, fotos, pacotes, financeiro e estoque para clínicas de estética e profissionais autônomos.','aesthetics/','vortexis-aesthetics/',0);
