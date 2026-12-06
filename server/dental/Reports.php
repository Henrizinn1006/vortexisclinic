<?php
declare(strict_types=1);
// Painel, alertas e relatórios gerenciais do Dental. Relatórios não contêm conteúdo clínico e não substituem contabilidade oficial.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Treatment.php';
require_once __DIR__.'/Inventory.php';
require_once __DIR__.'/Insurance.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice};

/** Pacientes sem horário futuro cuja última visita realizada passou do prazo padrão de retorno (meses). Dado administrativo. */
function returnsDue(array $c,?int $professional=null): array {
    $t=$c['tenant_id']; $months=(int)tenantSettings($t)['default_return_months']; $limit=(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->modify("-$months months")->format('Y-m-d H:i:s');
    $join=$professional?' JOIN dt_care_team ct ON ct.tenant_id=pt.tenant_id AND ct.patient_id=pt.id AND ct.professional_id='.(int)$professional:'';
    $items=rows("SELECT pt.id,pt.name,pt.phone,(SELECT MAX(a.start_at) FROM dt_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.status='completed') last_at FROM dt_patients pt$join WHERE pt.tenant_id=? AND pt.status='active' AND NOT EXISTS (SELECT 1 FROM dt_appointments f WHERE f.tenant_id=pt.tenant_id AND f.patient_id=pt.id AND f.status IN ('scheduled','confirmed') AND f.start_at>=UTC_TIMESTAMP()) HAVING last_at IS NOT NULL AND last_at<? ORDER BY last_at LIMIT 500",[$t,$limit]);
    foreach ($items as &$i) $i['days']=intdiv(time()-strtotime($i['last_at'].' UTC'),86400);
    return $items;
}
function alertList(array $c): array {
    $t=$c['tenant_id']; $s=tenantSettings($t); $today=today($c); $alerts=[];
    $plus=fn(int $days)=>(new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
    if (can($c,'finance.read')) {
        foreach (rows('SELECT r.id,r.description,r.due_date,r.amount,r.discount,pt.name patient_name,(SELECT COALESCE(SUM(p.amount),0) FROM dt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM dt_receivables r JOIN dt_patients pt ON pt.tenant_id=r.tenant_id AND pt.id=r.patient_id WHERE r.tenant_id=? AND r.canceled_at IS NULL AND r.due_date<? ORDER BY r.due_date LIMIT 200',[$t,$today]) as $r) {
            $bal=dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']); if ($bal<=0) continue;
            $alerts[]=['key'=>'receivable_overdue:'.$r['id'],'type'=>'receivable_overdue','severity'=>'high','title'=>'Conta vencida: '.$r['patient_name'],'text'=>$r['description'].' · venceu em '.brDate($r['due_date']).' · saldo '.moneyLabel($bal).'.','link'=>'financeiro'];
        }
        foreach (rows('SELECT id,description,due_date,amount FROM dt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on IS NULL AND due_date<?',[$t,$today]) as $e)
            $alerts[]=['key'=>'expense_overdue:'.$e['id'],'type'=>'expense_overdue','severity'=>'medium','title'=>'Despesa vencida','text'=>$e['description'].' · '.brDate($e['due_date']).' · '.moneyLabel(dbCents($e['amount'])).'.','link'=>'financeiro'];
    }
    if (can($c,'clinical.read') && $c['is_professional']) {
        foreach (returnsDue($c,(int)$c['id']) as $p)
            $alerts[]=['key'=>'return_due:'.$p['id'].':'.substr($p['last_at'],0,10),'type'=>'return_due','severity'=>'low','title'=>'Retorno periódico sem agendamento: '.$p['name'],'text'=>'Última visita em '.utcToLocal($c,$p['last_at'])->format('d/m/Y').' ('.$p['days'].' dias).','link'=>'paciente/'.$p['id']];
    }
    if (can($c,'treatment.read')) {
        foreach (rows("SELECT q.id,q.number,q.valid_until,pt.name FROM dt_quotes q JOIN dt_patients pt ON pt.tenant_id=q.tenant_id AND pt.id=q.patient_id WHERE q.tenant_id=? AND q.status='presented' AND q.valid_until BETWEEN ? AND ?",[$t,$today,$plus(7)]) as $q)
            $alerts[]=['key'=>'quote_expiring:'.$q['id'],'type'=>'quote_expiring','severity'=>'medium','title'=>'Orçamento perto da validade: '.$q['name'],'text'=>'Orçamento nº '.$q['number'].' vale até '.brDate($q['valid_until']).'.','link'=>'orcamentos'];
        foreach (rows("SELECT tp.id,tp.patient_id,pt.name,COUNT(*) n FROM dt_plan_items i JOIN dt_treatment_plans tp ON tp.tenant_id=i.tenant_id AND tp.id=i.plan_id JOIN dt_patients pt ON pt.tenant_id=tp.tenant_id AND pt.id=tp.patient_id WHERE i.tenant_id=? AND i.status='accepted' AND tp.status IN ('accepted','in_progress') AND NOT EXISTS (SELECT 1 FROM dt_appointments a WHERE a.tenant_id=tp.tenant_id AND a.patient_id=tp.patient_id AND a.status IN ('scheduled','confirmed') AND a.start_at>=UTC_TIMESTAMP()) GROUP BY tp.id,tp.patient_id,pt.name LIMIT 50",[$t]) as $p)
            $alerts[]=['key'=>'treatment_pending:'.$p['id'].':'.$p['n'],'type'=>'treatment_pending','severity'=>'medium','title'=>'Tratamento aceito sem horário: '.$p['name'],'text'=>$p['n'].' procedimento(s) aceito(s) aguardando execução e sem agendamento futuro.','link'=>'plano/'.$p['id']];
    }
    if (can($c,'inventory.read')) {
        foreach (array_filter(array_map(fn($i)=>inventoryRow($c,$i),rows('SELECT * FROM dt_inventory_items WHERE tenant_id=? AND active=1',[$t])),fn($i)=>$i['below_min'] || $i['expired_lots'] || $i['expiring_lots']) as $i)
            $alerts[]=['key'=>'stock:'.$i['id'].':'.(int)$i['below_min'].$i['expired_lots'].$i['expiring_lots'].':'.$i['quantity'],'type'=>'stock','severity'=>$i['expired_lots']||$i['below_min']?'high':'medium','title'=>'Estoque: '.$i['name'],'text'=>implode(' · ',array_filter([$i['below_min']?'abaixo do mínimo ('.str_replace('.',',',rtrim(rtrim($i['quantity'],'0'),'.')).' '.$i['unit'].')':'',$i['expired_lots']?$i['expired_lots'].' lote(s) vencido(s) com saldo':'',$i['expiring_lots']?$i['expiring_lots'].' lote(s) vencendo':''])).'.','link'=>'estoque'];
    }
    if (can($c,'insurance.manage')) {
        foreach (rows("SELECT a.id,a.valid_until,pt.name,i.name insurer FROM dt_insurance_authorizations a JOIN dt_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id JOIN dt_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id WHERE a.tenant_id=? AND a.status='active' AND a.valid_until BETWEEN ? AND ?",[$t,$today,$plus(7)]) as $a)
            $alerts[]=['key'=>'authorization_expiring:'.$a['id'],'type'=>'authorization_expiring','severity'=>'medium','title'=>'Autorização de convênio vencendo: '.$a['name'],'text'=>$a['insurer'].' · válida até '.brDate($a['valid_until']).'.','link'=>'convenios'];
    }
    if (can($c,'clinical.read') && $c['is_professional']) {
        foreach (rows("SELECT e.patient_id,pt.name,MAX(e.next_return_on) next_on FROM dt_ortho_events e JOIN dt_patients pt ON pt.tenant_id=e.tenant_id AND pt.id=e.patient_id JOIN dt_care_team ct ON ct.tenant_id=e.tenant_id AND ct.patient_id=e.patient_id AND ct.professional_id=? WHERE e.tenant_id=? GROUP BY e.patient_id,pt.name HAVING next_on IS NOT NULL AND next_on<=?",[$c['id'],$t,$plus(7)]) as $o)
            if (!scalar("SELECT 1 FROM dt_appointments WHERE tenant_id=? AND patient_id=? AND status IN ('scheduled','confirmed') AND start_at>=UTC_TIMESTAMP() LIMIT 1",[$t,$o['patient_id']]))
                $alerts[]=['key'=>'ortho_return:'.$o['patient_id'].':'.$o['next_on'],'type'=>'ortho_return','severity'=>'medium','title'=>'Manutenção ortodôntica sem horário: '.$o['name'],'text'=>'Retorno previsto para '.brDate($o['next_on']).'.','link'=>'paciente/'.$o['patient_id'].'/ortodontia'];
    }
    if (can($c,'schedule.read')) {
        foreach (rows("SELECT id,name,maintenance_until,next_maintenance_on FROM dt_resources WHERE tenant_id=? AND kind='equipment' AND active=1 AND (next_maintenance_on<=? OR maintenance_until>=?)",[$t,$plus((int)$s['alert_days_maintenance']),$today]) as $r) {
            $now=$r['maintenance_until'] && $r['maintenance_until']>=$today;
            $alerts[]=['key'=>'maintenance:'.$r['id'].':'.($r['next_maintenance_on']??'').':'.($r['maintenance_until']??''),'type'=>'maintenance','severity'=>$now?'medium':'low','title'=>($now?'Equipamento em manutenção: ':'Manutenção programada: ').$r['name'],'text'=>$now?'Indisponível até '.brDate($r['maintenance_until']).'.':'Próxima manutenção em '.brDate($r['next_maintenance_on']).'.','link'=>'configuracoes'];
        }
    }
    $dismissed=array_flip(array_map('strval',query('SELECT alert_key FROM dt_alert_dismissals WHERE tenant_id=?',[$t])->fetchAll(\PDO::FETCH_COLUMN)));
    $out=[]; $seen=[];
    foreach ($alerts as $a) { if (isset($dismissed[$a['key']]) || isset($seen[$a['key']])) continue; $seen[$a['key']]=true; $out[]=$a; }
    usort($out,fn($x,$y)=>['high'=>0,'medium'=>1,'low'=>2][$x['severity']]<=>['high'=>0,'medium'=>1,'low'=>2][$y['severity']]);
    return $out;
}
function reportData(array $c,string $type,string $from,string $to): array {
    $t=$c['tenant_id']; [$a,$b]=dayBounds($c,$from,$to); $pro=($_GET['professional_id']??'')!==''?integer($_GET['professional_id']):null;
    $pf=$pro?' AND a.professional_id='.(int)$pro:'';
    $needFinance=fn()=>can($c,'finance.read')?null:fail(403,'Sem permissão.','forbidden');
    if ($type==='financial') {
        $needFinance();
        $methods=rows('SELECT method,COUNT(*) n,SUM(amount) total FROM dt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY method ORDER BY total DESC',[$t,$from,$to]);
        $expenses=rows('SELECT category,COUNT(*) n,SUM(amount) total FROM dt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC',[$t,$from,$to]);
        $months=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount-discount) sold FROM dt_receivables WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $cash=rows("SELECT DATE_FORMAT(paid_on,'%Y-%m') month,SUM(amount) received FROM dt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $expM=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount) total FROM dt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month",[$t,$from,$to]);
        $sold=array_sum(array_map(fn($r)=>dbCents($r['sold']),$months)); $received=array_sum(array_map(fn($r)=>dbCents($r['received']),$cash)); $exp=array_sum(array_map(fn($r)=>dbCents($r['total']),$expenses));
        $idx=fn($list,$k)=>array_column(array_map(fn($r)=>['m'=>$r['month'],'v'=>dbCents($r[$k])],$list),'v','m');
        $S=$idx($months,'sold'); $R=$idx($cash,'received'); $E=$idx($expM,'total'); $all=array_unique(array_merge(array_keys($S),array_keys($R),array_keys($E))); sort($all);
        $rows=array_map(fn($m)=>[$m,dec($S[$m]??0),dec($R[$m]??0),dec($E[$m]??0),dec(($S[$m]??0)-($E[$m]??0))],$all);
        return ['title'=>'Receitas, despesas e resultado','columns'=>['Mês','Receitas (competência)','Recebido (caixa)','Despesas (competência)','Resultado (competência)'],'rows'=>$rows,
            'summary'=>['Receitas por competência'=>moneyLabel($sold),'Recebido no caixa'=>moneyLabel($received),'Despesas por competência'=>moneyLabel($exp),'Resultado operacional estimado'=>moneyLabel($sold-$exp)],
            'extra'=>['methods'=>$methods,'expenses'=>$expenses]];
    }
    if ($type==='occupancy') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $pros=rows("SELECT u.id,u.name,m.capacity FROM dt_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='dentist' OR m.is_professional=1)".($pro?' AND u.id='.(int)$pro:'').' ORDER BY u.name',[$t]);
        $rows=[]; $days=[]; for ($d=new \DateTimeImmutable($from); $d->format('Y-m-d')<=$to; $d=$d->modify('+1 day')) $days[]=(int)$d->format('w');
        foreach ($pros as $p) {
            $avail=0; foreach (rows('SELECT weekday,TIME_TO_SEC(TIMEDIFF(end_time,start_time)) secs FROM dt_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$p['id']]) as $h) $avail+=(int)$h['secs']*count(array_filter($days,fn($w)=>$w===(int)$h['weekday']));
            $avail*=max(1,(int)$p['capacity']);
            $s=row("SELECT COALESCE(SUM(CASE WHEN status IN ('scheduled','confirmed','in_progress','completed') THEN TIMESTAMPDIFF(SECOND,start_at,end_at) END),0) booked,SUM(status='completed') done,SUM(status='no_show') noshow,SUM(status='canceled') canceled,COUNT(*) total FROM dt_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status<>'rescheduled' AND start_at>=? AND start_at<?",[$t,$p['id'],$a,$b]);
            $rows[]=[$p['name'],(int)$p['capacity'],round((int)$s['booked']/3600,1),$avail?round((int)$s['booked']/$avail*100,1).'%':'sem jornada',(int)$s['done'],(int)$s['noshow'],(int)$s['total']?round((int)$s['noshow']/(int)$s['total']*100,1).'%':'0%',(int)$s['canceled']];
        }
        $res=rows("SELECT r.name,r.kind,r.capacity,COUNT(a.id) n,COALESCE(SUM(TIMESTAMPDIFF(SECOND,a.start_at,a.end_at)),0) secs FROM dt_resources r LEFT JOIN dt_appointments a ON a.tenant_id=r.tenant_id AND (a.room_id=r.id OR a.equipment_id=r.id) AND a.status IN ('scheduled','confirmed','in_progress','completed') AND a.start_at>=? AND a.start_at<? WHERE r.tenant_id=? AND r.active=1 GROUP BY r.id,r.name,r.kind,r.capacity ORDER BY r.kind,r.name",[$a,$b,$t]);
        return ['title'=>'Ocupação da agenda e faltas','columns'=>['Dentista','Capacidade simultânea','Horas reservadas','Ocupação','Concluídas','Faltas','Taxa de faltas','Canceladas'],'rows'=>$rows,
            'summary'=>['Ocupação considera jornada × capacidade simultânea.'=>''],'extra'=>['resources'=>array_map(fn($r)=>['name'=>$r['name'],'kind'=>$r['kind'],'sessions'=>(int)$r['n'],'hours'=>round((int)$r['secs']/3600,1)],$res)]];
    }
    if ($type==='no_shows') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT a.start_at,pt.name patient_name,u.name professional_name,m.name service_name,a.status FROM dt_appointments a JOIN dt_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id JOIN users u ON u.id=a.professional_id LEFT JOIN dt_procedures m ON m.tenant_id=a.tenant_id AND m.id=a.service_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('no_show','canceled') AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
        $total=(int)scalar("SELECT COUNT(*) FROM dt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $ns=count(array_filter($items,fn($i)=>$i['status']==='no_show'));
        return ['title'=>'Faltas e cancelamentos','columns'=>['Data','Paciente','Dentista','Procedimento','Situação'],'rows'=>array_map(fn($i)=>[utcToLocal($c,$i['start_at'])->format('d/m/Y H:i'),$i['patient_name'],$i['professional_name'],$i['service_name']??'',$i['status']==='no_show'?'Falta':'Cancelada'],$items),
            'summary'=>['Horários agendados no período'=>(string)$total,'Faltas'=>(string)$ns,'Cancelamentos'=>(string)(count($items)-$ns),'Taxa de faltas'=>$total?round($ns/$total*100,1).'%':'0%']];
    }
    if ($type==='production') {
        if (!can($c,'finance.read') && !can($c,'reports')) fail(403,'Sem permissão.','forbidden');
        $pi=$pro?' AND i.done_by='.(int)$pro:'';
        $items=rows("SELECT u.name professional_name,p.name procedure_name,COUNT(*) n,SUM(i.unit_price*i.quantity) total,SUM(p.estimated_cost*i.quantity) cost FROM dt_plan_items i JOIN dt_procedures p ON p.tenant_id=i.tenant_id AND p.id=i.procedure_id JOIN users u ON u.id=i.done_by WHERE i.tenant_id=? AND i.status='done' AND i.done_at>=? AND i.done_at<?$pi GROUP BY u.id,u.name,p.id,p.name ORDER BY u.name,total DESC",[$t,$a,$b]);
        return ['title'=>'Produção por dentista e procedimento','columns'=>['Dentista','Procedimento','Executados','Valor (preço do plano)','Custo estimado'],'rows'=>array_map(fn($r)=>[$r['professional_name'],$r['procedure_name'],(int)$r['n'],dec(dbCents($r['total'])),dec(dbCents($r['cost']))],$items),
            'summary'=>['Procedimentos executados'=>(string)array_sum(array_column($items,'n')),'Valor produzido'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['total']),$items))),'Custo estimado (cadastro)'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['cost']),$items)))]];
    }
    if ($type==='pending_treatments') {
        if (!can($c,'treatment.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT pt.name patient_name,tp.title,p.name procedure_name,i.tooth,i.status,i.unit_price*i.quantity total,(SELECT MIN(a.start_at) FROM dt_appointments a WHERE a.tenant_id=tp.tenant_id AND a.patient_id=tp.patient_id AND a.status IN ('scheduled','confirmed') AND a.start_at>=UTC_TIMESTAMP()) next_at FROM dt_plan_items i JOIN dt_treatment_plans tp ON tp.tenant_id=i.tenant_id AND tp.id=i.plan_id JOIN dt_patients pt ON pt.tenant_id=tp.tenant_id AND pt.id=tp.patient_id JOIN dt_procedures p ON p.tenant_id=i.tenant_id AND p.id=i.procedure_id WHERE i.tenant_id=? AND i.status IN ('planned','accepted') AND tp.status NOT IN ('canceled','completed') ORDER BY i.status DESC,pt.name LIMIT 2000",[$t]);
        return ['title'=>'Tratamentos pendentes','columns'=>['Paciente','Plano','Procedimento','Dente','Situação','Valor','Próximo horário'],'rows'=>array_map(fn($r)=>[$r['patient_name'],$r['title'],$r['procedure_name'],$r['tooth']??'',$r['status']==='accepted'?'Aceito, a executar':'Planejado (sem aceite)',dec(dbCents($r['total'])),$r['next_at']?utcToLocal($c,$r['next_at'])->format('d/m/Y H:i'):'sem horário'],$items),
            'summary'=>['Aceitos a executar'=>(string)count(array_filter($items,fn($r)=>$r['status']==='accepted')),'Planejados sem aceite'=>(string)count(array_filter($items,fn($r)=>$r['status']==='planned')),'Valor aceito a executar'=>moneyLabel(array_sum(array_map(fn($r)=>$r['status']==='accepted'?dbCents($r['total']):0,$items)))]];
    }
    if ($type==='quotes') {
        if (!can($c,'treatment.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT q.number,q.status,q.subtotal,q.discount,q.accepted_total,q.created_at,q.accepted_at,pt.name patient_name FROM dt_quotes q JOIN dt_patients pt ON pt.tenant_id=q.tenant_id AND pt.id=q.patient_id WHERE q.tenant_id=? AND q.created_at>=? AND q.created_at<? ORDER BY q.number',[$t,$a,$b]);
        $presented=array_filter($items,fn($q)=>$q['status']!=='draft' && $q['status']!=='canceled'); $acc=array_filter($items,fn($q)=>in_array($q['status'],['accepted','partially_accepted'],true));
        return ['title'=>'Orçamentos e aceites','columns'=>['Nº','Paciente','Criado','Situação','Valor orçado','Aceito'],'rows'=>array_map(fn($q)=>[(int)$q['number'],$q['patient_name'],utcToLocal($c,$q['created_at'])->format('d/m/Y'),QUOTE_STATUS[$q['status']],dec(dbCents($q['subtotal'])-dbCents($q['discount'])),$q['accepted_total']!==null?dec(dbCents($q['accepted_total'])):''],$items),
            'summary'=>['Orçamentos apresentados'=>(string)count($presented),'Aceitos (total ou parcial)'=>(string)count($acc),'Taxa de aceite'=>$presented?round(count($acc)/count($presented)*100,1).'%':'0%','Valor aceito'=>moneyLabel(array_sum(array_map(fn($q)=>dbCents((string)$q['accepted_total']),$acc)))]];
    }
    if ($type==='inventory') {
        if (!can($c,'inventory.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT i.name,i.unit,m.kind,SUM(m.quantity) qty,SUM(m.quantity*m.unit_cost) cost,COUNT(*) n FROM dt_stock_movements m JOIN dt_inventory_items i ON i.tenant_id=m.tenant_id AND i.id=m.item_id WHERE m.tenant_id=? AND m.kind IN ('consume','discard') AND m.created_at>=? AND m.created_at<? GROUP BY i.id,i.name,i.unit,m.kind ORDER BY i.name",[$t,$a,$b]);
        $neg=(int)scalar('SELECT COUNT(*) FROM dt_stock_movements WHERE tenant_id=? AND negative_authorized=1 AND created_at>=? AND created_at<?',[$t,$a,$b]);
        return ['title'=>'Consumo e perdas de estoque','columns'=>['Item','Tipo','Movimentações','Quantidade','Custo estimado'],'rows'=>array_map(fn($r)=>[$r['name'],$r['kind']==='consume'?'Consumo':'Descarte/perda',(int)$r['n'],decQty(-dbQty($r['qty'])).' '.$r['unit'],dec((int)round(-(float)$r['cost']*100))],$items),
            'summary'=>['Saídas com saldo negativo autorizado no período'=>(string)$neg]];
    }
    if ($type==='insurance') {
        if (!can($c,'insurance.manage') && !can($c,'finance.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT i.name insurer,a.billing_status,COUNT(*) n,SUM(a.amount) amount,SUM(a.paid_amount) paid FROM dt_insurance_authorizations a JOIN dt_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id WHERE a.tenant_id=? AND a.valid_from BETWEEN ? AND ? GROUP BY i.id,i.name,a.billing_status ORDER BY i.name',[$t,$from,$to]);
        return ['title'=>'Convênios: autorizações e repasses','columns'=>['Convênio','Faturamento','Autorizações','Valor autorizado','Valor recebido'],'rows'=>array_map(fn($r)=>[$r['insurer'],BILLING_STATUS[$r['billing_status']],(int)$r['n'],dec(dbCents($r['amount'])),dec(dbCents($r['paid']))],$items),
            'summary'=>['Valor autorizado'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['amount']),$items))),'Valor recebido'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['paid']),$items)))]];
    }
    if ($type==='patients') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden');
        $active=(int)scalar("SELECT COUNT(DISTINCT patient_id) FROM dt_treatment_plans WHERE tenant_id=? AND status IN ('accepted','in_progress')",[$t]);
        $attended=(int)scalar("SELECT COUNT(DISTINCT patient_id) FROM dt_appointments WHERE tenant_id=? AND status='completed' AND start_at>=? AND start_at<?",[$t,$a,$b]);
        $new=(int)scalar('SELECT COUNT(*) FROM dt_patients WHERE tenant_id=? AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $items=rows("SELECT pt.name,COUNT(*) n,MAX(a.start_at) last_at FROM dt_appointments a JOIN dt_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY pt.id,pt.name ORDER BY n DESC LIMIT 500",[$t,$a,$b]);
        return ['title'=>'Pacientes ativos e atendidos','columns'=>['Paciente','Atendimentos no período','Último atendimento'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],utcToLocal($c,$r['last_at'])->format('d/m/Y')],$items),
            'summary'=>['Pacientes em tratamento (plano aceito ou em execução)'=>(string)$active,'Pacientes atendidos no período'=>(string)$attended,'Novos cadastros no período'=>(string)$new]];
    }
    if ($type==='returns') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $done=rows("SELECT a.patient_id,a.start_at,(SELECT COUNT(*) FROM dt_appointments p WHERE p.tenant_id=a.tenant_id AND p.patient_id=a.patient_id AND p.status='completed' AND p.start_at<a.start_at) previous FROM dt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $returns=count(array_filter($done,fn($x)=>(int)$x['previous']>0)); $due=returnsDue($c,$pro);
        return ['title'=>'Retornos periódicos','columns'=>['Paciente sem retorno agendado','Última visita','Dias desde a última visita'],'rows'=>array_map(fn($r)=>[$r['name'],utcToLocal($c,$r['last_at'])->format('d/m/Y'),$r['days']],$due),
            'summary'=>['Atendimentos no período'=>(string)count($done),'Primeiras visitas'=>(string)(count($done)-$returns),'Retornos realizados'=>(string)$returns,'Pacientes com retorno vencido'=>(string)count($due)]];
    }
    if ($type==='receivables') {
        $needFinance(); require_once __DIR__.'/Finance.php';
        $items=array_values(array_filter(receivableRows($c,'r.canceled_at IS NULL',[]),fn($r)=>!in_array($r['state'],['paid','canceled'],true)));
        $labels=['open'=>'Em aberto','partial'=>'Parcial','overdue'=>'Vencido','partial_overdue'=>'Parcial vencido'];
        return ['title'=>'Recebíveis em aberto','columns'=>['Paciente','Descrição','Vencimento','Valor líquido','Pago','Saldo','Situação'],'rows'=>array_map(fn($r)=>[$r['patient_name'],$r['description'],brDate($r['due_date']),dec(dbCents($r['amount'])-dbCents($r['discount'])),dec(dbCents($r['paid'])),$r['balance'],$labels[$r['state']]??$r['state']],$items),
            'summary'=>['Saldo a receber'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['balance']),$items)))]];
    }
    fail(404,'Relatório não encontrado.','not_found');
}
function reportsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='dashboard' && $method==='GET') {
        if (!can($c,'dashboard')) fail(403,'Sem permissão.','forbidden');
        if (can($c,'treatment.read')) write($c,fn()=>expireQuotes($c));
        $today=today($c); [$a,$b]=dayBounds($c,$today,$today); $data=['today'=>$today,'metrics'=>[]];
        if (can($c,'schedule.read')) {
            $pf=(!isManager($c) && $c['role']==='dentist')?' AND a.professional_id='.(int)$c['id']:'';
            $data['today_items']=rows("SELECT a.id,a.start_at,a.end_at,a.status,a.patient_id,pt.name patient_name,m.name service_name,u.name professional_name,r.name room_name,e.name equipment_name FROM dt_appointments a LEFT JOIN dt_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id LEFT JOIN dt_procedures m ON m.tenant_id=a.tenant_id AND m.id=a.service_id JOIN users u ON u.id=a.professional_id LEFT JOIN dt_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id LEFT JOIN dt_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
            $data['metrics']['today']=count($data['today_items']);
            $data['metrics']['unconfirmed']=(int)scalar("SELECT COUNT(*) FROM dt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='scheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,now(),gmdate('Y-m-d H:i:s',time()+2*86400)]);
            [$wa]=dayBounds($c,(new \DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d'),$today);
            $data['metrics']['no_shows_30d']=(int)scalar("SELECT COUNT(*) FROM dt_appointments a WHERE a.tenant_id=? AND a.status='no_show' AND a.start_at>=? AND a.start_at<?$pf",[$t,$wa,$b]);
        }
        if (can($c,'clinical.read') && $c['is_professional']) {
            $data['metrics']['my_patients']=(int)scalar('SELECT COUNT(*) FROM dt_care_team WHERE tenant_id=? AND professional_id=?',[$t,$c['id']]);
            $data['metrics']['returns_due']=count(returnsDue($c,(int)$c['id']));
        }
        if (can($c,'treatment.read')) {
            $data['metrics']['accepted_pending']=(int)scalar("SELECT COUNT(*) FROM dt_plan_items i JOIN dt_treatment_plans tp ON tp.tenant_id=i.tenant_id AND tp.id=i.plan_id WHERE i.tenant_id=? AND i.status='accepted' AND tp.status IN ('accepted','in_progress')",[$t]);
            $data['metrics']['open_quotes']=(int)scalar("SELECT COUNT(*) FROM dt_quotes WHERE tenant_id=? AND status='presented'",[$t]);
        }
        if (can($c,'inventory.read')) $data['metrics']['stock_alerts']=count(array_filter(array_map(fn($i)=>inventoryRow($c,$i),rows('SELECT * FROM dt_inventory_items WHERE tenant_id=? AND active=1',[$t])),fn($i)=>$i['below_min'] || $i['expired_lots'] || $i['expiring_lots']));
        if (can($c,'finance.read')) {
            [$from,$to]=period($c,$_GET);
            $data['metrics']['received_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM dt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
            $data['metrics']['received_today_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM dt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on=?',[$t,$today]));
            $open=rows('SELECT r.amount,r.discount,r.due_date,(SELECT COALESCE(SUM(p.amount),0) FROM dt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM dt_receivables r WHERE r.tenant_id=? AND r.canceled_at IS NULL',[$t]);
            $data['metrics']['open_cents']=0; $data['metrics']['overdue_cents']=0;
            foreach ($open as $r) { $bal=max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])); $data['metrics']['open_cents']+=$bal; if ($r['due_date']<$today) $data['metrics']['overdue_cents']+=$bal; }
            $data['period']=['from'=>$from,'to'=>$to];
        }
        if (can($c,'patients.read')) $data['metrics']['active_patients']=(int)scalar("SELECT COUNT(*) FROM dt_patients WHERE tenant_id=? AND status='active'",[$t]);
        $alerts=alertList($c); $data['alerts']=array_slice($alerts,0,8); $data['alerts_total']=count($alerts);
        $data['access']=access($t);
        return $data;
    }
    if ($route==='alerts' && $method==='GET') return ['items'=>alertList($c)];
    if ($route==='alerts/dismiss' && $method==='POST') {
        $d=body(); $key=text($d,'key',3,160); $state=choice($d['state']??'dismissed',['dismissed','resolved']);
        $visible=array_column(alertList($c),'key'); if (!in_array($key,$visible,true)) fail(404,'Alerta não encontrado ou já resolvido.','not_found');
        return write($c,function() use($c,$t,$key,$state) { query('INSERT IGNORE INTO dt_alert_dismissals(tenant_id,alert_key,state,actor_id) VALUES (?,?,?,?)',[$t,$key,$state,$c['id']]); trail($c,'alert.'.$state,'alert',null,['key'=>$key]); return ['ok'=>true]; });
    }
    if (preg_match('#^reports/(financial|occupancy|no_shows|production|pending_treatments|quotes|returns|patients|receivables|inventory|insurance)$#',$route,$m) && $method==='GET') {
        if (!can($c,'reports') && !isManager($c)) fail(403,'Sem permissão para relatórios.','forbidden');
        [$from,$to]=period($c,$_GET); $data=reportData($c,$m[1],$from,$to);
        $format=choice($_GET['format']??'json',['json','csv','pdf']);
        if ($format==='json') return $data+['from'=>$from,'to'=>$to];
        if (!can($c,'reports.export')) fail(403,'Sem permissão para exportar.','forbidden');
        write($c,fn()=>trail($c,'report.exported','report',null,['type'=>$m[1],'format'=>$format,'from'=>$from,'to'=>$to]));
        $file='dental-'.$m[1].'-'.$from.'-'.$to;
        if ($format==='csv') csvFile($data['columns'],$data['rows'],$file.'.csv');
        $html='<h1>'.esc($data['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Período '.esc(brDate($from)).' a '.esc(brDate($to)).' · Gerado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p>';
        if ($data['summary']) { $html.='<table>'; foreach ($data['summary'] as $k=>$v) $html.='<tr><th>'.esc($k).'</th><td class="right">'.esc($v).'</td></tr>'; $html.='</table><br>'; }
        $html.='<table><thead><tr>'; foreach ($data['columns'] as $col) $html.='<th>'.esc($col).'</th>'; $html.='</tr></thead><tbody>';
        foreach ($data['rows'] as $r) { $html.='<tr>'; foreach ($r as $v) $html.='<td>'.esc($v).'</td>'; $html.='</tr>'; }
        if (!$data['rows']) $html.='<tr><td colspan="'.count($data['columns']).'">Sem dados no período.</td></tr>';
        $html.='</tbody></table><p class="muted" style="margin-top:18px">Relatório gerencial. Não substitui escrituração contábil ou fiscal oficial. Não contém conteúdo clínico.</p>';
        sendFile(pdfBytes($html,count($data['columns'])>5),'application/pdf',$file.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
