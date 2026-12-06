<?php
declare(strict_types=1);
// Painel, alertas e relatórios gerenciais. Relatórios não são contabilidade fiscal oficial.
namespace VC\AE;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Packages.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice};

function alertList(array $c): array {
    $t=$c['tenant_id']; $s=tenantSettings($t); $today=today($c); $alerts=[];
    $plus=fn(int $days)=>(new \DateTimeImmutable($today))->modify("+$days days")->format('Y-m-d');
    if (can($c,'stock.read')) {
        foreach (rows('SELECT i.id,i.name,i.unit,i.quantity,i.min_quantity,(SELECT MAX(m.id) FROM ae_stock_movements m WHERE m.tenant_id=i.tenant_id AND m.item_id=i.id) last_move FROM ae_inventory_items i WHERE i.tenant_id=? AND i.active=1 AND i.min_quantity>0 AND i.quantity<=i.min_quantity',[$t]) as $i)
            $alerts[]=['key'=>'stock_min:'.$i['id'].':'.(int)$i['last_move'],'type'=>'stock_min','severity'=>dbQty($i['quantity'])<=0?'high':'medium','title'=>'Estoque mínimo: '.$i['name'],'text'=>'Saldo '.rtrim(rtrim($i['quantity'],'0'),'.').' '.$i['unit'].' (mínimo '.rtrim(rtrim($i['min_quantity'],'0'),'.').').','link'=>'estoque'];
        foreach (rows('SELECT l.id,l.lot_code,l.expires_on,l.quantity,i.name,i.unit FROM ae_inventory_lots l JOIN ae_inventory_items i ON i.tenant_id=l.tenant_id AND i.id=l.item_id WHERE l.tenant_id=? AND l.quantity>0 AND l.expires_on IS NOT NULL AND l.expires_on<=?',[$t,$plus((int)$s['alert_days_lots'])]) as $l)
            $alerts[]=['key'=>'lot_expiring:'.$l['id'],'type'=>'lot_expiring','severity'=>$l['expires_on']<$today?'high':'medium','title'=>($l['expires_on']<$today?'Lote vencido: ':'Lote próximo do vencimento: ').$l['name'],'text'=>'Lote '.$l['lot_code'].' · validade '.brDate($l['expires_on']).' · saldo '.rtrim(rtrim($l['quantity'],'0'),'.').' '.$l['unit'].'.','link'=>'estoque'];
    }
    if (can($c,'finance.read')) {
        foreach (rows('SELECT r.id,r.description,r.due_date,r.amount,r.discount,cl.name client_name,(SELECT COALESCE(SUM(p.amount),0) FROM ae_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ae_receivables r JOIN ae_clients cl ON cl.tenant_id=r.tenant_id AND cl.id=r.client_id WHERE r.tenant_id=? AND r.canceled_at IS NULL AND r.due_date<? ORDER BY r.due_date LIMIT 200',[$t,$today]) as $r) {
            $bal=dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid']); if ($bal<=0) continue;
            $alerts[]=['key'=>'receivable_overdue:'.$r['id'],'type'=>'receivable_overdue','severity'=>'high','title'=>'Conta vencida: '.$r['client_name'],'text'=>$r['description'].' · venceu em '.brDate($r['due_date']).' · saldo '.moneyLabel($bal).'.','link'=>'financeiro'];
        }
        foreach (rows('SELECT id,description,due_date,amount FROM ae_expenses WHERE tenant_id=? AND canceled_at IS NULL AND paid_on IS NULL AND due_date<?',[$t,$today]) as $e)
            $alerts[]=['key'=>'expense_overdue:'.$e['id'],'type'=>'expense_overdue','severity'=>'medium','title'=>'Despesa vencida','text'=>$e['description'].' · '.brDate($e['due_date']).' · '.moneyLabel(dbCents($e['amount'])).'.','link'=>'financeiro'];
    }
    if (can($c,'packages.read')) {
        foreach (rows("SELECT k.id,k.name,k.expires_on,k.total_sessions,k.used_sessions,cl.name client_name FROM ae_client_packages k JOIN ae_clients cl ON cl.tenant_id=k.tenant_id AND cl.id=k.client_id WHERE k.tenant_id=? AND k.status='active' AND k.expires_on IS NOT NULL AND k.expires_on<=?",[$t,$plus((int)$s['alert_days_packages'])]) as $k)
            $alerts[]=['key'=>'package_expiring:'.$k['id'].':'.$k['expires_on'],'type'=>'package_expiring','severity'=>'medium','title'=>'Pacote próximo da validade: '.$k['client_name'],'text'=>$k['name'].' · '.((int)$k['total_sessions']-(int)$k['used_sessions']).' sessão(ões) restante(s) · validade '.brDate($k['expires_on']).'.','link'=>'pacotes'];
    }
    if (can($c,'schedule.read')) {
        $proFilter=isManager($c)||!$c['is_professional']?'':' AND e.professional_id='.(int)$c['id'];
        foreach (rows("SELECT e.id,e.return_date,e.client_id,cl.name client_name FROM ae_encounters e JOIN ae_clients cl ON cl.tenant_id=e.tenant_id AND cl.id=e.client_id WHERE e.tenant_id=? AND cl.status='active' AND e.return_date IS NOT NULL AND e.return_date<=?$proFilter AND NOT EXISTS (SELECT 1 FROM ae_appointments a WHERE a.tenant_id=e.tenant_id AND a.client_id=e.client_id AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','in_progress','completed') AND a.start_at>e.created_at AND (e.appointment_id IS NULL OR a.id<>e.appointment_id))",[$t,$plus(7)]) as $r)
            $alerts[]=['key'=>'return_pending:'.$r['id'],'type'=>'return_pending','severity'=>$r['return_date']<$today?'high':'low','title'=>'Retorno a agendar: '.$r['client_name'],'text'=>'Retorno previsto para '.brDate($r['return_date']).'.','link'=>'cliente/'.$r['client_id']];
    }
    $dismissed=array_flip(array_map('strval',query('SELECT alert_key FROM ae_alert_dismissals WHERE tenant_id=?',[$t])->fetchAll(\PDO::FETCH_COLUMN)));
    $out=[]; $seen=[];
    foreach ($alerts as $a) { if (isset($dismissed[$a['key']]) || isset($seen[$a['key']])) continue; $seen[$a['key']]=true; $out[]=$a; }
    usort($out,fn($x,$y)=>['high'=>0,'medium'=>1,'low'=>2][$x['severity']]<=>['high'=>0,'medium'=>1,'low'=>2][$y['severity']]);
    return $out;
}
function reportData(array $c,string $type,string $from,string $to): array {
    $t=$c['tenant_id']; [$a,$b]=dayBounds($c,$from,$to); $pro=($_GET['professional_id']??'')!==''?integer($_GET['professional_id']):null;
    $pf=$pro?' AND a.professional_id='.(int)$pro:'';
    if ($type==='financial') {
        if (!can($c,'finance.read')) fail(403,'Sem permissão.','forbidden');
        $methods=rows('SELECT method,COUNT(*) n,SUM(amount) total FROM ae_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY method ORDER BY total DESC',[$t,$from,$to]);
        $expenses=rows('SELECT category,COUNT(*) n,SUM(amount) total FROM ae_expenses WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY category ORDER BY total DESC',[$t,$from,$to]);
        $months=rows("SELECT DATE_FORMAT(competence_date,'%Y-%m') month,SUM(amount-discount) sold FROM ae_receivables WHERE tenant_id=? AND canceled_at IS NULL AND competence_date BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $cash=rows("SELECT DATE_FORMAT(paid_on,'%Y-%m') month,SUM(amount) received FROM ae_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ? GROUP BY month ORDER BY month",[$t,$from,$to]);
        $sold=array_sum(array_map(fn($r)=>dbCents($r['sold']),$months)); $received=array_sum(array_map(fn($r)=>dbCents($r['received']),$cash)); $exp=array_sum(array_map(fn($r)=>dbCents($r['total']),$expenses));
        $rows=[]; foreach (array_unique(array_merge(array_column($months,'month'),array_column($cash,'month'))) as $mth) { $s=0; $r=0; foreach ($months as $x) if ($x['month']===$mth) $s=dbCents($x['sold']); foreach ($cash as $x) if ($x['month']===$mth) $r=dbCents($x['received']); $rows[]=[$mth,dec($s),dec($r)]; }
        sort($rows);
        return ['title'=>'Faturamento, caixa e despesas','columns'=>['Mês','Faturado (competência)','Recebido (caixa)'],'rows'=>$rows,
            'summary'=>['Faturado por competência'=>moneyLabel($sold),'Recebido no caixa'=>moneyLabel($received),'Despesas por competência'=>moneyLabel($exp),'Resultado operacional estimado'=>moneyLabel($sold-$exp)],
            'extra'=>['methods'=>$methods,'expenses'=>$expenses]];
    }
    if ($type==='procedures') {
        $items=rows("SELECT p.name,COUNT(*) n,SUM(a.price) revenue,SUM(a.client_package_id IS NOT NULL) by_package FROM ae_appointments a JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id WHERE a.tenant_id=? AND a.status='completed' AND a.start_at>=? AND a.start_at<?$pf GROUP BY p.id,p.name ORDER BY n DESC",[$t,$a,$b]);
        $completed=array_sum(array_column($items,'n')); $avulso=array_sum(array_map(fn($r)=>dbCents($r['revenue']),$items)); $avulsoN=$completed-array_sum(array_column($items,'by_package'));
        return ['title'=>'Procedimentos mais realizados','columns'=>['Procedimento','Realizados','Via pacote','Valor avulso'],'rows'=>array_map(fn($r)=>[$r['name'],(int)$r['n'],(int)$r['by_package'],dec(dbCents($r['revenue']))],$items),
            'summary'=>['Atendimentos concluídos'=>(string)$completed,'Ticket médio (avulsos)'=>moneyLabel($avulsoN?intdiv($avulso,$avulsoN):0)]];
    }
    if ($type==='occupancy') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $pros=rows("SELECT u.id,u.name FROM ae_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='professional' OR m.is_professional=1)".($pro?' AND u.id='.(int)$pro:'').' ORDER BY u.name',[$t]);
        $rows=[]; $days=[]; for ($d=new \DateTimeImmutable($from); $d->format('Y-m-d')<=$to; $d=$d->modify('+1 day')) $days[]=(int)$d->format('w');
        foreach ($pros as $p) {
            $avail=0; foreach (rows('SELECT weekday,TIME_TO_SEC(TIMEDIFF(end_time,start_time)) secs FROM ae_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$p['id']]) as $h) $avail+=(int)$h['secs']*count(array_filter($days,fn($w)=>$w===(int)$h['weekday']));
            $s=row("SELECT COALESCE(SUM(CASE WHEN status IN ('scheduled','confirmed','in_progress','completed') THEN TIMESTAMPDIFF(SECOND,start_at,end_at) END),0) booked,SUM(status='completed') done,SUM(status='no_show') noshow,SUM(status='canceled') canceled,COUNT(*) total FROM ae_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status<>'rescheduled' AND start_at>=? AND start_at<?",[$t,$p['id'],$a,$b]);
            $rows[]=[$p['name'],round((int)$s['booked']/3600,1),$avail?round((int)$s['booked']/3600/($avail/3600)*100,1).'%':'sem jornada',(int)$s['done'],(int)$s['noshow'],(int)$s['total']?round((int)$s['noshow']/(int)$s['total']*100,1).'%':'0%',(int)$s['canceled']];
        }
        return ['title'=>'Ocupação da agenda e faltas','columns'=>['Profissional','Horas reservadas','Ocupação','Concluídos','Faltas','Taxa de faltas','Cancelados'],'rows'=>$rows,'summary'=>[]];
    }
    if ($type==='receivables') {
        if (!can($c,'finance.read')) fail(403,'Sem permissão.','forbidden'); require_once __DIR__.'/Finance.php';
        $items=array_values(array_filter(receivableRows($c,'r.canceled_at IS NULL',[]),fn($r)=>!in_array($r['state'],['paid','canceled'],true)));
        $labels=['open'=>'Em aberto','partial'=>'Parcial','overdue'=>'Vencido','partial_overdue'=>'Parcial vencido'];
        return ['title'=>'Recebíveis em aberto','columns'=>['Cliente','Descrição','Vencimento','Valor líquido','Pago','Saldo','Situação'],'rows'=>array_map(fn($r)=>[$r['client_name'],$r['description'],brDate($r['due_date']),dec(dbCents($r['amount'])-dbCents($r['discount'])),dec(dbCents($r['paid'])),$r['balance'],$labels[$r['state']]??$r['state']],$items),
            'summary'=>['Saldo a receber'=>moneyLabel(array_sum(array_map(fn($r)=>dbCents($r['balance']),$items)))]];
    }
    if ($type==='packages') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        $sold=rows('SELECT k.name,cl.name client_name,k.purchased_on,k.total_sessions,k.used_sessions,k.price,k.status,k.expires_on FROM ae_client_packages k JOIN ae_clients cl ON cl.tenant_id=k.tenant_id AND cl.id=k.client_id WHERE k.tenant_id=? AND k.purchased_on BETWEEN ? AND ? ORDER BY k.purchased_on',[$t,$from,$to]);
        $consumed=(int)scalar('SELECT COALESCE(SUM(quantity),0) FROM ae_package_sessions WHERE tenant_id=? AND created_at>=? AND created_at<?',[$t,$a,$b]);
        $st=['active'=>'Ativo','completed'=>'Concluído','expired'=>'Vencido','canceled'=>'Cancelado'];
        return ['title'=>'Pacotes vendidos e consumo','columns'=>['Pacote','Cliente','Compra','Sessões usadas','Valor','Validade','Situação'],'rows'=>array_map(fn($k)=>[$k['name'],$k['client_name'],brDate($k['purchased_on']),$k['used_sessions'].'/'.$k['total_sessions'],dec(dbCents($k['price'])),brDate($k['expires_on']),$st[$k['status']]],$sold),
            'summary'=>['Pacotes vendidos'=>(string)count($sold),'Valor vendido'=>moneyLabel(array_sum(array_map(fn($k)=>dbCents($k['price']),$sold))),'Sessões consumidas no período (líquido)'=>(string)$consumed]];
    }
    if ($type==='stock') {
        if (!can($c,'stock.read')) fail(403,'Sem permissão.','forbidden');
        $items=rows("SELECT i.name,i.unit,SUM(CASE WHEN m.kind='consumption' THEN -m.quantity ELSE 0 END) consumed,SUM(CASE WHEN m.kind='loss' THEN -m.quantity ELSE 0 END) lost,SUM(CASE WHEN m.kind='in' THEN m.quantity ELSE 0 END) received,SUM(CASE WHEN m.kind='reversal' THEN m.quantity ELSE 0 END) reversed,SUM(CASE WHEN m.kind IN ('consumption','loss') THEN -m.quantity*i.unit_cost ELSE 0 END) cost FROM ae_stock_movements m JOIN ae_inventory_items i ON i.tenant_id=m.tenant_id AND i.id=m.item_id WHERE m.tenant_id=? AND m.created_at>=? AND m.created_at<? GROUP BY i.id,i.name,i.unit ORDER BY consumed DESC",[$t,$a,$b]);
        $q=fn($v)=>rtrim(rtrim(number_format((float)$v,3,'.',''),'0'),'.');
        return ['title'=>'Consumo de estoque','columns'=>['Item','Unidade','Entradas','Consumo em atendimentos','Perdas','Estornos','Custo estimado (consumo + perdas)'],'rows'=>array_map(fn($r)=>[$r['name'],$r['unit'],$q($r['received']),$q($r['consumed']),$q($r['lost']),$q($r['reversed']),number_format((float)$r['cost'],2,'.','')],$items),
            'summary'=>['Custo é estimado pelo custo unitário atual do item.'=>'']];
    }
    fail(404,'Relatório não encontrado.','not_found');
}
function reportsRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='dashboard' && $method==='GET') {
        if (!can($c,'dashboard')) fail(403,'Sem permissão.','forbidden');
        if (can($c,'packages.read')) write($c,fn()=>expirePackages($c));
        $today=today($c); [$a,$b]=dayBounds($c,$today,$today); $data=['today'=>$today,'metrics'=>[]];
        if (can($c,'schedule.read')) {
            $pf=(!isManager($c) && $c['role']==='professional')?' AND a.professional_id='.(int)$c['id']:'';
            $data['today_items']=rows("SELECT a.id,a.start_at,a.end_at,a.status,a.client_id,cl.name client_name,p.name procedure_name,u.name professional_name,r.name room_name FROM ae_appointments a LEFT JOIN ae_clients cl ON cl.tenant_id=a.tenant_id AND cl.id=a.client_id LEFT JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id JOIN users u ON u.id=a.professional_id LEFT JOIN ae_rooms r ON r.tenant_id=a.tenant_id AND r.id=a.room_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status NOT IN ('rescheduled') AND a.start_at>=? AND a.start_at<?$pf ORDER BY a.start_at",[$t,$a,$b]);
            $data['upcoming']=rows("SELECT a.id,a.start_at,a.status,cl.name client_name,p.name procedure_name,u.name professional_name FROM ae_appointments a LEFT JOIN ae_clients cl ON cl.tenant_id=a.tenant_id AND cl.id=a.client_id LEFT JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed') AND a.start_at>=?$pf ORDER BY a.start_at LIMIT 8",[$t,$b]);
            $data['metrics']['today']=count($data['today_items']);
            $data['metrics']['unconfirmed']=(int)scalar("SELECT COUNT(*) FROM ae_appointments a WHERE a.tenant_id=? AND a.kind='appointment' AND a.status='scheduled' AND a.start_at>=? AND a.start_at<?$pf",[$t,now(),gmdate('Y-m-d H:i:s',time()+2*86400)]);
        }
        if (can($c,'finance.read')) {
            [$from,$to]=period($c,$_GET);
            $data['metrics']['received_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ae_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on BETWEEN ? AND ?',[$t,$from,$to]));
            $data['metrics']['received_today_cents']=dbCents(scalar('SELECT COALESCE(SUM(amount),0) FROM ae_payments WHERE tenant_id=? AND reversed_at IS NULL AND paid_on=?',[$t,$today]));
            $open=rows('SELECT r.amount,r.discount,r.due_date,(SELECT COALESCE(SUM(p.amount),0) FROM ae_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ae_receivables r WHERE r.tenant_id=? AND r.canceled_at IS NULL',[$t]);
            $data['metrics']['open_cents']=0; $data['metrics']['overdue_cents']=0;
            foreach ($open as $r) { $bal=max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])); $data['metrics']['open_cents']+=$bal; if ($r['due_date']<$today) $data['metrics']['overdue_cents']+=$bal; }
            $data['period']=['from'=>$from,'to'=>$to];
        }
        if (can($c,'clients.read')) $data['metrics']['active_clients']=(int)scalar("SELECT COUNT(*) FROM ae_clients WHERE tenant_id=? AND status='active'",[$t]);
        $alerts=alertList($c); $data['alerts']=array_slice($alerts,0,8); $data['alerts_total']=count($alerts);
        $data['access']=access($t);
        return $data;
    }
    if ($route==='alerts' && $method==='GET') return ['items'=>alertList($c)];
    if ($route==='alerts/dismiss' && $method==='POST') {
        $d=body(); $key=text($d,'key',3,120); $state=choice($d['state']??'dismissed',['dismissed','resolved']);
        $visible=array_column(alertList($c),'key'); if (!in_array($key,$visible,true)) fail(404,'Alerta não encontrado ou já resolvido.','not_found');
        return write($c,function() use($c,$t,$key,$state) { query('INSERT IGNORE INTO ae_alert_dismissals(tenant_id,alert_key,state,actor_id) VALUES (?,?,?,?)',[$t,$key,$state,$c['id']]); trail($c,'alert.'.$state,'alert',null,['key'=>$key]); return ['ok'=>true]; });
    }
    if (preg_match('#^reports/(financial|procedures|occupancy|receivables|packages|stock)$#',$route,$m) && $method==='GET') {
        if (!can($c,'reports')) fail(403,'Sem permissão para relatórios.','forbidden');
        [$from,$to]=period($c,$_GET); $data=reportData($c,$m[1],$from,$to);
        $format=choice($_GET['format']??'json',['json','csv','pdf']);
        if ($format==='json') return $data+['from'=>$from,'to'=>$to];
        if (!can($c,'reports.export')) fail(403,'Sem permissão para exportar.','forbidden');
        write($c,fn()=>trail($c,'report.exported','report',null,['type'=>$m[1],'format'=>$format,'from'=>$from,'to'=>$to]));
        $file='aesthetics-'.$m[1].'-'.$from.'-'.$to;
        if ($format==='csv') csvFile($data['columns'],$data['rows'],$file.'.csv');
        $html='<h1>'.esc($data['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Período '.esc(brDate($from)).' a '.esc(brDate($to)).' · Gerado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p>';
        if ($data['summary']) { $html.='<table>'; foreach ($data['summary'] as $k=>$v) $html.='<tr><th>'.esc($k).'</th><td class="right">'.esc($v).'</td></tr>'; $html.='</table><br>'; }
        $html.='<table><thead><tr>'; foreach ($data['columns'] as $col) $html.='<th>'.esc($col).'</th>'; $html.='</tr></thead><tbody>';
        foreach ($data['rows'] as $r) { $html.='<tr>'; foreach ($r as $v) $html.='<td>'.esc($v).'</td>'; $html.='</tr>'; }
        if (!$data['rows']) $html.='<tr><td colspan="'.count($data['columns']).'">Sem dados no período.</td></tr>';
        $html.='</tbody></table><p class="muted" style="margin-top:18px">Relatório gerencial. Não substitui escrituração contábil ou fiscal oficial. Não contém registros clínicos.</p>';
        sendFile(pdfBytes($html,count($data['columns'])>5),'application/pdf',$file.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
