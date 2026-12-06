<?php
declare(strict_types=1);
// Integração com os produtos especializados por ADAPTADORES SOMENTE LEITURA (contrato v1).
// O atendimento continua canônico no produto de origem: o Management mostra uma projeção administrativa mínima
// (identificador estável, origem, profissional, unidade, sala, horário, estado e valores), nunca cópias editáveis.
// Nada de prontuário: notas, anamneses, sessões, avaliações e arquivos clínicos não são lidos.
// O vínculo exige a mesma pessoa como gestora/titular no Management e no ambiente do produto (verificado no servidor).
namespace VC\MG;

require_once __DIR__.'/Core.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const CONTRACT_VERSION='mg-adapter/1';
/** Mapeamento por produto. Tabelas e colunas são constantes do código; só colunas administrativas são lidas. */
function adapters(): array {
    $std=fn(string $p,string $svcTable,string $svcCol='service_id',string $room='room_id',string $resTable=null)=>['appointments'=>"{$p}_appointments",'patients'=>"{$p}_patients",'patient_col'=>'patient_id','service_table'=>$svcTable,'service_col'=>$svcCol,
        'room_col'=>$room,'rooms'=>$resTable??"{$p}_resources",'statuses'=>['scheduled'=>'requested','confirmed'=>'confirmed','in_progress'=>'in_service','completed'=>'completed','no_show'=>'no_show','canceled'=>'canceled','rescheduled'=>'canceled'],
        'memberships'=>"{$p}_memberships",'manager_roles'=>['manager'],'receivables'=>"{$p}_receivables",'payments'=>"{$p}_payments",'kind_col'=>'kind'];
    return [
        'therapy'=>['appointments'=>'appointments','patients'=>'patients','patient_col'=>'patient_id','service_table'=>null,'service_col'=>null,'room_col'=>null,'rooms'=>null,
            'statuses'=>['scheduled'=>'requested','confirmed'=>'confirmed','completed'=>'completed','missed'=>'no_show','canceled'=>'canceled','rescheduled'=>'canceled'],'memberships'=>null,'manager_roles'=>[],'receivables'=>null,'payments'=>'therapy','kind_col'=>'kind'],
        'aesthetics'=>array_replace($std('ae','ae_procedures','procedure_id','room_id','ae_rooms'),['patients'=>'ae_clients','patient_col'=>'client_id']),
        'physio'=>$std('ph','ph_modalities','modality_id'),
        'nutrition'=>$std('nu','nu_services'), 'dental'=>$std('dt','dt_services'), 'speech'=>$std('sp','sp_services'), 'occupational'=>$std('oc','oc_services'),
        // Medical: chegada na recepção vira "aguardando"; motivo da consulta e prontuário nunca são lidos.
        'medical'=>array_replace_recursive($std('md','md_services'),['statuses'=>['waiting'=>'waiting']]),
        // Vet: só agenda administrativa (horário, veterinário, sala, serviço, nome do animal e estado). Prontuário, internação e tutores nunca são lidos.
        'vet'=>array_replace_recursive($std('vt','vt_services'),['patients'=>'vt_animals','patient_col'=>'animal_id','statuses'=>['waiting'=>'waiting']]),
    ];
}
/** Gestor/titular do ambiente do produto? (Therapy: titular da conta.) */
function managesProductTenant(string $product,int $tenant,int $user): bool {
    $a=adapters()[$product]??null; if (!$a) return false;
    $t=row('SELECT owner_user_id,status,product FROM tenants WHERE id=?',[$tenant]); if (!$t || $t['product']!==$product || $t['status']!=='active') return false;
    if ((int)$t['owner_user_id']===$user) return true;
    if (!$a['memberships']) return false;
    return (bool)scalar("SELECT 1 FROM {$a['memberships']} WHERE tenant_id=? AND user_id=? AND status='active' AND role IN ('".implode("','",$a['manager_roles'])."')",[$tenant,$user]);
}
/** Vínculos ativos e ainda válidos: se quem vinculou deixou de gerir o ambiente do produto, a leitura para na hora (sem apagar o vínculo). */
function activeLinks(array $c): array {
    static $cache=[]; return $cache[$c['tenant_id']]??=array_values(array_filter(rows("SELECT * FROM mg_product_links WHERE tenant_id=? AND status='active'",[$c['tenant_id']]),fn($l)=>managesProductTenant($l['product'],(int)$l['product_tenant_id'],(int)$l['linked_by'])));
}
/** Projeção administrativa de agendamentos de um vínculo, no intervalo UTC. Retorna eventos somente leitura. */
function linkEvents(array $c,array $link,string $from,string $to,?int $professional=null): array {
    $a=adapters()[$link['product']]; $T=$a['appointments']; $P=$a['patients']; $pc=$a['patient_col'];
    $svc=$a['service_table']?", s.name service_name":", NULL service_name"; $svcJoin=$a['service_table']?" LEFT JOIN {$a['service_table']} s ON s.tenant_id=x.tenant_id AND s.id=x.{$a['service_col']}":'';
    $room=$a['room_col']?", r.name room_name":", NULL room_name"; $roomJoin=$a['room_col']?" LEFT JOIN {$a['rooms']} r ON r.tenant_id=x.tenant_id AND r.id=x.{$a['room_col']}":'';
    $args=[$link['product_tenant_id'],$to,$from]; $pw=''; if ($professional) { $pw=' AND x.professional_id=?'; $args[]=$professional; }
    $rows=rows("SELECT x.id,x.{$a['kind_col']} kind,x.professional_id,u.name professional_name,x.start_at,x.end_at,x.status,p.name patient_name$svc$room FROM $T x JOIN users u ON u.id=x.professional_id LEFT JOIN $P p ON p.tenant_id=x.tenant_id AND p.id=x.$pc$svcJoin$roomJoin
        WHERE x.tenant_id=? AND x.start_at<? AND x.end_at>?$pw ORDER BY x.start_at LIMIT 2000",$args);
    return array_map(fn($r)=>['uid'=>$link['product'].':'.$link['product_tenant_id'].':'.$r['id'],'origin'=>$link['product'],'link_id'=>(int)$link['id'],'read_only'=>true,'kind'=>$r['kind']==='block'?'block':'appointment',
        'unit_id'=>(int)$link['unit_id'],'specialty_id'=>$link['specialty_id']?(int)$link['specialty_id']:null,'professional_id'=>(int)$r['professional_id'],'professional_name'=>$r['professional_name'],
        'patient_name'=>$r['kind']==='block'?null:$r['patient_name'],'service_name'=>$r['service_name'],'room_name'=>$r['room_name'],'start_at'=>$r['start_at'],'end_at'=>$r['end_at'],
        'status'=>$a['statuses'][$r['status']]??'requested','source_status'=>$r['status']],$rows);
}
/** Eventos externos de todos os vínculos ativos, respeitando o escopo de unidade de quem consulta. */
function externalEvents(array $c,string $from,string $to,?int $professional=null): array {
    $out=[]; foreach (activeLinks($c) as $l) if (unitAllowed($c,(int)$l['unit_id'])) $out=array_merge($out,linkEvents($c,$l,$from,$to,$professional)); return $out;
}
/** Conflito do profissional com atendimentos dos produtos vinculados (mesma pessoa = mesmo users.id). */
function externalBusy(array $c,int $professional,string $start,string $end): ?array {
    foreach (activeLinks($c) as $l) foreach (linkEvents($c,$l,$start,$end,$professional) as $e) if (!in_array($e['status'],['canceled','no_show'],true)) return $e;
    return null;
}
/** Receita recebida nos produtos vinculados com financeiro incluído (somente totais; estornos descontados). */
function externalRevenue(array $c,string $fromDate,string $toDate,?int $unit=null): array {
    $out=[]; foreach (activeLinks($c) as $l) {
        if (!$l['include_finance'] || !unitAllowed($c,(int)$l['unit_id']) || ($unit && (int)$l['unit_id']!==$unit)) continue; $a=adapters()[$l['product']];
        $cents=$a['payments']==='therapy'
            ? (int)scalar('SELECT COALESCE(SUM(amount_cents),0) FROM payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_date BETWEEN ? AND ?',[$l['product_tenant_id'],$fromDate,$toDate])
            : (int)round((float)scalar("SELECT COALESCE(SUM(amount),0)*100 FROM {$a['payments']} WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?",[$l['product_tenant_id'],$fromDate,$toDate]));
        $out[]=['product'=>$l['product'],'link_id'=>(int)$l['id'],'unit_id'=>(int)$l['unit_id'],'received_cents'=>$cents];
    }
    return $out;
}

function integrationsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='integrations' && $method==='GET') {
        if (!can($c,'integrations.manage')) fail(403,'Sem permissão.','forbidden');
        // Ambientes que a própria pessoa gerencia nos produtos e que ainda não estão vinculados (candidatos verificáveis).
        $cand=[]; foreach (adapters() as $p=>$a) {
            $ids=array_map('intval',query("SELECT id FROM tenants WHERE product=? AND status='active' AND owner_user_id=?",[$p,$c['id']])->fetchAll(\PDO::FETCH_COLUMN));
            if ($a['memberships']) $ids=array_merge($ids,array_map('intval',query("SELECT m.tenant_id FROM {$a['memberships']} m JOIN tenants x ON x.id=m.tenant_id AND x.status='active' WHERE m.user_id=? AND m.status='active' AND m.role IN ('".implode("','",$a['manager_roles'])."')",[$c['id']])->fetchAll(\PDO::FETCH_COLUMN)));
            foreach (array_unique($ids) as $id) $cand[]=['product'=>$p,'product_tenant_id'=>$id,'name'=>scalar('SELECT name FROM tenants WHERE id=?',[$id])];
        }
        return ['contract'=>CONTRACT_VERSION,'items'=>rows('SELECT l.*,x.name product_tenant_name,u.name unit_name,s.name specialty_name,us.name linked_by_name FROM mg_product_links l JOIN tenants x ON x.id=l.product_tenant_id JOIN mg_units u ON u.tenant_id=l.tenant_id AND u.id=l.unit_id LEFT JOIN mg_specialties s ON s.tenant_id=l.tenant_id AND s.id=l.specialty_id JOIN users us ON us.id=l.linked_by WHERE l.tenant_id=? ORDER BY l.status,l.product',[$t]),
            'candidates'=>array_values(array_filter($cand,fn($x)=>!scalar("SELECT 1 FROM mg_product_links WHERE tenant_id=? AND product=? AND product_tenant_id=? AND status='active'",[$t,$x['product'],$x['product_tenant_id']]))),
            'pending'=>[['product'=>'medical','note'=>'Vortexis Medical ainda não existe: adaptador previsto no contrato, não implementado.'],['product'=>'vet','note'=>'Vortexis Vet ainda não existe: exigirá modelo animal/tutor distinto de paciente.']]];
    }
    if ($route==='integrations' && $method==='POST') {
        if (!can($c,'integrations.manage')) fail(403,'Sem permissão.','forbidden'); recentAuth($c);
        $d=body(); $product=choice($d['product']??'',array_keys(adapters())); $pt=integer($d['product_tenant_id']??0); $unit=assertUnit($c,$d['unit_id']??0);
        $spec=idOrNull($d['specialty_id']??null); if ($spec) owned($c,'mg_specialties',$spec,'Especialidade');
        if (!managesProductTenant($product,$pt,$c['id'])) fail(403,'Você precisa ser titular ou gestor ativo do ambiente do produto para vinculá-lo.','link_forbidden');
        return write($c,function() use($c,$t,$product,$pt,$unit,$spec,$d) {
            $old=row('SELECT id,status FROM mg_product_links WHERE tenant_id=? AND product=? AND product_tenant_id=? FOR UPDATE',[$t,$product,$pt]);
            if ($old && $old['status']==='active') fail(409,'Este ambiente já está vinculado.');
            if ($old) { query("UPDATE mg_product_links SET status='active',unit_id=?,specialty_id=?,include_finance=?,linked_by=?,revoked_at=NULL,revoked_by=NULL WHERE tenant_id=? AND id=?",[$unit,$spec,flag($d,'include_finance')?1:0,$c['id'],$t,$old['id']]); $id=(int)$old['id']; }
            else $id=insert('mg_product_links',['tenant_id'=>$t,'product'=>$product,'product_tenant_id'=>$pt,'unit_id'=>$unit,'specialty_id'=>$spec,'include_finance'=>flag($d,'include_finance')?1:0,'linked_by'=>$c['id']]);
            trail($c,'integration.linked','mg_product_link',$id,['product'=>$product,'product_tenant_id'=>$pt]);
            // Registro também no ambiente do produto, para o gestor de lá saber que há uma leitura administrativa.
            \VC\audit('mg.integration.linked_from_management','tenant',$pt,['management_tenant_id'=>$t],['id'=>$c['id'],'tenant_id'=>$pt]);
            return ['id'=>$id];
        });
    }
    if (preg_match('#^integrations/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        if (!can($c,'integrations.manage')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $l=lockOwned($c,'mg_product_links',(int)$m[1],'Vínculo'); query("UPDATE mg_product_links SET status='revoked',revoked_at=?,revoked_by=? WHERE tenant_id=? AND id=?",[now(),$c['id'],$t,$l['id']]); trail($c,'integration.revoked','mg_product_link',(int)$l['id']); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
