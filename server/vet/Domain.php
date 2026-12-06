<?php
declare(strict_types=1);
// Regras compartilhadas do Vet: pacotes (consumo por política), repasses, recebíveis e utilidades clínicas (versões, adendos, campos configuráveis).
// Sempre chamadas dentro de write(), que trava o tenant e serializa as escritas.
namespace VC\VT;

use function VC\{fail,query,row,rows,scalar,insert,now,json,text,integer,choice,dateValue,encrypt,decrypt};

const ACTIVE_STATUSES=['scheduled','confirmed','waiting','in_progress','completed'];

// ---------- Pacotes ----------
function reserved(array $c,string $column,int $id,?int $exclude=null): int {
    if ($column!=='animal_package_id') throw new \LogicException('column');
    return (int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND $column=? AND status IN ('scheduled','confirmed','in_progress')".($exclude?' AND id<>'.(int)$exclude:''),[$c['tenant_id'],$id]);
}
function consumedNet(array $c,int $appointment): int { return (int)scalar('SELECT COALESCE(SUM(quantity),0) FROM vt_package_sessions WHERE tenant_id=? AND appointment_id=?',[$c['tenant_id'],$appointment]); }
function packageCheckSchedulable(array $c,array $pkg,int $patient,?int $service,string $localDate,?int $exclude=null): void {
    if ((int)$pkg['animal_id']!==$patient) fail(422,'O pacote pertence a outro animal.');
    if ($pkg['status']!=='active') fail(422,'O pacote não está ativo.');
    if ($service && (int)$pkg['service_id']!==$service) fail(422,'O pacote é de outro tipo de atendimento.');
    if ($pkg['expires_on'] && $pkg['expires_on']<$localDate) fail(422,'A data escolhida é posterior à validade do pacote.');
    if ((int)$pkg['used_sessions']+reserved($c,'animal_package_id',(int)$pkg['id'],$exclude)>=(int)$pkg['total_sessions']) fail(409,'O pacote não tem sessões disponíveis para novo agendamento.');
}
/** Decide se o desfecho consome sessão conforme a política registrada no pacote no momento da venda. */
function consumptionReason(array $c,array $appointment,string $status,?array $pkg): ?string {
    if ($status==='completed') return 'completed';
    if (!$pkg) return null;
    if ($status==='no_show' && $pkg['consume_on_no_show']) return 'no_show';
    if ($status==='canceled' && $pkg['late_cancel_hours']!==null && strtotime($appointment['start_at'].' UTC')-time()<(int)$pkg['late_cancel_hours']*3600) return 'late_cancel';
    return null;
}
/** Consumo atômico e idempotente: saldo líquido por agendamento nunca passa de 1. */
function consumeFor(array $c,array $appointment,string $status): array {
    $out=['package'=>null];
    if (consumedNet($c,(int)$appointment['id'])>=1) return $out;
    $local=utcToLocal($c,$appointment['start_at'])->format('Y-m-d');
    if ($appointment['animal_package_id']) {
        $pkg=lockOwned($c,'vt_animal_packages',(int)$appointment['animal_package_id'],'Pacote');
        $reason=consumptionReason($c,$appointment,$status,$pkg);
        if ($reason) {
            if ($pkg['status']!=='active') fail(409,'O pacote vinculado não está ativo. Remova o vínculo ou ajuste o pacote.');
            if ($pkg['expires_on'] && $pkg['expires_on']<$local) fail(409,'O pacote vinculado estava vencido na data da sessão.');
            if ((int)$pkg['used_sessions']>=(int)$pkg['total_sessions']) fail(409,'O pacote vinculado não possui saldo.');
            insert('vt_package_sessions',['tenant_id'=>$c['tenant_id'],'animal_package_id'=>$pkg['id'],'appointment_id'=>$appointment['id'],'kind'=>'consume','reason_code'=>$reason,'quantity'=>1,'actor_id'=>$c['id']]);
            $used=(int)$pkg['used_sessions']+1;
            query('UPDATE vt_animal_packages SET used_sessions=?,status=?,version=version+1 WHERE tenant_id=? AND id=?',[$used,$used>=(int)$pkg['total_sessions']?'completed':'active',$c['tenant_id'],$pkg['id']]);
            trail($c,'package.session_consumed','vt_patient_package',(int)$pkg['id'],['appointment_id'=>(int)$appointment['id'],'reason'=>$reason]);
            $out['package']=$reason;
        }
    }
    return $out;
}
/** Estorno autorizado: devolve o saldo consumido pelo agendamento, preservando a trilha. */
function reverseFor(array $c,array $appointment,string $reason): bool {
    $done=false;
    foreach (rows("SELECT animal_package_id,SUM(quantity) net FROM vt_package_sessions WHERE tenant_id=? AND appointment_id=? GROUP BY animal_package_id HAVING net>0",[$c['tenant_id'],$appointment['id']]) as $r) {
        $pkg=lockOwned($c,'vt_animal_packages',(int)$r['animal_package_id'],'Pacote');
        insert('vt_package_sessions',['tenant_id'=>$c['tenant_id'],'animal_package_id'=>$pkg['id'],'appointment_id'=>$appointment['id'],'kind'=>'reversal','reason_code'=>'reopen','quantity'=>-1,'reason'=>$reason,'actor_id'=>$c['id']]);
        query("UPDATE vt_animal_packages SET used_sessions=GREATEST(used_sessions-1,0),status=IF(status='completed','active',status),version=version+1 WHERE tenant_id=? AND id=?",[$c['tenant_id'],$pkg['id']]);
        trail($c,'package.session_reversed','vt_patient_package',(int)$pkg['id'],['appointment_id'=>(int)$appointment['id']]);
        $done=true;
    }
    return $done;
}

// ---------- Comissões ----------
function commissionRule(array $c,int $professional,?int $service,string $basis): ?array {
    if ($service) { $r=row('SELECT * FROM vt_commission_rules WHERE tenant_id=? AND professional_id=? AND service_id=? AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$service,$basis]); if ($r) return $r; }
    return row('SELECT * FROM vt_commission_rules WHERE tenant_id=? AND professional_id=? AND service_id IS NULL AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$basis]);
}
function commissionValue(array $rule,int $base): int { $v=dbCents($rule['value']); return $rule['kind']==='fixed'?$v:intdiv($base*$v+5000,10000); }
function commissionUpsert(array $c,array $rule,string $field,int $ref,int $base): void {
    $amount=commissionValue($rule,$base);
    $snapshot=json(['rule_id'=>(int)$rule['id'],'kind'=>$rule['kind'],'value'=>$rule['value'],'basis'=>$rule['basis'],'service_id'=>$rule['service_id']]);
    $existing=row("SELECT id,status FROM vt_commissions WHERE tenant_id=? AND $field=? AND rule_id=? FOR UPDATE",[$c['tenant_id'],$ref,$rule['id']]);
    if ($existing && $existing['status']!=='canceled') return;
    if ($existing) query("UPDATE vt_commissions SET status='pending',base_amount=?,amount=?,rule_snapshot=?,paid_at=NULL,paid_by=NULL WHERE tenant_id=? AND id=?",[dec($base),dec($amount),$snapshot,$c['tenant_id'],$existing['id']]);
    else insert('vt_commissions',['tenant_id'=>$c['tenant_id'],'professional_id'=>$rule['professional_id'],'rule_id'=>$rule['id'],$field=>$ref,'rule_snapshot'=>$snapshot,'base_amount'=>dec($base),'amount'=>dec($amount)]);
}
function appointmentBase(array $c,array $a): int {
    if ($a['animal_package_id']) { $p=row('SELECT price,total_sessions FROM vt_animal_packages WHERE tenant_id=? AND id=?',[$c['tenant_id'],$a['animal_package_id']]); return intdiv(dbCents($p['price']),max(1,(int)$p['total_sessions'])); }
    return dbCents($a['price']);
}
function commissionOnCompletion(array $c,array $a): void {
    $rule=commissionRule($c,(int)$a['professional_id'],$a['service_id']?(int)$a['service_id']:null,'completion');
    if ($rule) commissionUpsert($c,$rule,'appointment_id',(int)$a['id'],appointmentBase($c,$a));
}
function commissionOnPayment(array $c,array $payment,array $receivable): void {
    if (!$receivable['professional_id']) return;
    $service=null;
    if ($receivable['appointment_id']) $service=scalar('SELECT service_id FROM vt_appointments WHERE tenant_id=? AND id=?',[$c['tenant_id'],$receivable['appointment_id']]);
    elseif ($receivable['animal_package_id']) $service=scalar('SELECT service_id FROM vt_animal_packages WHERE tenant_id=? AND id=?',[$c['tenant_id'],$receivable['animal_package_id']]);
    $rule=commissionRule($c,(int)$receivable['professional_id'],$service?(int)$service:null,'receipt');
    if ($rule) commissionUpsert($c,$rule,'payment_id',(int)$payment['id'],dbCents($payment['amount']));
}
function commissionCancel(array $c,string $field,int $ref): int {
    if (!in_array($field,['appointment_id','payment_id'],true)) throw new \LogicException('field');
    query("UPDATE vt_commissions SET status='canceled' WHERE tenant_id=? AND $field=? AND status='pending'",[$c['tenant_id'],$ref]);
    return (int)scalar("SELECT COUNT(*) FROM vt_commissions WHERE tenant_id=? AND $field=? AND status='paid'",[$c['tenant_id'],$ref]);
}

// ---------- Recebíveis ----------
function receivablePaid(array $c,int $id): int { return dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM vt_payments WHERE tenant_id=? AND receivable_id=? AND reversed_at IS NULL',[$c['tenant_id'],$id])); }
function receivableState(array $r,string $today): string {
    if ($r['canceled_at']) return 'canceled';
    $net=dbCents($r['amount'])-dbCents($r['discount']); $paid=dbCents($r['paid']??0);
    if ($paid>=$net) return 'paid';
    if ($r['due_date']<$today) return $paid>0?'partial_overdue':'overdue';
    return $paid>0?'partial':'open';
}
function createReceivables(array $c,int $patient,string $description,int $total,int $discount,int $installments,string $firstDue,string $competence,?int $appointment=null,?int $package=null,?int $professional=null,string $discountReason='',?int $quote=null): array {
    if ($total<=0) fail(422,'Informe um valor maior que zero.');
    if ($discount<0 || $discount>=$total) fail(422,'O desconto deve ser menor que o valor total.');
    if ($installments<1 || $installments>24) fail(422,'Use de 1 a 24 parcelas.');
    if ($total<$installments*2) fail(422,'O valor é pequeno demais para esse parcelamento.');
    $group=bin2hex(random_bytes(16)); $ids=[];
    // Responsável financeiro: tutor com vínculo ativo marcado como financeiro (registrado na cobrança para relatórios de inadimplência).
    $tutor=scalar('SELECT tutor_id FROM vt_animal_tutors WHERE tenant_id=? AND animal_id=? AND is_financial=1 AND revoked_at IS NULL AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?) ORDER BY is_primary DESC,id LIMIT 1',[$c['tenant_id'],$patient,today($c),today($c)]);
    $base=intdiv($total,$installments); $dbase=intdiv($discount,$installments); $due=new \DateTimeImmutable($firstDue);
    for ($i=1;$i<=$installments;$i++) {
        $amount=$base+($i===1?$total-$base*$installments:0); $disc=$dbase+($i===1?$discount-$dbase*$installments:0);
        if ($disc>=$amount) fail(422,'O desconto não pode zerar uma parcela.');
        $day=(int)$due->format('d'); $month=$due->modify('first day of this month')->modify('+'.($i-1).' months');
        $date=$month->setDate((int)$month->format('Y'),(int)$month->format('m'),min($day,(int)$month->format('t')))->format('Y-m-d');
        $ids[]=insert('vt_receivables',['tenant_id'=>$c['tenant_id'],'animal_id'=>$patient,'appointment_id'=>$appointment,'animal_package_id'=>$package,'professional_id'=>$professional,'tutor_id'=>$tutor?(int)$tutor:null,'quote_id'=>$quote,
            'description'=>$installments>1?mb_substr($description,0,180)." ($i/$installments)":$description,'amount'=>dec($amount),'discount'=>dec($disc),'discount_reason'=>$disc>0?$discountReason:'',
            'installment_no'=>$i,'installments'=>$installments,'group_key'=>$group,'due_date'=>$date,'competence_date'=>$competence,'created_by'=>$c['id']]);
    }
    trail($c,'finance.receivable_created','vt_receivable',$ids[0],['installments'=>$installments,'amount'=>dec($total),'discount'=>dec($discount),'appointment_id'=>$appointment,'package_id'=>$package]);
    return $ids;
}

// ---------- PDF (Dompdf local, sem recursos remotos) ----------
function pdfBytes(string $body,bool $landscape=false): string {
    require_once dirname(__DIR__).'/vendor/pdf-package/dompdf/autoload.inc.php';
    $temp=\VC\config()['storage'].'/pdf-cache'; if (!is_dir($temp)) mkdir($temp,0700,true);
    $o=new \Dompdf\Options(); $o->set('isRemoteEnabled',false); $o->set('isPhpEnabled',false); $o->set('isJavascriptEnabled',false); $o->set('defaultFont','DejaVu Sans');
    $o->set('tempDir',$temp); $o->set('fontCache',$temp); $o->set('chroot',realpath(dirname(__DIR__).'/vendor/pdf-package'));
    $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><style>@page{margin:36px}body{font-family:DejaVu Sans;font-size:10px;color:#1C2B33;line-height:1.55}h1{color:#173B63;font-size:18px;margin:4px 0 10px}h2{color:#173B63;font-size:12px;margin:14px 0 6px}.brand{font-size:10px;letter-spacing:3px;color:#173B63;border-bottom:2px solid #28A67A;padding-bottom:6px}.muted{color:#5B6B77}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border-bottom:1px solid #DFEAE7;text-align:left;padding:6px;word-wrap:break-word;vertical-align:top}th{background:#E6F6F0}tr{page-break-inside:avoid}.box{border:1px solid #DFEAE7;padding:10px;margin-top:12px}.right{text-align:right}</style></head><body><p class="brand">VORTEXIS VET</p>'.$body.'</body></html>';
    $pdf=new \Dompdf\Dompdf($o); $pdf->loadHtml($html,'UTF-8'); $pdf->setPaper('A4',$landscape?'landscape':'portrait'); $pdf->render(); return (string)$pdf->output();
}
function sendFile(string $bytes,string $mime,string $filename,bool $inline=false): never {
    header_remove('Content-Type'); header('Content-Type: '.$mime); header('Cache-Control: no-store, private');
    header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.preg_replace('/[^a-zA-Z0-9._-]/','-',$filename).'"');
    header('Content-Length: '.strlen($bytes)); echo $bytes; exit;
}
function csvFile(array $columns,array $items,string $filename): never {
    $out=fopen('php://temp','w+b'); fwrite($out,"\xEF\xBB\xBF");
    foreach (array_merge([$columns],$items) as $line) fputcsv($out,array_map(fn($v)=>preg_match('/^[\s]*[=+@\-\t\r]/u',(string)$v)?"'".$v:(string)$v,$line),';','"','');
    rewind($out); sendFile((string)stream_get_contents($out),'text/csv; charset=utf-8',$filename);
}
/** Alertas do animal: alergias ativas registradas, com origem e data. Exibidos como registro, nunca como sugestão. */
function patientAlerts(array $c,int $patient): array {
    $out=[]; foreach (rows("SELECT a.id,a.version,a.encrypted_payload,a.updated_at,u.name author FROM vt_allergies a JOIN users u ON u.id=a.recorded_by WHERE a.tenant_id=? AND a.animal_id=? AND a.status='active' ORDER BY a.id",[$c['tenant_id'],$patient]) as $r) {
        $x=json_decode(decrypt($r['encrypted_payload'],"{$c['tenant_id']}:vt_allergy:{$r['id']}:{$r['version']}"),true);
        $out[]=['id'=>(int)$r['id'],'substance'=>$x['substance'],'reaction'=>$x['reaction']??'','severity'=>$x['severity']??'','source'=>$x['source']??'','recorded_at'=>$r['updated_at'],'recorded_by'=>$r['author']];
    }
    return ['allergies'=>$out];
}
/** Consentimento vigente (último registro, não revogado e concedido). */
function consentGranted(array $c,int $patient,string $kind): bool {
    return (bool)scalar('SELECT granted FROM vt_consents WHERE tenant_id=? AND animal_id=? AND kind=? AND revoked_at IS NULL ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$patient,$kind]);
}
/** Menor de 18 anos na data de hoje do ambiente. */
function numberValue(mixed $raw,string $label,float $min,float $max,int $decimals=2): ?string {
    if ($raw===null || $raw==='') return null; // ausente: nunca vira zero
    $v=str_replace(',','.',trim((string)$raw));
    if (!preg_match('/^-?\d{1,6}(\.\d{1,'.$decimals.'})?$/D',$v)) fail(422,"$label: use número com até $decimals casas decimais.");
    if ((float)$v<$min || (float)$v>$max) fail(422,"$label: valor fora da faixa aceita ($min a $max).");
    return $v;
}
/** Campos configuráveis de modelos (anamnese, instrumentos). */
function fieldsValue(mixed $fields,int $max=80): array {
    if (!is_array($fields) || !array_is_list($fields) || !$fields || count($fields)>$max) fail(422,"Inclua de 1 a $max campos no modelo.");
    $keys=[]; $out=[];
    foreach ($fields as $f) {
        if (!is_array($f)) fail(422,'Campo inválido.');
        $key=text($f,'key',1,40); if (!preg_match('/^[a-z0-9_]+$/D',$key) || isset($keys[$key])) fail(422,'Use identificadores únicos com letras minúsculas, números e sublinhado.'); $keys[$key]=true;
        $type=choice($f['type']??'',['text','textarea','select','boolean','date','number','score']); $item=['key'=>$key,'label'=>text($f,'label',1,200),'type'=>$type,'required'=>flag($f,'required')];
        if ($type==='select') { $opts=$f['options']??[]; if (!is_array($opts) || !$opts || count($opts)>30) fail(422,'Campos de seleção precisam de 1 a 30 opções.'); $item['options']=array_values(array_map(fn($o)=>is_string($o)&&trim($o)!==''&&mb_strlen($o)<=100?trim($o):fail(422,'Opção inválida.'),$opts)); }
        if (in_array($type,['number','score'],true)) { $item['unit']=text($f,'unit',0,30); $item['reference']=text($f,'reference',0,200); }
        $out[]=$item;
    }
    return $out;
}
/** Respostas: cada campo aceita valor, "não avaliado" (na) ou "não se aplica" (nap). Obrigatórios exigem uma das três na finalização. */
function answersValue(array $fields,mixed $answers,bool $strict): array {
    if (!is_array($answers)) fail(422,'Respostas inválidas.');
    $out=[];
    foreach ($fields as $f) {
        $raw=$answers[$f['key']]??null; $state=is_array($raw)?($raw['state']??'value'):'value'; $v=is_array($raw)?($raw['value']??null):$raw;
        if (in_array($state,['not_assessed','not_applicable'],true)) { $out[$f['key']]=['state'=>$state,'value'=>null]; continue; }
        if ($v===null || $v==='') { if ($strict && $f['required']) fail(422,'Responda (ou marque não avaliado / não se aplica) antes de finalizar: '.$f['label'],'validation',[$f['key']=>'Obrigatório.']); $out[$f['key']]=null; continue; }
        $val=match($f['type']) {
            'text'=>is_string($v)&&mb_strlen($v)<=500?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'textarea'=>is_string($v)&&mb_strlen($v)<=5000?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'select'=>is_string($v)&&in_array($v,$f['options'],true)?$v:fail(422,'Opção inválida: '.$f['label']),
            'boolean'=>in_array($v,[true,false,'sim','nao','1','0'],true)?($v===true||$v==='sim'||$v==='1'):fail(422,'Resposta inválida: '.$f['label']),
            'date'=>dateValue($v),
            'number','score'=>numberValue($v,$f['label'],-99999,999999),
        };
        $out[$f['key']]=['state'=>'value','value'=>$val];
    }
    return $out;
}
/** Histórico de versões cifradas. */
function revisionSave(array $c,string $entity,int $id,int $version,string $cipher,string $reason): void {
    query('INSERT IGNORE INTO vt_revisions(tenant_id,entity,entity_id,version,encrypted_payload,reason,actor_id) VALUES (?,?,?,?,?,?,?)',[$c['tenant_id'],$entity,$id,$version,$cipher,$reason,$c['id']]);
}
function revisionList(array $c,string $entity,int $id): array {
    return rows('SELECT r.version,r.reason,r.created_at,u.name actor_name FROM vt_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.entity=? AND r.entity_id=? ORDER BY r.version',[$c['tenant_id'],$entity,$id]);
}
function revisionGet(array $c,string $entity,int $id,int $version,string $purpose): array {
    $r=row('SELECT * FROM vt_revisions WHERE tenant_id=? AND entity=? AND entity_id=? AND version=?',[$c['tenant_id'],$entity,$id,$version]); if (!$r) fail(404,'Versão não encontrada.','not_found');
    return ['version'=>(int)$r['version'],'reason'=>$r['reason'],'created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],$purpose),true)];
}
/** Adendo após finalização: o original não muda. Autor, data e justificativa ficam registrados; texto cifrado. */
function addendumPurpose(int $t,int $id): string { return "$t:vt_addendum:$id"; }
function addendumAdd(array $c,string $entity,int $id,array $d): int {
    $reason=text($d,'reason',5,500); $txt=text($d,'text',3,6000);
    $aid=insert('vt_addenda',['tenant_id'=>$c['tenant_id'],'entity'=>$entity,'entity_id'=>$id,'encrypted_payload'=>'pending','author_id'=>$c['id']]);
    query('UPDATE vt_addenda SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json(['reason'=>$reason,'text'=>$txt]),addendumPurpose($c['tenant_id'],$aid)),$c['tenant_id'],$aid]);
    trail($c,$entity.'.addendum','vt_'.$entity,$id,['addendum_id'=>$aid]); return $aid;
}
function addendaList(array $c,string $entity,int $id): array {
    return array_map(fn($a)=>['id'=>(int)$a['id'],'created_at'=>$a['created_at'],'author_name'=>$a['author_name']]+json_decode(decrypt($a['encrypted_payload'],addendumPurpose($c['tenant_id'],(int)$a['id'])),true),
        rows('SELECT a.*,u.name author_name FROM vt_addenda a JOIN users u ON u.id=a.author_id WHERE a.tenant_id=? AND a.entity=? AND a.entity_id=? ORDER BY a.id',[$c['tenant_id'],$entity,$id]));
}
const INFORMANTS=['tutor_report'=>'Relato do tutor','records'=>'Documentos / registros anteriores','observation'=>'Observação do veterinário','other_clinic'=>'Informação de outra clínica'];
function templateFields(array $c,?int $versionId): ?array {
    if (!$versionId) return null; $v=row('SELECT fields_json FROM vt_anamnesis_template_versions WHERE tenant_id=? AND id=?',[$c['tenant_id'],$versionId]); return $v?json_decode($v['fields_json'],true):null;
}
