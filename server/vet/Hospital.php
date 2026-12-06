<?php
declare(strict_types=1);
// Internação (módulo opcional, desligado por padrão em Configurações). Leitos são recursos do tipo "bed".
// Admissão, responsável, evolução e ordens registradas pelo veterinário; administração de medicamentos e alimentação registradas pela equipe
// SOMENTE contra uma ordem ativa do veterinário (dose, via e horário escritos por ele; o sistema não calcula doses). Alta, transferência ou óbito encerram.
// Não há monitoramento em tempo real, alarmes clínicos ou integração com equipamentos.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Patients.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const ADMISSION_OUTCOMES=['discharged'=>'Alta','transferred'=>'Transferência','deceased'=>'Óbito'];
const ENTRY_KINDS=['evolution'=>'Evolução','order'=>'Ordem do veterinário','administration'=>'Administração registrada','feeding'=>'Alimentação'];

function admissionPurpose(int $t,int $id): string { return "$t:vt_admission:$id"; }
function entryPurpose(int $t,int $id): string { return "$t:vt_admission_entry:$id"; }
function hospitalEnabled(array $c): void { if (!tenantSettings($c['tenant_id'])['hospitalization_enabled']) fail(422,'O módulo de internação está desativado. Ative em Configurações se a clínica usa internação.','module_disabled'); }
function admissionEntries(array $c,array $a): array {
    $t=$c['tenant_id']; $out=[];
    foreach (rows('SELECT e.*,u.name author_name FROM vt_admission_entries e JOIN users u ON u.id=e.author_id WHERE e.tenant_id=? AND e.admission_id=? ORDER BY e.recorded_at,e.id',[$t,$a['id']]) as $e)
        $out[]=['id'=>(int)$e['id'],'kind'=>$e['kind'],'order_id'=>$e['order_id']?(int)$e['order_id']:null,'status'=>$e['status'],'recorded_at'=>$e['recorded_at'],'author_name'=>$e['author_name']]+json_decode(decrypt($e['encrypted_payload'],entryPurpose($t,(int)$e['id'])),true);
    return $out;
}
function bedFree(array $c,int $bed,?int $except=null): void {
    $b=owned($c,'vt_resources',$bed,'Leito'); if ($b['kind']!=='bed' || !$b['active'] || $b['availability']!=='available') fail(422,'Leito indisponível.');
    $busy=(int)scalar("SELECT COUNT(*) FROM vt_admissions WHERE tenant_id=? AND bed_id=? AND status='admitted'".($except?' AND id<>'.(int)$except:''),[$c['tenant_id'],$bed]);
    if ($busy>=(int)$b['capacity']) fail(409,'Leito ocupado.','bed_busy');
}

function hospitalRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if (!can($c,'clinical.read') && !can($c,'clinical.assist')) fail(403,'Sem permissão.','forbidden');
    if ($route==='admissions' && $method==='GET') {
        $st=choice($_GET['status']??'admitted',['admitted','discharged','transferred','deceased']);
        return ['items'=>rows('SELECT d.id,d.animal_id,a.name animal_name,s.name species,d.bed_id,b.name bed_name,d.status,d.admitted_at,d.discharged_at,u.name professional_name FROM vt_admissions d JOIN vt_animals a ON a.tenant_id=d.tenant_id AND a.id=d.animal_id JOIN vt_species s ON s.tenant_id=a.tenant_id AND s.id=a.species_id LEFT JOIN vt_resources b ON b.tenant_id=d.tenant_id AND b.id=d.bed_id JOIN users u ON u.id=d.professional_id WHERE d.tenant_id=? AND d.status=? ORDER BY d.admitted_at DESC LIMIT 200',[$t,$st]),
            'enabled'=>(bool)tenantSettings($t)['hospitalization_enabled'],'beds'=>rows("SELECT b.id,b.name,b.capacity,b.availability,(SELECT COUNT(*) FROM vt_admissions d WHERE d.tenant_id=b.tenant_id AND d.bed_id=b.id AND d.status='admitted') occupied FROM vt_resources b WHERE b.tenant_id=? AND b.kind='bed' AND b.active=1 ORDER BY b.name",[$t]),
            'note'=>'Registro de internação. Não há monitoramento em tempo real nem alarmes automáticos.'];
    }
    if ($route==='admissions' && $method==='POST') {
        hospitalEnabled($c); $d=body(); $p=owned($c,'vt_animals',$d['animal_id']??0,'Animal'); clinicalAccess($c,(int)$p['id'],'clinical.write'); if ($p['status']!=='active') fail(422,'Animal não está ativo.');
        $bed=idOrNull($d['bed_id']??null); $tutor=idOrNull($d['tutor_id']??null)??financialTutor($c,(int)$p['id']); if ($tutor && !tutorActive($c,(int)$p['id'],$tutor)) fail(422,'Tutor sem vínculo vigente.');
        $x=['reason'=>text($d,'reason',3,4000),'initial_state'=>text($d,'initial_state',0,4000),'consent_note'=>text($d,'consent_note',0,500)];
        return write($c,function() use($c,$t,$p,$bed,$tutor,$x) {
            if (scalar("SELECT 1 FROM vt_admissions WHERE tenant_id=? AND animal_id=? AND status='admitted'",[$t,$p['id']])) fail(409,'O animal já está internado.');
            if ($bed) bedFree($c,$bed);
            $id=insert('vt_admissions',['tenant_id'=>$t,'animal_id'=>$p['id'],'bed_id'=>$bed,'professional_id'=>$c['id'],'tutor_id'=>$tutor,'admitted_at'=>now(),'encrypted_payload'=>'pending','created_by'=>$c['id']]);
            query('UPDATE vt_admissions SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),admissionPurpose($t,$id)),$t,$id]);
            trail($c,'admission.created','vt_admission',$id,['animal_id'=>(int)$p['id'],'bed_id'=>$bed]); return ['id'=>$id];
        });
    }
    if (preg_match('#^admissions/(\d+)$#',$route,$m) && $method==='GET') {
        $a=owned($c,'vt_admissions',$m[1],'Internação'); clinicalAccess($c,(int)$a['animal_id'],can($c,'clinical.read')?'clinical.read':'clinical.assist');
        $x=json_decode(decrypt($a['encrypted_payload'],admissionPurpose($t,(int)$a['id'])),true);
        write($c,fn()=>trail($c,'admission.viewed','vt_admission',(int)$a['id']));
        // Auxiliar vê ordens, administrações e alimentação (necessário para registrar); evolução clínica só para quem lê prontuário.
        $entries=admissionEntries($c,$a); if (!can($c,'clinical.read')) $entries=array_values(array_filter($entries,fn($e)=>$e['kind']!=='evolution'));
        return ['id'=>(int)$a['id'],'animal_id'=>(int)$a['animal_id'],'animal_name'=>scalar('SELECT name FROM vt_animals WHERE tenant_id=? AND id=?',[$t,$a['animal_id']]),'bed_id'=>$a['bed_id']?(int)$a['bed_id']:null,
            'bed_name'=>$a['bed_id']?scalar('SELECT name FROM vt_resources WHERE tenant_id=? AND id=?',[$t,$a['bed_id']]):null,'status'=>$a['status'],'outcome'=>$a['outcome'],'admitted_at'=>$a['admitted_at'],'discharged_at'=>$a['discharged_at'],
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$a['professional_id']]),'tutor_name'=>$a['tutor_id']?scalar('SELECT name FROM vt_tutors WHERE tenant_id=? AND id=?',[$t,$a['tutor_id']]):null,
            'details'=>can($c,'clinical.read')?$x:['reason'=>null],'entries'=>$entries,'alerts'=>patientAlerts($c,(int)$a['animal_id']),'kinds'=>ENTRY_KINDS,'outcomes'=>ADMISSION_OUTCOMES];
    }
    // Registros: evolução e ordens pelo veterinário; administração e alimentação contra ordem ativa (auxiliar ou veterinário).
    if (preg_match('#^admissions/(\d+)/entries$#',$route,$m) && $method==='POST') {
        $d=body(); $kind=choice($d['kind']??'',array_keys(ENTRY_KINDS));
        return write($c,function() use($c,$t,$m,$d,$kind) {
            $a=lockOwned($c,'vt_admissions',(int)$m[1],'Internação'); if ($a['status']!=='admitted') fail(422,'Internação encerrada: registros novos não são aceitos.');
            clinicalAccess($c,(int)$a['animal_id'],in_array($kind,['evolution','order'],true)?'clinical.write':'clinical.assist');
            $at=($d['recorded_local']??'')!==''?localToUtc($c,$d['recorded_local'],'horário do registro'):now(); if ($at>gmdate('Y-m-d H:i:s',time()+300)) fail(422,'O registro não pode estar no futuro.');
            $order=null;
            $x=match($kind) {
                'evolution'=>['text'=>text($d,'text',3,6000)],
                'order'=>['item'=>text($d,'item',2,200),'dose_text'=>text($d,'dose_text',1,120),'route'=>text($d,'route',0,60),'frequency'=>text($d,'frequency',2,120),'instructions'=>text($d,'instructions',0,1000),'order_type'=>choice($d['order_type']??'medication',['medication','feeding','procedure'])],
                default=>(function() use($c,$t,$a,$d,$kind,&$order) { $order=(int)($d['order_id']??0); $o=$order<1?null:row('SELECT * FROM vt_admission_entries WHERE tenant_id=? AND id=? AND admission_id=? AND kind=\'order\' FOR UPDATE',[$t,$order,$a['id']]);
                    if (!$o) fail(422,'Registre a administração ou alimentação contra uma ordem do veterinário.','order_required'); if ($o['status']!=='active') fail(422,'Ordem suspensa ou concluída.');
                    return ['result'=>choice($d['result']??'done',['done','not_done','partial']),'note'=>text($d,'note',0,1000),'amount_text'=>text($d,'amount_text',0,120)]+($kind==='administration'?[]:['food'=>text($d,'food',0,200)]); })(),
            };
            if (in_array($kind,['administration','feeding'],true) && ($x['result']!=='done') && mb_strlen($x['note'])<3) fail(422,'Explique por que não foi feito ou foi parcial.');
            $id=insert('vt_admission_entries',['tenant_id'=>$t,'admission_id'=>$a['id'],'kind'=>$kind,'order_id'=>$order,'encrypted_payload'=>'pending','recorded_at'=>$at,'author_id'=>$c['id']]);
            query('UPDATE vt_admission_entries SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),entryPurpose($t,$id)),$t,$id]);
            trail($c,'admission.entry_'.$kind,'vt_admission',(int)$a['id'],['entry_id'=>$id]); return ['id'=>$id];
        });
    }
    if (preg_match('#^admission-entries/(\d+)/(suspend|complete)$#',$route,$m) && $method==='POST') {
        $reason=text(body(),'reason',3,300);
        return write($c,function() use($c,$t,$m,$reason) { $e=lockOwned($c,'vt_admission_entries',(int)$m[1],'Ordem'); $a=owned($c,'vt_admissions',$e['admission_id'],'Internação'); clinicalAccess($c,(int)$a['animal_id'],'clinical.write');
            if ($e['kind']!=='order' || $e['status']!=='active') fail(422,'Só ordens ativas podem ser suspensas ou concluídas.');
            query('UPDATE vt_admission_entries SET status=? WHERE tenant_id=? AND id=?',[$m[2]==='suspend'?'suspended':'done',$t,$e['id']]); trail($c,'admission.order_'.$m[2],'vt_admission',(int)$a['id'],['entry_id'=>(int)$e['id'],'reason'=>$reason]); return ['ok'=>true]; });
    }
    if (preg_match('#^admissions/(\d+)/bed$#',$route,$m) && $method==='POST') {
        $bed=integer(body()['bed_id']??0);
        return write($c,function() use($c,$t,$m,$bed) { $a=lockOwned($c,'vt_admissions',(int)$m[1],'Internação'); clinicalAccess($c,(int)$a['animal_id'],'clinical.write'); if ($a['status']!=='admitted') fail(422,'Internação encerrada.');
            bedFree($c,$bed,(int)$a['id']); query('UPDATE vt_admissions SET bed_id=?,version=version+1 WHERE tenant_id=? AND id=?',[$bed,$t,$a['id']]); trail($c,'admission.bed_changed','vt_admission',(int)$a['id'],['from'=>$a['bed_id'],'to'=>$bed]); return ['ok'=>true]; });
    }
    // Encerramento: alta, transferência ou óbito, com resumo. Ordens ativas são encerradas; óbito atualiza a situação do cadastro.
    if (preg_match('#^admissions/(\d+)/close$#',$route,$m) && $method==='POST') {
        $d=body(); $outcome=choice($d['outcome']??'',array_keys(ADMISSION_OUTCOMES)); $summary=text($d,'summary',5,6000); $dest=text($d,'destination',0,200);
        if ($outcome==='transferred' && $dest==='') fail(422,'Informe o destino da transferência.');
        return write($c,function() use($c,$t,$m,$outcome,$summary,$dest) {
            $a=lockOwned($c,'vt_admissions',(int)$m[1],'Internação'); clinicalAccess($c,(int)$a['animal_id'],'clinical.write'); if ($a['status']!=='admitted') fail(422,'Internação já encerrada.');
            $x=json_decode(decrypt($a['encrypted_payload'],admissionPurpose($t,(int)$a['id'])),true)+['closing_summary'=>$summary,'destination'=>$dest];
            query('UPDATE vt_admissions SET status=?,outcome=?,discharged_at=?,encrypted_payload=?,version=version+1 WHERE tenant_id=? AND id=?',[$outcome,$outcome,now(),encrypt(json($x),admissionPurpose($t,(int)$a['id'])),$t,$a['id']]);
            query("UPDATE vt_admission_entries SET status='done' WHERE tenant_id=? AND admission_id=? AND kind='order' AND status='active'",[$t,$a['id']]);
            if ($outcome==='deceased') query("UPDATE vt_animals SET status='deceased',status_note='Óbito registrado na internação',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['animal_id']]);
            trail($c,'admission.'.$outcome,'vt_admission',(int)$a['id']); return ['status'=>$outcome];
        });
    }
    fail(404,'Operação não encontrada.');
}
