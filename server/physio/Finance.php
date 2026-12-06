<?php
declare(strict_types=1);
// Financeiro da clínica (não confundir com a assinatura Vortexis): recebíveis, pagamentos parciais, estornos, despesas e comissões.
namespace VC\PH;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue};

const PAYMENT_METHODS=['pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','convenio','outro'];
function receivableRows(array $c,string $where,array $args,string $limit='LIMIT 1000'): array {
    $items=rows("SELECT r.*,pt.name patient_name,u.name professional_name,(SELECT COALESCE(SUM(p.amount),0) FROM ph_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ph_receivables r JOIN ph_patients pt ON pt.tenant_id=r.tenant_id AND pt.id=r.patient_id LEFT JOIN users u ON u.id=r.professional_id WHERE r.tenant_id=? AND $where ORDER BY r.due_date,r.id $limit",array_merge([$c['tenant_id']],$args));
    $today=today($c);
    foreach ($items as &$r) { $r['state']=receivableState($r,$today); $r['balance']=dec(max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']))); }
    return $items;
}
function financeRoute(string $route,string $method): mixed {
    $m=[];
    if (str_starts_with($route,'commissions')) return commissionsRoute($route,$method);
    $c=ctx(); $t=$c['tenant_id'];
    $read=fn()=>can($c,'finance.read')?$c:fail(403,'Sem permissão para o financeiro.','forbidden');
    $writePerm=fn()=>can($c,'finance.write')?$c:fail(403,'Sem permissão para lançamentos financeiros.','forbidden');
    if ($route==='finance/summary' && $method==='GET') {
        $read(); [$from,$to]=period($c,$_GET);
        $sold=row('SELECT COALESCE(SUM(amount),0) gross,COALESCE(SUM(discount),0) discount FROM ph_receivables WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ?',[$t,$from,$to]);
        $received=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
        $expPaid=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
        $expComp=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ?',[$t,$from,$to]));
        $open=0; $overdue=0; $today=today($c);
        foreach (receivableRows($c,'r.canceled_at IS NULL',[],'') as $r) { $b=dbCents($r['balance']); $open+=$b; if ($r['due_date']<$today) $overdue+=$b; }
        $payable=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on IS NULL',[$t]));
        $net=dbCents($sold['gross'])-dbCents($sold['discount']);
        return ['from'=>$from,'to'=>$to,'sold_cents'=>$net,'discount_cents'=>dbCents($sold['discount']),'received_cents'=>$received,'expenses_paid_cents'=>$expPaid,'expenses_competence_cents'=>$expComp,
            'result_cash_cents'=>$received-$expPaid,'result_competence_cents'=>$net-$expComp,'open_receivables_cents'=>$open,'overdue_cents'=>$overdue,'open_payables_cents'=>$payable];
    }
    if ($route==='finance/receivables' && $method==='GET') {
        $read(); [$from,$to]=period($c,$_GET,730); $where='r.due_date BETWEEN ? AND ?'; $args=[$from,$to];
        if (($_GET['patient_id']??'')!=='') { $where.=' AND r.patient_id=?'; $args[]=integer($_GET['patient_id']); }
        $items=receivableRows($c,$where,$args);
        $state=text($_GET,'state',0,20); if ($state!=='') { choice($state,['open','partial','overdue','partial_overdue','paid','canceled','pending']); $items=array_values(array_filter($items,fn($r)=>$state==='pending'?!in_array($r['state'],['paid','canceled'],true):$r['state']===$state)); }
        return ['items'=>$items,'from'=>$from,'to'=>$to];
    }
    if ($route==='finance/receivables' && $method==='POST') {
        $writePerm(); $d=body(); $patient=owned($c,'ph_patients',$d['patient_id']??0,'Paciente');
        $amount=cents($d['amount']??'','valor',1); $discount=cents($d['discount']??'0','desconto'); $reason=text($d,'discount_reason',0,300);
        if ($discount>0 && $reason==='') fail(422,'Informe o motivo do desconto.','validation',['discount_reason'=>'Obrigatório com desconto.']);
        $appointment=idOrNull($d['appointment_id']??null); if ($appointment) { $a=owned($c,'ph_appointments',$appointment,'Atendimento'); if ((int)$a['patient_id']!==(int)$patient['id']) fail(422,'O atendimento é de outro paciente.'); }
        $pro=idOrNull($d['professional_id']??null); if ($pro) assertProfessional($c,$pro);
        $auth=idOrNull($d['authorization_id']??null); if ($auth) { $au=owned($c,'ph_authorizations',$auth,'Autorização'); if ((int)$au['patient_id']!==(int)$patient['id']) fail(422,'A autorização é de outro paciente.'); }
        $due=dateValue($d['first_due']??today($c)); $comp=dateValue($d['competence_date']??$due);
        return write($c,function() use($c,$patient,$d,$amount,$discount,$reason,$appointment,$pro,$due,$comp,$auth) {
            if ($appointment && scalar('SELECT id FROM ph_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL',[$c['tenant_id'],$appointment])) fail(409,'Já existe cobrança ativa para este atendimento.');
            return ['ids'=>createReceivables($c,(int)$patient['id'],text($d,'description',2,200),$amount,$discount,integer($d['installments']??1,1,24),$due,$comp,$appointment,null,$pro,$reason,$auth)];
        });
    }
    if (preg_match('#^finance/receivables/(\d+)$#',$route,$m) && $method==='GET') {
        $read(); $r=receivableRows($c,'r.id=?',[(int)$m[1]],'LIMIT 1'); if (!$r) fail(404,'Cobrança não encontrada.','not_found'); $r=$r[0];
        $r['payments']=rows('SELECT p.id,p.amount,p.method,p.paid_on,p.note,p.reconciled_at,p.reversed_at,p.reversal_reason,u.name created_by_name FROM ph_payments p JOIN users u ON u.id=p.created_by WHERE p.tenant_id=? AND p.receivable_id=? ORDER BY p.id',[$t,$r['id']]);
        return $r;
    }
    if (preg_match('#^finance/receivables/(\d+)/cancel$#',$route,$m) && $method==='POST') {
        $writePerm(); $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) {
            $r=lockOwned($c,'ph_receivables',(int)$m[1],'Cobrança'); if ($r['canceled_at']) fail(422,'Cobrança já cancelada.');
            if (receivablePaid($c,(int)$r['id'])>0) fail(409,'Estorne os pagamentos confirmados antes de cancelar a cobrança.');
            query('UPDATE ph_receivables SET canceled_at=?,cancel_reason=? WHERE tenant_id=? AND id=?',[now(),$reason,$t,$r['id']]); trail($c,'finance.receivable_canceled','ph_receivable',(int)$r['id'],['reason'=>$reason]); return ['canceled'=>true];
        });
    }
    if ($route==='finance/payments' && $method==='GET') {
        $read(); [$from,$to]=period($c,$_GET);
        return ['items'=>rows('SELECT p.id,p.receivable_id,p.amount,p.method,p.paid_on,p.note,p.reconciled_at,p.reversed_at,r.description,pt.name patient_name FROM ph_payments p JOIN ph_receivables r ON r.tenant_id=p.tenant_id AND r.id=p.receivable_id JOIN ph_patients pt ON pt.tenant_id=r.tenant_id AND pt.id=r.patient_id WHERE p.tenant_id=? AND p.paid_on BETWEEN ? AND ? ORDER BY p.paid_on DESC,p.id DESC LIMIT 2000',[$t,$from,$to])];
    }
    if ($route==='finance/payments' && $method==='POST') {
        $writePerm(); $d=body(); $amount=cents($d['amount']??'','valor',1); $methodValue=choice($d['method']??'',PAYMENT_METHODS);
        $paid=dateValue($d['paid_on']??today($c)); if ($paid>today($c)) fail(422,'O pagamento não pode ter data futura.');
        $key=text($d,'idempotency_key',36,36); if (!preg_match('/^[a-f0-9-]{36}$/D',$key)) fail(422,'Chave de idempotência inválida.'); $note=text($d,'note',0,300);
        return write($c,function() use($c,$t,$d,$amount,$methodValue,$paid,$key,$note) {
            $r=lockOwned($c,'ph_receivables',integer($d['receivable_id']??0),'Cobrança');
            $existing=row('SELECT id,receivable_id,amount FROM ph_payments WHERE tenant_id=? AND idempotency_key=?',[$t,$key]);
            if ($existing) { if ((int)$existing['receivable_id']!==(int)$r['id'] || dbCents($existing['amount'])!==$amount) fail(409,'Chave de idempotência reutilizada com outros dados.'); return ['id'=>(int)$existing['id'],'duplicate'=>true]; }
            if ($r['canceled_at']) fail(422,'Cobrança cancelada.');
            $balance=dbCents($r['amount'])-dbCents($r['discount'])-receivablePaid($c,(int)$r['id']);
            if ($amount>$balance) fail(422,'O valor excede o saldo em aberto ('.moneyLabel($balance).').');
            $id=insert('ph_payments',['tenant_id'=>$t,'receivable_id'=>$r['id'],'amount'=>dec($amount),'method'=>$methodValue,'paid_on'=>$paid,'note'=>$note,'idempotency_key'=>$key,'created_by'=>$c['id']]);
            commissionOnPayment($c,row('SELECT * FROM ph_payments WHERE tenant_id=? AND id=?',[$t,$id]),$r);
            trail($c,'finance.payment_recorded','ph_payment',$id,['amount'=>dec($amount),'receivable_id'=>(int)$r['id']]); return ['id'=>$id,'balance'=>dec($balance-$amount)];
        });
    }
    if (preg_match('#^finance/payments/(\d+)/(reverse|reconcile)$#',$route,$m) && $method==='POST') {
        $writePerm(); $d=body();
        if ($m[2]==='reverse' && !isManager($c) && $c['role']!=='finance') fail(403,'Somente gestores e financeiro estornam pagamentos.','forbidden');
        return write($c,function() use($c,$t,$m,$d) {
            $p=lockOwned($c,'ph_payments',(int)$m[1],'Pagamento'); if ($p['reversed_at']) fail(422,'Pagamento já estornado.');
            if ($m[2]==='reconcile') { query('UPDATE ph_payments SET reconciled_at=COALESCE(reconciled_at,?),reconciled_by=COALESCE(reconciled_by,?) WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$p['id']]); trail($c,'finance.payment_reconciled','ph_payment',(int)$p['id']); return ['reconciled'=>true]; }
            $reason=text($d,'reason',5,300);
            query('UPDATE ph_payments SET reversed_at=?,reversed_by=?,reversal_reason=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$reason,$t,$p['id']]);
            $paidCommissions=commissionCancel($c,'payment_id',(int)$p['id']);
            trail($c,'finance.payment_reversed','ph_payment',(int)$p['id'],['amount'=>$p['amount'],'reason'=>$reason,'paid_commissions'=>$paidCommissions]); return ['reversed'=>true,'paid_commissions_to_review'=>$paidCommissions];
        });
    }
    if ($route==='finance/expenses' && $method==='GET') {
        $read(); [$from,$to]=period($c,$_GET,730);
        $items=rows('SELECT e.*,s.name supplier_name FROM ph_expenses e LEFT JOIN ph_suppliers s ON s.tenant_id=e.tenant_id AND s.id=e.supplier_id WHERE e.tenant_id=? AND e.due_date BETWEEN ? AND ? ORDER BY e.due_date,e.id LIMIT 2000',[$t,$from,$to]);
        $today=today($c); foreach ($items as &$e) $e['state']=$e['canceled_at']?'canceled':($e['paid_on']?'paid':($e['due_date']<$today?'overdue':'open'));
        return ['items'=>$items,'categories'=>array_column(rows('SELECT DISTINCT category FROM ph_expenses WHERE tenant_id=? ORDER BY category',[$t]),'category')];
    }
    if ($route==='finance/expenses' && $method==='POST') {
        $writePerm(); $d=body(); $supplier=idOrNull($d['supplier_id']??null); if ($supplier) owned($c,'ph_suppliers',$supplier,'Fornecedor');
        $due=dateValue($d['due_date']??today($c)); $paid=dateValue($d['paid_on']??null,true); if ($paid && $paid>today($c)) fail(422,'Pagamento com data futura.');
        $v=['tenant_id'=>$t,'category'=>text($d,'category',2,80),'description'=>text($d,'description',2,200),'supplier_id'=>$supplier,'amount'=>dec(cents($d['amount']??'','valor',1)),'due_date'=>$due,'competence_date'=>dateValue($d['competence_date']??$due),'paid_on'=>$paid,'method'=>$paid?choice($d['method']??'',PAYMENT_METHODS):null,'created_by'=>$c['id']];
        return write($c,function() use($c,$v) { $id=insert('ph_expenses',$v); trail($c,'finance.expense_created','ph_expense',$id,['amount'=>$v['amount']]); return ['id'=>$id]; });
    }
    if (preg_match('#^finance/expenses/(\d+)/(pay|cancel)$#',$route,$m) && $method==='POST') {
        $writePerm(); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $e=lockOwned($c,'ph_expenses',(int)$m[1],'Despesa'); if ($e['canceled_at']) fail(422,'Despesa cancelada.');
            if ($m[2]==='pay') { if ($e['paid_on']) fail(422,'Despesa já paga.'); $paid=dateValue($d['paid_on']??today($c)); if ($paid>today($c)) fail(422,'Data futura.'); query('UPDATE ph_expenses SET paid_on=?,method=? WHERE tenant_id=? AND id=?',[$paid,choice($d['method']??'',PAYMENT_METHODS),$t,$e['id']]); trail($c,'finance.expense_paid','ph_expense',(int)$e['id']); return ['paid'=>true]; }
            $reason=text($d,'reason',5,300); query('UPDATE ph_expenses SET canceled_at=?,cancel_reason=? WHERE tenant_id=? AND id=?',[now(),$reason,$t,$e['id']]); trail($c,'finance.expense_canceled','ph_expense',(int)$e['id'],['was_paid'=>(bool)$e['paid_on'],'reason'=>$reason]); return ['canceled'=>true];
        });
    }
    if ($route==='finance/suppliers' && $method==='GET') { if (!can($c,'finance.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT id,name,contact,active FROM ph_suppliers WHERE tenant_id=? ORDER BY active DESC,name',[$t])]; }
    if ($route==='finance/suppliers' && $method==='POST') {
        if (!can($c,'finance.write') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$d) { $id=insert('ph_suppliers',['tenant_id'=>$t,'name'=>text($d,'name',2,160),'contact'=>text($d,'contact',0,250)]); trail($c,'supplier.created','ph_supplier',$id); return ['id'=>$id]; });
    }
    fail(404,'Operação não encontrada.');
}
function commissionsRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id']; $manage=can($c,'commissions.manage');
    if ($route==='commissions/rules' && $method==='GET') {
        if (!$manage && !$c['is_professional']) fail(403,'Sem permissão.','forbidden');
        $where=$manage?'':' AND r.professional_id='.(int)$c['id'];
        return ['items'=>rows("SELECT r.*,u.name professional_name,p.name modality_name FROM ph_commission_rules r JOIN users u ON u.id=r.professional_id LEFT JOIN ph_modalities p ON p.tenant_id=r.tenant_id AND p.id=r.modality_id WHERE r.tenant_id=?$where ORDER BY r.active DESC,u.name,r.id DESC",[$t])];
    }
    if ($route==='commissions/rules' && $method==='POST') {
        $c=permit('commissions.manage'); $d=body(); $pro=assertProfessional($c,$d['professional_id']??0); $proc=idOrNull($d['modality_id']??null); if ($proc) owned($c,'ph_modalities',$proc,'Modalidade');
        $kind=choice($d['kind']??'',['percent','fixed']); $value=cents($d['value']??'','valor'); if ($kind==='percent' && $value>10000) fail(422,'Percentual máximo de 100%.'); $basis=choice($d['basis']??'',['completion','receipt']);
        return write($c,function() use($c,$t,$pro,$proc,$kind,$value,$basis) {
            // Regras são imutáveis: nova regra desativa a anterior do mesmo escopo, e transações já geradas preservam o snapshot.
            query('UPDATE ph_commission_rules SET active=0 WHERE tenant_id=? AND professional_id=? AND basis=? AND '.($proc?'modality_id=?':'modality_id IS NULL').' AND active=1',$proc?[$t,$pro,$basis,$proc]:[$t,$pro,$basis]);
            $id=insert('ph_commission_rules',['tenant_id'=>$t,'professional_id'=>$pro,'modality_id'=>$proc,'kind'=>$kind,'value'=>dec($value),'basis'=>$basis,'created_by'=>$c['id']]);
            trail($c,'commission.rule_created','ph_commission_rule',$id,['kind'=>$kind,'value'=>dec($value),'basis'=>$basis]); return ['id'=>$id];
        });
    }
    if (preg_match('#^commissions/rules/(\d+)/deactivate$#',$route,$m) && $method==='POST') {
        $c=permit('commissions.manage');
        return write($c,function() use($c,$t,$m) { $r=lockOwned($c,'ph_commission_rules',(int)$m[1],'Regra'); query('UPDATE ph_commission_rules SET active=0 WHERE tenant_id=? AND id=?',[$t,$r['id']]); trail($c,'commission.rule_deactivated','ph_commission_rule',(int)$r['id']); return ['deactivated'=>true]; });
    }
    if ($route==='commissions' && $method==='GET') {
        if (!$manage && !$c['is_professional']) fail(403,'Sem permissão.','forbidden'); [$from,$to]=period($c,$_GET); [$a,$b]=dayBounds($c,$from,$to);
        $where='c.tenant_id=? AND c.created_at>=? AND c.created_at<?'; $args=[$t,$a,$b];
        if (!$manage) { $where.=' AND c.professional_id=?'; $args[]=$c['id']; } elseif (($_GET['professional_id']??'')!=='') { $where.=' AND c.professional_id=?'; $args[]=integer($_GET['professional_id']); }
        if (($_GET['status']??'')!=='') { $where.=' AND c.status=?'; $args[]=choice($_GET['status'],['pending','paid','canceled']); }
        $items=rows("SELECT c.id,c.professional_id,c.appointment_id,c.payment_id,c.rule_snapshot,c.base_amount,c.amount,c.status,c.paid_at,c.created_at,u.name professional_name,COALESCE(pt1.name,pt2.name) patient_name FROM ph_commissions c JOIN users u ON u.id=c.professional_id LEFT JOIN ph_appointments a ON a.tenant_id=c.tenant_id AND a.id=c.appointment_id LEFT JOIN ph_patients pt1 ON pt1.tenant_id=a.tenant_id AND pt1.id=a.patient_id LEFT JOIN ph_payments p ON p.tenant_id=c.tenant_id AND p.id=c.payment_id LEFT JOIN ph_receivables r ON r.tenant_id=p.tenant_id AND r.id=p.receivable_id LEFT JOIN ph_patients pt2 ON pt2.tenant_id=r.tenant_id AND pt2.id=r.patient_id WHERE $where ORDER BY c.created_at DESC LIMIT 2000",$args);
        $totals=['pending'=>0,'paid'=>0]; foreach ($items as $i) if (isset($totals[$i['status']])) $totals[$i['status']]+=dbCents($i['amount']);
        return ['items'=>$items,'totals_cents'=>$totals,'from'=>$from,'to'=>$to];
    }
    if ($route==='commissions/pay' && $method==='POST') {
        $c=permit('commissions.manage'); $ids=body()['ids']??[]; if (!is_array($ids) || !$ids || count($ids)>500) fail(422,'Selecione as comissões.'); $ids=array_values(array_unique(array_map(fn($x)=>integer($x),$ids)));
        return write($c,function() use($c,$t,$ids) {
            $n=0; foreach ($ids as $id) { $r=lockOwned($c,'ph_commissions',$id,'Comissão'); if ($r['status']!=='pending') fail(422,'A comissão #'.$id.' não está pendente.'); query("UPDATE ph_commissions SET status='paid',paid_at=?,paid_by=? WHERE tenant_id=? AND id=?",[now(),$c['id'],$t,$id]); $n++; }
            trail($c,'commission.paid','ph_commission',null,['ids'=>$ids]); return ['paid'=>$n];
        });
    }
    fail(404,'Operação não encontrada.');
}
