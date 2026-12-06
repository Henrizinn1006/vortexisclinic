<?php
declare(strict_types=1);
// Regras compartilhadas do Dental: comissões/repasses, recebíveis, PDF e alertas de saúde do paciente.
// Sempre chamadas dentro de write(), que trava o tenant e serializa as escritas.
namespace VC\DT;

use function VC\{fail,query,row,rows,scalar,insert,now,json,decrypt};

const ACTIVE_STATUSES=['scheduled','confirmed','in_progress','completed'];

// ---------- Comissões ----------
function commissionRule(array $c,int $professional,?int $service,string $basis): ?array {
    if ($service) { $r=row('SELECT * FROM dt_commission_rules WHERE tenant_id=? AND professional_id=? AND service_id=? AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$service,$basis]); if ($r) return $r; }
    return row('SELECT * FROM dt_commission_rules WHERE tenant_id=? AND professional_id=? AND service_id IS NULL AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$basis]);
}
function commissionValue(array $rule,int $base): int { $v=dbCents($rule['value']); return $rule['kind']==='fixed'?$v:intdiv($base*$v+5000,10000); }
function commissionUpsert(array $c,array $rule,string $field,int $ref,int $base): void {
    $amount=commissionValue($rule,$base);
    $snapshot=json(['rule_id'=>(int)$rule['id'],'kind'=>$rule['kind'],'value'=>$rule['value'],'basis'=>$rule['basis'],'service_id'=>$rule['service_id']]);
    $existing=row("SELECT id,status FROM dt_commissions WHERE tenant_id=? AND $field=? AND rule_id=? FOR UPDATE",[$c['tenant_id'],$ref,$rule['id']]);
    if ($existing && $existing['status']!=='canceled') return;
    if ($existing) query("UPDATE dt_commissions SET status='pending',base_amount=?,amount=?,rule_snapshot=?,paid_at=NULL,paid_by=NULL WHERE tenant_id=? AND id=?",[dec($base),dec($amount),$snapshot,$c['tenant_id'],$existing['id']]);
    else insert('dt_commissions',['tenant_id'=>$c['tenant_id'],'professional_id'=>$rule['professional_id'],'rule_id'=>$rule['id'],$field=>$ref,'rule_snapshot'=>$snapshot,'base_amount'=>dec($base),'amount'=>dec($amount)]);
}
/** Repasse na execução: item do plano executado, base = preço do item (quantidade × unitário). */
function commissionOnExecution(array $c,array $item,int $professional): void {
    $rule=commissionRule($c,$professional,(int)$item['procedure_id'],'completion');
    if ($rule) commissionUpsert($c,$rule,'plan_item_id',(int)$item['id'],dbCents($item['unit_price'])*(int)$item['quantity']);
}
function commissionOnPayment(array $c,array $payment,array $receivable): void {
    if (!$receivable['professional_id']) return;
    $rule=commissionRule($c,(int)$receivable['professional_id'],null,'receipt');
    if ($rule) commissionUpsert($c,$rule,'payment_id',(int)$payment['id'],dbCents($payment['amount']));
}
function commissionCancel(array $c,string $field,int $ref): int {
    if (!in_array($field,['plan_item_id','payment_id'],true)) throw new \LogicException('field');
    query("UPDATE dt_commissions SET status='canceled' WHERE tenant_id=? AND $field=? AND status='pending'",[$c['tenant_id'],$ref]);
    return (int)scalar("SELECT COUNT(*) FROM dt_commissions WHERE tenant_id=? AND $field=? AND status='paid'",[$c['tenant_id'],$ref]);
}

// ---------- Recebíveis ----------
function receivablePaid(array $c,int $id): int { return dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM dt_payments WHERE tenant_id=? AND receivable_id=? AND reversed_at IS NULL',[$c['tenant_id'],$id])); }
function receivableState(array $r,string $today): string {
    if ($r['canceled_at']) return 'canceled';
    $net=dbCents($r['amount'])-dbCents($r['discount']); $paid=dbCents($r['paid']??0);
    if ($paid>=$net) return 'paid';
    if ($r['due_date']<$today) return $paid>0?'partial_overdue':'overdue';
    return $paid>0?'partial':'open';
}
function createReceivables(array $c,int $patient,string $description,int $total,int $discount,int $installments,string $firstDue,string $competence,?int $appointment=null,?int $quote=null,?int $professional=null,string $discountReason=''): array {
    if ($total<=0) fail(422,'Informe um valor maior que zero.');
    if ($discount<0 || $discount>=$total) fail(422,'O desconto deve ser menor que o valor total.');
    if ($installments<1 || $installments>48) fail(422,'Use de 1 a 48 parcelas.');
    if ($total<$installments*2) fail(422,'O valor é pequeno demais para esse parcelamento.');
    $group=bin2hex(random_bytes(16)); $ids=[];
    $base=intdiv($total,$installments); $dbase=intdiv($discount,$installments); $due=new \DateTimeImmutable($firstDue);
    for ($i=1;$i<=$installments;$i++) {
        $amount=$base+($i===1?$total-$base*$installments:0); $disc=$dbase+($i===1?$discount-$dbase*$installments:0);
        if ($disc>=$amount) fail(422,'O desconto não pode zerar uma parcela.');
        $day=(int)$due->format('d'); $month=$due->modify('first day of this month')->modify('+'.($i-1).' months');
        $date=$month->setDate((int)$month->format('Y'),(int)$month->format('m'),min($day,(int)$month->format('t')))->format('Y-m-d');
        $ids[]=insert('dt_receivables',['tenant_id'=>$c['tenant_id'],'patient_id'=>$patient,'appointment_id'=>$appointment,'quote_id'=>$quote,'professional_id'=>$professional,
            'description'=>$installments>1?mb_substr($description,0,180)." ($i/$installments)":$description,'amount'=>dec($amount),'discount'=>dec($disc),'discount_reason'=>$disc>0?$discountReason:'',
            'installment_no'=>$i,'installments'=>$installments,'group_key'=>$group,'due_date'=>$date,'competence_date'=>$competence,'created_by'=>$c['id']]);
    }
    trail($c,'finance.receivable_created','dt_receivable',$ids[0],['installments'=>$installments,'amount'=>dec($total),'discount'=>dec($discount),'appointment_id'=>$appointment,'quote_id'=>$quote]);
    return $ids;
}

// ---------- PDF (Dompdf local, sem recursos remotos) ----------
function pdfBytes(string $body,bool $landscape=false): string {
    require_once dirname(__DIR__).'/vendor/pdf-package/dompdf/autoload.inc.php';
    $temp=\VC\config()['storage'].'/pdf-cache'; if (!is_dir($temp)) mkdir($temp,0700,true);
    $o=new \Dompdf\Options(); $o->set('isRemoteEnabled',false); $o->set('isPhpEnabled',false); $o->set('isJavascriptEnabled',false); $o->set('defaultFont','DejaVu Sans');
    $o->set('tempDir',$temp); $o->set('fontCache',$temp); $o->set('chroot',realpath(dirname(__DIR__).'/vendor/pdf-package'));
    $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><style>@page{margin:36px}body{font-family:DejaVu Sans;font-size:10px;color:#1C2B33;line-height:1.55}h1{color:#173B63;font-size:18px;margin:4px 0 10px}h2{color:#173B63;font-size:12px;margin:14px 0 6px}.brand{font-size:10px;letter-spacing:3px;color:#173B63;border-bottom:2px solid #28A67A;padding-bottom:6px}.muted{color:#5B6B77}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border-bottom:1px solid #DFEAE7;text-align:left;padding:6px;word-wrap:break-word;vertical-align:top}th{background:#E6F6F0}tr{page-break-inside:avoid}.box{border:1px solid #DFEAE7;padding:10px;margin-top:12px}.right{text-align:right}</style></head><body><p class="brand">VORTEXIS DENTAL</p>'.$body.'</body></html>';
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
/** Alertas de saúde informados na última anamnese finalizada (alergias, medicamentos, condições). Exibidos ao planejar e executar, sem interpretação. */
/** Marcadores de atenção informados na anamnese. Exibidos ao planejar e executar procedimentos; não geram condutas. */
const ALERT_TAGS=['alergia_latex'=>'Alergia a látex (informada)','alergia_anestesico'=>'Alergia a anestésico local (informada)','alergia_penicilina'=>'Alergia a penicilina (informada)','alergia_aine'=>'Alergia a anti-inflamatórios (informada)',
    'alergia_iodo'=>'Alergia a iodo (informada)','anticoagulante'=>'Uso de anticoagulante/antiagregante','bisfosfonato'=>'Uso de bisfosfonato','gestante'=>'Gestação informada','marcapasso'=>'Marcapasso',
    'cardiopatia'=>'Cardiopatia informada','hipertensao'=>'Hipertensão informada','diabetes'=>'Diabetes informado','sangramento'=>'Histórico de sangramento','outro'=>'Outro alerta (ver anamnese)'];
function patientAlerts(array $c,int $patient): array {
    $r=row("SELECT id,version,encrypted_payload FROM dt_records WHERE tenant_id=? AND patient_id=? AND kind='anamnesis' AND status='final' ORDER BY recorded_on DESC,id DESC LIMIT 1",[$c['tenant_id'],$patient]);
    if (!$r) return ['tags'=>[],'allergies'=>'','medications'=>'','conditions'=>'','source'=>null,'labels'=>[]];
    $x=json_decode(decrypt($r['encrypted_payload'],"{$c['tenant_id']}:dt_record:{$r['id']}:{$r['version']}"),true);
    return ['tags'=>$x['alert_tags']??[],'allergies'=>$x['allergies']??'','medications'=>$x['medications']??'','conditions'=>$x['conditions']??'','source'=>(int)$r['id'],'labels'=>array_intersect_key(ALERT_TAGS,array_flip($x['alert_tags']??[]))];
}
