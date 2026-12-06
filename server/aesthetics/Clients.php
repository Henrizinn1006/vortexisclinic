<?php
declare(strict_types=1);
// Clientes, ficha de saúde (cifrada) e anamneses versionadas.
namespace VC\AE;

use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

function cpfValue(string $cpf): string {
    if ($cpf==='') return '';
    $d=preg_replace('/\D/','',$cpf);
    if (strlen($d)!==11 || preg_match('/^(\d)\1{10}$/',$d)) fail(422,'CPF inválido.','validation',['cpf'=>'Confira os números ou deixe em branco.']);
    for ($t=9;$t<11;$t++) { $s=0; for ($i=0;$i<$t;$i++) $s+=(int)$d[$i]*($t+1-$i); if ((int)$d[$t]!==((10*$s)%11)%10) fail(422,'CPF inválido.','validation',['cpf'=>'Confira os números ou deixe em branco.']); }
    return substr($d,0,3).'.'.substr($d,3,3).'.'.substr($d,6,3).'-'.substr($d,9,2);
}
function clientInput(array $d): array {
    $email=strtolower(text($d,'email',0,254)); if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.','validation',['email'=>'Confira o e-mail.']);
    $phone=text($d,'phone',0,30); if ($phone!=='' && !preg_match('/^[\d\s()+.-]{8,30}$/D',$phone)) fail(422,'Telefone inválido.','validation',['phone'=>'Use apenas números, espaços e sinais.']);
    $birth=dateValue($d['birth_date']??null,true); if ($birth && $birth>gmdate('Y-m-d')) fail(422,'A data de nascimento não pode estar no futuro.');
    return ['name'=>text($d,'name',2,160),'phone'=>$phone,'email'=>$email,'birth_date'=>$birth,'cpf'=>cpfValue(text($d,'cpf',0,14)),
        'guardian_name'=>text($d,'guardian_name',0,160),'guardian_contact'=>text($d,'guardian_contact',0,160),
        'contact_preference'=>choice($d['contact_preference']??'whatsapp',['whatsapp','telefone','email','nenhum']),'notes'=>text($d,'notes',0,4000)];
}
const HEALTH_FIELDS=['allergies'=>2000,'conditions'=>2000,'contraindications'=>2000,'medications'=>2000,'notes'=>4000];
function healthData(array $c,int $client): ?array {
    $h=row('SELECT h.*,u.name updated_by_name FROM ae_client_health h JOIN users u ON u.id=h.updated_by WHERE h.tenant_id=? AND h.client_id=?',[$c['tenant_id'],$client]);
    if (!$h) return null;
    $data=json_decode(decrypt($h['encrypted_payload'],$c['tenant_id'].':ae_health:'.$client.':'.$h['version']),true);
    return ['content'=>$data,'version'=>(int)$h['version'],'updated_at'=>$h['updated_at'],'updated_by_name'=>$h['updated_by_name']];
}
function fieldsValue(mixed $fields): array {
    if (!is_array($fields) || !array_is_list($fields) || !$fields || count($fields)>80) fail(422,'Inclua de 1 a 80 campos no modelo.');
    $keys=[]; $out=[];
    foreach ($fields as $f) {
        if (!is_array($f)) fail(422,'Campo inválido.');
        $key=text($f,'key',1,40); if (!preg_match('/^[a-z0-9_]+$/D',$key) || isset($keys[$key])) fail(422,'Use identificadores únicos com letras minúsculas, números e sublinhado.'); $keys[$key]=true;
        $type=choice($f['type']??'',['text','textarea','select','boolean','date']); $item=['key'=>$key,'label'=>text($f,'label',1,200),'type'=>$type,'required'=>flag($f,'required')];
        if ($type==='select') { $opts=$f['options']??[]; if (!is_array($opts) || !$opts || count($opts)>30) fail(422,'Campos de seleção precisam de 1 a 30 opções.'); $item['options']=array_values(array_map(fn($o)=>is_string($o)&&trim($o)!==''&&mb_strlen($o)<=100?trim($o):fail(422,'Opção inválida.'),$opts)); }
        $out[]=$item;
    }
    return $out;
}
function answersValue(array $fields,mixed $answers): array {
    if (!is_array($answers)) fail(422,'Respostas inválidas.');
    $out=[];
    foreach ($fields as $f) {
        $v=$answers[$f['key']]??null;
        if ($v===null || $v==='') { if ($f['required']) fail(422,'Responda: '.$f['label'],'validation',[$f['key']=>'Obrigatório.']); $out[$f['key']]=null; continue; }
        $out[$f['key']]=match($f['type']) {
            'text'=>is_string($v)&&mb_strlen($v)<=500?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'textarea'=>is_string($v)&&mb_strlen($v)<=5000?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'select'=>is_string($v)&&in_array($v,$f['options'],true)?$v:fail(422,'Opção inválida: '.$f['label']),
            'boolean'=>in_array($v,[true,false,'sim','nao','1','0'],true)?($v===true||$v==='sim'||$v==='1'):fail(422,'Resposta inválida: '.$f['label']),
            'date'=>dateValue($v),
        };
    }
    return $out;
}
function clientsRoute(string $route,string $method): mixed {
    $m=[];
    if (str_starts_with($route,'anamnesis')) return anamnesisRoute($route,$method);
    if ($route==='clients' && $method==='GET') {
        $c=permit('clients.read'); [$p,$per,$off]=page($_GET);
        $q=text($_GET,'q',0,100); $status=text($_GET,'status',0,20); if ($status!=='') choice($status,['active','archived']);
        $where='c.tenant_id=?'; $args=[$c['tenant_id']];
        if ($q!=='') { $digits=preg_replace('/\D/','',$q); $where.=' AND (c.name LIKE ? OR c.email LIKE ?'.($digits!==''?' OR REPLACE(REPLACE(REPLACE(REPLACE(c.phone,\' \',\'\'),\'-\',\'\'),\'(\',\'\'),\')\',\'\') LIKE ? OR REPLACE(REPLACE(c.cpf,\'.\',\'\'),\'-\',\'\') LIKE ?':'').')'; array_push($args,'%'.$q.'%','%'.$q.'%'); if ($digits!=='') array_push($args,'%'.$digits.'%',$digits.'%'); }
        if ($status!=='') { $where.=' AND c.status=?'; $args[]=$status; }
        $total=(int)scalar("SELECT COUNT(*) FROM ae_clients c WHERE $where",$args);
        $items=rows("SELECT c.id,c.name,c.phone,c.email,c.status,c.birth_date,c.contact_preference,(SELECT MAX(a.start_at) FROM ae_appointments a WHERE a.tenant_id=c.tenant_id AND a.client_id=c.id AND a.status='completed') last_visit,(SELECT MIN(a.start_at) FROM ae_appointments a WHERE a.tenant_id=c.tenant_id AND a.client_id=c.id AND a.start_at>=UTC_TIMESTAMP() AND a.status IN ('scheduled','confirmed')) next_visit FROM ae_clients c WHERE $where ORDER BY c.name LIMIT $per OFFSET $off",$args);
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    if ($route==='clients' && $method==='POST') {
        $c=permit('clients.write'); $v=clientInput(body());
        return write($c,function() use($c,$v) { $id=insert('ae_clients',$v+['tenant_id'=>$c['tenant_id'],'created_by'=>$c['id']]); trail($c,'client.created','ae_client',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^clients/(\d+)$#',$route,$m) && $method==='GET') {
        $c=permit('clients.read'); $client=owned($c,'ae_clients',$m[1],'Cliente'); $t=$c['tenant_id']; $id=(int)$client['id'];
        $summary=['completed'=>(int)scalar("SELECT COUNT(*) FROM ae_appointments WHERE tenant_id=? AND client_id=? AND status='completed'",[$t,$id]),
            'no_show'=>(int)scalar("SELECT COUNT(*) FROM ae_appointments WHERE tenant_id=? AND client_id=? AND status='no_show'",[$t,$id]),
            'next'=>row("SELECT a.id,a.start_at,p.name procedure_name FROM ae_appointments a LEFT JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id WHERE a.tenant_id=? AND a.client_id=? AND a.start_at>=? AND a.status IN ('scheduled','confirmed') ORDER BY a.start_at LIMIT 1",[$t,$id,now()]),
            'last'=>row("SELECT a.id,a.start_at,p.name procedure_name FROM ae_appointments a LEFT JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id WHERE a.tenant_id=? AND a.client_id=? AND a.status='completed' ORDER BY a.start_at DESC LIMIT 1",[$t,$id]),
            'active_packages'=>(int)scalar("SELECT COUNT(*) FROM ae_client_packages WHERE tenant_id=? AND client_id=? AND status='active'",[$t,$id])];
        if (can($c,'finance.read')) {
            $summary['open_cents']=(int)array_sum(array_map(fn($r)=>max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])),rows('SELECT r.amount,r.discount,(SELECT COALESCE(SUM(p.amount),0) FROM ae_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ae_receivables r WHERE r.tenant_id=? AND r.client_id=? AND r.canceled_at IS NULL',[$t,$id])));
        }
        $canClinical=false; try { clinicalAccess($c,$id,'health.read'); $canClinical=true; } catch (\VC\ApiError) {}
        $alerts=[];
        if ($canClinical) {
            $h=healthData($c,$id); if ($h) foreach (['allergies'=>'Alergias','contraindications'=>'Contraindicações informadas','conditions'=>'Condições informadas'] as $k=>$label) if (trim((string)($h['content'][$k]??''))!=='') $alerts[]=['label'=>$label,'text'=>$h['content'][$k]];
            foreach (rows('SELECT id,encrypted_payload,template_version_id FROM ae_anamnesis_responses WHERE tenant_id=? AND client_id=? AND flagged_count>0 ORDER BY id DESC LIMIT 5',[$t,$id]) as $r) {
                $payload=json_decode(decrypt($r['encrypted_payload'],"$t:ae_anamnesis:".$r['id']),true); $fields=json_decode((string)scalar('SELECT fields_json FROM ae_anamnesis_template_versions WHERE tenant_id=? AND id=?',[$t,$r['template_version_id']]),true);
                $labels=array_column($fields,'label','key');
                foreach ($payload['flagged']??[] as $key) $alerts[]=['label'=>'Sinalizado na anamnese','text'=>($labels[$key]??$key).': '.(is_bool($payload['answers'][$key]??null)?($payload['answers'][$key]?'Sim':'Não'):(string)($payload['answers'][$key]??'—'))];
                if (($payload['alert_note']??'')!=='') $alerts[]=['label'=>'Observação do profissional','text'=>$payload['alert_note']];
            }
        }
        $consents=rows('SELECT kind,granted,granted_at,revoked_at FROM ae_consents WHERE tenant_id=? AND client_id=? AND revoked_at IS NULL ORDER BY id DESC',[$t,$id]);
        return ['client'=>$client,'summary'=>$summary,'clinical_access'=>$canClinical,'alerts'=>$alerts,'consents'=>$consents];
    }
    if (preg_match('#^clients/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('clients.write'); $d=body(); $v=clientInput($d); $version=integer($d['version']??0);
        return write($c,function() use($c,$m,$v,$version) {
            $old=lockOwned($c,'ae_clients',(int)$m[1],'Cliente'); if ((int)$old['version']!==$version) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE ae_clients SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$c['tenant_id'],$old['id']]));
            trail($c,'client.updated','ae_client',(int)$old['id'],['fields'=>array_keys(array_filter($v,fn($val,$k)=>(string)$old[$k]!==(string)$val,ARRAY_FILTER_USE_BOTH))]); return ['updated'=>true];
        });
    }
    if (preg_match('#^clients/(\d+)/(archive|restore)$#',$route,$m) && $method==='POST') {
        $c=permit('clients.write');
        return write($c,function() use($c,$m) {
            $old=lockOwned($c,'ae_clients',(int)$m[1],'Cliente'); $status=$m[2]==='archive'?'archived':'active';
            if ($status==='archived' && scalar("SELECT 1 FROM ae_appointments WHERE tenant_id=? AND client_id=? AND start_at>=? AND status IN ('scheduled','confirmed') LIMIT 1",[$c['tenant_id'],$old['id'],now()])) fail(409,'Cancele ou conclua os agendamentos futuros antes de arquivar.');
            query('UPDATE ae_clients SET status=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[$status,now(),$c['tenant_id'],$old['id']]);
            trail($c,'client.'.$m[2].'d','ae_client',(int)$old['id']); return ['status'=>$status];
        });
    }
    if (preg_match('#^clients/(\d+)/history$#',$route,$m) && $method==='GET') {
        $c=ctx(); if (!can($c,'clients.read') || !can($c,'schedule.read')) fail(403,'Você não tem permissão para esta operação.','forbidden'); $client=owned($c,'ae_clients',$m[1],'Cliente');
        return ['items'=>rows("SELECT a.id,a.start_at,a.end_at,a.status,a.price,a.notes,p.name procedure_name,u.name professional_name,(SELECT e.id FROM ae_encounters e WHERE e.tenant_id=a.tenant_id AND e.appointment_id=a.id) encounter_id FROM ae_appointments a LEFT JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.client_id=? ORDER BY a.start_at DESC LIMIT 300",[$c['tenant_id'],$client['id']])];
    }
    if (preg_match('#^clients/(\d+)/health$#',$route,$m)) {
        $c=ctx(); $client=owned($c,'ae_clients',$m[1],'Cliente'); $id=(int)$client['id'];
        if ($method==='GET') { clinicalAccess($c,$id,'health.read'); $data=healthData($c,$id); write($c,fn()=>trail($c,'health.viewed','ae_client',$id)); return ['health'=>$data]; }
        clinicalAccess($c,$id,'health.write'); $d=body(); $content=[]; foreach (HEALTH_FIELDS as $k=>$max) $content[$k]=text($d['content']??[],$k,0,$max); $version=integer($d['version']??0,0);
        return write($c,function() use($c,$id,$content,$version) {
            $old=row('SELECT version FROM ae_client_health WHERE tenant_id=? AND client_id=? FOR UPDATE',[$c['tenant_id'],$id]);
            if ((int)($old['version']??0)!==$version) fail(409,'A ficha de saúde foi alterada por outra pessoa. Recarregue antes de salvar.','version_conflict');
            $next=$version+1; $cipher=encrypt(json($content),$c['tenant_id'].':ae_health:'.$id.':'.$next);
            if ($old) query('UPDATE ae_client_health SET encrypted_payload=?,version=?,updated_by=?,updated_at=? WHERE tenant_id=? AND client_id=?',[$cipher,$next,$c['id'],now(),$c['tenant_id'],$id]);
            else insert('ae_client_health',['tenant_id'=>$c['tenant_id'],'client_id'=>$id,'encrypted_payload'=>$cipher,'version'=>$next,'updated_by'=>$c['id']]);
            trail($c,'health.updated','ae_client',$id,['version'=>$next]); return ['version'=>$next];
        });
    }
    fail(404,'Operação não encontrada.');
}
function anamnesisRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='anamnesis/templates' && $method==='GET') {
        if (!can($c,'health.read') && !can($c,'settings.manage')) fail(403,'Você não tem permissão para esta operação.','forbidden');
        $items=rows('SELECT t.id,t.name,t.active,t.current_version,v.id version_id,v.fields_json,v.created_at FROM ae_anamnesis_templates t JOIN ae_anamnesis_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); unset($i['fields_json']); }
        return ['items'=>$items];
    }
    if (($route==='anamnesis/templates' || preg_match('#^anamnesis/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,160); $fields=fieldsValue($d['fields']??null); $active=!array_key_exists('active',$d) || flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$fields,$active) {
            if (empty($m[1])) {
                $id=insert('ae_anamnesis_templates',['tenant_id'=>$t,'name'=>$name,'active'=>$active?1:0,'current_version'=>1]);
                insert('ae_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'fields_json'=>json($fields),'created_by'=>$c['id']]);
                trail($c,'anamnesis.template_created','ae_anamnesis_template',$id); return ['id'=>$id,'version'=>1];
            }
            $old=lockOwned($c,'ae_anamnesis_templates',(int)$m[1],'Modelo');
            $current=json_decode((string)scalar('SELECT fields_json FROM ae_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$old['id'],$old['current_version']]),true);
            $version=(int)$old['current_version'];
            // Respostas já salvas permanecem ligadas à versão usada. Mudança de campos gera nova versão.
            if ($current!==$fields) { $version++; insert('ae_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$old['id'],'version'=>$version,'fields_json'=>json($fields),'created_by'=>$c['id']]); }
            query('UPDATE ae_anamnesis_templates SET name=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,$version,$t,$old['id']]);
            trail($c,'anamnesis.template_updated','ae_anamnesis_template',(int)$old['id'],['version'=>$version]); return ['id'=>(int)$old['id'],'version'=>$version];
        });
    }
    if ($route==='anamnesis/responses' && $method==='GET') {
        $client=(int)owned($c,'ae_clients',$_GET['client_id']??0,'Cliente')['id']; clinicalAccess($c,$client,'health.read');
        return ['items'=>rows('SELECT r.id,r.flagged_count,r.created_at,t.name template_name,v.version,u.name author_name FROM ae_anamnesis_responses r JOIN ae_anamnesis_template_versions v ON v.tenant_id=r.tenant_id AND v.id=r.template_version_id JOIN ae_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id JOIN users u ON u.id=r.created_by WHERE r.tenant_id=? AND r.client_id=? ORDER BY r.id DESC',[$t,$client])];
    }
    if (preg_match('#^anamnesis/responses/(\d+)$#',$route,$m) && $method==='GET') {
        $r=owned($c,'ae_anamnesis_responses',$m[1],'Anamnese'); clinicalAccess($c,(int)$r['client_id'],'health.read');
        $v=row('SELECT v.version,v.fields_json,t.name FROM ae_anamnesis_template_versions v JOIN ae_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$r['template_version_id']]);
        $payload=json_decode(decrypt($r['encrypted_payload'],"$t:ae_anamnesis:".$r['id']),true);
        write($c,fn()=>trail($c,'anamnesis.viewed','ae_anamnesis_response',(int)$r['id']));
        return ['id'=>(int)$r['id'],'client_id'=>(int)$r['client_id'],'template_name'=>$v['name'],'version'=>(int)$v['version'],'fields'=>json_decode($v['fields_json'],true),'answers'=>$payload['answers'],'flagged'=>$payload['flagged'],'alert_note'=>$payload['alert_note']??'','created_at'=>$r['created_at']];
    }
    if ($route==='anamnesis/responses' && $method==='POST') {
        $d=body(); $client=(int)owned($c,'ae_clients',$d['client_id']??0,'Cliente')['id']; clinicalAccess($c,$client,'health.write');
        $tpl=owned($c,'ae_anamnesis_templates',$d['template_id']??0,'Modelo'); if (!$tpl['active']) fail(422,'Este modelo está inativo.');
        $version=row('SELECT id,fields_json FROM ae_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tpl['id'],$tpl['current_version']]);
        $fields=json_decode($version['fields_json'],true); $answers=answersValue($fields,$d['answers']??[]);
        $flagged=$d['flagged']??[]; if (!is_array($flagged)) fail(422,'Sinalizações inválidas.'); $keys=array_column($fields,'key'); $flagged=array_values(array_unique(array_filter($flagged,fn($k)=>is_string($k)&&in_array($k,$keys,true))));
        $note=text($d,'alert_note',0,1000);
        return write($c,function() use($c,$t,$client,$version,$answers,$flagged,$note) {
            $id=insert('ae_anamnesis_responses',['tenant_id'=>$t,'client_id'=>$client,'template_version_id'=>$version['id'],'encrypted_payload'=>'pending','flagged_count'=>count($flagged)+($note!==''?1:0),'created_by'=>$c['id']]);
            query('UPDATE ae_anamnesis_responses SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json(['answers'=>$answers,'flagged'=>$flagged,'alert_note'=>$note]),"$t:ae_anamnesis:$id"),$t,$id]);
            trail($c,'anamnesis.recorded','ae_anamnesis_response',$id,['flagged'=>count($flagged)]); return ['id'=>$id];
        });
    }
    fail(404,'Operação não encontrada.');
}
