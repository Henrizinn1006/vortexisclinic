<?php
declare(strict_types=1);
// Financeiro administrativo: contas a receber (com competência, vencimento e baixa separados), pagamentos com alocação,
// parciais, várias formas e parcelas; estorno sempre como lançamento compensatório (nada é apagado), despesas,
// recorrências idempotentes, centros de custo, categorias, caixa por unidade, conciliação e pacotes.
// Valores em DECIMAL BRL no banco e em centavos inteiros no código. Não emite nota fiscal.
namespace VC\MG;

require_once __DIR__.'/Core.php';
require_once __DIR__.'/Payouts.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const METHODS=['pix'=>'Pix','dinheiro'=>'Dinheiro','debito'=>'Cartão de débito','credito'=>'Cartão de crédito','boleto'=>'Boleto','transferencia'=>'Transferência','convenio'=>'Convênio','gateway'=>'Gateway'];

function categoryId(int $tenant,string $kind,string $name): ?int { $v=scalar('SELECT id FROM mg_categories WHERE tenant_id=? AND kind=? AND name=?',[$tenant,$kind,$name]); return $v?(int)$v:null; }
function addDays(string $date,int $days): string { return (new \DateTimeImmutable($date))->modify("+$days days")->format('Y-m-d'); }
/** Recebido líquido de um lançamento (pagamentos menos estornos). */
function entryReceived(int $tenant,int $entry): int { return dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM mg_payment_allocations WHERE tenant_id=? AND entry_id=?',[$tenant,$entry])); }
/** Recalcula situação e data de baixa a partir das alocações (fonte única da verdade). */
function refreshEntry(array $c,int $entry): array {
    $t=$c['tenant_id']; $e=row('SELECT * FROM mg_billing_entries WHERE tenant_id=? AND id=?',[$t,$entry]); if ($e['status']==='canceled') return $e;
    $rec=entryReceived($t,$entry); $amount=dbCents($e['amount']);
    $status=$rec<=0?'open':($rec>=$amount?'paid':'partial');
    $settled=$status==='paid'?scalar('SELECT MAX(p.paid_on) FROM mg_payment_allocations a JOIN mg_payments p ON p.tenant_id=a.tenant_id AND p.id=a.payment_id WHERE a.tenant_id=? AND a.entry_id=? AND a.amount>0',[$t,$entry]):null;
    query('UPDATE mg_billing_entries SET status=?,settled_on=? WHERE tenant_id=? AND id=?',[$status,$settled,$t,$entry]);
    return array_merge($e,['status'=>$status,'settled_on'=>$settled,'received_cents'=>$rec]);
}
/** Lançamento a receber de um atendimento realizado (idempotente pela chave única atendimento+parcela). */
function createEntryForAppointment(array $c,array $a): ?int {
    $t=$c['tenant_id']; if (scalar('SELECT id FROM mg_billing_entries WHERE tenant_id=? AND appointment_id=? LIMIT 1',[$t,$a['id']])) return null;
    $day=utcToLocal($c,$a['start_at'])->format('Y-m-d'); $cents=dbCents($a['price']);
    $id=insert('mg_billing_entries',['tenant_id'=>$t,'unit_id'=>$a['unit_id'],'patient_id'=>$a['patient_id'],'appointment_id'=>$a['id'],'service_id'=>$a['service_id'],'professional_id'=>$a['professional_id'],'insurer_id'=>$a['insurer_id'],
        'category_id'=>categoryId($t,'income','Atendimentos'),'description'=>'Atendimento '.brDate($day),'gross'=>dec($cents),'amount'=>dec($cents),'competence_date'=>$day,'due_date'=>addDays($day,(int)tenantSettings($t)['default_due_days']),'created_by'=>$c['id']]);
    trail($c,'finance.entry_from_appointment','mg_billing_entry',$id,['appointment_id'=>(int)$a['id']]);
    return $id;
}
function entryFilter(array $c,array $q): array {
    [$uw,$ua]=unitScope($c,'e.unit_id'); $w="e.tenant_id=? AND $uw"; $a=array_merge([$c['tenant_id']],$ua);
    $field=choice($q['date_field']??'due_date',['due_date','competence_date','settled_on']);
    if (($q['from']??'')!=='') { $w.=" AND e.$field>=?"; $a[]=dateValue($q['from']); } if (($q['to']??'')!=='') { $w.=" AND e.$field<=?"; $a[]=dateValue($q['to']); }
    foreach (['unit_id','patient_id','professional_id','insurer_id','category_id','cost_center_id'] as $k) if (($q[$k]??'')!=='') { $w.=" AND e.$k=?"; $a[]=integer($q[$k]); }
    if (($q['status']??'')==='overdue') { $w.=" AND e.status IN ('open','partial') AND e.due_date<?"; $a[]=today($c); }
    elseif (($q['status']??'')!=='') { $w.=' AND e.status=?'; $a[]=choice($q['status'],['open','partial','paid','canceled']); }
    return [$w,$a];
}
function entryRows(array $c,string $w,array $a,int $limit=500,int $offset=0): array {
    return rows("SELECT e.*,u.name unit_name,p.name patient_name,us.name professional_name,i.name insurer_name,cat.name category_name,cc.name cost_center_name,
        (SELECT COALESCE(SUM(x.amount),0) FROM mg_payment_allocations x WHERE x.tenant_id=e.tenant_id AND x.entry_id=e.id) received
        FROM mg_billing_entries e JOIN mg_units u ON u.tenant_id=e.tenant_id AND u.id=e.unit_id LEFT JOIN mg_patients p ON p.tenant_id=e.tenant_id AND p.id=e.patient_id LEFT JOIN users us ON us.id=e.professional_id
        LEFT JOIN mg_insurers i ON i.tenant_id=e.tenant_id AND i.id=e.insurer_id LEFT JOIN mg_categories cat ON cat.tenant_id=e.tenant_id AND cat.id=e.category_id LEFT JOIN mg_cost_centers cc ON cc.tenant_id=e.tenant_id AND cc.id=e.cost_center_id
        WHERE $w ORDER BY e.due_date,e.id LIMIT $limit OFFSET $offset",$a);
}
/** Divide em parcelas sem perder centavos (a diferença vai na primeira). */
function splitCents(int $total,int $n): array { $base=intdiv($total,$n); $out=array_fill(0,$n,$base); $out[0]+=$total-$base*$n; return $out; }
function createEntries(array $c,array $base,int $grossCents,int $discount,int $surcharge,int $installments,string $firstDue): array {
    $net=$grossCents-$discount+$surcharge; if ($net<0) fail(422,'O desconto não pode ser maior que o valor.');
    $g=splitCents($grossCents,$installments); $ds=splitCents($discount,$installments); $ss=splitCents($surcharge,$installments); $group=$installments>1?uid():null; $ids=[];
    for ($i=0;$i<$installments;$i++) $ids[]=insert('mg_billing_entries',$base+['tenant_id'=>$c['tenant_id'],'gross'=>dec($g[$i]),'discount'=>dec($ds[$i]),'surcharge'=>dec($ss[$i]),'amount'=>dec($g[$i]-$ds[$i]+$ss[$i]),
        'due_date'=>(new \DateTimeImmutable($firstDue))->modify("+$i months")->format('Y-m-d'),'installment_no'=>$i+1,'installments'=>$installments,'group_key'=>$group,'created_by'=>$c['id']]);
    return $ids;
}
/**
 * Registra pagamento com alocação em um ou mais lançamentos. Idempotente pela chave enviada pelo cliente:
 * mesma chave + mesmo conteúdo devolve o pagamento original; mesma chave + conteúdo diferente é recusada.
 */
function registerPayment(array $c,array $d,string $source='manual'): array {
    $t=$c['tenant_id']; $key=text($d,'idempotency_key',8,80); $method=choice($d['method']??'',array_keys(METHODS)); $paidOn=dateValue($d['paid_on']??today($c));
    if ($paidOn>today($c) && $source==='manual') fail(422,'A data de pagamento não pode estar no futuro.');
    $alloc=[]; foreach ((array)($d['allocations']??[]) as $x) { $e=integer($x['entry_id']??0); $alloc[$e]=($alloc[$e]??0)+cents($x['amount']??0,'valor alocado',1); }
    if (!$alloc) fail(422,'Informe ao menos um lançamento e o valor pago.'); ksort($alloc);
    $fee=cents($d['fee']??0,'taxa'); $ref=text($d,'reference',0,120);
    $hash=hash('sha256',json(['m'=>$method,'d'=>$paidOn,'a'=>$alloc,'f'=>$fee,'r'=>$ref]));
    $old=row('SELECT * FROM mg_payments WHERE tenant_id=? AND idempotency_key=?',[$t,$key]);
    if ($old) { if (!hash_equals($old['request_hash'],$hash)) fail(409,'Esta chave de idempotência já foi usada com outros dados.','idempotency_conflict'); return ['id'=>(int)$old['id'],'replayed'=>true]; }
    $unit=null; $entries=[];
    foreach ($alloc as $eid=>$amt) {
        $e=lockOwned($c,'mg_billing_entries',$eid,'Lançamento'); if (!unitAllowed($c,(int)$e['unit_id'])) fail(404,'Lançamento não encontrado.','not_found');
        if ($e['status']==='canceled') fail(422,'Lançamento cancelado não recebe pagamento.');
        if ($unit!==null && $unit!==(int)$e['unit_id']) fail(422,'Um pagamento só pode quitar lançamentos da mesma unidade (caixa por unidade).'); $unit=(int)$e['unit_id'];
        $left=dbCents($e['amount'])-entryReceived($t,$eid); if ($amt>$left) fail(422,'Valor maior que o saldo em aberto do lançamento ('.moneyLabel(max(0,$left)).').','overpayment');
        $entries[]=$e;
    }
    $total=array_sum($alloc); if ($fee>$total) fail(422,'A taxa não pode ser maior que o valor.');
    $id=insert('mg_payments',['tenant_id'=>$t,'unit_id'=>$unit,'amount'=>dec($total),'fee'=>dec($fee),'method'=>$method,'paid_on'=>$paidOn,'reference'=>$ref,'idempotency_key'=>$key,'request_hash'=>$hash,'source'=>$source,'created_by'=>$c['id']]);
    foreach ($alloc as $eid=>$amt) insert('mg_payment_allocations',['tenant_id'=>$t,'payment_id'=>$id,'entry_id'=>$eid,'amount'=>dec($amt)]);
    foreach ($entries as $e) { $r=refreshEntry($c,(int)$e['id']); accrueForPayment($c,$r,$id,$alloc[(int)$e['id']],$fee*$alloc[(int)$e['id']]/max(1,$total),$paidOn); }
    trail($c,'finance.payment_registered','mg_payment',$id,['amount'=>$total,'method'=>$method,'entries'=>array_keys($alloc),'source'=>$source]);
    return ['id'=>$id,'replayed'=>false];
}
/** Estorno integral como pagamento compensatório negativo (uma vez por pagamento; histórico preservado). */
function refundPayment(array $c,int $paymentId,string $reason,string $source='manual',?string $key=null): array {
    $t=$c['tenant_id']; $p=lockOwned($c,'mg_payments',$paymentId,'Pagamento'); if (!unitAllowed($c,(int)$p['unit_id'])) fail(404,'Pagamento não encontrado.','not_found');
    if ($p['reversal_of_id']) fail(422,'Não é possível estornar um estorno.');
    if ($x=scalar('SELECT id FROM mg_payments WHERE tenant_id=? AND reversal_of_id=?',[$t,$p['id']])) return ['id'=>(int)$x,'replayed'=>true];
    $id=insert('mg_payments',['tenant_id'=>$t,'unit_id'=>$p['unit_id'],'amount'=>dec(-dbCents($p['amount'])),'fee'=>'0.00','method'=>$p['method'],'paid_on'=>today($c),'reference'=>$p['reference'],
        'idempotency_key'=>$key??('refund:'.$p['id']),'request_hash'=>hash('sha256','refund:'.$p['id']),'reversal_of_id'=>$p['id'],'reversal_reason'=>$reason,'source'=>$source,'created_by'=>$c['id']]);
    foreach (rows('SELECT entry_id,amount FROM mg_payment_allocations WHERE tenant_id=? AND payment_id=?',[$t,$p['id']]) as $a) {
        insert('mg_payment_allocations',['tenant_id'=>$t,'payment_id'=>$id,'entry_id'=>$a['entry_id'],'amount'=>dec(-dbCents($a['amount']))]);
        lockOwned($c,'mg_billing_entries',(int)$a['entry_id']); refreshEntry($c,(int)$a['entry_id']);
    }
    reversePayoutsForPayment($c,(int)$p['id'],$id);
    trail($c,'finance.payment_refunded','mg_payment',(int)$p['id'],['refund_id'=>$id,'amount'=>dbCents($p['amount']),'reason'=>$reason]);
    return ['id'=>$id,'replayed'=>false];
}
function generateRecurring(array $c,string $until): int {
    $t=$c['tenant_id']; $n=0;
    foreach (rows('SELECT * FROM mg_recurring_expenses WHERE tenant_id=? AND active=1 AND starts_on<=?',[$t,$until]) as $r) {
        $m=new \DateTimeImmutable(substr($r['starts_on'],0,7).'-01');
        for ($i=0;$i<36;$i++,$m=$m->modify('+1 month')) {
            $due=$m->format('Y-m-').str_pad((string)$r['day_of_month'],2,'0',STR_PAD_LEFT); if ($due>$until) break; if ($due<$r['starts_on'] || ($r['ends_on'] && $due>$r['ends_on'])) continue;
            // Chave única recorrência+competência: rodar de novo (inclusive pelo cron) não duplica.
            $ok=query('INSERT IGNORE INTO mg_expenses(tenant_id,unit_id,description,amount,category_id,cost_center_id,supplier_id,recurring_id,competence_date,due_date,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$t,$r['unit_id'],$r['description'],$r['amount'],$r['category_id'],$r['cost_center_id'],$r['supplier_id'],$r['id'],$m->format('Y-m-01'),$due,$r['created_by']])->rowCount(); $n+=$ok;
        }
        query('UPDATE mg_recurring_expenses SET last_generated=? WHERE tenant_id=? AND id=?',[$until,$t,$r['id']]);
    }
    return $n;
}
function cashSummary(array $c,string $from,string $to,?int $unit): array {
    $t=$c['tenant_id']; [$uw,$ua]=unitScope($c,'unit_id'); $u=$unit?' AND unit_id=?':''; $ux=$unit?[$unit]:[];
    $in=rows("SELECT paid_on day,SUM(CASE WHEN amount>0 THEN amount ELSE 0 END) received,SUM(CASE WHEN amount<0 THEN -amount ELSE 0 END) refunded,SUM(fee) fees FROM mg_payments WHERE tenant_id=? AND paid_on BETWEEN ? AND ? AND $uw$u GROUP BY paid_on",array_merge([$t,$from,$to],$ua,$ux));
    $out=rows("SELECT paid_on day,SUM(amount) paid FROM mg_expenses WHERE tenant_id=? AND status='paid' AND paid_on BETWEEN ? AND ? AND $uw$u GROUP BY paid_on",array_merge([$t,$from,$to],$ua,$ux));
    $days=[]; foreach ($in as $r) $days[$r['day']]=['day'=>$r['day'],'received'=>dbCents($r['received']),'refunded'=>dbCents($r['refunded']),'fees'=>dbCents($r['fees']),'paid'=>0];
    foreach ($out as $r) { $days[$r['day']]??=['day'=>$r['day'],'received'=>0,'refunded'=>0,'fees'=>0,'paid'=>0]; $days[$r['day']]['paid']=dbCents($r['paid']); }
    ksort($days); $tot=['received'=>0,'refunded'=>0,'fees'=>0,'paid'=>0]; $bal=0;
    foreach ($days as &$d) { foreach ($tot as $k=>$_) $tot[$k]+=$d[$k]; $bal+=$d['received']-$d['refunded']-$d['fees']-$d['paid']; $d['balance']=$bal; } unset($d);
    return ['from'=>$from,'to'=>$to,'unit_id'=>$unit,'days'=>array_values($days),'totals'=>$tot+['net'=>$tot['received']-$tot['refunded']-$tot['fees']-$tot['paid']],
        'definition'=>'Regime de caixa: recebido (data do pagamento) − estornos (data do estorno) − taxas − despesas pagas (data do pagamento). Lançamentos em aberto não entram.'];
}

function financeRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id']; $get=$method==='GET';
    $need=function(string $p) use($c) { if (!can($c,$p)) fail(403,'Você não tem permissão para esta operação.','forbidden'); };
    if (str_starts_with($route,'finance/')) $need('finance.read');
    // ---------- Lançamentos a receber ----------
    if ($route==='finance/entries' && $get) {
        [$w,$a]=entryFilter($c,$_GET); [$p,$per,$off]=page($_GET,50);
        $sum=row("SELECT COUNT(*) n,COALESCE(SUM(e.amount),0) amount,COALESCE(SUM((SELECT COALESCE(SUM(x.amount),0) FROM mg_payment_allocations x WHERE x.tenant_id=e.tenant_id AND x.entry_id=e.id)),0) received FROM mg_billing_entries e WHERE $w AND e.status<>'canceled'",$a);
        return ['items'=>entryRows($c,$w,$a,$per,$off),'page'=>$p,'per_page'=>$per,'total'=>(int)scalar("SELECT COUNT(*) FROM mg_billing_entries e WHERE $w",$a),'summary'=>$sum,'methods'=>METHODS];
    }
    if ($route==='finance/entries' && $method==='POST') {
        $need('finance.write'); $d=body(); $unit=assertUnit($c,$d['unit_id']??0);
        $patient=idOrNull($d['patient_id']??null); if ($patient) owned($c,'mg_patients',$patient,'Paciente');
        foreach (['category_id'=>'mg_categories','cost_center_id'=>'mg_cost_centers','insurer_id'=>'mg_insurers','service_id'=>'mg_services'] as $k=>$tb) if (idOrNull($d[$k]??null)) owned($c,$tb,$d[$k]);
        if (idOrNull($d['category_id']??null) && owned($c,'mg_categories',$d['category_id'])['kind']!=='income') fail(422,'Use uma categoria de receita.');
        $comp=dateValue($d['competence_date']??today($c)); $due=dateValue($d['due_date']??$comp); $n=integer($d['installments']??1,1,24);
        $gross=cents($d['gross']??0,'valor',1); $disc=cents($d['discount']??0,'desconto'); $sur=cents($d['surcharge']??0,'acréscimo');
        $base=['unit_id'=>$unit,'patient_id'=>$patient,'service_id'=>idOrNull($d['service_id']??null),'professional_id'=>($p=idOrNull($d['professional_id']??null))?assertProfessional($c,$p):null,'insurer_id'=>idOrNull($d['insurer_id']??null),
            'category_id'=>idOrNull($d['category_id']??null),'cost_center_id'=>idOrNull($d['cost_center_id']??null),'description'=>text($d,'description',2,200),'competence_date'=>$comp];
        return write($c,function() use($c,$base,$gross,$disc,$sur,$n,$due) { $ids=createEntries($c,$base,$gross,$disc,$sur,$n,$due); trail($c,'finance.entry_created','mg_billing_entry',$ids[0],['installments'=>$n,'gross'=>$gross]); return ['ids'=>$ids]; });
    }
    if (preg_match('#^finance/entries/(\d+)$#',$route,$m) && $get) {
        $e=entryRows($c,'e.tenant_id=? AND e.id=?',[$t,(int)$m[1]])[0]??fail(404,'Lançamento não encontrado.','not_found'); if (!unitAllowed($c,(int)$e['unit_id'])) fail(404,'Lançamento não encontrado.','not_found');
        $e['payments']=rows('SELECT p.id,p.method,p.paid_on,p.reference,p.reversal_of_id,p.reversal_reason,p.source,p.reconciled_at,a.amount FROM mg_payment_allocations a JOIN mg_payments p ON p.tenant_id=a.tenant_id AND p.id=a.payment_id WHERE a.tenant_id=? AND a.entry_id=? ORDER BY p.id',[$t,$e['id']]);
        $e['installment_group']=$e['group_key']?rows('SELECT id,installment_no,amount,due_date,status FROM mg_billing_entries WHERE tenant_id=? AND group_key=? ORDER BY installment_no',[$t,$e['group_key']]):[];
        return $e;
    }
    // Desconto/acréscimo só antes de qualquer recebimento; depois, ajuste vira novo lançamento ou estorno.
    if (preg_match('#^finance/entries/(\d+)/adjust$#',$route,$m) && $method==='POST') {
        $need('finance.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $e=lockOwned($c,'mg_billing_entries',(int)$m[1],'Lançamento'); if (!unitAllowed($c,(int)$e['unit_id'])) fail(404,'Lançamento não encontrado.','not_found');
            if ($e['status']!=='open' || entryReceived($t,(int)$e['id'])!==0) fail(422,'Só é possível ajustar lançamentos sem recebimento.');
            $disc=cents($d['discount']??0,'desconto'); $sur=cents($d['surcharge']??0,'acréscimo'); $net=dbCents($e['gross'])-$disc+$sur; if ($net<0) fail(422,'O desconto não pode ser maior que o valor.');
            $due=dateValue($d['due_date']??$e['due_date']); $reason=text($d,'reason',3,300);
            query('UPDATE mg_billing_entries SET discount=?,surcharge=?,amount=?,due_date=? WHERE tenant_id=? AND id=?',[dec($disc),dec($sur),dec($net),$due,$t,$e['id']]);
            trail($c,'finance.entry_adjusted','mg_billing_entry',(int)$e['id'],['before'=>dbCents($e['amount']),'after'=>$net,'reason'=>$reason]); return ['amount'=>dec($net)]; });
    }
    if (preg_match('#^finance/entries/(\d+)/cancel$#',$route,$m) && $method==='POST') {
        $need('finance.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $e=lockOwned($c,'mg_billing_entries',(int)$m[1],'Lançamento'); if (!unitAllowed($c,(int)$e['unit_id'])) fail(404,'Lançamento não encontrado.','not_found');
            if ($e['status']==='canceled') return ['canceled'=>true]; if (entryReceived($t,(int)$e['id'])!==0) fail(422,'Estorne os pagamentos antes de cancelar o lançamento.','has_payments');
            $reason=text($d,'reason',3,300); query("UPDATE mg_billing_entries SET status='canceled',canceled_at=?,cancel_reason=? WHERE tenant_id=? AND id=?",[now(),$reason,$t,$e['id']]);
            reversePayoutsForEntry($c,(int)$e['id']); trail($c,'finance.entry_canceled','mg_billing_entry',(int)$e['id'],['reason'=>$reason]); return ['canceled'=>true]; });
    }
    // ---------- Pagamentos ----------
    if ($route==='finance/payments' && $get) {
        [$uw,$ua]=unitScope($c,'p.unit_id'); $w="p.tenant_id=? AND $uw"; $a=array_merge([$t],$ua);
        if (($_GET['from']??'')!=='') { $w.=' AND p.paid_on>=?'; $a[]=dateValue($_GET['from']); } if (($_GET['to']??'')!=='') { $w.=' AND p.paid_on<=?'; $a[]=dateValue($_GET['to']); }
        if (($_GET['unit_id']??'')!=='') { $w.=' AND p.unit_id=?'; $a[]=integer($_GET['unit_id']); } if (($_GET['reconciled']??'')!=='') $w.=$_GET['reconciled']==='1'?' AND p.reconciled_at IS NOT NULL':' AND p.reconciled_at IS NULL';
        return ['items'=>rows("SELECT p.id,p.unit_id,u.name unit_name,p.amount,p.fee,p.method,p.paid_on,p.reference,p.reversal_of_id,p.reversal_reason,p.source,p.reconciled_at,(SELECT r.id FROM mg_payments r WHERE r.tenant_id=p.tenant_id AND r.reversal_of_id=p.id) refunded_by,
            (SELECT GROUP_CONCAT(x.entry_id) FROM mg_payment_allocations x WHERE x.tenant_id=p.tenant_id AND x.payment_id=p.id) entry_ids FROM mg_payments p JOIN mg_units u ON u.tenant_id=p.tenant_id AND u.id=p.unit_id WHERE $w ORDER BY p.paid_on DESC,p.id DESC LIMIT 500",$a),'methods'=>METHODS];
    }
    if ($route==='finance/payments' && $method==='POST') { $need('finance.write'); $d=body(); return write($c,fn()=>registerPayment($c,$d)); }
    if (preg_match('#^finance/payments/(\d+)/refund$#',$route,$m) && $method==='POST') { $need('finance.write'); recentAuth($c); $d=body(); $reason=text($d,'reason',3,300); return write($c,fn()=>refundPayment($c,(int)$m[1],$reason)); }
    if (preg_match('#^finance/(payments|expenses)/(\d+)/reconcile$#',$route,$m) && $method==='POST') {
        $need('finance.write');
        return write($c,function() use($c,$t,$m) { $tb='mg_'.$m[1]; $x=lockOwned($c,$tb,(int)$m[2],'Registro'); if (!unitAllowed($c,(int)$x['unit_id'])) fail(404,'Registro não encontrado.','not_found');
            if ($tb==='mg_expenses' && $x['status']!=='paid') fail(422,'Só despesas pagas podem ser conciliadas.');
            $on=$x['reconciled_at']?null:now(); query("UPDATE $tb SET reconciled_at=? WHERE tenant_id=? AND id=?",[$on,$t,$x['id']]); trail($c,'finance.'.($on?'reconciled':'unreconciled'),$tb,(int)$x['id']); return ['reconciled'=>(bool)$on]; });
    }
    // ---------- Despesas ----------
    if ($route==='finance/expenses' && $get) {
        [$uw,$ua]=unitScope($c,'x.unit_id'); $w="x.tenant_id=? AND $uw"; $a=array_merge([$t],$ua); $f=choice($_GET['date_field']??'due_date',['due_date','competence_date','paid_on']);
        if (($_GET['from']??'')!=='') { $w.=" AND x.$f>=?"; $a[]=dateValue($_GET['from']); } if (($_GET['to']??'')!=='') { $w.=" AND x.$f<=?"; $a[]=dateValue($_GET['to']); }
        foreach (['unit_id','category_id','cost_center_id'] as $k) if (($_GET[$k]??'')!=='') { $w.=" AND x.$k=?"; $a[]=integer($_GET[$k]); }
        if (($_GET['status']??'')!=='') { $w.=' AND x.status=?'; $a[]=choice($_GET['status'],['open','paid','canceled']); }
        return ['items'=>rows("SELECT x.*,u.name unit_name,cat.name category_name,cc.name cost_center_name,s.name supplier_name FROM mg_expenses x JOIN mg_units u ON u.tenant_id=x.tenant_id AND u.id=x.unit_id LEFT JOIN mg_categories cat ON cat.tenant_id=x.tenant_id AND cat.id=x.category_id LEFT JOIN mg_cost_centers cc ON cc.tenant_id=x.tenant_id AND cc.id=x.cost_center_id LEFT JOIN mg_suppliers s ON s.tenant_id=x.tenant_id AND s.id=x.supplier_id WHERE $w ORDER BY x.due_date,x.id LIMIT 500",$a)];
    }
    if ($route==='finance/expenses' && $method==='POST') {
        $need('finance.write'); $d=body(); $unit=assertUnit($c,$d['unit_id']??0); $cat=idOrNull($d['category_id']??null); if ($cat && owned($c,'mg_categories',$cat,'Categoria')['kind']!=='expense') fail(422,'Use uma categoria de despesa.');
        foreach (['cost_center_id'=>'mg_cost_centers','supplier_id'=>'mg_suppliers'] as $k=>$tb) if (idOrNull($d[$k]??null)) owned($c,$tb,$d[$k]);
        $paid=flag($d,'paid'); $comp=dateValue($d['competence_date']??today($c));
        $row=['tenant_id'=>$t,'unit_id'=>$unit,'description'=>text($d,'description',2,200),'amount'=>dec(cents($d['amount']??0,'valor',1)),'category_id'=>$cat,'cost_center_id'=>idOrNull($d['cost_center_id']??null),'supplier_id'=>idOrNull($d['supplier_id']??null),
            'competence_date'=>$comp,'due_date'=>dateValue($d['due_date']??$comp),'paid_on'=>$paid?dateValue($d['paid_on']??today($c)):null,'method'=>$paid?choice($d['method']??'pix',array_keys(METHODS)):null,'status'=>$paid?'paid':'open','created_by'=>$c['id']];
        return write($c,function() use($c,$row) { $id=insert('mg_expenses',$row); trail($c,'finance.expense_created','mg_expense',$id,['amount'=>$row['amount']]); return ['id'=>$id]; });
    }
    if (preg_match('#^finance/expenses/(\d+)/(pay|cancel)$#',$route,$m) && $method==='POST') {
        $need('finance.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $x=lockOwned($c,'mg_expenses',(int)$m[1],'Despesa'); if (!unitAllowed($c,(int)$x['unit_id'])) fail(404,'Despesa não encontrada.','not_found');
            if ($x['status']!=='open') fail(422,'Despesa já paga ou cancelada. Para desfazer um pagamento, lance um ajuste compensatório.');
            if ($m[2]==='pay') query("UPDATE mg_expenses SET status='paid',paid_on=?,method=? WHERE tenant_id=? AND id=?",[dateValue($d['paid_on']??today($c)),choice($d['method']??'pix',array_keys(METHODS)),$t,$x['id']]);
            else query("UPDATE mg_expenses SET status='canceled',cancel_reason=? WHERE tenant_id=? AND id=?",[text($d,'reason',3,300),$t,$x['id']]);
            trail($c,'finance.expense_'.$m[2],'mg_expense',(int)$x['id']); return ['status'=>$m[2]==='pay'?'paid':'canceled']; });
    }
    if ($route==='finance/recurring' && $get) return ['items'=>rows('SELECT r.*,u.name unit_name,cat.name category_name FROM mg_recurring_expenses r JOIN mg_units u ON u.tenant_id=r.tenant_id AND u.id=r.unit_id LEFT JOIN mg_categories cat ON cat.tenant_id=r.tenant_id AND cat.id=r.category_id WHERE r.tenant_id=? ORDER BY r.active DESC,r.description',[$t])];
    if ($route==='finance/recurring' && $method==='POST') {
        $need('finance.write'); $d=body(); $unit=assertUnit($c,$d['unit_id']??0); foreach (['category_id'=>'mg_categories','cost_center_id'=>'mg_cost_centers','supplier_id'=>'mg_suppliers'] as $k=>$tb) if (idOrNull($d[$k]??null)) owned($c,$tb,$d[$k]);
        $row=['tenant_id'=>$t,'unit_id'=>$unit,'description'=>text($d,'description',2,200),'amount'=>dec(cents($d['amount']??0,'valor',1)),'day_of_month'=>integer($d['day_of_month']??5,1,28),'category_id'=>idOrNull($d['category_id']??null),
            'cost_center_id'=>idOrNull($d['cost_center_id']??null),'supplier_id'=>idOrNull($d['supplier_id']??null),'starts_on'=>dateValue($d['starts_on']??today($c)),'ends_on'=>($d['ends_on']??'')!==''?dateValue($d['ends_on']):null,'created_by'=>$c['id']];
        return write($c,function() use($c,$row) { $id=insert('mg_recurring_expenses',$row); trail($c,'finance.recurring_created','mg_recurring_expense',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^finance/recurring/(\d+)/stop$#',$route,$m) && $method==='POST') { $need('finance.write'); return write($c,function() use($c,$t,$m) { $r=lockOwned($c,'mg_recurring_expenses',(int)$m[1],'Recorrência'); query('UPDATE mg_recurring_expenses SET active=0,ends_on=COALESCE(ends_on,?) WHERE tenant_id=? AND id=?',[today($c),$t,$r['id']]); trail($c,'finance.recurring_stopped','mg_recurring_expense',(int)$r['id']); return ['stopped'=>true]; }); }
    if ($route==='finance/recurring/generate' && $method==='POST') { $need('finance.write'); $d=body(); $until=dateValue($d['until']??(new \DateTimeImmutable(today($c)))->modify('last day of next month')->format('Y-m-d')); return write($c,function() use($c,$until) { $n=generateRecurring($c,$until); trail($c,'finance.recurring_generated','tenant',$c['tenant_id'],['created'=>$n,'until'=>$until]); return ['created'=>$n]; }); }
    // ---------- Caixa por unidade ----------
    if ($route==='finance/cash' && $get) { [$from,$to]=period($c,$_GET,400); $unit=($_GET['unit_id']??'')!==''?assertUnit($c,$_GET['unit_id']):null; return cashSummary($c,$from,$to,$unit); }
    // ---------- Cadastros auxiliares ----------
    if (preg_match('#^finance/(categories|cost-centers|suppliers)$#',$route,$m)) {
        $tb=['categories'=>'mg_categories','cost-centers'=>'mg_cost_centers','suppliers'=>'mg_suppliers'][$m[1]];
        if ($get) return ['items'=>rows("SELECT * FROM $tb WHERE tenant_id=? ORDER BY name",[$t])];
        $need('finance.write'); $d=body(); $id=idOrNull($d['id']??null);
        $row=match($m[1]) { 'categories'=>['kind'=>choice($d['kind']??'',['income','expense']),'name'=>text($d,'name',2,100),'active'=>flag($d,'active')||!array_key_exists('active',$d)?1:0],
            'cost-centers'=>['name'=>text($d,'name',2,100),'unit_id'=>($u=idOrNull($d['unit_id']??null))?assertUnit($c,$u):null,'active'=>flag($d,'active')||!array_key_exists('active',$d)?1:0],
            'suppliers'=>['name'=>text($d,'name',2,160),'document'=>preg_replace('/\D/','',(string)($d['document']??'')),'contact'=>text($d,'contact',0,200)] };
        return write($c,function() use($c,$t,$tb,$id,$row,$m) {
            if (scalar("SELECT 1 FROM $tb WHERE tenant_id=? AND name=?".($m[1]==='categories'?' AND kind=?':'').($id?' AND id<>?':''),array_values(array_filter([$t,$row['name'],$m[1]==='categories'?$row['kind']:null,$id],fn($v)=>$v!==null)))) fail(409,'Já existe um cadastro com este nome.');
            if ($id) { lockOwned($c,$tb,$id); $set=implode(',',array_map(fn($k)=>"$k=?",array_keys($row))); query("UPDATE $tb SET $set WHERE tenant_id=? AND id=?",array_merge(array_values($row),[$t,$id])); }
            else $id=insert($tb,['tenant_id'=>$t]+$row);
            trail($c,'finance.'.$m[1].'_saved',$tb,$id); return ['id'=>$id]; });
    }
    // ---------- Pacotes ----------
    if ($route==='finance/package-plans' && $get) return ['items'=>rows('SELECT pp.*,s.name service_name FROM mg_package_plans pp JOIN mg_services s ON s.tenant_id=pp.tenant_id AND s.id=pp.service_id WHERE pp.tenant_id=? ORDER BY pp.active DESC,pp.name',[$t])];
    if ($route==='finance/package-plans' && $method==='POST') {
        $need('prices.manage'); $d=body(); $svc=(int)owned($c,'mg_services',$d['service_id']??0,'Serviço')['id'];
        $row=['service_id'=>$svc,'name'=>text($d,'name',2,120),'sessions'=>integer($d['sessions']??0,1,200),'price'=>dec(cents($d['price']??0,'preço')),'validity_days'=>integer($d['validity_days']??90,1,1095),'active'=>array_key_exists('active',$d)?(flag($d,'active')?1:0):1];
        return write($c,function() use($c,$t,$d,$row) { if ($id=idOrNull($d['id']??null)) { lockOwned($c,'mg_package_plans',$id,'Plano'); if (scalar('SELECT 1 FROM mg_packages WHERE tenant_id=? AND plan_id=?',[$t,$id])) $row=['name'=>$row['name'],'active'=>$row['active']]; $set=implode(',',array_map(fn($k)=>"$k=?",array_keys($row))); query("UPDATE mg_package_plans SET $set WHERE tenant_id=? AND id=?",array_merge(array_values($row),[$t,$id])); }
            else $id=insert('mg_package_plans',['tenant_id'=>$t]+$row); trail($c,'finance.package_plan_saved','mg_package_plan',$id); return ['id'=>$id]; });
    }
    if ($route==='finance/packages' && $get) { $w='k.tenant_id=?'; $a=[$t]; if (($_GET['patient_id']??'')!=='') { $w.=' AND k.patient_id=?'; $a[]=integer($_GET['patient_id']); }
        return ['items'=>rows("SELECT k.*,p.name patient_name,pp.name plan_name,s.name service_name FROM mg_packages k JOIN mg_patients p ON p.tenant_id=k.tenant_id AND p.id=k.patient_id JOIN mg_package_plans pp ON pp.tenant_id=k.tenant_id AND pp.id=k.plan_id JOIN mg_services s ON s.tenant_id=k.tenant_id AND s.id=k.service_id WHERE $w ORDER BY k.id DESC LIMIT 300",$a)]; }
    if ($route==='finance/packages' && $method==='POST') {
        $need('finance.write'); $d=body(); $unit=assertUnit($c,$d['unit_id']??0); $p=owned($c,'mg_patients',$d['patient_id']??0,'Paciente'); $plan=owned($c,'mg_package_plans',$d['plan_id']??0,'Plano'); if (!$plan['active']) fail(422,'Plano inativo.');
        $n=integer($d['installments']??1,1,12); $disc=cents($d['discount']??0,'desconto');
        return write($c,function() use($c,$t,$unit,$p,$plan,$n,$disc) {
            $id=insert('mg_packages',['tenant_id'=>$t,'patient_id'=>$p['id'],'plan_id'=>$plan['id'],'service_id'=>$plan['service_id'],'sessions'=>$plan['sessions'],'price'=>$plan['price'],'expires_on'=>addDays(today($c),(int)$plan['validity_days']),'created_by'=>$c['id']]);
            $ids=createEntries($c,['unit_id'=>$unit,'patient_id'=>$p['id'],'package_id'=>$id,'service_id'=>$plan['service_id'],'category_id'=>categoryId($t,'income','Pacotes'),'description'=>'Pacote '.$plan['name'],'competence_date'=>today($c)],dbCents($plan['price']),$disc,0,$n,today($c));
            trail($c,'finance.package_sold','mg_package',$id,['entries'=>$ids]); return ['id'=>$id,'entry_ids'=>$ids]; });
    }
    if (preg_match('#^finance/packages/(\d+)/cancel$#',$route,$m) && $method==='POST') {
        $need('finance.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $k=lockOwned($c,'mg_packages',(int)$m[1],'Pacote'); if ($k['status']==='canceled') return ['canceled'=>true];
            $reason=text($d,'reason',3,300); query("UPDATE mg_packages SET status='canceled' WHERE tenant_id=? AND id=?",[$t,$k['id']]);
            // Parcelas futuras sem recebimento são canceladas; o que foi pago continua registrado (reembolso é decisão financeira, via estorno).
            $n=0; foreach (rows("SELECT id FROM mg_billing_entries WHERE tenant_id=? AND package_id=? AND status='open' FOR UPDATE",[$t,$k['id']]) as $e) if (entryReceived($t,(int)$e['id'])===0) { query("UPDATE mg_billing_entries SET status='canceled',canceled_at=?,cancel_reason=? WHERE tenant_id=? AND id=?",[now(),'Pacote cancelado: '.$reason,$t,$e['id']]); $n++; }
            trail($c,'finance.package_canceled','mg_package',(int)$k['id'],['reason'=>$reason,'entries_canceled'=>$n,'sessions_used'=>(int)$k['used']]); return ['canceled'=>true,'entries_canceled'=>$n]; });
    }
    fail(404,'Operação não encontrada.');
}
