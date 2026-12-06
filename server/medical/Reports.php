<?php
declare(strict_types=1);
// Painel, alertas e relatórios administrativos do Medical (sem conteúdo clínico, não substituem contabilidade oficial).
// Relatórios clínicos individuais ficam no prontuário (Clinical.php), restritos à relação assistencial.
namespace VC\MD;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Packages.php';
require_once __DIR__.'/Resources.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice};

/** Pacientes do médico(a) sem consulta futura cuja última consulta realizada passou do prazo padrão de retorno. Dado administrativo, sem conteúdo clínico. */
function returnsDue(array $c,?int $professional=null): array {
    $t=$c['tenant_id']; $days=(int)tenantSettings($t)['default_return_days']; $limit=gmdate('Y-m-d H:i:s',time()-$days*86400);
    $join=$professional?' JOIN md_care_team ct ON ct.tenant_id=pt.tenant_id AND ct.patient_id=pt.id AND ct.professional_id='.(int)$professional:'';
    $items=rows("SELECT pt.id,pt.name,(SELECT MAX(a.start_at) FROM md_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.status='completed') last_at FROM md_patients pt$join WHERE pt.tenant_id=? AND pt.status='active' AND NOT EXISTS (SELECT 1 FROM md_appointments f WHERE f.tenant_id=pt.tenant_id AND f.patient_id=pt.id AND f.start_at>=UTC_TIMESTAMP() AND f.status IN ('scheduled','confirmed')) HAVING last_at IS NOT NULL AND last_at<? ORDER BY last_at LIMIT 500",[$t,$limit]);
    foreach ($items as &$i) $i['days']=intdiv(time()-strtotime($i['last_at'].' UTC'),86400);
    return $items;
}
function alertList(array $c): array {
    $t=$c['tenant_id']; $s=tenantSettings($t); $today=today($c); $alerts=[];
    $plus=fn(int $days)=>(new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
    if (can($c,'finance.read')) {
        foreach (rows('SELECT r.id,r.description,r.due_date,r.amount,r.discount,pt.name patient_name,(SELECT COALESCE(SUM(p.amount),0) FROM md_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM md_receivables r JOIN md_patients pt ON pt.tenant_id=r.tenant_id AND pt.id=r.patient_id WHERE r.tenant_id=? AND r.canceled_at IS NULL AND r.due_date<? ORDER BY r.due_date LIMIT 200',[$t,$today]) as $r) {
            $bal=dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']); if ($bal<=0) continue;
            $alerts[]=['key'=>'receivable_overdue:'.$r['id'],'type'=>'receivable_overdue','severity'=>'high','title'=>'Conta vencida: '.$r['patient_name'],'text'=>$r['description'].' · venceu em '.brDate($r['due_date']).' · saldo '.moneyLabel($bal).'.','link'=>'financeiro'];
        }
        foreach (rows('SELECT id,description,due_date,amount FROM md_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on IS NULL AND due_date<?',[$t,$today]) as $e)
            $alerts[]=['key'=>'expense_overdue:'.$e['id'],'type'=>'expense_overdue','severity'=>'medium','title'=>'Despesa vencida','text'=>$e['description'].' · '.brDate($e['due_date']).' · '.moneyLabel(dbCents($e['amount'])).'.','link'=>'financeiro'];
    }
    if (can($c,'packages.read')) {
        foreach (rows("SELECT k.id,k.name,k.expires_on,k.total_sessions,k.used_sessions,pt.name patient_name FROM md_patient_packages k JOIN md_patients pt ON pt.tenant_id=k.tenant_id AND pt.id=k.patient_id WHERE k.tenant_id=? AND k.status='active' AND k.expires_on IS NOT NULL AND k.expires_on<=?",[$t,$plus((int)$s['alert_days_packages'])]) as $k)
            $alerts[]=['key'=>'package_expiring:'.$k['id'].':'.$k['expires_on'],'type'=>'package_expiring','severity'=>'medium','title'=>'Pacote próximo da validade: '.$k['patient_name'],'text'=>$k['name'].' · '.((int)$k['total_sessions']-(int)$k['used_sessions']).' sessão(ões) restante(s) · validade '.brDate($k['expires_on']).'.','link'=>'pacotes'];
    }
    if (can($c,'schedule.read')) {
        foreach (returnsDue($c,$c['role']==='doctor'?(int)$c['id']:null) as $p)
            $alerts[]=['key'=>'return_due:'.$p['id'].':'.substr($p['last_at'],0,10),'type'=>'return_due','severity'=>'low','title'=>'Retorno sem agendamento: '.$p['name'],'text'=>'Última sessão em '.utcToLocal($c,$p['last_at'])->format('d/m/Y').' ('.$p['days'].' dias).','link'=>'paciente/'.$p['id']];
    }
    if (can($c,'schedule.read') || can($c,'resources.manage')) {
        foreach (rows("SELECT id,kind,name,availability,maintenance_until,next_maintenance_on FROM md_resources WHERE tenant_id=? AND active=1 AND (next_maintenance_on<=? OR maintenance_until>=? OR availability<>'available')",[$t,$plus((int)$s['alert_days_maintenance']),$today]) as $r) {
            $now=$r['availability']!=='available' || ($r['maintenance_until'] && $r['maintenance_until']>=$today);
            $alerts[]=['key'=>'resource:'.$r['id'].':'.$r['availability'].':'.($r['next_maintenance_on']??'').':'.($r['maintenance_until']??''),'type'=>'maintenance','severity'=>$now?'medium':'low',
                'title'=>($now?(AVAILABILITY[$r['availability']]!=='Disponível'?AVAILABILITY[$r['availability']]:'Em manutenção').': ':'Manutenção programada: ').$r['name'],
                'text'=>$r['maintenance_until'] && $r['maintenance_until']>=$today?'Indisponível até '.brDate($r['maintenance_until']).'.':($now?'Libere o recurso em Recursos após resolver.':'Próxima manutenção em '.brDate($r['next_maintenance_on']).'.'),'link'=>'recursos'];
        }
    }
    if ($c['is_professional'] && can($c,'clinical.read') && $c['mfa_ok']) {
        // Documentação pendente do próprio médico: consultas em rascunho e atendimentos sem consulta finalizada. Só contagens.
        $drafts=(int)scalar("SELECT COUNT(*) FROM md_encounters WHERE tenant_id=? AND professional_id=? AND status='draft' AND started_at<?",[$t,$c['id'],gmdate('Y-m-d H:i:s',time()-86400)]);
        if ($drafts) $alerts[]=['key'=>'encounter_drafts:'.$c['id'].':'.$drafts,'type'=>'documentation','severity'=>'medium','title'=>"$drafts consulta(s) em rascunho há mais de 1 dia",'text'=>'Finalize ou complete o registro no prontuário.','link'=>'consultas'];
        $open=(int)scalar("SELECT COUNT(*) FROM md_appointments WHERE tenant_id=? AND professional_id=? AND status='in_progress' AND end_at<?",[$t,$c['id'],gmdate('Y-m-d H:i:s',time()-3*3600)]);
        if ($open) $alerts[]=['key'=>'encounter_open:'.$c['id'].':'.$open,'type'=>'documentation','severity'=>'medium','title'=>"$open atendimento(s) ainda em andamento",'text'=>'Finalize a consulta e conclua o atendimento.','link'=>'consultas'];
        $exams=(int)scalar("SELECT COUNT(*) FROM md_exam_orders WHERE tenant_id=? AND professional_id=? AND status IN ('requested','collected') AND requested_on<?",[$t,$c['id'],(new \DateTimeImmutable($today))->modify('-'.(int)$s['alert_days_exams'].' days')->format('Y-m-d')]);
        if ($exams) $alerts[]=['key'=>'exams_pending:'.$c['id'].':'.$exams,'type'=>'exams','severity'=>'low','title'=>"$exams pedido(s) de exame sem resultado há mais de {$s['alert_days_exams']} dias",'text'=>'Verifique os resultados com o paciente.','link'=>'exames'];
    }
    if (can($c,'schedule.write')) {
        $n=(int)scalar("SELECT COUNT(*) FROM md_return_requests WHERE tenant_id=? AND status='open'",[$t]);
        if ($n) $alerts[]=['key'=>'return_requests:'.$n,'type'=>'returns','severity'=>'medium','title'=>"$n pedido(s) de retorno pelo portal",'text'=>'Agende ou responda em Agenda › Pedidos de retorno.','link'=>'agenda'];
    }
    if (can($c,'finance.read')) {
        $n=(int)scalar("SELECT COUNT(*) FROM md_insurance_guides WHERE tenant_id=? AND status IN ('open','sent') AND created_at<?",[$t,gmdate('Y-m-d H:i:s',time()-45*86400)]);
        if ($n) $alerts[]=['key'=>'guides_old:'.$n,'type'=>'guides','severity'=>'low','title'=>"$n guia(s) de convênio sem retorno há mais de 45 dias",'text'=>'Confira o pagamento ou a glosa com a operadora.','link'=>'financeiro'];
    }
    $dismissed=array_flip(array_map('strval',query('SELECT alert_key FROM md_alert_dismissals WHERE tenant_id=?',[$t])->fetchAll(\PDO::FETCH_COLUMN)));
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
        $methods=rows('SELECT method,COUNT(*) n,SUM(amount) total FROM md_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY method ORDER BY total DESC',[$t,$from,$to]);
        $expenses=rows('SELECT category,COUNT(*) n,SUM(amount) total FROM md_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC',[$t,$from,$to]);
        $months=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount-discount) sold FROM md_receivables WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $cash=rows("SELECT DATE_FORMAT(paid_on,'%Y-%m') month,SUM(amount) received FROM md_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $expM=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount) total FROM md_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month",[$t,$from,$to]);
        $sold=array_sum(array_map(fn($r)=>dbCents($r['sold']),$months)); $received=array_sum(array_map(fn($r)=>dbCents($r['received']),$cash)); $exp=array_sum(array_map(fn($r)=>dbCents($r['total']),$expenses));
        $idx=fn($list,$k)=>array_column(array_map(fn($r)=>['m'=>$r['month'],'v'=>dbCents($r[$k])],$list),'v','m');
        $S=$idx($months,'sold'); $R=$idx($cash,'received'); $E=$idx($expM,'total'); $all=array_unique(array_merge(array_keys($S),array_keys($R),array_keys($E))); sort($all);
        $rows=array_map(fn($m)=>[$m,dec($S[$m]??0),dec($R[$m]??0),dec($E[$m]??0),dec(($S[$m]??0)-($E[$m]??0))],$all);
        // Prevista: consultas agendadas/confirmadas no período ainda sem cobrança (valor do agendamento).
        $forecast=dbCents(scalar("SELECT COALESCE(SUM(a.price),0) FROM md_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','waiting','in_progress') AND a.start_at>=? AND a.start_at<? AND NOT EXISTS (SELECT 1 FROM md_receivables r WHERE r.tenant_id=a.tenant_id AND r.appointment_id=a.id AND r.canceled_at IS NULL)",[$t,$a,$b]));
        return ['title'=>'Receitas, despesas e resultado','columns'=>['Mês','Receitas faturadas (competência)','Recebido (caixa)','Despesas (competência)','Resultado (competência)'],'rows'=>$rows,
            'summary'=>['Receita prevista (agenda sem cobrança)'=>moneyLabel($forecast),'Receita faturada (competência)'=>moneyLabel($sold),'Recebido no caixa'=>moneyLabel($received),'Despesas por competência'=>moneyLabel($exp),'Resultado operacional estimado'=>moneyLabel($sold-$exp)],
            'extra'=>['methods'=>$methods,'expenses'=>$expenses]];
    }
    if ($type==='occupancy') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $pros=rows("SELECT u.id,u.name,m.capacity FROM md_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='doctor' OR m.is_professional=1)".($pro?' AND u.id='.(int)$pro:'').' ORDER BY u.name',[$t]);
        $rows=[]; $days=[]; for ($d=new \DateTimeImmutable($from); $d->format('Y-m-d')<=$to; $d=$d->modify('+1 day')) $days[]=(int)$d->format('w');
        foreach ($pros as $p) {
            $avail=0; foreach (rows('SELECT weekday,TIME_TO_SEC(TIMEDIFF(end_time,start_time)) secs FROM md_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$p['id']]) as $h) $avail+=(int)$h['secs']*count(array_filter($days,fn($w)=>$w===(int)$h['weekday']));
            $avail*=max(1,(int)$p['capacity']);
            $s=row("SELECT COALESCE(SUM(CASE WHEN status IN ('scheduled','confirmed','in_progress','completed') THEN TIMESTAMPDIFF(SECOND,start_at,end_at) END),0) booked,SUM(status='completed') done,SUM(status='no_show') noshow,SUM(status='canceled') canceled,COUNT(*) total FROM md_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status<>'rescheduled' AND start_at>=? AND start_at<?",[$t,$p['id'],$a,$b]);
            $rows[]=[$p['name'],(int)$p['capacity'],round((int)$s['booked']/3600,1),$avail?round((int)$s['booked']/$avail*100,1).'%':'sem jornada',(int)$s['done'],(int)$s['noshow'],(int)$s['total']?round((int)$s['noshow']/(int)$s['total']*100,1).'%':'0%',(int)$s['canceled']];
        }
        $res=rows("SELECT r.name,r.kind,r.capacity,COUNT(a.id) n,COALESCE(SUM(TIMESTAMPDIFF(SECOND,a.start_at,a.end_at)),0) secs FROM md_resources r LEFT JOIN md_appointments a ON a.tenant_id=r.tenant_id AND (a.room_id=r.id OR a.equipment_id=r.id) AND a.status IN ('scheduled','confirmed','in_progress','completed') AND a.start_at>=? AND a.start_at<? WHERE r.tenant_id=? AND r.active=1 GROUP BY r.id,r.name,r.kind,r.capacity ORDER BY r.kind,r.name",[$a,$b,$t]);
        return ['title'=>'Ocupação da agenda e faltas','columns'=>['Médico(a)','Capacidade simultânea','Horas reservadas','Ocupação','Concluídas','Faltas','Taxa de faltas','Canceladas'],'rows'=>$rows,
            'summary'=>['Ocupação = horas reservadas ÷ (jornada cadastrada × capacidade simultânea). Taxa de faltas = faltas ÷ consultas agendadas.'=>''],'extra'=>['resources'=>array_map(fn($r)=>['name'=>$r['name'],'kind'=>$r['kind'],'sessions'=>(int)$r['n'],'hours'=>round((int)$r['secs']/3600,1)],$res)]];
    }
    if ($type==='no_shows') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT a.start_at,pt.name patient_name,u.name professional_name,m.name service_name,a.status FROM md_appointments a JOIN md_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id JOIN users u ON u.id=a.professional_id LEFT JOIN md_services m ON m.tenant_id=a.tenant_id AND m.id=a.service_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('no_show','canceled') AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
        $total=(int)scalar("SELECT COUNT(*) FROM md_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $ns=count(array_filter($items,fn($i)=>$i['status']==='no_show'));
        return ['title'=>'Faltas e cancelamentos','columns'=>['Data','Paciente','Médico(a)','Serviço','Situação'],'rows'=>array_map(fn($i)=>[utcToLocal($c,$i['start_at'])->format('d/m/Y H:i'),$i['patient_name'],$i['professional_name'],$i['service_name']??'',$i['status']==='no_show'?'Falta':'Cancelada'],$items),
            'summary'=>['Consultas agendadas no período'=>(string)$total,'Faltas'=>(string)$ns,'Cancelamentos'=>(string)(count($items)-$ns),'Taxa de faltas'=>$total?round($ns/$total*100,1).'%':'0%']];
    }
    if ($type==='sessions') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT u.name professional_name,COALESCE(m.name,'Sem serviço') service_name,COUNT(*) n,SUM(a.patient_package_id IS NOT NULL) by_package,SUM(a.is_return=1) online,SUM(EXISTS(SELECT 1 FROM md_encounters s WHERE s.tenant_id=a.tenant_id AND s.appointment_id=a.id AND s.status='final')) documented FROM md_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN md_services m ON m.tenant_id=a.tenant_id AND m.id=a.service_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY u.id,u.name,m.id,m.name ORDER BY u.name,n DESC",[$t,$a,$b]);
        return ['title'=>'Consultas realizadas','columns'=>['Médico(a)','Serviço','Realizadas','Via pacote','Marcadas como retorno','Com prontuário finalizado'],'rows'=>array_map(fn($r)=>[$r['professional_name'],$r['service_name'],(int)$r['n'],(int)$r['by_package'],(int)$r['online'],(int)$r['documented']],$items),
            'summary'=>['Total realizadas'=>(string)array_sum(array_column($items,'n')),'Sem prontuário finalizado'=>(string)(array_sum(array_column($items,'n'))-array_sum(array_column($items,'documented')))]];
    }
    if ($type==='waitlist') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT pt.name,w.priority,w.preference,w.created_at,COALESCE(s.name,'') service_name FROM md_waitlist w JOIN md_patients pt ON pt.tenant_id=w.tenant_id AND pt.id=w.patient_id LEFT JOIN md_services s ON s.tenant_id=w.tenant_id AND s.id=w.service_id WHERE w.tenant_id=? AND w.status='waiting' ORDER BY FIELD(w.priority,'high','normal','low'),w.created_at",[$t]);
        return ['title'=>'Lista de espera','columns'=>['Paciente','Prioridade','Serviço','Preferência','Desde','Dias'],'rows'=>array_map(fn($r)=>[$r['name'],['high'=>'Alta','normal'=>'Normal','low'=>'Baixa'][$r['priority']],$r['service_name'],$r['preference'],utcToLocal($c,$r['created_at'])->format('d/m/Y'),intdiv(time()-strtotime($r['created_at'].' UTC'),86400)],$items),'summary'=>['Aguardando'=>(string)count($items)]];
    }
    if ($type==='patients') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden');
        $active=(int)scalar("SELECT COUNT(*) FROM md_patients WHERE tenant_id=? AND status='active'",[$t]);
        $attended=(int)scalar("SELECT COUNT(DISTINCT patient_id) FROM md_appointments WHERE tenant_id=? AND status='completed' AND start_at>=? AND start_at<?",[$t,$a,$b]);
        $new=(int)scalar('SELECT COUNT(*) FROM md_patients WHERE tenant_id=? AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $items=rows("SELECT pt.name,COUNT(*) n,MAX(a.start_at) last_at FROM md_appointments a JOIN md_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY pt.id,pt.name ORDER BY n DESC LIMIT 500",[$t,$a,$b]);
        return ['title'=>'Pacientes atendidos','columns'=>['Paciente','Consultas no período','Última consulta'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],utcToLocal($c,$r['last_at'])->format('d/m/Y')],$items),
            'summary'=>['Cadastros ativos'=>(string)$active,'Pacientes atendidos no período'=>(string)$attended,'Novos cadastros no período'=>(string)$new]];
    }
    if ($type==='returns') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $done=rows("SELECT a.patient_id,a.start_at,(SELECT COUNT(*) FROM md_appointments p WHERE p.tenant_id=a.tenant_id AND p.patient_id=a.patient_id AND p.status='completed' AND p.start_at<a.start_at) previous FROM md_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $returns=count(array_filter($done,fn($x)=>(int)$x['previous']>0)); $due=returnsDue($c,$pro);
        return ['title'=>'Retornos','columns'=>['Paciente sem retorno agendado','Última consulta','Dias desde a última consulta'],'rows'=>array_map(fn($r)=>[$r['name'],utcToLocal($c,$r['last_at'])->format('d/m/Y'),$r['days']],$due),
            'summary'=>['Consultas no período'=>(string)count($done),'Primeiras consultas'=>(string)(count($done)-$returns),'Retornos realizados'=>(string)$returns,'Pacientes com retorno vencido'=>(string)count($due)]];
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
        $sold=rows('SELECT k.name,pt.name patient_name,k.purchased_on,k.total_sessions,k.used_sessions,k.price,k.status,k.expires_on FROM md_patient_packages k JOIN md_patients pt ON pt.tenant_id=k.tenant_id AND pt.id=k.patient_id WHERE k.tenant_id=? AND k.purchased_on BETWEEN ? AND ? ORDER BY k.purchased_on',[$t,$from,$to]);
        $consumed=(int)scalar('SELECT COALESCE(SUM(quantity),0) FROM md_package_sessions WHERE tenant_id=? AND patient_package_id IS NOT NULL AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $st=['active'=>'Ativo','completed'=>'Concluído','expired'=>'Vencido','canceled'=>'Cancelado'];
        return ['title'=>'Pacotes vendidos e consumo','columns'=>['Pacote','Paciente','Compra','Sessões usadas','Valor','Validade','Situação'],'rows'=>array_map(fn($k)=>[$k['name'],$k['patient_name'],brDate($k['purchased_on']),$k['used_sessions'].'/'.$k['total_sessions'],dec(dbCents($k['price'])),brDate($k['expires_on']),$st[$k['status']]??$k['status']],$sold),
            'summary'=>['Pacotes vendidos'=>(string)count($sold),'Valor vendido'=>moneyLabel(array_sum(array_map(fn($k)=>dbCents($k['price']),$sold))),'Sessões consumidas no período (líquido)'=>(string)$consumed]];
    }
    if ($type==='guides') {
        $needFinance();
        $items=rows("SELECT g.*,p.name patient_name,i.name insurer_name FROM md_insurance_guides g JOIN md_patients p ON p.tenant_id=g.tenant_id AND p.id=g.patient_id JOIN md_insurers i ON i.tenant_id=g.tenant_id AND i.id=g.insurer_id WHERE g.tenant_id=? AND DATE(g.created_at) BETWEEN ? AND ? ORDER BY g.created_at",[$t,$from,$to]);
        $st=['open'=>'Aberta','sent'=>'Enviada (fora do sistema)','paid'=>'Paga','partial'=>'Paga parcialmente','denied'=>'Glosada','canceled'=>'Cancelada'];
        return ['title'=>'Guias de convênio (registro administrativo)','columns'=>['Data','Convênio','Paciente','Número','Tipo','Valor','Pago','Situação'],'rows'=>array_map(fn($g)=>[brDate(substr($g['created_at'],0,10)),$g['insurer_name'],$g['patient_name'],$g['number'],$g['kind'],dec(dbCents($g['amount'])),dec(dbCents($g['paid_amount'])),$st[$g['status']]],$items),
            'summary'=>['Guias'=>(string)count($items),'Valor total'=>moneyLabel(array_sum(array_map(fn($g)=>dbCents($g['amount']),$items))),'Recebido'=>moneyLabel(array_sum(array_map(fn($g)=>dbCents($g['paid_amount']),$items))),'Glosas'=>(string)count(array_filter($items,fn($g)=>$g['status']==='denied'))]];
    }
    if ($type==='commissions') {
        $needFinance();
        $items=rows("SELECT u.name,COUNT(*) n,SUM(c.amount) total,SUM(c.status='paid') paid_n,SUM(CASE WHEN c.status='paid' THEN c.amount ELSE 0 END) paid FROM md_commissions c JOIN users u ON u.id=c.professional_id WHERE c.tenant_id=? AND c.status<>'canceled' AND c.created_at>=? AND c.created_at<?".($pro?' AND c.professional_id='.(int)$pro:'')." GROUP BY u.id,u.name ORDER BY u.name",[$t,$a,$b]);
        return ['title'=>'Repasses','columns'=>['Médico(a)','Itens','Total','Pagos','Valor pago'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],dec(dbCents($r['total'])),(int)$r['paid_n'],dec(dbCents($r['paid']))],$items),'summary'=>['Total de repasses'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['total']),$items)))]];
    }
    if ($type==='expenses') {
        $needFinance();
        $items=rows('SELECT competence_date,category,description,amount,paid_on FROM md_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? ORDER BY competence_date',[$t,$from,$to]);
        return ['title'=>'Despesas','columns'=>['Competência','Categoria','Descrição','Valor','Pago em'],'rows'=>array_map(fn($e)=>[brDate($e['competence_date']),$e['category'],$e['description'],dec(dbCents($e['amount'])),brDate($e['paid_on'])],$items),'summary'=>['Total'=>moneyLabel(array_sum(array_map(fn($e)=>dbCents($e['amount']),$items)))]];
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
            // Filtro por médico e unidade (sala) com acesso aos registros de origem. O médico vê a própria agenda.
            $pf=$c['role']==='doctor'?' AND a.professional_id='.(int)$c['id']:((($_GET['professional_id']??'')!=='')?' AND a.professional_id='.integer($_GET['professional_id']):'');
            if (($_GET['unit_id']??'')!=='') $pf.=' AND a.room_id IN (SELECT id FROM md_resources WHERE tenant_id='.(int)$t.' AND unit_id='.integer($_GET['unit_id']).')';
            $data['today_items']=rows("SELECT a.id,a.start_at,a.end_at,a.status,a.patient_id,a.mode,pt.name patient_name,m.name service_name,u.name professional_name,r.name room_name,e.name equipment_name FROM md_appointments a LEFT JOIN md_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id LEFT JOIN md_services m ON m.tenant_id=a.tenant_id AND m.id=a.service_id JOIN users u ON u.id=a.professional_id LEFT JOIN md_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id LEFT JOIN md_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
            $data['metrics']['today']=count($data['today_items']);
            $data['metrics']['unconfirmed']=(int)scalar("SELECT COUNT(*) FROM md_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='scheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,now(),gmdate('Y-m-d H:i:s',time()+2*86400)]);
            [$wa]=dayBounds($c,(new \DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d'),$today);
            $data['metrics']['no_shows_30d']=(int)scalar("SELECT COUNT(*) FROM md_appointments a WHERE a.tenant_id=? AND a.status='no_show' AND a.start_at>=? AND a.start_at<?$pf",[$t,$wa,$b]);
        }
        if (can($c,'clinical.read') && $c['is_professional'] && $c['mfa_ok']) {
            $data['metrics']['my_patients']=(int)scalar('SELECT COUNT(*) FROM md_care_team WHERE tenant_id=? AND professional_id=?',[$t,$c['id']]);
            $data['metrics']['encounter_drafts']=(int)scalar("SELECT COUNT(*) FROM md_encounters WHERE tenant_id=? AND professional_id=? AND status='draft'",[$t,$c['id']]);
            $data['metrics']['exams_pending']=(int)scalar("SELECT COUNT(*) FROM md_exam_orders WHERE tenant_id=? AND professional_id=? AND status IN ('requested','collected')",[$t,$c['id']]);
        }
        if (can($c,'schedule.read')) $data['metrics']['returns_due']=count(returnsDue($c,$c['role']==='doctor'?(int)$c['id']:null));
        if (can($c,'packages.read')) $data['metrics']['package_sessions_left']=(int)scalar("SELECT COALESCE(SUM(total_sessions-used_sessions),0) FROM md_patient_packages WHERE tenant_id=? AND status='active'",[$t]);
        if (can($c,'patients.read')) $data['metrics']['active_patients']=(int)scalar("SELECT COUNT(*) FROM md_patients WHERE tenant_id=? AND status='active'",[$t]);
        if (can($c,'schedule.read')) $data['metrics']['waitlist']=(int)scalar("SELECT COUNT(*) FROM md_waitlist WHERE tenant_id=? AND status='waiting'",[$t]);
        if (can($c,'finance.read')) {
            [$from,$to]=period($c,$_GET);
            $data['metrics']['received_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM md_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
            $data['metrics']['received_today_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM md_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on=?',[$t,$today]));
            $open=rows('SELECT r.amount,r.discount,r.due_date,(SELECT COALESCE(SUM(p.amount),0) FROM md_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM md_receivables r WHERE r.tenant_id=? AND r.canceled_at IS NULL',[$t]);
            $data['metrics']['open_cents']=0; $data['metrics']['overdue_cents']=0;
            foreach ($open as $r) { $bal=max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])); $data['metrics']['open_cents']+=$bal; if ($r['due_date']<$today) $data['metrics']['overdue_cents']+=$bal; }
            $data['period']=['from'=>$from,'to'=>$to];
        }
        if (can($c,'patients.read')) $data['metrics']['active_patients']=(int)scalar("SELECT COUNT(*) FROM md_patients WHERE tenant_id=? AND status='active'",[$t]);
        $alerts=alertList($c); $data['alerts']=array_slice($alerts,0,8); $data['alerts_total']=count($alerts);
        $data['access']=access($t);
        return $data;
    }
    if ($route==='alerts' && $method==='GET') return ['items'=>alertList($c)];
    if ($route==='alerts/dismiss' && $method==='POST') {
        $d=body(); $key=text($d,'key',3,160); $state=choice($d['state']??'dismissed',['dismissed','resolved']);
        $visible=array_column(alertList($c),'key'); if (!in_array($key,$visible,true)) fail(404,'Alerta não encontrado ou já resolvido.','not_found');
        return write($c,function() use($c,$t,$key,$state) { query('INSERT IGNORE INTO md_alert_dismissals(tenant_id,alert_key,state,actor_id) VALUES (?,?,?,?)',[$t,$key,$state,$c['id']]); trail($c,'alert.'.$state,'alert',null,['key'=>$key]); return ['ok'=>true]; });
    }
    if (preg_match('#^reports/(financial|occupancy|no_shows|sessions|waitlist|returns|patients|receivables|packages|guides|commissions|expenses)$#',$route,$m) && $method==='GET') {
        if (!can($c,'reports') && !isManager($c)) fail(403,'Sem permissão para relatórios.','forbidden');
        [$from,$to]=period($c,$_GET); $data=reportData($c,$m[1],$from,$to);
        $format=choice($_GET['format']??'json',['json','csv','pdf']);
        if ($format==='json') return $data+['from'=>$from,'to'=>$to];
        if (!can($c,'reports.export')) fail(403,'Sem permissão para exportar.','forbidden');
        write($c,fn()=>trail($c,'report.exported','report',null,['type'=>$m[1],'format'=>$format,'from'=>$from,'to'=>$to]));
        $file='medical-'.$m[1].'-'.$from.'-'.$to;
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
