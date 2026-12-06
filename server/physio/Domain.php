<?php
declare(strict_types=1);
// Regras compartilhadas do Physio: pacotes e autorizações de convênio (consumo por política), comissões e recebíveis.
// Sempre chamadas dentro de write(), que trava o tenant e serializa as escritas.
namespace VC\PH;

use function VC\{fail,query,row,rows,scalar,insert,now,json};

const ACTIVE_STATUSES=['scheduled','confirmed','in_progress','completed'];

// ---------- Pacotes e convênio ----------
function reserved(array $c,string $column,int $id,?int $exclude=null): int {
    if (!in_array($column,['patient_package_id','authorization_id'],true)) throw new \LogicException('column');
    return (int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND $column=? AND status IN ('scheduled','confirmed','in_progress')".($exclude?' AND id<>'.(int)$exclude:''),[$c['tenant_id'],$id]);
}
function consumedNet(array $c,int $appointment): int { return (int)scalar('SELECT COALESCE(SUM(quantity),0) FROM ph_package_sessions WHERE tenant_id=? AND appointment_id=?',[$c['tenant_id'],$appointment]); }
function packageCheckSchedulable(array $c,array $pkg,int $patient,?int $modality,string $localDate,?int $exclude=null): void {
    if ((int)$pkg['patient_id']!==$patient) fail(422,'O pacote pertence a outro paciente.');
    if ($pkg['status']!=='active') fail(422,'O pacote não está ativo.');
    if ($modality && (int)$pkg['modality_id']!==$modality) fail(422,'O pacote é de outra modalidade.');
    if ($pkg['expires_on'] && $pkg['expires_on']<$localDate) fail(422,'A data escolhida é posterior à validade do pacote.');
    if ((int)$pkg['used_sessions']+reserved($c,'patient_package_id',(int)$pkg['id'],$exclude)>=(int)$pkg['total_sessions']) fail(409,'O pacote não tem sessões disponíveis para novo agendamento.');
}
function authorizationCheckSchedulable(array $c,array $auth,int $patient,string $localDate,?int $exclude=null): void {
    if ((int)$auth['patient_id']!==$patient) fail(422,'A autorização pertence a outro paciente.');
    if ($auth['status']!=='active') fail(422,'A autorização do convênio não está ativa.');
    if ($auth['valid_from']>$localDate || ($auth['valid_until'] && $auth['valid_until']<$localDate)) fail(422,'A data está fora da validade da autorização do convênio.');
    if ((int)$auth['used_sessions']+reserved($c,'authorization_id',(int)$auth['id'],$exclude)>=(int)$auth['authorized_sessions']) fail(409,'A autorização não tem sessões disponíveis.');
}
/** Decide se o desfecho consome sessão conforme a política registrada no pacote. Convênio consome somente sessão realizada. */
function consumptionReason(array $c,array $appointment,string $status,?array $pkg): ?string {
    if ($status==='completed') return 'completed';
    if (!$pkg) return null;
    if ($status==='no_show' && $pkg['consume_on_no_show']) return 'no_show';
    if ($status==='canceled' && $pkg['late_cancel_hours']!==null && strtotime($appointment['start_at'].' UTC')-time()<(int)$pkg['late_cancel_hours']*3600) return 'late_cancel';
    return null;
}
/** Consumo atômico e idempotente: saldo líquido por agendamento nunca passa de 1. */
function consumeFor(array $c,array $appointment,string $status): array {
    $out=['package'=>null,'authorization'=>null];
    if (consumedNet($c,(int)$appointment['id'])>=1) return $out;
    $local=utcToLocal($c,$appointment['start_at'])->format('Y-m-d');
    if ($appointment['patient_package_id']) {
        $pkg=lockOwned($c,'ph_patient_packages',(int)$appointment['patient_package_id'],'Pacote');
        $reason=consumptionReason($c,$appointment,$status,$pkg);
        if ($reason) {
            if ($pkg['status']!=='active') fail(409,'O pacote vinculado não está ativo. Remova o vínculo ou ajuste o pacote.');
            if ($pkg['expires_on'] && $pkg['expires_on']<$local) fail(409,'O pacote vinculado estava vencido na data da sessão.');
            if ((int)$pkg['used_sessions']>=(int)$pkg['total_sessions']) fail(409,'O pacote vinculado não possui saldo.');
            insert('ph_package_sessions',['tenant_id'=>$c['tenant_id'],'patient_package_id'=>$pkg['id'],'appointment_id'=>$appointment['id'],'kind'=>'consume','reason_code'=>$reason,'quantity'=>1,'actor_id'=>$c['id']]);
            $used=(int)$pkg['used_sessions']+1;
            query('UPDATE ph_patient_packages SET used_sessions=?,status=?,version=version+1 WHERE tenant_id=? AND id=?',[$used,$used>=(int)$pkg['total_sessions']?'completed':'active',$c['tenant_id'],$pkg['id']]);
            trail($c,'package.session_consumed','ph_patient_package',(int)$pkg['id'],['appointment_id'=>(int)$appointment['id'],'reason'=>$reason]);
            $out['package']=$reason;
        }
    }
    if ($appointment['authorization_id'] && $status==='completed') {
        $auth=lockOwned($c,'ph_authorizations',(int)$appointment['authorization_id'],'Autorização');
        if ($auth['status']!=='active') fail(409,'A autorização do convênio não está ativa.');
        if ((int)$auth['used_sessions']>=(int)$auth['authorized_sessions']) fail(409,'A autorização do convênio não possui saldo.');
        insert('ph_package_sessions',['tenant_id'=>$c['tenant_id'],'authorization_id'=>$auth['id'],'appointment_id'=>$appointment['id'],'kind'=>'consume','reason_code'=>'completed','quantity'=>1,'actor_id'=>$c['id']]);
        $used=(int)$auth['used_sessions']+1;
        query('UPDATE ph_authorizations SET used_sessions=?,status=?,version=version+1 WHERE tenant_id=? AND id=?',[$used,$used>=(int)$auth['authorized_sessions']?'completed':'active',$c['tenant_id'],$auth['id']]);
        trail($c,'insurance.session_consumed','ph_authorization',(int)$auth['id'],['appointment_id'=>(int)$appointment['id']]);
        $out['authorization']='completed';
    }
    return $out;
}
/** Estorno autorizado: devolve o saldo consumido pelo agendamento, preservando a trilha. */
function reverseFor(array $c,array $appointment,string $reason): bool {
    $done=false;
    foreach (rows("SELECT patient_package_id,authorization_id,SUM(quantity) net FROM ph_package_sessions WHERE tenant_id=? AND appointment_id=? GROUP BY patient_package_id,authorization_id HAVING net>0",[$c['tenant_id'],$appointment['id']]) as $r) {
        if ($r['patient_package_id']) {
            $pkg=lockOwned($c,'ph_patient_packages',(int)$r['patient_package_id'],'Pacote');
            insert('ph_package_sessions',['tenant_id'=>$c['tenant_id'],'patient_package_id'=>$pkg['id'],'appointment_id'=>$appointment['id'],'kind'=>'reversal','reason_code'=>'reopen','quantity'=>-1,'reason'=>$reason,'actor_id'=>$c['id']]);
            query("UPDATE ph_patient_packages SET used_sessions=GREATEST(used_sessions-1,0),status=IF(status='completed','active',status),version=version+1 WHERE tenant_id=? AND id=?",[$c['tenant_id'],$pkg['id']]);
            trail($c,'package.session_reversed','ph_patient_package',(int)$pkg['id'],['appointment_id'=>(int)$appointment['id']]);
        } else {
            $a=lockOwned($c,'ph_authorizations',(int)$r['authorization_id'],'Autorização');
            insert('ph_package_sessions',['tenant_id'=>$c['tenant_id'],'authorization_id'=>$a['id'],'appointment_id'=>$appointment['id'],'kind'=>'reversal','reason_code'=>'reopen','quantity'=>-1,'reason'=>$reason,'actor_id'=>$c['id']]);
            query("UPDATE ph_authorizations SET used_sessions=GREATEST(used_sessions-1,0),status=IF(status='completed','active',status),version=version+1 WHERE tenant_id=? AND id=?",[$c['tenant_id'],$a['id']]);
            trail($c,'insurance.session_reversed','ph_authorization',(int)$a['id'],['appointment_id'=>(int)$appointment['id']]);
        }
        $done=true;
    }
    return $done;
}

// ---------- Comissões ----------
function commissionRule(array $c,int $professional,?int $modality,string $basis): ?array {
    if ($modality) { $r=row('SELECT * FROM ph_commission_rules WHERE tenant_id=? AND professional_id=? AND modality_id=? AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$modality,$basis]); if ($r) return $r; }
    return row('SELECT * FROM ph_commission_rules WHERE tenant_id=? AND professional_id=? AND modality_id IS NULL AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$basis]);
}
function commissionValue(array $rule,int $base): int { $v=dbCents($rule['value']); return $rule['kind']==='fixed'?$v:intdiv($base*$v+5000,10000); }
function commissionUpsert(array $c,array $rule,string $field,int $ref,int $base): void {
    $amount=commissionValue($rule,$base);
    $snapshot=json(['rule_id'=>(int)$rule['id'],'kind'=>$rule['kind'],'value'=>$rule['value'],'basis'=>$rule['basis'],'modality_id'=>$rule['modality_id']]);
    $existing=row("SELECT id,status FROM ph_commissions WHERE tenant_id=? AND $field=? AND rule_id=? FOR UPDATE",[$c['tenant_id'],$ref,$rule['id']]);
    if ($existing && $existing['status']!=='canceled') return;
    if ($existing) query("UPDATE ph_commissions SET status='pending',base_amount=?,amount=?,rule_snapshot=?,paid_at=NULL,paid_by=NULL WHERE tenant_id=? AND id=?",[dec($base),dec($amount),$snapshot,$c['tenant_id'],$existing['id']]);
    else insert('ph_commissions',['tenant_id'=>$c['tenant_id'],'professional_id'=>$rule['professional_id'],'rule_id'=>$rule['id'],$field=>$ref,'rule_snapshot'=>$snapshot,'base_amount'=>dec($base),'amount'=>dec($amount)]);
}
function appointmentBase(array $c,array $a): int {
    if ($a['patient_package_id']) { $p=row('SELECT price,total_sessions FROM ph_patient_packages WHERE tenant_id=? AND id=?',[$c['tenant_id'],$a['patient_package_id']]); return intdiv(dbCents($p['price']),max(1,(int)$p['total_sessions'])); }
    if ($a['authorization_id']) return dbCents(scalar('SELECT session_value FROM ph_authorizations WHERE tenant_id=? AND id=?',[$c['tenant_id'],$a['authorization_id']]));
    return dbCents($a['price']);
}
function commissionOnCompletion(array $c,array $a): void {
    $rule=commissionRule($c,(int)$a['professional_id'],$a['modality_id']?(int)$a['modality_id']:null,'completion');
    if ($rule) commissionUpsert($c,$rule,'appointment_id',(int)$a['id'],appointmentBase($c,$a));
}
function commissionOnPayment(array $c,array $payment,array $receivable): void {
    if (!$receivable['professional_id']) return;
    $modality=null;
    if ($receivable['appointment_id']) $modality=scalar('SELECT modality_id FROM ph_appointments WHERE tenant_id=? AND id=?',[$c['tenant_id'],$receivable['appointment_id']]);
    elseif ($receivable['patient_package_id']) $modality=scalar('SELECT modality_id FROM ph_patient_packages WHERE tenant_id=? AND id=?',[$c['tenant_id'],$receivable['patient_package_id']]);
    $rule=commissionRule($c,(int)$receivable['professional_id'],$modality?(int)$modality:null,'receipt');
    if ($rule) commissionUpsert($c,$rule,'payment_id',(int)$payment['id'],dbCents($payment['amount']));
}
function commissionCancel(array $c,string $field,int $ref): int {
    if (!in_array($field,['appointment_id','payment_id'],true)) throw new \LogicException('field');
    query("UPDATE ph_commissions SET status='canceled' WHERE tenant_id=? AND $field=? AND status='pending'",[$c['tenant_id'],$ref]);
    return (int)scalar("SELECT COUNT(*) FROM ph_commissions WHERE tenant_id=? AND $field=? AND status='paid'",[$c['tenant_id'],$ref]);
}

// ---------- Recebíveis ----------
function receivablePaid(array $c,int $id): int { return dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_payments WHERE tenant_id=? AND receivable_id=? AND reversed_at IS NULL',[$c['tenant_id'],$id])); }
function receivableState(array $r,string $today): string {
    if ($r['canceled_at']) return 'canceled';
    $net=dbCents($r['amount'])-dbCents($r['discount']); $paid=dbCents($r['paid']??0);
    if ($paid>=$net) return 'paid';
    if ($r['due_date']<$today) return $paid>0?'partial_overdue':'overdue';
    return $paid>0?'partial':'open';
}
function createReceivables(array $c,int $patient,string $description,int $total,int $discount,int $installments,string $firstDue,string $competence,?int $appointment=null,?int $package=null,?int $professional=null,string $discountReason='',?int $authorization=null): array {
    if ($total<=0) fail(422,'Informe um valor maior que zero.');
    if ($discount<0 || $discount>=$total) fail(422,'O desconto deve ser menor que o valor total.');
    if ($installments<1 || $installments>24) fail(422,'Use de 1 a 24 parcelas.');
    if ($total<$installments*2) fail(422,'O valor é pequeno demais para esse parcelamento.');
    $group=bin2hex(random_bytes(16)); $ids=[];
    $base=intdiv($total,$installments); $dbase=intdiv($discount,$installments); $due=new \DateTimeImmutable($firstDue);
    for ($i=1;$i<=$installments;$i++) {
        $amount=$base+($i===1?$total-$base*$installments:0); $disc=$dbase+($i===1?$discount-$dbase*$installments:0);
        if ($disc>=$amount) fail(422,'O desconto não pode zerar uma parcela.');
        $day=(int)$due->format('d'); $month=$due->modify('first day of this month')->modify('+'.($i-1).' months');
        $date=$month->setDate((int)$month->format('Y'),(int)$month->format('m'),min($day,(int)$month->format('t')))->format('Y-m-d');
        $ids[]=insert('ph_receivables',['tenant_id'=>$c['tenant_id'],'patient_id'=>$patient,'appointment_id'=>$appointment,'patient_package_id'=>$package,'authorization_id'=>$authorization,'professional_id'=>$professional,
            'description'=>$installments>1?mb_substr($description,0,180)." ($i/$installments)":$description,'amount'=>dec($amount),'discount'=>dec($disc),'discount_reason'=>$disc>0?$discountReason:'',
            'installment_no'=>$i,'installments'=>$installments,'group_key'=>$group,'due_date'=>$date,'competence_date'=>$competence,'created_by'=>$c['id']]);
    }
    trail($c,'finance.receivable_created','ph_receivable',$ids[0],['installments'=>$installments,'amount'=>dec($total),'discount'=>dec($discount),'appointment_id'=>$appointment,'package_id'=>$package]);
    return $ids;
}

// ---------- PDF (Dompdf local, sem recursos remotos) ----------
function pdfBytes(string $body,bool $landscape=false): string {
    require_once dirname(__DIR__).'/vendor/pdf-package/dompdf/autoload.inc.php';
    $temp=\VC\config()['storage'].'/pdf-cache'; if (!is_dir($temp)) mkdir($temp,0700,true);
    $o=new \Dompdf\Options(); $o->set('isRemoteEnabled',false); $o->set('isPhpEnabled',false); $o->set('isJavascriptEnabled',false); $o->set('defaultFont','DejaVu Sans');
    $o->set('tempDir',$temp); $o->set('fontCache',$temp); $o->set('chroot',realpath(dirname(__DIR__).'/vendor/pdf-package'));
    $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><style>@page{margin:36px}body{font-family:DejaVu Sans;font-size:10px;color:#1C2B33;line-height:1.55}h1{color:#173B63;font-size:18px;margin:4px 0 10px}h2{color:#173B63;font-size:12px;margin:14px 0 6px}.brand{font-size:10px;letter-spacing:3px;color:#173B63;border-bottom:2px solid #28A67A;padding-bottom:6px}.muted{color:#5B6B77}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border-bottom:1px solid #DFEAE7;text-align:left;padding:6px;word-wrap:break-word;vertical-align:top}th{background:#E6F6F0}tr{page-break-inside:avoid}.box{border:1px solid #DFEAE7;padding:10px;margin-top:12px}.right{text-align:right}</style></head><body><p class="brand">VORTEXIS PHYSIO</p>'.$body.'</body></html>';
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
