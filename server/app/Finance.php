<?php
declare(strict_types=1);
namespace VC;
function invoiceRows(?int $patient=null): array {
    [$where,$args]=scope('i');
    if ($patient) { $where.=' AND i.patient_id=?'; $args[]=$patient; }
    $items=rows("SELECT i.*,p.name patient_name,COALESCE((SELECT SUM(ft.amount_cents) FROM financial_transactions ft JOIN payments pay ON pay.tenant_id=ft.tenant_id AND pay.id=ft.payment_id AND pay.reversed_at IS NULL WHERE ft.tenant_id=i.tenant_id AND ft.invoice_id=i.id),0) paid_cents FROM invoices i JOIN patients p ON p.tenant_id=i.tenant_id AND p.id=i.patient_id WHERE $where ORDER BY i.due_date,i.id LIMIT 5001",$args);
    if (count($items)>5000) fail(422,'Use o financeiro individual do paciente para reduzir os resultados.'); $today=localToday();
    foreach($items as &$item) { $item['net_cents']=(int)$item['amount_cents']-(int)$item['discount_cents']; $item['paid_cents']=(int)$item['paid_cents']; $item['balance_cents']=$item['voided_at']?0:max(0,$item['net_cents']-$item['paid_cents']); $item['financial_status']=$item['voided_at']?'void':($item['balance_cents']===0?'paid':($item['due_date']<$today?'overdue':($item['paid_cents']>0?'partial':'pending'))); }
    return $items;
}
function allocatePayment(int $paymentId,int $invoiceId,int $amount): void {
    $pay=owned('payments',$paymentId); $invoice=owned('invoices',$invoiceId); $tenant=context()['tenant_id'];
    if ($pay['reversed_at'] || $invoice['voided_at'] || $pay['patient_id']!==$invoice['patient_id']) fail(422,'Pagamento e cobrança devem pertencer ao mesmo paciente e estar ativos.');
    $allocated=(int)scalar('SELECT COALESCE(SUM(amount_cents),0) FROM financial_transactions WHERE tenant_id=? AND payment_id=?',[$tenant,$paymentId]);
    $paid=(int)scalar('SELECT COALESCE(SUM(ft.amount_cents),0) FROM financial_transactions ft JOIN payments p ON p.tenant_id=ft.tenant_id AND p.id=ft.payment_id WHERE ft.tenant_id=? AND ft.invoice_id=? AND p.reversed_at IS NULL',[$tenant,$invoiceId]);
    if ($amount>(int)$pay['amount_cents']-$allocated || $amount>(int)$invoice['amount_cents']-(int)$invoice['discount_cents']-$paid) fail(409,'O valor excede o saldo do pagamento ou da cobrança.','balance_conflict');
    insert('financial_transactions',['tenant_id'=>$tenant,'payment_id'=>$paymentId,'invoice_id'=>$invoiceId,'amount_cents'=>$amount]); audit('payment.allocated','payment',$paymentId,['invoice_id'=>$invoiceId,'amount_cents'=>$amount]);
}
function financeRoute(string $route,string $method): mixed {
    $c=permit('finance'); $tenant=$c['tenant_id'];
    if ($route==='finance' && $method==='GET') {
        $patient=empty($_GET['patient_id'])?null:integer($_GET['patient_id']); if ($patient) owned('patients',$patient);
        $invoices=invoiceRows($patient); [$where,$args]=scope('pay'); [$from,$to]=period($_GET);
        if ($patient) { $where.=' AND pay.patient_id=?'; $args[]=$patient; }
        $payments=rows("SELECT pay.*,p.name patient_name,COALESCE((SELECT SUM(ft.amount_cents) FROM financial_transactions ft WHERE ft.tenant_id=pay.tenant_id AND ft.payment_id=pay.id),0) allocated_cents FROM payments pay JOIN patients p ON p.tenant_id=pay.tenant_id AND p.id=pay.patient_id WHERE $where ORDER BY pay.paid_date DESC,pay.id DESC LIMIT 5001",$args);
        if (count($payments)>5000) fail(422,'Selecione um paciente para reduzir os recebimentos.');
        $credit=0; $received=0; foreach($payments as &$p) { $p['available_cents']=$p['reversed_at']?0:max(0,(int)$p['amount_cents']-(int)$p['allocated_cents']); $credit+=$p['available_cents']; if (!$p['reversed_at'] && $p['paid_date']>=$from && $p['paid_date']<=$to) $received+=(int)$p['amount_cents']; }
        [$pw,$pa]=scope('pk'); if($patient){$pw.=' AND pk.patient_id=?';$pa[]=$patient;}
        $packages=rows("SELECT pk.*,p.name patient_name,(SELECT COUNT(*) FROM appointments a WHERE a.tenant_id=pk.tenant_id AND a.package_id=pk.id AND a.status NOT IN ('canceled','rescheduled')) used_sessions FROM packages pk JOIN patients p ON p.tenant_id=pk.tenant_id AND p.id=pk.patient_id WHERE $pw ORDER BY pk.id DESC LIMIT 1000",$pa);
        return ['invoices'=>$invoices,'payments'=>$payments,'packages'=>$packages,'summary'=>['received_cents'=>$received,'pending_cents'=>array_sum(array_column($invoices,'balance_cents')),'credit_cents'=>$credit,'overdue_cents'=>array_sum(array_map(fn($i)=>$i['financial_status']==='overdue'?$i['balance_cents']:0,$invoices))],'period'=>[$from,$to]];
    }
    if ($method!=='POST') fail(404,'Operação não encontrada.'); $d=body();
    return tx($tenant,function() use($route,$d,$c,$tenant){
        if (in_array($route,['finance/invoices','finance/packages'],true)) {
            $patient=owned('patients',integer($d['patient_id']??0)); $amount=integer($d['amount_cents']??0,0,100000000); $discount=integer($d['discount_cents']??0,0,$amount); $due=dateValue($d['due_date']??null); $description=text($d,'description',2,200); $package=null;
            if ($route==='finance/packages') $package=insert('packages',['tenant_id'=>$tenant,'patient_id'=>$patient['id'],'professional_id'=>$patient['professional_id'],'name'=>mb_substr($description,0,160),'total_sessions'=>integer($d['total_sessions']??0,1,100)]);
            $id=insert('invoices',['tenant_id'=>$tenant,'patient_id'=>$patient['id'],'professional_id'=>$patient['professional_id'],'description'=>$description,'amount_cents'=>$amount,'discount_cents'=>$discount,'due_date'=>$due,'package_id'=>$package]); audit('invoice.created','invoice',$id,['package_id'=>$package]); return ['id'=>$id,'package_id'=>$package];
        }
        if ($route==='finance/payments') {
            $patient=owned('patients',integer($d['patient_id']??0)); $key=text($d,'idempotency_key',36,36); if(!preg_match('/^[0-9a-f-]{36}$/i',$key))fail(422,'Identificador da operação inválido.');
            $requestHash=hash('sha256',json(['patient_id'=>(int)$patient['id'],'amount_cents'=>$d['amount_cents']??null,'method'=>$d['method']??null,'paid_date'=>$d['paid_date']??null,'invoice_id'=>empty($d['invoice_id'])?null:(int)$d['invoice_id'],'note'=>$d['note']??'']));
            $existing=row('SELECT id,patient_id,request_hash FROM payments WHERE tenant_id=? AND idempotency_key=?',[$tenant,$key]); if($existing){ if((int)$existing['patient_id']!==(int)$patient['id'] || !hash_equals($existing['request_hash'],$requestHash))fail(409,'Esta operação já foi registrada com outros valores. Reabra o formulário.'); return ['id'=>(int)$existing['id'],'replayed'=>true]; }
            $amount=integer($d['amount_cents']??0,1,100000000); $paid=dateValue($d['paid_date']??null); if($paid>localToday())fail(422,'Recebimentos não podem ter data futura.');
            $id=insert('payments',['tenant_id'=>$tenant,'patient_id'=>$patient['id'],'professional_id'=>$patient['professional_id'],'amount_cents'=>$amount,'method'=>choice($d['method']??'',['pix','dinheiro','cartao','transferencia']),'paid_date'=>$paid,'note'=>text($d,'note',0,300),'idempotency_key'=>$key,'request_hash'=>$requestHash]);
            if(!empty($d['invoice_id'])) allocatePayment($id,integer($d['invoice_id']),$amount);
            audit('payment.received','payment',$id,['amount_cents'=>$amount]); return ['id'=>$id];
        }
        if ($route==='finance/allocate') { allocatePayment(integer($d['payment_id']??0),integer($d['invoice_id']??0),integer($d['amount_cents']??0,1,100000000)); return ['allocated'=>true]; }
        if (preg_match('#^finance/payments/(\d+)/reverse$#',$route,$m)) {
            permit('settings'); $pay=owned('payments',integer($m[1])); if($pay['reversed_at'])fail(409,'O recebimento já foi estornado.'); $reason=text($d,'reason',10,300);
            query('UPDATE payments SET reversed_at=? WHERE tenant_id=? AND id=?',[now(),$tenant,$pay['id']]); audit('payment.reversed','payment',(int)$pay['id'],['reason'=>$reason]); return ['reversed'=>true];
        }
        if (preg_match('#^finance/invoices/(\d+)/void$#',$route,$m)) {
            $invoice=owned('invoices',integer($m[1])); $reason=text($d,'reason',10,300);
            $paid=(int)scalar('SELECT COALESCE(SUM(ft.amount_cents),0) FROM financial_transactions ft JOIN payments p ON p.tenant_id=ft.tenant_id AND p.id=ft.payment_id WHERE ft.tenant_id=? AND ft.invoice_id=? AND p.reversed_at IS NULL',[$tenant,$invoice['id']]);
            if($paid>0 || $invoice['voided_at'])fail(409,'Estorne os recebimentos vinculados antes de anular esta cobrança.');
            query('UPDATE invoices SET voided_at=? WHERE tenant_id=? AND id=?',[now(),$tenant,$invoice['id']]); audit('invoice.voided','invoice',(int)$invoice['id'],['reason'=>$reason]); return ['voided'=>true];
        }
        fail(404,'Operação não encontrada.');
    });
}
