<?php
declare(strict_types=1);
// Regras de negócio compartilhadas: pacotes, comissões, recebíveis e estoque. Sempre chamadas dentro de write() (trava do tenant).
namespace VC\AE;

use function VC\{fail,query,row,rows,scalar,insert,now,json};

// ---------- Pacotes ----------
function packageReserved(array $c,int $package,?int $exclude=null): int {
    return (int)scalar("SELECT COUNT(*) FROM ae_appointments WHERE tenant_id=? AND client_package_id=? AND status IN ('scheduled','confirmed','in_progress')".($exclude?' AND id<>'.(int)$exclude:''),[$c['tenant_id'],$package]);
}
function packageNet(array $c,int $appointment): int { return (int)scalar('SELECT COALESCE(SUM(quantity),0) FROM ae_package_sessions WHERE tenant_id=? AND appointment_id=?',[$c['tenant_id'],$appointment]); }
function packageCheckSchedulable(array $c,array $pkg,int $client,?int $procedure,string $localDate,?int $exclude=null): void {
    if ((int)$pkg['client_id']!==$client) fail(422,'O pacote pertence a outro cliente.');
    if ($pkg['status']!=='active') fail(422,'O pacote não está ativo.');
    if ($procedure && (int)$pkg['procedure_id']!==$procedure) fail(422,'O pacote é de outro procedimento.');
    if ($pkg['expires_on'] && $pkg['expires_on']<$localDate) fail(422,'A data escolhida é posterior à validade do pacote.');
    if ((int)$pkg['used_sessions']+packageReserved($c,(int)$pkg['id'],$exclude)>=(int)$pkg['total_sessions']) fail(409,'O pacote não tem sessões disponíveis para novo agendamento.');
}
/** Consumo idempotente: somente na conclusão e somente uma vez por agendamento (saldo líquido). */
function packageConsume(array $c,array $appointment): ?int {
    if (!$appointment['client_package_id']) return null;
    $pkg=lockOwned($c,'ae_client_packages',(int)$appointment['client_package_id'],'Pacote');
    if (packageNet($c,(int)$appointment['id'])>=1) return null;
    if (!in_array($pkg['status'],['active'],true)) fail(409,'O pacote vinculado não está ativo. Remova o vínculo ou ajuste o pacote.');
    $local=utcToLocal($c,$appointment['start_at'])->format('Y-m-d');
    if ($pkg['expires_on'] && $pkg['expires_on']<$local) fail(409,'O pacote vinculado estava vencido na data do atendimento.');
    if ((int)$pkg['used_sessions']>=(int)$pkg['total_sessions']) fail(409,'O pacote vinculado não possui saldo.');
    $id=insert('ae_package_sessions',['tenant_id'=>$c['tenant_id'],'client_package_id'=>$pkg['id'],'appointment_id'=>$appointment['id'],'kind'=>'consume','quantity'=>1,'actor_id'=>$c['id']]);
    $used=(int)$pkg['used_sessions']+1;
    query('UPDATE ae_client_packages SET used_sessions=?,status=?,version=version+1 WHERE tenant_id=? AND id=?',[$used,$used>=(int)$pkg['total_sessions']?'completed':'active',$c['tenant_id'],$pkg['id']]);
    trail($c,'package.session_consumed','ae_client_package',(int)$pkg['id'],['appointment_id'=>(int)$appointment['id'],'used'=>$used]);
    return $id;
}
function packageReverse(array $c,array $appointment,string $reason): bool {
    if (!$appointment['client_package_id'] || packageNet($c,(int)$appointment['id'])<1) return false;
    $pkg=lockOwned($c,'ae_client_packages',(int)$appointment['client_package_id'],'Pacote');
    insert('ae_package_sessions',['tenant_id'=>$c['tenant_id'],'client_package_id'=>$pkg['id'],'appointment_id'=>$appointment['id'],'kind'=>'reversal','quantity'=>-1,'reason'=>$reason,'actor_id'=>$c['id']]);
    $used=max(0,(int)$pkg['used_sessions']-1);
    query("UPDATE ae_client_packages SET used_sessions=?,status=IF(status='completed','active',status),version=version+1 WHERE tenant_id=? AND id=?",[$used,$c['tenant_id'],$pkg['id']]);
    trail($c,'package.session_reversed','ae_client_package',(int)$pkg['id'],['appointment_id'=>(int)$appointment['id'],'used'=>$used]);
    return true;
}

// ---------- Comissões ----------
function commissionRule(array $c,int $professional,?int $procedure,string $basis): ?array {
    if ($procedure) { $r=row('SELECT * FROM ae_commission_rules WHERE tenant_id=? AND professional_id=? AND procedure_id=? AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$procedure,$basis]); if ($r) return $r; }
    return row('SELECT * FROM ae_commission_rules WHERE tenant_id=? AND professional_id=? AND procedure_id IS NULL AND basis=? AND active=1 ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$professional,$basis]);
}
function commissionValue(array $rule,int $base): int {
    $v=dbCents($rule['value']);
    return $rule['kind']==='fixed'?$v:intdiv($base*$v+5000,10000);
}
function commissionUpsert(array $c,array $rule,string $field,int $ref,int $base): void {
    $amount=commissionValue($rule,$base);
    $snapshot=json(['rule_id'=>(int)$rule['id'],'kind'=>$rule['kind'],'value'=>$rule['value'],'basis'=>$rule['basis'],'procedure_id'=>$rule['procedure_id']]);
    $existing=row("SELECT id,status FROM ae_commissions WHERE tenant_id=? AND $field=? AND rule_id=? FOR UPDATE",[$c['tenant_id'],$ref,$rule['id']]);
    if ($existing && $existing['status']!=='canceled') return;
    if ($existing) query("UPDATE ae_commissions SET status='pending',base_amount=?,amount=?,rule_snapshot=?,paid_at=NULL,paid_by=NULL WHERE tenant_id=? AND id=?",[dec($base),dec($amount),$snapshot,$c['tenant_id'],$existing['id']]);
    else insert('ae_commissions',['tenant_id'=>$c['tenant_id'],'professional_id'=>$rule['professional_id'],'rule_id'=>$rule['id'],$field=>$ref,'rule_snapshot'=>$snapshot,'base_amount'=>dec($base),'amount'=>dec($amount)]);
}
function appointmentBase(array $c,array $a): int {
    if ($a['client_package_id']) { $p=row('SELECT price,total_sessions FROM ae_client_packages WHERE tenant_id=? AND id=?',[$c['tenant_id'],$a['client_package_id']]); return intdiv(dbCents($p['price']),max(1,(int)$p['total_sessions'])); }
    return dbCents($a['price']);
}
function commissionOnCompletion(array $c,array $a): void {
    $rule=commissionRule($c,(int)$a['professional_id'],$a['procedure_id']?(int)$a['procedure_id']:null,'completion');
    if ($rule) commissionUpsert($c,$rule,'appointment_id',(int)$a['id'],appointmentBase($c,$a));
}
function commissionOnPayment(array $c,array $payment,array $receivable): void {
    if (!$receivable['professional_id']) return;
    $procedure=null;
    if ($receivable['appointment_id']) $procedure=scalar('SELECT procedure_id FROM ae_appointments WHERE tenant_id=? AND id=?',[$c['tenant_id'],$receivable['appointment_id']]);
    elseif ($receivable['client_package_id']) $procedure=scalar('SELECT procedure_id FROM ae_client_packages WHERE tenant_id=? AND id=?',[$c['tenant_id'],$receivable['client_package_id']]);
    $rule=commissionRule($c,(int)$receivable['professional_id'],$procedure?(int)$procedure:null,'receipt');
    if ($rule) commissionUpsert($c,$rule,'payment_id',(int)$payment['id'],dbCents($payment['amount']));
}
/** Cancela comissões pendentes. Comissões já repassadas não são alteradas: retornam para conferência manual. */
function commissionCancel(array $c,string $field,int $ref): int {
    query("UPDATE ae_commissions SET status='canceled' WHERE tenant_id=? AND $field=? AND status='pending'",[$c['tenant_id'],$ref]);
    return (int)scalar("SELECT COUNT(*) FROM ae_commissions WHERE tenant_id=? AND $field=? AND status='paid'",[$c['tenant_id'],$ref]);
}

// ---------- Recebíveis ----------
function receivablePaid(array $c,int $id): int { return dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ae_payments WHERE tenant_id=? AND receivable_id=? AND reversed_at IS NULL',[$c['tenant_id'],$id])); }
function receivableState(array $r,string $today): string {
    if ($r['canceled_at']) return 'canceled';
    $net=dbCents($r['amount'])-dbCents($r['discount']); $paid=dbCents($r['paid']??0);
    if ($paid>=$net) return 'paid';
    if ($r['due_date']<$today) return $paid>0?'partial_overdue':'overdue';
    return $paid>0?'partial':'open';
}
function createReceivables(array $c,int $client,string $description,int $total,int $discount,int $installments,string $firstDue,string $competence,?int $appointment=null,?int $package=null,?int $professional=null,string $discountReason=''): array {
    if ($total<=0) fail(422,'Informe um valor maior que zero.');
    if ($discount<0 || $discount>=$total) fail(422,'O desconto deve ser menor que o valor total.');
    if ($installments<1 || $installments>24) fail(422,'Use de 1 a 24 parcelas.');
    if ($total<$installments*2) fail(422,'O valor é pequeno demais para esse parcelamento.');
    $group=bin2hex(random_bytes(16)); $ids=[];
    $base=intdiv($total,$installments); $dbase=intdiv($discount,$installments);
    $due=new \DateTimeImmutable($firstDue);
    for ($i=1;$i<=$installments;$i++) {
        $amount=$base+($i===1?$total-$base*$installments:0); $disc=$dbase+($i===1?$discount-$dbase*$installments:0);
        if ($disc>=$amount) fail(422,'O desconto não pode zerar uma parcela.');
        $day=(int)$due->format('d'); $month=$due->modify('first day of this month')->modify('+'.($i-1).' months');
        $date=$month->setDate((int)$month->format('Y'),(int)$month->format('m'),min($day,(int)$month->format('t')))->format('Y-m-d');
        $ids[]=insert('ae_receivables',['tenant_id'=>$c['tenant_id'],'client_id'=>$client,'appointment_id'=>$appointment,'client_package_id'=>$package,'professional_id'=>$professional,
            'description'=>$installments>1?mb_substr($description,0,180)." ($i/$installments)":$description,'amount'=>dec($amount),'discount'=>dec($disc),'discount_reason'=>$disc>0?$discountReason:'',
            'installment_no'=>$i,'installments'=>$installments,'group_key'=>$group,'due_date'=>$date,'competence_date'=>$competence,'created_by'=>$c['id']]);
    }
    trail($c,'finance.receivable_created','ae_receivable',$ids[0],['installments'=>$installments,'amount'=>dec($total),'discount'=>dec($discount),'appointment_id'=>$appointment,'package_id'=>$package]);
    return $ids;
}

// ---------- Estoque ----------
function stockMove(array $c,int $item,?int $lot,string $kind,int $milli,string $reason,?int $encounter=null,?int $unitCost=null,?int $reverses=null): int {
    $it=lockOwned($c,'ae_inventory_items',$item,'Item de estoque');
    if (!$it['active'] && $milli<0 && $kind!=='reversal') fail(422,'Item inativo não pode ter saídas.');
    if ($it['track_lots'] && !$lot && $kind!=='adjust') fail(422,'Informe o lote para movimentar "'.$it['name'].'".');
    $new=dbQty($it['quantity'])+$milli;
    $policy=(bool)$it['allow_negative'] || (bool)tenantSettings($c['tenant_id'])['allow_negative_stock'];
    if ($new<0 && !$policy) fail(409,'Saldo insuficiente de "'.$it['name'].'". Disponível: '.decQty(dbQty($it['quantity'])).' '.$it['unit'].'.','insufficient_stock');
    if ($lot) {
        $l=lockOwned($c,'ae_inventory_lots',$lot,'Lote'); if ((int)$l['item_id']!==$item) fail(422,'O lote não pertence ao item.');
        $lnew=dbQty($l['quantity'])+$milli; if ($lnew<0) fail(409,'Saldo insuficiente no lote '.$l['lot_code'].'.','insufficient_stock');
        query('UPDATE ae_inventory_lots SET quantity=? WHERE tenant_id=? AND id=?',[decQty($lnew),$c['tenant_id'],$lot]);
    }
    $id=insert('ae_stock_movements',['tenant_id'=>$c['tenant_id'],'item_id'=>$item,'lot_id'=>$lot,'kind'=>$kind,'quantity'=>decQty($milli),'unit_cost'=>$unitCost===null?null:dec($unitCost),'reason'=>mb_substr($reason,0,300),'encounter_id'=>$encounter,'reverses_id'=>$reverses,'actor_id'=>$c['id']]);
    $sets='quantity=?'; $args=[decQty($new)];
    if ($kind==='in' && $unitCost!==null) { $sets.=',unit_cost=?'; $args[]=dec($unitCost); }
    query("UPDATE ae_inventory_items SET $sets WHERE tenant_id=? AND id=?",array_merge($args,[$c['tenant_id'],$item]));
    return $id;
}

// ---------- PDF (Dompdf local, sem recursos remotos) ----------
function pdfBytes(string $body,bool $landscape=false): string {
    require_once dirname(__DIR__).'/vendor/pdf-package/dompdf/autoload.inc.php';
    $temp=\VC\config()['storage'].'/pdf-cache'; if (!is_dir($temp)) mkdir($temp,0700,true);
    $o=new \Dompdf\Options(); $o->set('isRemoteEnabled',false); $o->set('isPhpEnabled',false); $o->set('isJavascriptEnabled',false); $o->set('defaultFont','DejaVu Sans');
    $o->set('tempDir',$temp); $o->set('fontCache',$temp); $o->set('chroot',realpath(dirname(__DIR__).'/vendor/pdf-package'));
    $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><style>@page{margin:36px}body{font-family:DejaVu Sans;font-size:10px;color:#1C2B33;line-height:1.55}h1{color:#173B63;font-size:18px;margin:4px 0 10px}h2{color:#173B63;font-size:12px;margin:14px 0 6px}.brand{font-size:10px;letter-spacing:3px;color:#173B63;border-bottom:2px solid #28A67A;padding-bottom:6px}.muted{color:#5B6B77}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border-bottom:1px solid #DFEAE7;text-align:left;padding:6px;word-wrap:break-word;vertical-align:top}th{background:#E6F6F0}tr{page-break-inside:avoid}.box{border:1px solid #DFEAE7;padding:10px;margin-top:12px}.right{text-align:right}</style></head><body><p class="brand">VORTEXIS AESTHETICS</p>'.$body.'</body></html>';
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
