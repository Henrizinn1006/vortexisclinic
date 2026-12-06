<?php
declare(strict_types=1);
// Registro único dos produtos integrados da Vortexis Clinic.
// Login central, painel de administração, tokens, preços, catálogo e backup leem esta lista:
// um produto novo entra aqui uma vez, em vez de ser repetido em cada arquivo do núcleo.
namespace VC;

/**
 * Produtos com ambiente próprio (além do Vortexis Therapy, que usa tenant_users).
 * prefix: prefixo das tabelas e das chaves de configuração (ex.: ph_memberships, ph_grace_days).
 * ns: namespace PHP do produto. token: prefixo dos tokens de acesso.
 * launch/landing: caminhos fixos no catálogo. files: pasta privada de arquivos cifrados e tabela que a referencia.
 */
const SUITE_PRODUCTS=[
    'aesthetics'=>['name'=>'Vortexis Aesthetics','short'=>'Aesthetics','prefix'=>'ae','ns'=>'AE','dir'=>'aesthetics','token'=>'VA-','launch'=>'aesthetics/','landing'=>'vortexis-aesthetics/','files'=>'ae-photos','files_table'=>'ae_photos'],
    'physio'=>['name'=>'Vortexis Physio','short'=>'Physio','prefix'=>'ph','ns'=>'PH','dir'=>'physio','token'=>'VP-','launch'=>'physio/','landing'=>'vortexis-physio/','files'=>'ph-files','files_table'=>'ph_attachments'],
    'nutrition'=>['name'=>'Vortexis Nutrition','short'=>'Nutrition','prefix'=>'nu','ns'=>'NU','dir'=>'nutrition','token'=>'VN-','launch'=>'nutrition/','landing'=>'vortexis-nutrition/','files'=>'nu-files','files_table'=>'nu_attachments'],
    'dental'=>['name'=>'Vortexis Dental','short'=>'Dental','prefix'=>'dt','ns'=>'DT','dir'=>'dental','token'=>'VD-','launch'=>'dental/','landing'=>'vortexis-dental/','files'=>'dt-files','files_table'=>'dt_attachments'],
    'speech'=>['name'=>'Vortexis Speech','short'=>'Speech','prefix'=>'sp','ns'=>'SP','dir'=>'speech','token'=>'VS-','launch'=>'speech/','landing'=>'vortexis-speech/','files'=>'sp-files','files_table'=>'sp_attachments'],
    'occupational'=>['name'=>'Vortexis Occupational','short'=>'Occupational','prefix'=>'oc','ns'=>'OC','dir'=>'occupational','token'=>'VO-','launch'=>'occupational/','landing'=>'vortexis-occupational/','files'=>'oc-files','files_table'=>'oc_attachments'],
    'vet'=>['name'=>'Vortexis Vet','short'=>'Vet','prefix'=>'vt','ns'=>'VT','dir'=>'vet','token'=>'VVT-','launch'=>'vet/','landing'=>'vortexis-vet/','files'=>'vt-files','files_table'=>'vt_attachments'],
    'medical'=>['name'=>'Vortexis Medical','short'=>'Medical','prefix'=>'md','ns'=>'MD','dir'=>'medical','token'=>'VMD-','launch'=>'medical/','landing'=>'vortexis-medical/','files'=>'md-files','files_table'=>'md_attachments'],
    'management'=>['name'=>'Vortexis Management','short'=>'Management','prefix'=>'mg','ns'=>'MG','dir'=>'management','token'=>'VM-','launch'=>'management/','landing'=>'vortexis-management/','files'=>'mg-files','files_table'=>''],
];
/** Todos os produtos aceitos em tokens, filtros e criação de contas. */
function productSlugs(): array { return ['therapy',...array_keys(SUITE_PRODUCTS)]; }
function suiteProduct(string $slug): ?array { return SUITE_PRODUCTS[$slug]??null; }
/** Carrega o núcleo do produto e devolve o nome qualificado de uma função dele. */
function productFunction(string $slug,string $file,string $fn): string {
    $p=SUITE_PRODUCTS[$slug]??fail(422,'Produto inválido.');
    require_once dirname(__DIR__).'/'.$p['dir'].'/'.$file.'.php';
    return 'VC\\'.$p['ns'].'\\'.$fn;
}
/** Usuário tem vínculo ativo ou convite em algum produto que não é o Therapy. */
function hasSuiteMembership(int $user,bool $activeTenantOnly=false): bool {
    $parts=[];$args=[];
    foreach (SUITE_PRODUCTS as $slug=>$p) {
        $parts[]=$activeTenantOnly
            ?"SELECT 1 FROM {$p['prefix']}_memberships m JOIN tenants t ON t.id=m.tenant_id WHERE m.user_id=? AND m.status IN ('active','invited') AND t.status='active' AND t.product='$slug'"
            :"SELECT 1 FROM {$p['prefix']}_memberships WHERE user_id=? AND status IN ('active','invited')";
        $args[]=$user;
    }
    return (bool)scalar(implode(' UNION ',$parts).' LIMIT 1',$args);
}
function suiteProductNames(): string { return implode(', ',array_column(SUITE_PRODUCTS,'short')); }
