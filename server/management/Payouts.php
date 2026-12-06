<?php
declare(strict_types=1);
// Repasses: regra fixa ou percentual, base bruta/líquida/recebida, vigência. A regra é CONGELADA no item no momento
// do cálculo (rule_snapshot): mudar a regra depois não altera o passado. Itens têm chave de origem única (idempotência).
// Estornos e cancelamentos geram itens compensatórios negativos, que entram no próximo lote se o atual já foi fechado.
// Lote: aberto -> fechado -> aprovado -> pago (gera despesa paga). Cada passo é idempotente.
namespace VC\MG;

require_once __DIR__.'/Core.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const PAYOUT_BASES=['gross'=>'Valor bruto','net'=>'Valor líquido (após descontos)','received'=>'Valor recebido'];
const BATCH_STATUSES=['open'=>'Aberto','closed'=>'Fechado','approved'=>'Aprovado','paid'=>'Pago','canceled'=>'Cancelado'];

/** Regra mais específica vigente na data: serviço > unidade > geral. */
function ruleFor(int $tenant,int $pro,int $unit,?int $service,string $date): ?array {
    return row('SELECT * FROM mg_payout_rules WHERE tenant_id=? AND professional_id=? AND (unit_id IS NULL OR unit_id=?) AND (service_id IS NULL OR service_id<=>?) AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?)
        ORDER BY service_id IS NULL,unit_id IS NULL,valid_from DESC LIMIT 1',[$tenant,$pro,$unit,$service,$date,$date]);
}
function payoutAmount(array $rule,int $baseCents): int {
    $v=(string)$rule['value']; [$i,$d]=array_pad(explode('.',$v),2,''); $milli=(int)$i*10000+(int)str_pad(substr($d,0,4),4,'0');   // 4 casas decimais exatas
    return $rule['kind']==='fixed' ? intdiv($milli+50,100) : intdiv($baseCents*$milli+500000,1000000);              // arredondamento meio-para-cima em centavos
}
function snapshot(array $r): string { return json(['id'=>(int)$r['id'],'kind'=>$r['kind'],'value'=>$r['value'],'base'=>$r['base'],'deduct_fees'=>(bool)$r['deduct_fees'],'valid_from'=>$r['valid_from'],'valid_until'=>$r['valid_until'],'unit_id'=>$r['unit_id']?(int)$r['unit_id']:null,'service_id'=>$r['service_id']?(int)$r['service_id']:null]); }
function addItem(array $c,array $row): ?int {
    // INSERT IGNORE na chave de origem: reprocessar (retentativa, webhook repetido) não duplica.
    $vals=array_values(['tenant_id'=>$c['tenant_id']]+$row);
    $n=query('INSERT IGNORE INTO mg_payout_items('.implode(',',array_merge(['tenant_id'],array_keys($row))).') VALUES ('.implode(',',array_fill(0,count($vals),'?')).')',$vals)->rowCount();
    return $n?(int)scalar('SELECT id FROM mg_payout_items WHERE tenant_id=? AND source_key=?',[$c['tenant_id'],$row['source_key']]):null;
}
/** Congelamento na conclusão: regras de base bruta/líquida (e fixas). Base recebida espera o pagamento. */
function accrueForAppointment(array $c,array $a): void {
    $t=$c['tenant_id']; $day=utcToLocal($c,$a['start_at'])->format('Y-m-d');
    $r=ruleFor($t,(int)$a['professional_id'],(int)$a['unit_id'],$a['service_id']?(int)$a['service_id']:null,$day); if (!$r || ($r['base']==='received' && $r['kind']==='percent')) return;
    $e=row('SELECT id,gross,amount FROM mg_billing_entries WHERE tenant_id=? AND appointment_id=? AND status<>? ORDER BY installment_no LIMIT 1',[$t,$a['id'],'canceled']);
    $base=$r['base']==='gross'?dbCents($a['price']):($e?dbCents($e['amount']):dbCents($a['price']));
    if ($a['package_id']) { $k=row('SELECT price,sessions FROM mg_packages WHERE tenant_id=? AND id=?',[$t,$a['package_id']]); $base=intdiv(dbCents($k['price']),max(1,(int)$k['sessions'])); }   // sessão de pacote: valor proporcional
    addItem($c,['professional_id'=>$a['professional_id'],'unit_id'=>$a['unit_id'],'source_key'=>'appt:'.$a['id'],'appointment_id'=>$a['id'],'entry_id'=>$e['id']??null,'rule_id'=>$r['id'],'rule_snapshot'=>snapshot($r),
        'reference_date'=>$day,'base_amount'=>dec($base),'amount'=>dec(payoutAmount($r,$base))]);
}
/** No pagamento: base recebida (percentual) sempre; e, se o congelamento for no pagamento, as demais quando o lançamento quita. */
function accrueForPayment(array $c,array $entry,int $paymentId,int $allocCents,float $feeShare,string $paidOn): void {
    $t=$c['tenant_id']; $pro=$entry['professional_id']?(int)$entry['professional_id']:null; if (!$pro) return;
    $ref=$entry['appointment_id']?utcToLocal($c,(string)scalar('SELECT start_at FROM mg_appointments WHERE tenant_id=? AND id=?',[$t,$entry['appointment_id']]))->format('Y-m-d'):$entry['competence_date'];
    $r=ruleFor($t,$pro,(int)$entry['unit_id'],$entry['service_id']?(int)$entry['service_id']:null,$ref); if (!$r) return;
    if ($r['base']==='received' && $r['kind']==='percent') {
        $base=$allocCents-($r['deduct_fees']?(int)round($feeShare):0);
        addItem($c,['professional_id'=>$pro,'unit_id'=>$entry['unit_id'],'source_key'=>"rcv:$paymentId:{$entry['id']}",'appointment_id'=>$entry['appointment_id'],'entry_id'=>$entry['id'],'payment_id'=>$paymentId,'rule_id'=>$r['id'],
            'rule_snapshot'=>snapshot($r),'reference_date'=>$paidOn,'base_amount'=>dec($base),'amount'=>dec(payoutAmount($r,$base))]);
        return;
    }
    if (tenantSettings($t)['payout_freeze']!=='payment' || $entry['status']!=='paid') return;
    if ($entry['appointment_id'] && scalar("SELECT 1 FROM mg_payout_items WHERE tenant_id=? AND source_key=?",[$t,'appt:'.$entry['appointment_id']])) return;
    $base=$r['base']==='gross'?dbCents($entry['gross']):dbCents($entry['amount'])-($r['deduct_fees']?(int)round($feeShare):0);
    addItem($c,['professional_id'=>$pro,'unit_id'=>$entry['unit_id'],'source_key'=>"paid:{$entry['id']}:$paymentId",'appointment_id'=>$entry['appointment_id'],'entry_id'=>$entry['id'],'payment_id'=>$paymentId,'rule_id'=>$r['id'],
        'rule_snapshot'=>snapshot($r),'reference_date'=>$paidOn,'base_amount'=>dec($base),'amount'=>dec(payoutAmount($r,$base))]);
}
function reverseItem(array $c,array $i,string $note): void {
    if (dbCents($i['amount'])===0) return;
    addItem($c,['professional_id'=>$i['professional_id'],'unit_id'=>$i['unit_id'],'source_key'=>'rev:'.$i['id'],'appointment_id'=>$i['appointment_id'],'entry_id'=>$i['entry_id'],'payment_id'=>$i['payment_id'],'rule_id'=>$i['rule_id'],
        'rule_snapshot'=>$i['rule_snapshot'],'reference_date'=>today($c),'base_amount'=>dec(-dbCents($i['base_amount'])),'amount'=>dec(-dbCents($i['amount'])),'note'=>$note]);
}
function reversePayoutsForPayment(array $c,int $paymentId,int $refundId): void {
    foreach (rows("SELECT * FROM mg_payout_items WHERE tenant_id=? AND payment_id=? AND source_key NOT LIKE 'rev:%'",[$c['tenant_id'],$paymentId]) as $i) reverseItem($c,$i,"Estorno do pagamento #$paymentId (lançamento compensatório #$refundId)");
}
function reversePayoutsForEntry(array $c,int $entry): void {
    foreach (rows("SELECT * FROM mg_payout_items WHERE tenant_id=? AND entry_id=? AND source_key LIKE 'appt:%'",[$c['tenant_id'],$entry]) as $i) reverseItem($c,$i,"Cobrança #$entry cancelada");
}
function batchItems(array $c,int $batch): array {
    return rows('SELECT i.*,p.name patient_name,s.name service_name,u.name unit_name FROM mg_payout_items i JOIN mg_units u ON u.tenant_id=i.tenant_id AND u.id=i.unit_id LEFT JOIN mg_appointments a ON a.tenant_id=i.tenant_id AND a.id=i.appointment_id
        LEFT JOIN mg_patients p ON p.tenant_id=a.tenant_id AND p.id=a.patient_id LEFT JOIN mg_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id WHERE i.tenant_id=? AND i.batch_id=? ORDER BY i.reference_date,i.id',[$c['tenant_id'],$batch]);
}
function batchRow(array $c,int $id): array {
    return row('SELECT b.*,u.name professional_name,un.name unit_name,uc.name closed_by_name,ua.name approved_by_name FROM mg_payout_batches b JOIN users u ON u.id=b.professional_id LEFT JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id LEFT JOIN users uc ON uc.id=b.closed_by LEFT JOIN users ua ON ua.id=b.approved_by WHERE b.tenant_id=? AND b.id=?',[$c['tenant_id'],$id]) ?? fail(404,'Lote não encontrado.','not_found');
}
function attachItems(array $c,array $b): int {
    $args=[$b['id'],$c['tenant_id'],$b['professional_id'],$b['period_to']]; $u=''; if ($b['unit_id']) { $u=' AND unit_id=?'; $args[]=$b['unit_id']; }
    // Itens sem lote até o fim do período (inclui compensações de estornos posteriores a lotes já fechados).
    $n=query("UPDATE mg_payout_items SET batch_id=? WHERE tenant_id=? AND professional_id=? AND batch_id IS NULL AND reference_date<=?$u",$args)->rowCount();
    query('UPDATE mg_payout_batches SET total=(SELECT COALESCE(SUM(amount),0) FROM mg_payout_items WHERE tenant_id=? AND batch_id=?) WHERE tenant_id=? AND id=?',[$c['tenant_id'],$b['id'],$c['tenant_id'],$b['id']]);
    return $n;
}

function payoutsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id']; $get=$method==='GET';
    $need=function(string $p) use($c) { if (!can($c,$p)) fail(403,'Você não tem permissão para esta operação.','forbidden'); };
    // Extrato do próprio profissional (sem permissão de repasses: só os seus itens e lotes).
    if ($route==='payouts/mine' && $get) {
        if (!$c['is_professional']) fail(403,'Disponível para profissionais.','forbidden'); [$from,$to]=period($c,$_GET,400);
        return ['items'=>rows('SELECT i.id,i.reference_date,i.base_amount,i.amount,i.note,i.batch_id,b.status batch_status,u.name unit_name FROM mg_payout_items i JOIN mg_units u ON u.tenant_id=i.tenant_id AND u.id=i.unit_id LEFT JOIN mg_payout_batches b ON b.tenant_id=i.tenant_id AND b.id=i.batch_id WHERE i.tenant_id=? AND i.professional_id=? AND i.reference_date BETWEEN ? AND ? ORDER BY i.reference_date',[$t,$c['id'],$from,$to]),
            'batches'=>rows('SELECT id,period_from,period_to,status,total,paid_on FROM mg_payout_batches WHERE tenant_id=? AND professional_id=? ORDER BY id DESC LIMIT 50',[$t,$c['id']])];
    }
    $need('payouts.read');
    if ($route==='payouts/rules' && $get) {
        $w='r.tenant_id=?'; $a=[$t]; if (($_GET['professional_id']??'')!=='') { $w.=' AND r.professional_id=?'; $a[]=integer($_GET['professional_id']); }
        return ['items'=>rows("SELECT r.*,u.name professional_name,un.name unit_name,s.name service_name FROM mg_payout_rules r JOIN users u ON u.id=r.professional_id LEFT JOIN mg_units un ON un.tenant_id=r.tenant_id AND un.id=r.unit_id LEFT JOIN mg_services s ON s.tenant_id=r.tenant_id AND s.id=r.service_id WHERE $w ORDER BY u.name,r.valid_from DESC",$a),'bases'=>PAYOUT_BASES,
            'note'=>'Regras não são editadas: uma nova vigência encerra a anterior. Itens já calculados guardam a regra usada.'];
    }
    if ($route==='payouts/rules' && $method==='POST') {
        $need('payouts.manage'); $d=body(); $pro=assertProfessional($c,$d['professional_id']??0); $unit=($u=idOrNull($d['unit_id']??null))?assertUnit($c,$u):null; $svc=($s=idOrNull($d['service_id']??null))?(int)owned($c,'mg_services',$s,'Serviço')['id']:null;
        $kind=choice($d['kind']??'',['fixed','percent']); $raw=str_replace(',','.',trim((string)($d['value']??''))); if (!preg_match('/^\d{1,8}(\.\d{1,4})?$/',$raw)) fail(422,'Valor inválido.','validation',['value'=>'Use número com até 4 casas.']);
        if ($kind==='percent' && (float)$raw>100) fail(422,'Percentual acima de 100%.'); $from=dateValue($d['valid_from']??today($c)); $base=choice($d['base']??'gross',array_keys(PAYOUT_BASES));
        return write($c,function() use($c,$t,$pro,$unit,$svc,$kind,$raw,$from,$base,$d) {
            $prev=rows('SELECT * FROM mg_payout_rules WHERE tenant_id=? AND professional_id=? AND unit_id<=>? AND service_id<=>? AND (valid_until IS NULL OR valid_until>=?) FOR UPDATE',[$t,$pro,$unit,$svc,$from]);
            foreach ($prev as $p) { if ($p['valid_from']>=$from) fail(409,'Já existe regra com início nesta data ou depois para o mesmo escopo. Encerre-a antes.','rule_overlap');
                query('UPDATE mg_payout_rules SET valid_until=? WHERE tenant_id=? AND id=?',[(new \DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d'),$t,$p['id']]); }
            $id=insert('mg_payout_rules',['tenant_id'=>$t,'professional_id'=>$pro,'unit_id'=>$unit,'service_id'=>$svc,'kind'=>$kind,'value'=>$raw,'base'=>$base,'deduct_fees'=>flag($d,'deduct_fees')?1:0,'valid_from'=>$from,'created_by'=>$c['id']]);
            trail($c,'payouts.rule_created','mg_payout_rule',$id,['professional_id'=>$pro,'kind'=>$kind,'value'=>$raw,'base'=>$base,'valid_from'=>$from,'ended'=>array_column($prev,'id')]); return ['id'=>$id]; });
    }
    if (preg_match('#^payouts/rules/(\d+)/end$#',$route,$m) && $method==='POST') {
        $need('payouts.manage'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $r=lockOwned($c,'mg_payout_rules',(int)$m[1],'Regra'); $until=dateValue($d['valid_until']??today($c)); if ($until<$r['valid_from']) fail(422,'Data anterior ao início da regra.');
            query('UPDATE mg_payout_rules SET valid_until=? WHERE tenant_id=? AND id=?',[$until,$t,$r['id']]); trail($c,'payouts.rule_ended','mg_payout_rule',(int)$r['id'],['valid_until'=>$until]); return ['valid_until'=>$until]; });
    }
    // Itens pendentes e atendimentos realizados sem regra (para a gestão corrigir antes de fechar).
    if ($route==='payouts/items' && $get) {
        [$from,$to]=period($c,$_GET,400); [$uw,$ua]=unitScope($c,'i.unit_id'); $w="i.tenant_id=? AND i.reference_date BETWEEN ? AND ? AND $uw"; $a=array_merge([$t,$from,$to],$ua);
        if (($_GET['professional_id']??'')!=='') { $w.=' AND i.professional_id=?'; $a[]=integer($_GET['professional_id']); } if (($_GET['batched']??'')==='0') $w.=' AND i.batch_id IS NULL';
        [$da,$db]=dayBounds($c,$from,$to); [$uw2,$ua2]=unitScope($c,'a.unit_id');
        return ['items'=>rows("SELECT i.*,u.name professional_name,un.name unit_name FROM mg_payout_items i JOIN users u ON u.id=i.professional_id JOIN mg_units un ON un.tenant_id=i.tenant_id AND un.id=i.unit_id WHERE $w ORDER BY i.reference_date,i.id LIMIT 2000",$a),
            'without_rule'=>rows("SELECT a.id,a.start_at,a.professional_id,us.name professional_name,a.price FROM mg_appointments a JOIN users us ON us.id=a.professional_id WHERE a.tenant_id=? AND a.status='completed' AND a.kind='appointment' AND a.start_at>=? AND a.start_at<? AND $uw2
                AND NOT EXISTS (SELECT 1 FROM mg_payout_items i WHERE i.tenant_id=a.tenant_id AND i.appointment_id=a.id) ORDER BY a.start_at LIMIT 300",array_merge([$t,$da,$db],$ua2))];
    }
    if ($route==='payouts/batches' && $get) {
        [$uw,$ua]=unitScope($c,'b.unit_id'); $w="b.tenant_id=? AND (b.unit_id IS NULL OR $uw)"; $a=array_merge([$t],$ua); if (($_GET['status']??'')!=='') { $w.=' AND b.status=?'; $a[]=choice($_GET['status'],array_keys(BATCH_STATUSES)); }
        return ['items'=>rows("SELECT b.*,u.name professional_name,un.name unit_name,(SELECT COUNT(*) FROM mg_payout_items i WHERE i.tenant_id=b.tenant_id AND i.batch_id=b.id) items FROM mg_payout_batches b JOIN users u ON u.id=b.professional_id LEFT JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id WHERE $w ORDER BY b.id DESC LIMIT 200",$a),'statuses'=>BATCH_STATUSES];
    }
    if ($route==='payouts/batches' && $method==='POST') {
        $need('payouts.manage'); $d=body(); $pro=assertProfessional($c,$d['professional_id']??0); $unit=($u=idOrNull($d['unit_id']??null))?assertUnit($c,$u):null;
        if (!$unit && !$c['all_units']) fail(403,'Escolha uma unidade do seu escopo.','forbidden');
        $from=dateValue($d['period_from']??''); $to=dateValue($d['period_to']??''); if ($to<$from) fail(422,'Período inválido.');
        return write($c,function() use($c,$t,$pro,$unit,$from,$to) {
            if ($x=scalar("SELECT id FROM mg_payout_batches WHERE tenant_id=? AND professional_id=? AND unit_id<=>? AND status='open'",[$t,$pro,$unit])) fail(409,"Já existe o lote aberto #$x para este profissional. Feche-o ou cancele-o.",'batch_open');
            $id=insert('mg_payout_batches',['tenant_id'=>$t,'professional_id'=>$pro,'unit_id'=>$unit,'period_from'=>$from,'period_to'=>$to,'created_by'=>$c['id']]);
            $n=attachItems($c,batchRow($c,$id)); trail($c,'payouts.batch_created','mg_payout_batch',$id,['items'=>$n]); return ['id'=>$id,'items'=>$n]; });
    }
    if (preg_match('#^payouts/batches/(\d+)$#',$route,$m) && $get) { $b=batchRow($c,(int)$m[1]); if ($b['unit_id'] && !unitAllowed($c,(int)$b['unit_id'])) fail(404,'Lote não encontrado.','not_found'); $b['items_list']=batchItems($c,(int)$b['id']); return $b; }
    if (preg_match('#^payouts/batches/(\d+)/(refresh|close|approve|pay|cancel)$#',$route,$m) && $method==='POST') {
        $act=$m[2]; $need($act==='approve'?'payouts.approve':'payouts.manage'); $d=body();
        return write($c,function() use($c,$t,$m,$act,$d) {
            $b=lockOwned($c,'mg_payout_batches',(int)$m[1],'Lote'); if ($b['unit_id'] && !unitAllowed($c,(int)$b['unit_id'])) fail(404,'Lote não encontrado.','not_found');
            $target=['refresh'=>'open','close'=>'closed','approve'=>'approved','pay'=>'paid','cancel'=>'canceled'][$act];
            if ($b['status']===$target && $act!=='refresh') return ['status'=>$target,'total'=>$b['total'],'replayed'=>true];   // idempotente
            $from=['refresh'=>['open'],'close'=>['open'],'approve'=>['closed'],'pay'=>['approved'],'cancel'=>['open','closed']][$act];
            if (!in_array($b['status'],$from,true)) fail(422,'Transição não permitida: lote '.BATCH_STATUSES[$b['status']].'.','invalid_transition');
            if ($act==='refresh') { $n=attachItems($c,$b); trail($c,'payouts.batch_refreshed','mg_payout_batch',(int)$b['id'],['items'=>$n]); return ['items'=>$n]; }
            if ($act==='close') { attachItems($c,$b); query("UPDATE mg_payout_batches SET status='closed',closed_by=?,closed_at=? WHERE tenant_id=? AND id=?",[$c['id'],now(),$t,$b['id']]); }
            if ($act==='approve') { if ((int)$b['closed_by']===$c['id'] && $c['role']!=='owner') fail(403,'A aprovação deve ser feita por outra pessoa (segregação de funções).','segregation');
                query("UPDATE mg_payout_batches SET status='approved',approved_by=?,approved_at=? WHERE tenant_id=? AND id=?",[$c['id'],now(),$t,$b['id']]); }
            if ($act==='pay') { $total=dbCents($b['total']); $paidOn=dateValue($d['paid_on']??today($c)); $exp=null;
                if ($total>0) $exp=insert('mg_expenses',['tenant_id'=>$t,'unit_id'=>$b['unit_id']??(int)scalar("SELECT id FROM mg_units WHERE tenant_id=? ORDER BY id LIMIT 1",[$t]),'description'=>'Repasse lote #'.$b['id'].' — '.scalar('SELECT name FROM users WHERE id=?',[$b['professional_id']]),
                    'amount'=>dec($total),'category_id'=>categoryId($t,'expense','Folha e repasses'),'competence_date'=>$b['period_to'],'due_date'=>$paidOn,'paid_on'=>$paidOn,'method'=>choice($d['method']??'transferencia',array_keys(METHODS)),'status'=>'paid','created_by'=>$c['id']]);
                query("UPDATE mg_payout_batches SET status='paid',paid_on=?,expense_id=? WHERE tenant_id=? AND id=?",[$paidOn,$exp,$t,$b['id']]); }
            if ($act==='cancel') { query('UPDATE mg_payout_items SET batch_id=NULL WHERE tenant_id=? AND batch_id=?',[$t,$b['id']]); query("UPDATE mg_payout_batches SET status='canceled',total=0 WHERE tenant_id=? AND id=?",[$t,$b['id']]); }
            $after=batchRow($c,(int)$b['id']); trail($c,'payouts.batch_'.$act,'mg_payout_batch',(int)$b['id'],['from'=>$b['status'],'to'=>$after['status'],'total'=>$after['total']]);
            return ['status'=>$after['status'],'total'=>$after['total'],'replayed'=>false];
        });
    }
    fail(404,'Operação não encontrada.');
}
require_once __DIR__.'/Finance.php';
