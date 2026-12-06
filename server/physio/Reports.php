<?php
declare(strict_types=1);
// Painel, alertas e relatórios gerenciais do Physio. Relatórios não contêm conteúdo clínico e não substituem contabilidade oficial.
namespace VC\PH;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Packages.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice};

function alertList(array $c): array {
    $t=$c['tenant_id']; $s=tenantSettings($t); $today=today($c); $alerts=[];
    $plus=fn(int $days)=>(new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
    if (can($c,'finance.read')) {
        foreach (rows('SELECT r.id,r.description,r.due_date,r.amount,r.discount,pt.name patient_name,(SELECT COALESCE(SUM(p.amount),0) FROM ph_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ph_receivables r JOIN ph_patients pt ON pt.tenant_id=r.tenant_id AND pt.id=r.patient_id WHERE r.tenant_id=? AND r.canceled_at IS NULL AND r.due_date<? ORDER BY r.due_date LIMIT 200',[$t,$today]) as $r) {
            $bal=dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']); if ($bal<=0) continue;
            $alerts[]=['key'=>'receivable_overdue:'.$r['id'],'type'=>'receivable_overdue','severity'=>'high','title'=>'Conta vencida: '.$r['patient_name'],'text'=>$r['description'].' · venceu em '.brDate($r['due_date']).' · saldo '.moneyLabel($bal).'.','link'=>'financeiro'];
        }
        foreach (rows('SELECT id,description,due_date,amount FROM ph_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on IS NULL AND due_date<?',[$t,$today]) as $e)
            $alerts[]=['key'=>'expense_overdue:'.$e['id'],'type'=>'expense_overdue','severity'=>'medium','title'=>'Despesa vencida','text'=>$e['description'].' · '.brDate($e['due_date']).' · '.moneyLabel(dbCents($e['amount'])).'.','link'=>'financeiro'];
    }
    if (can($c,'packages.read')) {
        foreach (rows("SELECT k.id,k.name,k.expires_on,k.total_sessions,k.used_sessions,pt.name patient_name FROM ph_patient_packages k JOIN ph_patients pt ON pt.tenant_id=k.tenant_id AND pt.id=k.patient_id WHERE k.tenant_id=? AND k.status='active' AND k.expires_on IS NOT NULL AND k.expires_on<=?",[$t,$plus((int)$s['alert_days_packages'])]) as $k)
            $alerts[]=['key'=>'package_expiring:'.$k['id'].':'.$k['expires_on'],'type'=>'package_expiring','severity'=>'medium','title'=>'Pacote próximo da validade: '.$k['patient_name'],'text'=>$k['name'].' · '.((int)$k['total_sessions']-(int)$k['used_sessions']).' sessão(ões) restante(s) · validade '.brDate($k['expires_on']).'.','link'=>'pacotes'];
        foreach (rows("SELECT a.id,a.authorization_number,a.valid_until,a.authorized_sessions,a.used_sessions,pt.name patient_name,i.name insurer_name FROM ph_authorizations a JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id JOIN ph_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id WHERE a.tenant_id=? AND a.status='active' AND (a.valid_until<=? OR a.authorized_sessions-a.used_sessions<=2)",[$t,$plus((int)$s['alert_days_authorizations'])]) as $a)
            $alerts[]=['key'=>'authorization:'.$a['id'].':'.$a['valid_until'].':'.$a['used_sessions'],'type'=>'authorization','severity'=>$a['valid_until']<$today?'high':'medium','title'=>'Autorização de convênio: '.$a['patient_name'],'text'=>$a['insurer_name'].' nº '.$a['authorization_number'].' · '.((int)$a['authorized_sessions']-(int)$a['used_sessions']).' sessão(ões) restante(s) · válida até '.brDate($a['valid_until']).'.','link'=>'pacotes'];
    }
    if (can($c,'clinical.read') && $c['is_professional'] || isManager($c)) {
        $pf=isManager($c)?'':' AND tp.professional_id='.(int)$c['id'];
        foreach (rows("SELECT tp.id,tp.title,tp.reassessment_on,tp.patient_id,pt.name patient_name FROM ph_treatment_plans tp JOIN ph_patients pt ON pt.tenant_id=tp.tenant_id AND pt.id=tp.patient_id WHERE tp.tenant_id=? AND tp.status='active' AND tp.reassessment_on IS NOT NULL AND tp.reassessment_on<=?$pf",[$t,$plus(7)]) as $p)
            $alerts[]=['key'=>'reassessment:'.$p['id'].':'.$p['reassessment_on'],'type'=>'reassessment','severity'=>$p['reassessment_on']<$today?'high':'low','title'=>'Reavaliação prevista: '.$p['patient_name'],'text'=>$p['title'].' · reavaliação em '.brDate($p['reassessment_on']).'.','link'=>'paciente/'.$p['patient_id']];
    }
    if (can($c,'schedule.read')) {
        foreach (rows("SELECT id,name,maintenance_until,next_maintenance_on FROM ph_resources WHERE tenant_id=? AND kind='equipment' AND active=1 AND (next_maintenance_on<=? OR maintenance_until>=?)",[$t,$plus((int)$s['alert_days_maintenance']),$today]) as $r) {
            $now=$r['maintenance_until'] && $r['maintenance_until']>=$today;
            $alerts[]=['key'=>'maintenance:'.$r['id'].':'.($r['next_maintenance_on']??'').':'.($r['maintenance_until']??''),'type'=>'maintenance','severity'=>$now?'medium':'low','title'=>($now?'Equipamento em manutenção: ':'Manutenção programada: ').$r['name'],'text'=>$now?'Indisponível até '.brDate($r['maintenance_until']).'.':'Próxima manutenção em '.brDate($r['next_maintenance_on']).'.','link'=>'configuracoes'];
        }
    }
    $dismissed=array_flip(array_map('strval',query('SELECT alert_key FROM ph_alert_dismissals WHERE tenant_id=?',[$t])->fetchAll(\PDO::FETCH_COLUMN)));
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
        $methods=rows('SELECT method,COUNT(*) n,SUM(amount) total FROM ph_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY method ORDER BY total DESC',[$t,$from,$to]);
        $expenses=rows('SELECT category,COUNT(*) n,SUM(amount) total FROM ph_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC',[$t,$from,$to]);
        $months=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount-discount) sold FROM ph_receivables WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $cash=rows("SELECT DATE_FORMAT(paid_on,'%Y-%m') month,SUM(amount) received FROM ph_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $expM=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount) total FROM ph_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month",[$t,$from,$to]);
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
        $pros=rows("SELECT u.id,u.name,m.capacity FROM ph_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='professional' OR m.is_professional=1)".($pro?' AND u.id='.(int)$pro:'').' ORDER BY u.name',[$t]);
        $rows=[]; $days=[]; for ($d=new \DateTimeImmutable($from); $d->format('Y-m-d')<=$to; $d=$d->modify('+1 day')) $days[]=(int)$d->format('w');
        foreach ($pros as $p) {
            $avail=0; foreach (rows('SELECT weekday,TIME_TO_SEC(TIMEDIFF(end_time,start_time)) secs FROM ph_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$p['id']]) as $h) $avail+=(int)$h['secs']*count(array_filter($days,fn($w)=>$w===(int)$h['weekday']));
            $avail*=max(1,(int)$p['capacity']);
            $s=row("SELECT COALESCE(SUM(CASE WHEN status IN ('scheduled','confirmed','in_progress','completed') THEN TIMESTAMPDIFF(SECOND,start_at,end_at) END),0) booked,SUM(status='completed') done,SUM(status='no_show') noshow,SUM(status='canceled') canceled,COUNT(*) total FROM ph_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status<>'rescheduled' AND start_at>=? AND start_at<?",[$t,$p['id'],$a,$b]);
            $rows[]=[$p['name'],(int)$p['capacity'],round((int)$s['booked']/3600,1),$avail?round((int)$s['booked']/$avail*100,1).'%':'sem jornada',(int)$s['done'],(int)$s['noshow'],(int)$s['total']?round((int)$s['noshow']/(int)$s['total']*100,1).'%':'0%',(int)$s['canceled']];
        }
        $res=rows("SELECT r.name,r.kind,r.capacity,COUNT(a.id) n,COALESCE(SUM(TIMESTAMPDIFF(SECOND,a.start_at,a.end_at)),0) secs FROM ph_resources r LEFT JOIN ph_appointments a ON a.tenant_id=r.tenant_id AND (a.room_id=r.id OR a.equipment_id=r.id) AND a.status IN ('scheduled','confirmed','in_progress','completed') AND a.start_at>=? AND a.start_at<? WHERE r.tenant_id=? AND r.active=1 GROUP BY r.id,r.name,r.kind,r.capacity ORDER BY r.kind,r.name",[$a,$b,$t]);
        return ['title'=>'Ocupação da agenda e faltas','columns'=>['Fisioterapeuta','Capacidade simultânea','Horas reservadas','Ocupação','Concluídas','Faltas','Taxa de faltas','Canceladas'],'rows'=>$rows,
            'summary'=>['Ocupação considera jornada × capacidade simultânea.'=>''],'extra'=>['resources'=>array_map(fn($r)=>['name'=>$r['name'],'kind'=>$r['kind'],'sessions'=>(int)$r['n'],'hours'=>round((int)$r['secs']/3600,1)],$res)]];
    }
    if ($type==='no_shows') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT a.start_at,pt.name patient_name,u.name professional_name,m.name modality_name,a.status FROM ph_appointments a JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id JOIN users u ON u.id=a.professional_id LEFT JOIN ph_modalities m ON m.tenant_id=a.tenant_id AND m.id=a.modality_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('no_show','canceled') AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
        $total=(int)scalar("SELECT COUNT(*) FROM ph_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $ns=count(array_filter($items,fn($i)=>$i['status']==='no_show'));
        return ['title'=>'Faltas e cancelamentos','columns'=>['Data','Paciente','Fisioterapeuta','Modalidade','Situação'],'rows'=>array_map(fn($i)=>[utcToLocal($c,$i['start_at'])->format('d/m/Y H:i'),$i['patient_name'],$i['professional_name'],$i['modality_name']??'',$i['status']==='no_show'?'Falta':'Cancelada'],$items),
            'summary'=>['Sessões agendadas no período'=>(string)$total,'Faltas'=>(string)$ns,'Cancelamentos'=>(string)(count($items)-$ns),'Taxa de faltas'=>$total?round($ns/$total*100,1).'%':'0%']];
    }
    if ($type==='sessions') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT u.name professional_name,COALESCE(m.name,'Sem modalidade') modality_name,COUNT(*) n,SUM(a.patient_package_id IS NOT NULL) by_package,SUM(a.authorization_id IS NOT NULL) by_insurance FROM ph_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN ph_modalities m ON m.tenant_id=a.tenant_id AND m.id=a.modality_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY u.id,u.name,m.id,m.name ORDER BY u.name,n DESC",[$t,$a,$b]);
        return ['title'=>'Sessões realizadas','columns'=>['Fisioterapeuta','Modalidade','Realizadas','Via pacote','Via convênio','Avulsas'],'rows'=>array_map(fn($r)=>[$r['professional_name'],$r['modality_name'],(int)$r['n'],(int)$r['by_package'],(int)$r['by_insurance'],(int)$r['n']-(int)$r['by_package']-(int)$r['by_insurance']],$items),
            'summary'=>['Total de sessões realizadas'=>(string)array_sum(array_column($items,'n'))]];
    }
    if ($type==='patients') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden');
        $active=(int)scalar("SELECT COUNT(DISTINCT patient_id) FROM ph_treatment_plans WHERE tenant_id=? AND status='active'",[$t]);
        $attended=(int)scalar("SELECT COUNT(DISTINCT patient_id) FROM ph_appointments WHERE tenant_id=? AND status='completed' AND start_at>=? AND start_at<?",[$t,$a,$b]);
        $new=(int)scalar('SELECT COUNT(*) FROM ph_patients WHERE tenant_id=? AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $items=rows("SELECT pt.name,COUNT(*) n,MAX(a.start_at) last_at FROM ph_appointments a JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY pt.id,pt.name ORDER BY n DESC LIMIT 500",[$t,$a,$b]);
        return ['title'=>'Pacientes ativos e atendidos','columns'=>['Paciente','Sessões no período','Última sessão'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],utcToLocal($c,$r['last_at'])->format('d/m/Y')],$items),
            'summary'=>['Pacientes com plano ativo'=>(string)$active,'Pacientes atendidos no período'=>(string)$attended,'Novos cadastros no período'=>(string)$new]];
    }
    if ($type==='discharges') {
        if (!can($c,'clinical.read') && !isManager($c)) fail(403,'Sem permissão.','forbidden');
        $where=isManager($c)?'':' AND tp.professional_id='.(int)$c['id'];
        $items=rows("SELECT tp.ended_on,tp.status,tp.title,tp.planned_sessions,pt.name patient_name,u.name professional_name,(SELECT COUNT(*) FROM ph_sessions s WHERE s.tenant_id=tp.tenant_id AND s.plan_id=tp.id AND s.status='final') done FROM ph_treatment_plans tp JOIN ph_patients pt ON pt.tenant_id=tp.tenant_id AND pt.id=tp.patient_id JOIN users u ON u.id=tp.professional_id WHERE tp.tenant_id=? AND tp.status IN ('completed','closed') AND tp.ended_on BETWEEN ? AND ?$where ORDER BY tp.ended_on",[$t,$from,$to]);
        $alta=count(array_filter($items,fn($i)=>$i['status']==='completed'));
        return ['title'=>'Altas e encerramentos','columns'=>['Data','Paciente','Plano','Fisioterapeuta','Tipo','Sessões realizadas / previstas'],'rows'=>array_map(fn($i)=>[brDate($i['ended_on']),$i['patient_name'],$i['title'],$i['professional_name'],$i['status']==='completed'?'Alta':'Interrupção',$i['done'].'/'.$i['planned_sessions']],$items),
            'summary'=>['Altas'=>(string)$alta,'Interrupções'=>(string)(count($items)-$alta)]];
    }
    if ($type==='receivables') {
        $needFinance(); require_once __DIR__.'/Finance.php';
        $items=array_values(array_filter(receivableRows($c,'r.canceled_at IS NULL',[]),fn($r)=>!in_array($r['state'],['paid','canceled'],true)));
        $labels=['open'=>'Em aberto','partial'=>'Parcial','overdue'=>'Vencido','partial_overdue'=>'Parcial vencido'];
        return ['title'=>'Recebíveis em aberto','columns'=>['Paciente','Descrição','Vencimento','Valor líquido','Pago','Saldo','Situação'],'rows'=>array_map(fn($r)=>[$r['patient_name'],$r['description'],brDate($r['due_date']),dec(dbCents($r['amount'])-dbCents($r['discount'])),dec(dbCents($r['paid'])),$r['balance'],$labels[$r['state']]??$r['state']],$items),
            'summary'=>['Saldo a receber'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['balance']),$items)))]];
    }
    if ($type==='packages') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        $sold=rows('SELECT k.name,pt.name patient_name,k.purchased_on,k.total_sessions,k.used_sessions,k.price,k.status,k.expires_on FROM ph_patient_packages k JOIN ph_patients pt ON pt.tenant_id=k.tenant_id AND pt.id=k.patient_id WHERE k.tenant_id=? AND k.purchased_on BETWEEN ? AND ? ORDER BY k.purchased_on',[$t,$from,$to]);
        $consumed=(int)scalar('SELECT COALESCE(SUM(quantity),0) FROM ph_package_sessions WHERE tenant_id=? AND patient_package_id IS NOT NULL AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $st=['active'=>'Ativo','completed'=>'Concluído','expired'=>'Vencido','canceled'=>'Cancelado'];
        return ['title'=>'Pacotes vendidos e consumo','columns'=>['Pacote','Paciente','Compra','Sessões usadas','Valor','Validade','Situação'],'rows'=>array_map(fn($k)=>[$k['name'],$k['patient_name'],brDate($k['purchased_on']),$k['used_sessions'].'/'.$k['total_sessions'],dec(dbCents($k['price'])),brDate($k['expires_on']),$st[$k['status']]??$k['status']],$sold),
            'summary'=>['Pacotes vendidos'=>(string)count($sold),'Valor vendido'=>moneyLabel(array_sum(array_map(fn($k)=>dbCents($k['price']),$sold))),'Sessões consumidas no período (líquido)'=>(string)$consumed]];
    }
    if ($type==='insurance') {
        if (!can($c,'packages.read') && !can($c,'finance.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT i.name insurer_name,a.authorization_number,pt.name patient_name,a.authorized_sessions,a.used_sessions,a.session_value,a.valid_until,a.billing_status,a.status FROM ph_authorizations a JOIN ph_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id WHERE a.tenant_id=? AND a.valid_from<=? AND a.valid_until>=? ORDER BY i.name,a.valid_until',[$t,$to,$from]);
        $bs=['pending'=>'A faturar','billed'=>'Faturado','paid'=>'Pago','denied'=>'Glosado','partial'=>'Pago parcial'];
        return ['title'=>'Convênios e autorizações (controle manual, sem TISS)','columns'=>['Convênio','Autorização','Paciente','Usadas / autorizadas','Valor por sessão','Valor realizado','Validade','Faturamento'],
            'rows'=>array_map(fn($r)=>[$r['insurer_name'],$r['authorization_number'],$r['patient_name'],$r['used_sessions'].'/'.$r['authorized_sessions'],dec(dbCents($r['session_value'])),dec(dbCents($r['session_value'])*(int)$r['used_sessions']),brDate($r['valid_until']),$bs[$r['billing_status']]??$r['billing_status']],$items),
            'summary'=>['Valor realizado (estimado)'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['session_value'])*(int)$r['used_sessions'],$items)))]];
    }
    fail(404,'Relatório não encontrado.','not_found');
}
function reportsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='dashboard' && $method==='GET') {
        if (!can($c,'dashboard')) fail(403,'Sem permissão.','forbidden');
        if (can($c,'packages.read')) write($c,fn()=>expirePackages($c));
        $today=today($c); [$a,$b]=dayBounds($c,$today,$today); $data=['today'=>$today,'metrics'=>[]];
        if (can($c,'schedule.read')) {
            $pf=(!isManager($c) && $c['role']==='professional')?' AND a.professional_id='.(int)$c['id']:'';
            $data['today_items']=rows("SELECT a.id,a.start_at,a.end_at,a.status,a.patient_id,pt.name patient_name,m.name modality_name,u.name professional_name,r.name room_name,e.name equipment_name FROM ph_appointments a LEFT JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id LEFT JOIN ph_modalities m ON m.tenant_id=a.tenant_id AND m.id=a.modality_id JOIN users u ON u.id=a.professional_id LEFT JOIN ph_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id LEFT JOIN ph_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
            $data['metrics']['today']=count($data['today_items']);
            $data['metrics']['unconfirmed']=(int)scalar("SELECT COUNT(*) FROM ph_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='scheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,now(),gmdate('Y-m-d H:i:s',time()+2*86400)]);
            [$wa]=dayBounds($c,(new \DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d'),$today);
            $data['metrics']['no_shows_30d']=(int)scalar("SELECT COUNT(*) FROM ph_appointments a WHERE a.tenant_id=? AND a.status='no_show' AND a.start_at>=? AND a.start_at<?$pf",[$t,$wa,$b]);
        }
        if (can($c,'clinical.read') || isManager($c)) {
            $pf=isManager($c)?'':' AND professional_id='.(int)$c['id'];
            $data['metrics']['active_plans']=(int)scalar("SELECT COUNT(*) FROM ph_treatment_plans WHERE tenant_id=? AND status='active'$pf",[$t]);
            $data['metrics']['reassessments_due']=(int)scalar("SELECT COUNT(*) FROM ph_treatment_plans WHERE tenant_id=? AND status='active' AND reassessment_on<=?$pf",[$t,(new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d')]);
        }
        if (can($c,'finance.read')) {
            [$from,$to]=period($c,$_GET);
            $data['metrics']['received_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
            $data['metrics']['received_today_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ph_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on=?',[$t,$today]));
            $open=rows('SELECT r.amount,r.discount,r.due_date,(SELECT COALESCE(SUM(p.amount),0) FROM ph_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ph_receivables r WHERE r.tenant_id=? AND r.canceled_at IS NULL',[$t]);
            $data['metrics']['open_cents']=0; $data['metrics']['overdue_cents']=0;
            foreach ($open as $r) { $bal=max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])); $data['metrics']['open_cents']+=$bal; if ($r['due_date']<$today) $data['metrics']['overdue_cents']+=$bal; }
            $data['period']=['from'=>$from,'to'=>$to];
        }
        if (can($c,'patients.read')) $data['metrics']['active_patients']=(int)scalar("SELECT COUNT(*) FROM ph_patients WHERE tenant_id=? AND status='active'",[$t]);
        $alerts=alertList($c); $data['alerts']=array_slice($alerts,0,8); $data['alerts_total']=count($alerts);
        $data['access']=access($t);
        return $data;
    }
    if ($route==='alerts' && $method==='GET') return ['items'=>alertList($c)];
    if ($route==='alerts/dismiss' && $method==='POST') {
        $d=body(); $key=text($d,'key',3,160); $state=choice($d['state']??'dismissed',['dismissed','resolved']);
        $visible=array_column(alertList($c),'key'); if (!in_array($key,$visible,true)) fail(404,'Alerta não encontrado ou já resolvido.','not_found');
        return write($c,function() use($c,$t,$key,$state) { query('INSERT IGNORE INTO ph_alert_dismissals(tenant_id,alert_key,state,actor_id) VALUES (?,?,?,?)',[$t,$key,$state,$c['id']]); trail($c,'alert.'.$state,'alert',null,['key'=>$key]); return ['ok'=>true]; });
    }
    if (preg_match('#^reports/(financial|occupancy|no_shows|sessions|patients|discharges|receivables|packages|insurance)$#',$route,$m) && $method==='GET') {
        if (!can($c,'reports') && !isManager($c)) fail(403,'Sem permissão para relatórios.','forbidden');
        [$from,$to]=period($c,$_GET); $data=reportData($c,$m[1],$from,$to);
        $format=choice($_GET['format']??'json',['json','csv','pdf']);
        if ($format==='json') return $data+['from'=>$from,'to'=>$to];
        if (!can($c,'reports.export')) fail(403,'Sem permissão para exportar.','forbidden');
        write($c,fn()=>trail($c,'report.exported','report',null,['type'=>$m[1],'format'=>$format,'from'=>$from,'to'=>$to]));
        $file='physio-'.$m[1].'-'.$from.'-'.$to;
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
