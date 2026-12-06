<?php
declare(strict_types=1);
// Painel, alertas e relatórios administrativos do Vet (sem conteúdo clínico, não substituem contabilidade oficial).
// Relatórios clínicos individuais ficam no prontuário (Clinical.php), restritos à relação assistencial.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Packages.php';
require_once __DIR__.'/Resources.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice};

/** Animais do veterinário(a) sem horário futuro cujo último atendimento realizado passou do prazo padrão de retorno. Dado administrativo, sem conteúdo clínico. */
function returnsDue(array $c,?int $professional=null): array {
    $t=$c['tenant_id']; $days=(int)tenantSettings($t)['default_return_days']; $limit=gmdate('Y-m-d H:i:s',time()-$days*86400);
    $join=$professional?' JOIN vt_care_team ct ON ct.tenant_id=pt.tenant_id AND ct.animal_id=pt.id AND ct.professional_id='.(int)$professional:'';
    $items=rows("SELECT pt.id,pt.name,(SELECT MAX(a.start_at) FROM vt_appointments a WHERE a.tenant_id=pt.tenant_id AND a.animal_id=pt.id AND a.status='completed') last_at FROM vt_animals pt$join WHERE pt.tenant_id=? AND pt.status='active' AND NOT EXISTS (SELECT 1 FROM vt_appointments f WHERE f.tenant_id=pt.tenant_id AND f.animal_id=pt.id AND f.start_at>=UTC_TIMESTAMP() AND f.status IN ('scheduled','confirmed')) HAVING last_at IS NOT NULL AND last_at<? ORDER BY last_at LIMIT 500",[$t,$limit]);
    foreach ($items as &$i) $i['days']=intdiv(time()-strtotime($i['last_at'].' UTC'),86400);
    return $items;
}
function alertList(array $c): array {
    $t=$c['tenant_id']; $s=tenantSettings($t); $today=today($c); $alerts=[];
    $plus=fn(int $days)=>(new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
    if (can($c,'finance.read')) {
        foreach (rows('SELECT r.id,r.description,r.due_date,r.amount,r.discount,pt.name animal_name,(SELECT COALESCE(SUM(p.amount),0) FROM vt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM vt_receivables r JOIN vt_animals pt ON pt.tenant_id=r.tenant_id AND pt.id=r.animal_id WHERE r.tenant_id=? AND r.canceled_at IS NULL AND r.due_date<? ORDER BY r.due_date LIMIT 200',[$t,$today]) as $r) {
            $bal=dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']); if ($bal<=0) continue;
            $alerts[]=['key'=>'receivable_overdue:'.$r['id'],'type'=>'receivable_overdue','severity'=>'high','title'=>'Conta vencida: '.$r['animal_name'],'text'=>$r['description'].' · venceu em '.brDate($r['due_date']).' · saldo '.moneyLabel($bal).'.','link'=>'financeiro'];
        }
        foreach (rows('SELECT id,description,due_date,amount FROM vt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on IS NULL AND due_date<?',[$t,$today]) as $e)
            $alerts[]=['key'=>'expense_overdue:'.$e['id'],'type'=>'expense_overdue','severity'=>'medium','title'=>'Despesa vencida','text'=>$e['description'].' · '.brDate($e['due_date']).' · '.moneyLabel(dbCents($e['amount'])).'.','link'=>'financeiro'];
    }
    if (can($c,'packages.read')) {
        foreach (rows("SELECT k.id,k.name,k.expires_on,k.total_sessions,k.used_sessions,pt.name animal_name FROM vt_animal_packages k JOIN vt_animals pt ON pt.tenant_id=k.tenant_id AND pt.id=k.animal_id WHERE k.tenant_id=? AND k.status='active' AND k.expires_on IS NOT NULL AND k.expires_on<=?",[$t,$plus((int)$s['alert_days_packages'])]) as $k)
            $alerts[]=['key'=>'package_expiring:'.$k['id'].':'.$k['expires_on'],'type'=>'package_expiring','severity'=>'medium','title'=>'Pacote próximo da validade: '.$k['animal_name'],'text'=>$k['name'].' · '.((int)$k['total_sessions']-(int)$k['used_sessions']).' sessão(ões) restante(s) · validade '.brDate($k['expires_on']).'.','link'=>'pacotes'];
    }
    if (can($c,'schedule.read')) {
        foreach (returnsDue($c,$c['role']==='vet'?(int)$c['id']:null) as $p)
            $alerts[]=['key'=>'return_due:'.$p['id'].':'.substr($p['last_at'],0,10),'type'=>'return_due','severity'=>'low','title'=>'Retorno sem agendamento: '.$p['name'],'text'=>'Último atendimento em '.utcToLocal($c,$p['last_at'])->format('d/m/Y').' ('.$p['days'].' dias).','link'=>'animal/'.$p['id']];
    }
    if (can($c,'schedule.read') || can($c,'resources.manage')) {
        foreach (rows("SELECT id,kind,name,availability,maintenance_until,next_maintenance_on FROM vt_resources WHERE tenant_id=? AND active=1 AND (next_maintenance_on<=? OR maintenance_until>=? OR availability<>'available')",[$t,$plus((int)$s['alert_days_maintenance']),$today]) as $r) {
            $now=$r['availability']!=='available' || ($r['maintenance_until'] && $r['maintenance_until']>=$today);
            $alerts[]=['key'=>'resource:'.$r['id'].':'.$r['availability'].':'.($r['next_maintenance_on']??'').':'.($r['maintenance_until']??''),'type'=>'maintenance','severity'=>$now?'medium':'low',
                'title'=>($now?(AVAILABILITY[$r['availability']]!=='Disponível'?AVAILABILITY[$r['availability']]:'Em manutenção').': ':'Manutenção programada: ').$r['name'],
                'text'=>$r['maintenance_until'] && $r['maintenance_until']>=$today?'Indisponível até '.brDate($r['maintenance_until']).'.':($now?'Libere o recurso em Recursos após resolver.':'Próxima manutenção em '.brDate($r['next_maintenance_on']).'.'),'link'=>'recursos'];
        }
    }
    if ($c['is_professional'] && can($c,'clinical.read') && $c['mfa_ok']) {
        // Documentação pendente do próprio veterinário: atendimentos em rascunho e atendimentos sem atendimento finalizado. Só contagens.
        $drafts=(int)scalar("SELECT COUNT(*) FROM vt_encounters WHERE tenant_id=? AND professional_id=? AND status='draft' AND started_at<?",[$t,$c['id'],gmdate('Y-m-d H:i:s',time()-86400)]);
        if ($drafts) $alerts[]=['key'=>'encounter_drafts:'.$c['id'].':'.$drafts,'type'=>'documentation','severity'=>'medium','title'=>"$drafts atendimento(s) em rascunho há mais de 1 dia",'text'=>'Finalize ou complete o registro no prontuário.','link'=>'atendimentos'];
        $open=(int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND professional_id=? AND status='in_progress' AND end_at<?",[$t,$c['id'],gmdate('Y-m-d H:i:s',time()-3*3600)]);
        if ($open) $alerts[]=['key'=>'encounter_open:'.$c['id'].':'.$open,'type'=>'documentation','severity'=>'medium','title'=>"$open atendimento(s) ainda em andamento",'text'=>'Finalize o registro e conclua o horário na agenda.','link'=>'atendimentos'];
        $exams=(int)scalar("SELECT COUNT(*) FROM vt_exam_orders WHERE tenant_id=? AND professional_id=? AND status IN ('requested','collected') AND requested_on<?",[$t,$c['id'],(new \DateTimeImmutable($today))->modify('-'.(int)$s['alert_days_exams'].' days')->format('Y-m-d')]);
        if ($exams) $alerts[]=['key'=>'exams_pending:'.$c['id'].':'.$exams,'type'=>'exams','severity'=>'low','title'=>"$exams pedido(s) de exame sem resultado há mais de {$s['alert_days_exams']} dias",'text'=>'Verifique os resultados com o tutor ou o laboratório.','link'=>'exames'];
    }
    if (can($c,'schedule.write')) {
        $n=(int)scalar("SELECT COUNT(*) FROM vt_return_requests WHERE tenant_id=? AND status='open'",[$t]);
        if ($n) $alerts[]=['key'=>'return_requests:'.$n,'type'=>'returns','severity'=>'medium','title'=>"$n pedido(s) de retorno pelo portal",'text'=>'Agende ou responda em Agenda › Pedidos de retorno.','link'=>'agenda'];
    }
    if (can($c,'clinical.read') || can($c,'clinical.assist') || can($c,'schedule.write')) {
        $n=(int)scalar("SELECT COUNT(*) FROM vt_preventive_events e JOIN vt_animals a ON a.tenant_id=e.tenant_id AND a.id=e.animal_id WHERE e.tenant_id=? AND e.status='planned' AND e.planned_on<? AND a.status='active'",[$t,$today]);
        if ($n) $alerts[]=['key'=>'preventive_overdue:'.$today.':'.$n,'type'=>'preventive','severity'=>'medium','title'=>"$n vacina(s)/preventivo(s) previsto(s) com data vencida",'text'=>'Confira com os tutores e registre a aplicação ou cancele a previsão com motivo.','link'=>'vacinas'];
    }
    if (can($c,'stock.read') || can($c,'stock.write')) {
        require_once __DIR__.'/Stock.php'; $sa=stockAlerts($c);
        if ($sa['low']) $alerts[]=['key'=>'stock_low:'.$today.':'.count($sa['low']),'type'=>'stock','severity'=>'medium','title'=>count($sa['low']).' produto(s) abaixo do estoque mínimo','text'=>implode(', ',array_slice(array_column($sa['low'],'name'),0,5)).'.','link'=>'estoque'];
        $exp=array_filter($sa['expiring'],fn($l)=>$l['expired']); $soon=array_filter($sa['expiring'],fn($l)=>!$l['expired']);
        if ($exp) $alerts[]=['key'=>'stock_expired:'.$today.':'.count($exp),'type'=>'stock','severity'=>'high','title'=>count($exp).' lote(s) vencido(s) com saldo','text'=>'Registre a perda/descarte: lote vencido não pode ser usado.','link'=>'estoque'];
        if ($soon) $alerts[]=['key'=>'stock_expiring:'.$today.':'.count($soon),'type'=>'stock','severity'=>'low','title'=>count($soon).' lote(s) perto da validade','text'=>'Vencem em até '.(int)$s['alert_days_stock'].' dias.','link'=>'estoque'];
    }
    if (can($c,'quotes.write')) {
        $n=(int)scalar("SELECT COUNT(*) FROM vt_quotes WHERE tenant_id=? AND status='sent' AND valid_until BETWEEN ? AND ?",[$t,$today,$plus(3)]);
        if ($n) $alerts[]=['key'=>'quotes_expiring:'.$today.':'.$n,'type'=>'quotes','severity'=>'low','title'=>"$n orçamento(s) enviado(s) vencendo em até 3 dias",'text'=>'Confirme com o tutor ou atualize a validade em nova revisão.','link'=>'financeiro/orcamentos'];
    }
    $dismissed=array_flip(array_map('strval',query('SELECT alert_key FROM vt_alert_dismissals WHERE tenant_id=?',[$t])->fetchAll(\PDO::FETCH_COLUMN)));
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
        $methods=rows('SELECT method,COUNT(*) n,SUM(amount) total FROM vt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY method ORDER BY total DESC',[$t,$from,$to]);
        $expenses=rows('SELECT category,COUNT(*) n,SUM(amount) total FROM vt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC',[$t,$from,$to]);
        $months=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount-discount) sold FROM vt_receivables WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $cash=rows("SELECT DATE_FORMAT(paid_on,'%Y-%m') month,SUM(amount) received FROM vt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $expM=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount) total FROM vt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month",[$t,$from,$to]);
        $sold=array_sum(array_map(fn($r)=>dbCents($r['sold']),$months)); $received=array_sum(array_map(fn($r)=>dbCents($r['received']),$cash)); $exp=array_sum(array_map(fn($r)=>dbCents($r['total']),$expenses));
        $idx=fn($list,$k)=>array_column(array_map(fn($r)=>['m'=>$r['month'],'v'=>dbCents($r[$k])],$list),'v','m');
        $S=$idx($months,'sold'); $R=$idx($cash,'received'); $E=$idx($expM,'total'); $all=array_unique(array_merge(array_keys($S),array_keys($R),array_keys($E))); sort($all);
        $rows=array_map(fn($m)=>[$m,dec($S[$m]??0),dec($R[$m]??0),dec($E[$m]??0),dec(($S[$m]??0)-($E[$m]??0))],$all);
        // Prevista: atendimentos agendadas/confirmadas no período ainda sem cobrança (valor do agendamento).
        $forecast=dbCents(scalar("SELECT COALESCE(SUM(a.price),0) FROM vt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','waiting','in_progress') AND a.start_at>=? AND a.start_at<? AND NOT EXISTS (SELECT 1 FROM vt_receivables r WHERE r.tenant_id=a.tenant_id AND r.appointment_id=a.id AND r.canceled_at IS NULL)",[$t,$a,$b]));
        return ['title'=>'Receitas, despesas e resultado','columns'=>['Mês','Receitas faturadas (competência)','Recebido (caixa)','Despesas (competência)','Resultado (competência)'],'rows'=>$rows,
            'summary'=>['Receita prevista (agenda sem cobrança)'=>moneyLabel($forecast),'Receita faturada (competência)'=>moneyLabel($sold),'Recebido no caixa'=>moneyLabel($received),'Despesas por competência'=>moneyLabel($exp),'Resultado operacional estimado'=>moneyLabel($sold-$exp)],
            'extra'=>['methods'=>$methods,'expenses'=>$expenses]];
    }
    if ($type==='occupancy') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $pros=rows("SELECT u.id,u.name,m.capacity FROM vt_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='vet' OR m.is_professional=1)".($pro?' AND u.id='.(int)$pro:'').' ORDER BY u.name',[$t]);
        $rows=[]; $days=[]; for ($d=new \DateTimeImmutable($from); $d->format('Y-m-d')<=$to; $d=$d->modify('+1 day')) $days[]=(int)$d->format('w');
        foreach ($pros as $p) {
            $avail=0; foreach (rows('SELECT weekday,TIME_TO_SEC(TIMEDIFF(end_time,start_time)) secs FROM vt_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$p['id']]) as $h) $avail+=(int)$h['secs']*count(array_filter($days,fn($w)=>$w===(int)$h['weekday']));
            $avail*=max(1,(int)$p['capacity']);
            $s=row("SELECT COALESCE(SUM(CASE WHEN status IN ('scheduled','confirmed','in_progress','completed') THEN TIMESTAMPDIFF(SECOND,start_at,end_at) END),0) booked,SUM(status='completed') done,SUM(status='no_show') noshow,SUM(status='canceled') canceled,COUNT(*) total FROM vt_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status<>'rescheduled' AND start_at>=? AND start_at<?",[$t,$p['id'],$a,$b]);
            $rows[]=[$p['name'],(int)$p['capacity'],round((int)$s['booked']/3600,1),$avail?round((int)$s['booked']/$avail*100,1).'%':'sem jornada',(int)$s['done'],(int)$s['noshow'],(int)$s['total']?round((int)$s['noshow']/(int)$s['total']*100,1).'%':'0%',(int)$s['canceled']];
        }
        $res=rows("SELECT r.name,r.kind,r.capacity,COUNT(a.id) n,COALESCE(SUM(TIMESTAMPDIFF(SECOND,a.start_at,a.end_at)),0) secs FROM vt_resources r LEFT JOIN vt_appointments a ON a.tenant_id=r.tenant_id AND (a.room_id=r.id OR a.equipment_id=r.id) AND a.status IN ('scheduled','confirmed','in_progress','completed') AND a.start_at>=? AND a.start_at<? WHERE r.tenant_id=? AND r.active=1 GROUP BY r.id,r.name,r.kind,r.capacity ORDER BY r.kind,r.name",[$a,$b,$t]);
        return ['title'=>'Ocupação da agenda e faltas','columns'=>['Veterinário(a)','Capacidade simultânea','Horas reservadas','Ocupação','Concluídas','Faltas','Taxa de faltas','Canceladas'],'rows'=>$rows,
            'summary'=>['Ocupação = horas reservadas ÷ (jornada cadastrada × capacidade simultânea). Taxa de faltas = faltas ÷ atendimentos agendadas.'=>''],'extra'=>['resources'=>array_map(fn($r)=>['name'=>$r['name'],'kind'=>$r['kind'],'sessions'=>(int)$r['n'],'hours'=>round((int)$r['secs']/3600,1)],$res)]];
    }
    if ($type==='no_shows') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT a.start_at,pt.name animal_name,u.name professional_name,m.name service_name,a.status FROM vt_appointments a JOIN vt_animals pt ON pt.tenant_id=a.tenant_id AND pt.id=a.animal_id JOIN users u ON u.id=a.professional_id LEFT JOIN vt_services m ON m.tenant_id=a.tenant_id AND m.id=a.service_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('no_show','canceled') AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
        $total=(int)scalar("SELECT COUNT(*) FROM vt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $ns=count(array_filter($items,fn($i)=>$i['status']==='no_show'));
        return ['title'=>'Faltas e cancelamentos','columns'=>['Data','Animal','Veterinário(a)','Serviço','Situação'],'rows'=>array_map(fn($i)=>[utcToLocal($c,$i['start_at'])->format('d/m/Y H:i'),$i['animal_name'],$i['professional_name'],$i['service_name']??'',$i['status']==='no_show'?'Falta':'Cancelada'],$items),
            'summary'=>['Atendimentos agendadas no período'=>(string)$total,'Faltas'=>(string)$ns,'Cancelamentos'=>(string)(count($items)-$ns),'Taxa de faltas'=>$total?round($ns/$total*100,1).'%':'0%']];
    }
    if ($type==='sessions') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT u.name professional_name,COALESCE(m.name,'Sem serviço') service_name,COUNT(*) n,SUM(a.animal_package_id IS NOT NULL) by_package,SUM(a.is_return=1) online,SUM(EXISTS(SELECT 1 FROM vt_encounters s WHERE s.tenant_id=a.tenant_id AND s.appointment_id=a.id AND s.status='final')) documented FROM vt_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN vt_services m ON m.tenant_id=a.tenant_id AND m.id=a.service_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY u.id,u.name,m.id,m.name ORDER BY u.name,n DESC",[$t,$a,$b]);
        return ['title'=>'Atendimentos realizadas','columns'=>['Veterinário(a)','Serviço','Realizadas','Via pacote','Marcadas como retorno','Com prontuário finalizado'],'rows'=>array_map(fn($r)=>[$r['professional_name'],$r['service_name'],(int)$r['n'],(int)$r['by_package'],(int)$r['online'],(int)$r['documented']],$items),
            'summary'=>['Total realizadas'=>(string)array_sum(array_column($items,'n')),'Sem prontuário finalizado'=>(string)(array_sum(array_column($items,'n'))-array_sum(array_column($items,'documented')))]];
    }
    if ($type==='waitlist') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT pt.name,w.priority,w.preference,w.created_at,COALESCE(s.name,'') service_name FROM vt_waitlist w JOIN vt_animals pt ON pt.tenant_id=w.tenant_id AND pt.id=w.animal_id LEFT JOIN vt_services s ON s.tenant_id=w.tenant_id AND s.id=w.service_id WHERE w.tenant_id=? AND w.status='waiting' ORDER BY FIELD(w.priority,'high','normal','low'),w.created_at",[$t]);
        return ['title'=>'Lista de espera','columns'=>['Animal','Prioridade','Serviço','Preferência','Desde','Dias'],'rows'=>array_map(fn($r)=>[$r['name'],['high'=>'Alta','normal'=>'Normal','low'=>'Baixa'][$r['priority']],$r['service_name'],$r['preference'],utcToLocal($c,$r['created_at'])->format('d/m/Y'),intdiv(time()-strtotime($r['created_at'].' UTC'),86400)],$items),'summary'=>['Aguardando'=>(string)count($items)]];
    }
    if ($type==='patients') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden');
        $active=(int)scalar("SELECT COUNT(*) FROM vt_animals WHERE tenant_id=? AND status='active'",[$t]);
        $attended=(int)scalar("SELECT COUNT(DISTINCT animal_id) FROM vt_appointments WHERE tenant_id=? AND status='completed' AND start_at>=? AND start_at<?",[$t,$a,$b]);
        $new=(int)scalar('SELECT COUNT(*) FROM vt_animals WHERE tenant_id=? AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $items=rows("SELECT pt.name,COUNT(*) n,MAX(a.start_at) last_at FROM vt_appointments a JOIN vt_animals pt ON pt.tenant_id=a.tenant_id AND pt.id=a.animal_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY pt.id,pt.name ORDER BY n DESC LIMIT 500",[$t,$a,$b]);
        return ['title'=>'Animais atendidos','columns'=>['Animal','Atendimentos no período','Última atendimento'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],utcToLocal($c,$r['last_at'])->format('d/m/Y')],$items),
            'summary'=>['Cadastros ativos'=>(string)$active,'Animais atendidos no período'=>(string)$attended,'Novos cadastros no período'=>(string)$new]];
    }
    if ($type==='returns') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $done=rows("SELECT a.animal_id,a.start_at,(SELECT COUNT(*) FROM vt_appointments p WHERE p.tenant_id=a.tenant_id AND p.animal_id=a.animal_id AND p.status='completed' AND p.start_at<a.start_at) previous FROM vt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf",[$t,$a,$b]);
        $returns=count(array_filter($done,fn($x)=>(int)$x['previous']>0)); $due=returnsDue($c,$pro);
        return ['title'=>'Retornos','columns'=>['Animal sem retorno agendado','Última atendimento','Dias desde a última atendimento'],'rows'=>array_map(fn($r)=>[$r['name'],utcToLocal($c,$r['last_at'])->format('d/m/Y'),$r['days']],$due),
            'summary'=>['Atendimentos no período'=>(string)count($done),'Primeiras atendimentos'=>(string)(count($done)-$returns),'Retornos realizados'=>(string)$returns,'Animais com retorno vencido'=>(string)count($due)]];
    }
    if ($type==='receivables') {
        $needFinance(); require_once __DIR__.'/Finance.php';
        $items=array_values(array_filter(receivableRows($c,'r.canceled_at IS NULL',[]),fn($r)=>!in_array($r['state'],['paid','canceled'],true)));
        $labels=['open'=>'Em aberto','partial'=>'Parcial','overdue'=>'Vencido','partial_overdue'=>'Parcial vencido'];
        return ['title'=>'Recebíveis em aberto','columns'=>['Animal','Descrição','Vencimento','Valor líquido','Pago','Saldo','Situação'],'rows'=>array_map(fn($r)=>[$r['animal_name'],$r['description'],brDate($r['due_date']),dec(dbCents($r['amount'])-dbCents($r['discount'])),dec(dbCents($r['paid'])),$r['balance'],$labels[$r['state']]??$r['state']],$items),
            'summary'=>['Saldo a receber'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['balance']),$items)))]];
    }
    if ($type==='packages') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        $sold=rows('SELECT k.name,pt.name animal_name,k.purchased_on,k.total_sessions,k.used_sessions,k.price,k.status,k.expires_on FROM vt_animal_packages k JOIN vt_animals pt ON pt.tenant_id=k.tenant_id AND pt.id=k.animal_id WHERE k.tenant_id=? AND k.purchased_on BETWEEN ? AND ? ORDER BY k.purchased_on',[$t,$from,$to]);
        $consumed=(int)scalar('SELECT COALESCE(SUM(quantity),0) FROM vt_package_sessions WHERE tenant_id=? AND animal_package_id IS NOT NULL AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $st=['active'=>'Ativo','completed'=>'Concluído','expired'=>'Vencido','canceled'=>'Cancelado'];
        return ['title'=>'Pacotes vendidos e consumo','columns'=>['Pacote','Animal','Compra','Sessões usadas','Valor','Validade','Situação'],'rows'=>array_map(fn($k)=>[$k['name'],$k['animal_name'],brDate($k['purchased_on']),$k['used_sessions'].'/'.$k['total_sessions'],dec(dbCents($k['price'])),brDate($k['expires_on']),$st[$k['status']]??$k['status']],$sold),
            'summary'=>['Pacotes vendidos'=>(string)count($sold),'Valor vendido'=>moneyLabel(array_sum(array_map(fn($k)=>dbCents($k['price']),$sold))),'Sessões consumidas no período (líquido)'=>(string)$consumed]];
    }
    if ($type==='delinquency') {
        $needFinance();
        $items=rows("SELECT r.id,r.description,r.due_date,r.amount,r.discount,pt.name animal_name,g.name tutor_name,g.phone,(SELECT COALESCE(SUM(p.amount),0) FROM vt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM vt_receivables r JOIN vt_animals pt ON pt.tenant_id=r.tenant_id AND pt.id=r.animal_id LEFT JOIN vt_tutors g ON g.tenant_id=r.tenant_id AND g.id=r.tutor_id WHERE r.tenant_id=? AND r.canceled_at IS NULL AND r.due_date BETWEEN ? AND ? AND r.due_date<? ORDER BY r.due_date",[$t,$from,$to,today($c)]);
        $rows=[]; $sum=0; foreach ($items as $r) { $bal=dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']); if ($bal<=0) continue; $sum+=$bal; $rows[]=[brDate($r['due_date']),$r['tutor_name']?:'—',$r['animal_name'],$r['description'],dec($bal),(string)intdiv(strtotime(today($c))-strtotime($r['due_date']),86400)]; }
        return ['title'=>'Inadimplência (vencidas e não pagas)','columns'=>['Vencimento','Tutor financeiro','Animal','Descrição','Saldo','Dias em atraso'],'rows'=>$rows,'summary'=>['Contas vencidas'=>(string)count($rows),'Saldo vencido'=>moneyLabel($sum)]];
    }
    if ($type==='stock') {
        if (!can($c,'stock.read') && !can($c,'reports')) fail(403,'Sem permissão.','forbidden'); [$a2,$b2]=dayBounds($c,$from,$to);
        $items=rows("SELECT p.name,p.measure_unit,SUM(CASE WHEN m.kind='in' THEN m.qty ELSE 0 END) entradas,SUM(CASE WHEN m.kind='out' THEN -m.qty ELSE 0 END) saidas,SUM(CASE WHEN m.kind='consume' THEN -m.qty ELSE 0 END) consumo,SUM(CASE WHEN m.kind='loss' THEN -m.qty ELSE 0 END) perdas,SUM(CASE WHEN m.kind='adjust' THEN m.qty ELSE 0 END) ajustes FROM vt_stock_movements m JOIN vt_products p ON p.tenant_id=m.tenant_id AND p.id=m.product_id WHERE m.tenant_id=? AND m.created_at>=? AND m.created_at<? GROUP BY p.id ORDER BY p.name",[$t,$a2,$b2]);
        $f=fn($v)=>str_replace('.',',',rtrim(rtrim((string)$v,'0'),'.')?:'0');
        return ['title'=>'Movimentação de estoque','columns'=>['Produto','Unidade','Entradas','Saídas / vendas','Consumo em atendimentos','Perdas','Ajustes'],'rows'=>array_map(fn($r)=>[$r['name'],$r['measure_unit'],$f($r['entradas']),$f($r['saidas']),$f($r['consumo']),$f($r['perdas']),$f($r['ajustes'])],$items),'summary'=>['Produtos movimentados'=>(string)count($items)]];
    }
    if ($type==='preventive') {
        if (!can($c,'schedule.read') && !can($c,'reports')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT e.category,COUNT(*) n,SUM(e.status='applied') applied,SUM(e.status='planned') planned,SUM(e.status='canceled') canceled FROM vt_preventive_events e WHERE e.tenant_id=? AND COALESCE(e.applied_on,e.planned_on) BETWEEN ? AND ? GROUP BY e.category",[$t,$from,$to]);
        $cat=['vaccine'=>'Vacinas','deworming'=>'Vermifugação','ectoparasite'=>'Ectoparasitas','other'=>'Outros'];
        return ['title'=>'Vacinas e preventivos (quantidades, sem dados clínicos)','columns'=>['Categoria','Registros','Aplicados','Previstos','Cancelados'],'rows'=>array_map(fn($r)=>[$cat[$r['category']],(int)$r['n'],(int)$r['applied'],(int)$r['planned'],(int)$r['canceled']],$items),'summary'=>[]];
    }
    if ($type==='commissions') {
        $needFinance();
        $items=rows("SELECT u.name,COUNT(*) n,SUM(c.amount) total,SUM(c.status='paid') paid_n,SUM(CASE WHEN c.status='paid' THEN c.amount ELSE 0 END) paid FROM vt_commissions c JOIN users u ON u.id=c.professional_id WHERE c.tenant_id=? AND c.status<>'canceled' AND c.created_at>=? AND c.created_at<?".($pro?' AND c.professional_id='.(int)$pro:'')." GROUP BY u.id,u.name ORDER BY u.name",[$t,$a,$b]);
        return ['title'=>'Repasses','columns'=>['Veterinário(a)','Itens','Total','Pagos','Valor pago'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],dec(dbCents($r['total'])),(int)$r['paid_n'],dec(dbCents($r['paid']))],$items),'summary'=>['Total de repasses'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['total']),$items)))]];
    }
    if ($type==='expenses') {
        $needFinance();
        $items=rows('SELECT competence_date,category,description,amount,paid_on FROM vt_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? ORDER BY competence_date',[$t,$from,$to]);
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
            // Filtro por veterinário e unidade (sala) com acesso aos registros de origem. O veterinário vê a própria agenda.
            $pf=$c['role']==='vet'?' AND a.professional_id='.(int)$c['id']:((($_GET['professional_id']??'')!=='')?' AND a.professional_id='.integer($_GET['professional_id']):'');
            if (($_GET['unit_id']??'')!=='') $pf.=' AND a.room_id IN (SELECT id FROM vt_resources WHERE tenant_id='.(int)$t.' AND unit_id='.integer($_GET['unit_id']).')';
            $data['today_items']=rows("SELECT a.id,a.start_at,a.end_at,a.status,a.animal_id,a.mode,pt.name animal_name,m.name service_name,u.name professional_name,r.name room_name,e.name equipment_name FROM vt_appointments a LEFT JOIN vt_animals pt ON pt.tenant_id=a.tenant_id AND pt.id=a.animal_id LEFT JOIN vt_services m ON m.tenant_id=a.tenant_id AND m.id=a.service_id JOIN users u ON u.id=a.professional_id LEFT JOIN vt_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id LEFT JOIN vt_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status<>'rescheduled' AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
            $data['metrics']['today']=count($data['today_items']);
            $data['metrics']['unconfirmed']=(int)scalar("SELECT COUNT(*) FROM vt_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='scheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,now(),gmdate('Y-m-d H:i:s',time()+2*86400)]);
            [$wa]=dayBounds($c,(new \DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d'),$today);
            $data['metrics']['no_shows_30d']=(int)scalar("SELECT COUNT(*) FROM vt_appointments a WHERE a.tenant_id=? AND a.status='no_show' AND a.start_at>=? AND a.start_at<?$pf",[$t,$wa,$b]);
        }
        if (can($c,'clinical.read') && $c['is_professional'] && $c['mfa_ok']) {
            $data['metrics']['my_patients']=(int)scalar('SELECT COUNT(*) FROM vt_care_team WHERE tenant_id=? AND professional_id=?',[$t,$c['id']]);
            $data['metrics']['encounter_drafts']=(int)scalar("SELECT COUNT(*) FROM vt_encounters WHERE tenant_id=? AND professional_id=? AND status='draft'",[$t,$c['id']]);
            $data['metrics']['exams_pending']=(int)scalar("SELECT COUNT(*) FROM vt_exam_orders WHERE tenant_id=? AND professional_id=? AND status IN ('requested','collected')",[$t,$c['id']]);
        }
        if (can($c,'schedule.read')) $data['metrics']['returns_due']=count(returnsDue($c,$c['role']==='vet'?(int)$c['id']:null));
        if (can($c,'schedule.read') || can($c,'clinical.assist')) $data['metrics']['vaccines_due']=(int)scalar("SELECT COUNT(*) FROM vt_preventive_events e JOIN vt_animals a ON a.tenant_id=e.tenant_id AND a.id=e.animal_id WHERE e.tenant_id=? AND e.status='planned' AND e.category='vaccine' AND e.planned_on BETWEEN ? AND ? AND a.status='active'",[$t,$today,(new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d')]);
        if ((can($c,'clinical.read') || can($c,'clinical.assist')) && tenantSettings($t)['hospitalization_enabled']) $data['metrics']['admitted']=(int)scalar("SELECT COUNT(*) FROM vt_admissions WHERE tenant_id=? AND status='admitted'",[$t]);
        if (can($c,'stock.read') || can($c,'stock.write')) { require_once __DIR__.'/Stock.php'; $sa=stockAlerts($c); $data['metrics']['stock_alerts']=count($sa['low'])+count($sa['expiring']); }
        if (can($c,'packages.read')) $data['metrics']['package_sessions_left']=(int)scalar("SELECT COALESCE(SUM(total_sessions-used_sessions),0) FROM vt_animal_packages WHERE tenant_id=? AND status='active'",[$t]);
        if (can($c,'patients.read')) $data['metrics']['active_patients']=(int)scalar("SELECT COUNT(*) FROM vt_animals WHERE tenant_id=? AND status='active'",[$t]);
        if (can($c,'schedule.read')) $data['metrics']['waitlist']=(int)scalar("SELECT COUNT(*) FROM vt_waitlist WHERE tenant_id=? AND status='waiting'",[$t]);
        if (can($c,'finance.read')) {
            [$from,$to]=period($c,$_GET);
            $data['metrics']['received_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM vt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
            $data['metrics']['received_today_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM vt_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on=?',[$t,$today]));
            $open=rows('SELECT r.amount,r.discount,r.due_date,(SELECT COALESCE(SUM(p.amount),0) FROM vt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM vt_receivables r WHERE r.tenant_id=? AND r.canceled_at IS NULL',[$t]);
            $data['metrics']['open_cents']=0; $data['metrics']['overdue_cents']=0;
            foreach ($open as $r) { $bal=max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])); $data['metrics']['open_cents']+=$bal; if ($r['due_date']<$today) $data['metrics']['overdue_cents']+=$bal; }
            $data['period']=['from'=>$from,'to'=>$to];
        }
        if (can($c,'patients.read')) $data['metrics']['active_patients']=(int)scalar("SELECT COUNT(*) FROM vt_animals WHERE tenant_id=? AND status='active'",[$t]);
        $alerts=alertList($c); $data['alerts']=array_slice($alerts,0,8); $data['alerts_total']=count($alerts);
        $data['access']=access($t);
        return $data;
    }
    if ($route==='alerts' && $method==='GET') return ['items'=>alertList($c)];
    if ($route==='alerts/dismiss' && $method==='POST') {
        $d=body(); $key=text($d,'key',3,160); $state=choice($d['state']??'dismissed',['dismissed','resolved']);
        $visible=array_column(alertList($c),'key'); if (!in_array($key,$visible,true)) fail(404,'Alerta não encontrado ou já resolvido.','not_found');
        return write($c,function() use($c,$t,$key,$state) { query('INSERT IGNORE INTO vt_alert_dismissals(tenant_id,alert_key,state,actor_id) VALUES (?,?,?,?)',[$t,$key,$state,$c['id']]); trail($c,'alert.'.$state,'alert',null,['key'=>$key]); return ['ok'=>true]; });
    }
    if (preg_match('#^reports/(financial|occupancy|no_shows|sessions|waitlist|returns|patients|receivables|packages|delinquency|stock|preventive|commissions|expenses)$#',$route,$m) && $method==='GET') {
        if (!can($c,'reports') && !isManager($c)) fail(403,'Sem permissão para relatórios.','forbidden');
        [$from,$to]=period($c,$_GET); $data=reportData($c,$m[1],$from,$to);
        $format=choice($_GET['format']??'json',['json','csv','pdf']);
        if ($format==='json') return $data+['from'=>$from,'to'=>$to];
        if (!can($c,'reports.export')) fail(403,'Sem permissão para exportar.','forbidden');
        write($c,fn()=>trail($c,'report.exported','report',null,['type'=>$m[1],'format'=>$format,'from'=>$from,'to'=>$to]));
        $file='vet-'.$m[1].'-'.$from.'-'.$to;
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
