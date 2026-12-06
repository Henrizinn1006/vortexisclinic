<?php
declare(strict_types=1);
// Painel com drill-down, indicadores com denominador explícito, relatórios, alertas e exportações protegidas
// (token de uso limitado, expiração curta, mesma sessão e trilha de auditoria). Nada clínico.
namespace VC\MG;

require_once __DIR__.'/Schedule.php';
require_once __DIR__.'/Stock.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

function pdfBytes(string $body,bool $landscape=false): string {
    require_once dirname(__DIR__).'/vendor/pdf-package/dompdf/autoload.inc.php';
    $temp=\VC\config()['storage'].'/pdf-cache'; if (!is_dir($temp)) mkdir($temp,0700,true);
    $o=new \Dompdf\Options(); $o->set('isRemoteEnabled',false); $o->set('isPhpEnabled',false); $o->set('isJavascriptEnabled',false); $o->set('defaultFont','DejaVu Sans');
    $o->set('tempDir',$temp); $o->set('fontCache',$temp); $o->set('chroot',realpath(dirname(__DIR__).'/vendor/pdf-package'));
    $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><style>@page{margin:36px}body{font-family:DejaVu Sans;font-size:9.5px;color:#1C2B33;line-height:1.5}h1{color:#173B63;font-size:17px;margin:4px 0 10px}.brand{font-size:10px;letter-spacing:3px;color:#173B63;border-bottom:2px solid #28A67A;padding-bottom:6px}.muted{color:#5B6B77}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border-bottom:1px solid #DFEAE7;text-align:left;padding:5px;word-wrap:break-word;vertical-align:top}th{background:#E6F6F0}tr{page-break-inside:avoid}.right{text-align:right}</style></head><body><p class="brand">VORTEXIS MANAGEMENT</p>'.$body.'</body></html>';
    $pdf=new \Dompdf\Dompdf($o); $pdf->loadHtml($html,'UTF-8'); $pdf->setPaper('A4',$landscape?'landscape':'portrait'); $pdf->render(); return (string)$pdf->output();
}
function sendFile(string $bytes,string $mime,string $filename): never {
    header_remove('Content-Type'); header('Content-Type: '.$mime); header('Cache-Control: no-store, private');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^a-zA-Z0-9._-]/','-',$filename).'"'); header('Content-Length: '.strlen($bytes)); echo $bytes; exit;
}
function csvBytes(array $columns,array $items): string {
    $out=fopen('php://temp','w+b'); fwrite($out,"\xEF\xBB\xBF");
    // Neutraliza fórmulas (injeção em planilhas).
    foreach (array_merge([$columns],$items) as $line) fputcsv($out,array_map(fn($v)=>preg_match('/^[\s]*[=+@\-\t\r]/u',(string)$v)?"'".$v:(string)$v,$line),';','"','');
    rewind($out); return (string)stream_get_contents($out);
}
function money(mixed $dec): string { return moneyLabel(dbCents($dec)); }
function pct(int $num,int $den): ?float { return $den>0?round($num*100/$den,1):null; }

/** Filtros comuns: período, unidade (dentro do escopo), especialidade, profissional. */
function dashFilters(array $c,array $q): array {
    [$from,$to]=period($c,$q,400); [$a,$b]=dayBounds($c,$from,$to);
    $unit=($q['unit_id']??'')!==''?assertUnit($c,$q['unit_id']):null; $spec=($q['specialty_id']??'')!==''?integer($q['specialty_id']):null; $pro=($q['professional_id']??'')!==''?integer($q['professional_id']):null;
    if ($c['role']==='professional' && !can($c,'schedule.write')) $pro=$c['id'];
    [$uw,$ua]=unitScope($c,'a.unit_id'); $w="a.tenant_id=? AND a.kind='appointment' AND a.start_at>=? AND a.start_at<? AND $uw"; $args=array_merge([$c['tenant_id'],$a,$b],$ua);
    if ($unit) { $w.=' AND a.unit_id=?'; $args[]=$unit; } if ($spec) { $w.=' AND a.specialty_id=?'; $args[]=$spec; } if ($pro) { $w.=' AND a.professional_id=?'; $args[]=$pro; }
    return compact('from','to','a','b','unit','spec','pro','w','args');
}
/** Minutos disponíveis = jornada cadastrada dos profissionais no período (menos feriados). Denominador da ocupação. */
function availableMinutes(array $c,array $f): int {
    $t=$c['tenant_id']; [$uw,$ua]=unitScope($c,'h.unit_id'); $w="h.tenant_id=? AND h.user_id IS NOT NULL AND $uw"; $a=array_merge([$t],$ua);
    if ($f['unit']) { $w.=' AND h.unit_id=?'; $a[]=$f['unit']; } if ($f['pro']) { $w.=' AND h.user_id=?'; $a[]=$f['pro']; }
    if ($f['spec']) { $w.=' AND EXISTS (SELECT 1 FROM mg_professional_specialties ps WHERE ps.tenant_id=h.tenant_id AND ps.user_id=h.user_id AND ps.specialty_id=?)'; $a[]=$f['spec']; }
    $byDay=[]; foreach (rows("SELECT h.unit_id,h.weekday,TIMESTAMPDIFF(MINUTE,h.start_time,h.end_time) m FROM mg_work_hours h WHERE $w",$a) as $r) $byDay[(int)$r['weekday']][]=$r;
    $hol=[]; foreach (rows('SELECT holiday_on,unit_id FROM mg_holidays WHERE tenant_id=? AND holiday_on BETWEEN ? AND ?',[$t,$f['from'],$f['to']]) as $h) $hol[$h['holiday_on']][]=$h['unit_id'];
    $sum=0; for ($d=new \DateTimeImmutable($f['from']);$d->format('Y-m-d')<=$f['to'];$d=$d->modify('+1 day')) foreach ($byDay[(int)$d->format('w')]??[] as $r) {
        $h=$hol[$d->format('Y-m-d')]??[]; if (in_array(null,$h,true) || in_array($r['unit_id'],$h)) continue; $sum+=(int)$r['m']; }
    return $sum;
}
function dashboard(array $c,array $q): array {
    $t=$c['tenant_id']; $f=dashFilters($c,$q); $W=$f['w']; $A=$f['args'];
    $st=[]; foreach (rows("SELECT a.status,COUNT(*) n,SUM(TIMESTAMPDIFF(MINUTE,a.start_at,a.end_at)) mins FROM mg_appointments a WHERE $W GROUP BY a.status",$A) as $r) $st[$r['status']]=['n'=>(int)$r['n'],'mins'=>(int)$r['mins']];
    $n=fn($s)=>$st[$s]['n']??0; $total=array_sum(array_column($st,'n'));
    $done=$n('completed'); $ns=$n('no_show'); $canc=$n('canceled'); $booked=array_sum(array_map(fn($s)=>$st[$s]['mins']??0,ACTIVE_STATUSES)); $avail=availableMinutes($c,$f);
    $drill=fn(array $p)=>['route'=>'agenda','params'=>array_filter(['from'=>$f['from'],'to'=>$f['to'],'unit_id'=>$f['unit'],'specialty_id'=>$f['spec'],'professional_id'=>$f['pro']]+$p,fn($v)=>$v!==null)];
    $cards=[
        ['key'=>'appointments','label'=>'Agendamentos','value'=>$total,'definition'=>'Todos os atendimentos com início no período (inclui cancelados e faltas). Bloqueios não contam.','drill'=>$drill([])],
        ['key'=>'completed','label'=>'Realizados','value'=>$done,'definition'=>'Atendimentos com estado "Realizado".','drill'=>$drill(['status'=>'completed'])],
        ['key'=>'occupancy','label'=>'Ocupação','value'=>pct($booked,$avail),'unit'=>'%','numerator'=>$booked,'denominator'=>$avail,'definition'=>'Minutos agendados não cancelados e sem falta ÷ minutos de jornada cadastrada dos profissionais no período (feriados descontados). Sem jornada cadastrada = indisponível.','drill'=>$drill([])],
        ['key'=>'no_show_rate','label'=>'Taxa de faltas','value'=>pct($ns,$done+$ns),'unit'=>'%','numerator'=>$ns,'denominator'=>$done+$ns,'definition'=>'Faltas ÷ (realizados + faltas). Cancelados não entram no denominador.','drill'=>$drill(['status'=>'no_show'])],
        ['key'=>'cancel_rate','label'=>'Cancelamentos','value'=>pct($canc,$total),'unit'=>'%','numerator'=>$canc,'denominator'=>$total,'definition'=>'Cancelados (inclui remarcações) ÷ todos os agendamentos do período.','drill'=>$drill(['status'=>'canceled'])],
        ['key'=>'new_patients','label'=>'Novos pacientes','value'=>(int)scalar('SELECT COUNT(*) FROM mg_patients WHERE tenant_id=? AND created_at>=? AND created_at<?',[$t,$f['a'],$f['b']]),'definition'=>'Cadastros administrativos criados no período (todas as unidades).','drill'=>['route'=>'pacientes','params'=>[]]],
        ['key'=>'waitlist','label'=>'Lista de espera','value'=>(int)scalar("SELECT COUNT(*) FROM mg_waitlist WHERE tenant_id=? AND status='waiting'",[$t]),'definition'=>'Pessoas aguardando vaga agora (não depende do período).','drill'=>['route'=>'agenda','params'=>['view'=>'waitlist']]],
    ];
    $byPro=rows("SELECT a.professional_id id,u.name,COUNT(*) total,SUM(a.status='completed') completed,SUM(a.status='no_show') no_show,SUM(a.status='canceled') canceled FROM mg_appointments a JOIN users u ON u.id=a.professional_id WHERE $W GROUP BY a.professional_id ORDER BY total DESC",$A);
    $byUnit=rows("SELECT a.unit_id id,un.name,COUNT(*) total,SUM(a.status='completed') completed,SUM(a.status='no_show') no_show FROM mg_appointments a JOIN mg_units un ON un.tenant_id=a.tenant_id AND un.id=a.unit_id WHERE $W GROUP BY a.unit_id ORDER BY un.name",$A);
    $bySpec=rows("SELECT a.specialty_id id,COALESCE(s.name,'Sem especialidade') name,COUNT(*) total,SUM(a.status='completed') completed FROM mg_appointments a LEFT JOIN mg_specialties s ON s.tenant_id=a.tenant_id AND s.id=a.specialty_id WHERE $W GROUP BY a.specialty_id ORDER BY total DESC",$A);
    $out=['from'=>$f['from'],'to'=>$f['to'],'filters'=>['unit_id'=>$f['unit'],'specialty_id'=>$f['spec'],'professional_id'=>$f['pro']],'cards'=>$cards,'by_professional'=>$byPro,'by_unit'=>$byUnit,'by_specialty'=>$bySpec,'finance'=>null,
        'external'=>['events'=>count(externalEvents($c,$f['a'],$f['b'],$f['pro'])),'definition'=>'Atendimentos dos produtos vinculados no período (somente leitura, não somados aos indicadores acima).']];
    if (can($c,'dashboard.finance') && can($c,'finance.read')) {
        [$uw,$ua]=unitScope($c,'e.unit_id'); $ew="e.tenant_id=? AND e.status<>'canceled' AND $uw"; $ea=array_merge([$t],$ua); if ($f['unit']) { $ew.=' AND e.unit_id=?'; $ea[]=$f['unit']; } if ($f['pro']) { $ew.=' AND e.professional_id=?'; $ea[]=$f['pro']; }
        $billed=dbCents(scalar("SELECT COALESCE(SUM(e.amount),0) FROM mg_billing_entries e WHERE $ew AND e.competence_date BETWEEN ? AND ?",array_merge($ea,[$f['from'],$f['to']])));
        $overdue=dbCents(scalar("SELECT COALESCE(SUM(e.amount-(SELECT COALESCE(SUM(x.amount),0) FROM mg_payment_allocations x WHERE x.tenant_id=e.tenant_id AND x.entry_id=e.id)),0) FROM mg_billing_entries e WHERE $ew AND e.status IN ('open','partial') AND e.due_date<?",array_merge($ea,[today($c)])));
        $cash=cashSummary($c,$f['from'],$f['to'],$f['unit']); $billedCount=(int)scalar("SELECT COUNT(*) FROM mg_billing_entries e WHERE $ew AND e.appointment_id IS NOT NULL AND e.competence_date BETWEEN ? AND ?",array_merge($ea,[$f['from'],$f['to']]));
        $apptBilled=dbCents(scalar("SELECT COALESCE(SUM(e.amount),0) FROM mg_billing_entries e WHERE $ew AND e.appointment_id IS NOT NULL AND e.competence_date BETWEEN ? AND ?",array_merge($ea,[$f['from'],$f['to']])));
        $ext=externalRevenue($c,$f['from'],$f['to'],$f['unit']);
        $out['finance']=['cards'=>[
            ['key'=>'billed','label'=>'Faturado (competência)','cents'=>$billed,'definition'=>'Soma dos lançamentos a receber não cancelados com competência no período.','drill'=>['route'=>'financeiro','params'=>['date_field'=>'competence_date','from'=>$f['from'],'to'=>$f['to']]]],
            ['key'=>'received','label'=>'Recebido (caixa)','cents'=>$cash['totals']['received']-$cash['totals']['refunded'],'definition'=>'Pagamentos com data no período menos estornos com data no período.','drill'=>['route'=>'financeiro','params'=>['view'=>'payments','from'=>$f['from'],'to'=>$f['to']]]],
            ['key'=>'expenses','label'=>'Despesas pagas','cents'=>$cash['totals']['paid'],'definition'=>'Despesas com pagamento no período (inclui repasses pagos).','drill'=>['route'=>'financeiro','params'=>['view'=>'expenses','date_field'=>'paid_on','from'=>$f['from'],'to'=>$f['to']]]],
            ['key'=>'net_cash','label'=>'Resultado de caixa','cents'=>$cash['totals']['net'],'definition'=>$cash['definition'],'drill'=>['route'=>'financeiro','params'=>['view'=>'cash','from'=>$f['from'],'to'=>$f['to']]]],
            ['key'=>'overdue','label'=>'Em atraso (hoje)','cents'=>$overdue,'definition'=>'Saldo em aberto de lançamentos com vencimento anterior a hoje (não depende do período).','drill'=>['route'=>'financeiro','params'=>['status'=>'overdue']]],
            ['key'=>'avg_ticket','label'=>'Ticket médio','cents'=>$billedCount?intdiv($apptBilled,$billedCount):null,'numerator'=>$apptBilled,'denominator'=>$billedCount,'definition'=>'Faturado de atendimentos ÷ número de atendimentos faturados na competência (pacotes não entram).','drill'=>null],
        ],'external'=>$ext,'external_definition'=>'Recebido nos produtos vinculados com "incluir financeiro" ativo. Mostrado à parte para não duplicar com o financeiro do Management.'];
    }
    return $out;
}

/** Relatórios tabulares (mesma fonte para tela, CSV e PDF — garante consistência). */
function reportData(array $c,string $type,array $q): array {
    $t=$c['tenant_id']; $f=dashFilters($c,$q); $loc=fn($u)=>utcToLocal($c,$u)->format('d/m/Y H:i');
    $needFin=['receivables','payments','expenses','cash','payout_batch']; if (in_array($type,$needFin,true) && !can($c,'finance.read') && !($type==='payout_batch' && can($c,'payouts.read'))) fail(403,'Sem permissão para relatórios financeiros.','forbidden');
    switch ($type) {
        case 'appointments': case 'no_shows':
            $w=$f['w'].($type==='no_shows'?" AND a.status='no_show'":''); $rows=appointmentRows($c,$w,$f['args']);
            return ['title'=>$type==='no_shows'?'Faltas':'Agendamentos','columns'=>['Início','Unidade','Profissional','Especialidade','Serviço','Paciente','Sala','Estado','Encaixe','Valor'],
                'rows'=>array_map(fn($r)=>[$loc($r['start_at']),$r['unit_name'],$r['professional_name'],$r['specialty_name']??'',$r['service_name']??'',$r['patient_name']??'',$r['room_name']??'',STATUSES[$r['status']],$r['is_fit_in']?'Sim':'',money($r['price'])],$rows),
                'summary'=>['Total'=>count($rows)]];
        case 'occupancy':
            $d=dashboard($c,$q); $occ=$d['cards'][2];
            return ['title'=>'Ocupação por profissional','columns'=>['Profissional','Agendamentos','Realizados','Faltas','Cancelados'],'rows'=>array_map(fn($r)=>[$r['name'],$r['total'],$r['completed'],$r['no_show'],$r['canceled']],$d['by_professional']),
                'summary'=>['Ocupação geral'=>$occ['value']===null?'—':str_replace('.',',',(string)$occ['value']).'%','Minutos agendados'=>$occ['numerator'],'Minutos de jornada'=>$occ['denominator'],'Definição'=>$occ['definition']]];
        case 'receivables':
            [$w,$a]=entryFilter($c,['date_field'=>'competence_date','from'=>$f['from'],'to'=>$f['to'],'unit_id'=>$f['unit']]+array_intersect_key($q,['status'=>1])); $rows=entryRows($c,$w,$a,5000);
            $sum=0; $rec=0; foreach ($rows as $r) if ($r['status']!=='canceled') { $sum+=dbCents($r['amount']); $rec+=dbCents($r['received']); }
            return ['title'=>'Contas a receber (competência)','columns'=>['Competência','Vencimento','Unidade','Paciente','Descrição','Parcela','Valor','Recebido','Situação'],
                'rows'=>array_map(fn($r)=>[brDate($r['competence_date']),brDate($r['due_date']),$r['unit_name'],$r['patient_name']??'',$r['description'],$r['installment_no'].'/'.$r['installments'],money($r['amount']),money($r['received']),['open'=>'Em aberto','partial'=>'Parcial','paid'=>'Pago','canceled'=>'Cancelado'][$r['status']]],$rows),
                'summary'=>['Total (sem cancelados)'=>moneyLabel($sum),'Recebido'=>moneyLabel($rec),'Em aberto'=>moneyLabel($sum-$rec)]];
        case 'payments':
            [$uw,$ua]=unitScope($c,'p.unit_id'); $w="p.tenant_id=? AND p.paid_on BETWEEN ? AND ? AND $uw"; $a=array_merge([$t,$f['from'],$f['to']],$ua); if ($f['unit']) { $w.=' AND p.unit_id=?'; $a[]=$f['unit']; }
            $rows=rows("SELECT p.*,u.name unit_name FROM mg_payments p JOIN mg_units u ON u.tenant_id=p.tenant_id AND u.id=p.unit_id WHERE $w ORDER BY p.paid_on,p.id",$a); $sum=array_sum(array_map(fn($r)=>dbCents($r['amount']),$rows));
            return ['title'=>'Recebimentos e estornos','columns'=>['Data','Unidade','Forma','Valor','Taxa','Referência','Tipo','Conciliado'],'rows'=>array_map(fn($r)=>[brDate($r['paid_on']),$r['unit_name'],METHODS[$r['method']],money($r['amount']),money($r['fee']),$r['reference'],$r['reversal_of_id']?'Estorno de #'.$r['reversal_of_id']:'Pagamento',$r['reconciled_at']?'Sim':'Não'],$rows),'summary'=>['Líquido'=>moneyLabel($sum)]];
        case 'expenses':
            [$uw,$ua]=unitScope($c,'x.unit_id'); $w="x.tenant_id=? AND x.competence_date BETWEEN ? AND ? AND $uw"; $a=array_merge([$t,$f['from'],$f['to']],$ua); if ($f['unit']) { $w.=' AND x.unit_id=?'; $a[]=$f['unit']; }
            $rows=rows("SELECT x.*,u.name unit_name,cat.name category_name,cc.name cc_name FROM mg_expenses x JOIN mg_units u ON u.tenant_id=x.tenant_id AND u.id=x.unit_id LEFT JOIN mg_categories cat ON cat.tenant_id=x.tenant_id AND cat.id=x.category_id LEFT JOIN mg_cost_centers cc ON cc.tenant_id=x.tenant_id AND cc.id=x.cost_center_id WHERE $w ORDER BY x.competence_date,x.id",$a);
            return ['title'=>'Despesas (competência)','columns'=>['Competência','Vencimento','Pago em','Unidade','Descrição','Categoria','Centro de custo','Valor','Situação'],'rows'=>array_map(fn($r)=>[brDate($r['competence_date']),brDate($r['due_date']),brDate($r['paid_on']),$r['unit_name'],$r['description'],$r['category_name']??'',$r['cc_name']??'',money($r['amount']),['open'=>'Em aberto','paid'=>'Paga','canceled'=>'Cancelada'][$r['status']]],$rows),
                'summary'=>['Total (sem canceladas)'=>moneyLabel(array_sum(array_map(fn($r)=>$r['status']==='canceled'?0:dbCents($r['amount']),$rows)))]];
        case 'cash':
            $s=cashSummary($c,$f['from'],$f['to'],$f['unit']);
            return ['title'=>'Caixa por dia','columns'=>['Dia','Recebido','Estornos','Taxas','Despesas pagas','Saldo acumulado'],'rows'=>array_map(fn($d)=>[brDate($d['day']),moneyLabel($d['received']),moneyLabel($d['refunded']),moneyLabel($d['fees']),moneyLabel($d['paid']),moneyLabel($d['balance'])],$s['days']),
                'summary'=>['Resultado'=>moneyLabel($s['totals']['net']),'Definição'=>$s['definition']]];
        case 'payout_batch':
            $b=batchRow($c,integer($q['batch_id']??0)); if ($b['unit_id'] && !unitAllowed($c,(int)$b['unit_id'])) fail(404,'Lote não encontrado.','not_found'); $items=batchItems($c,(int)$b['id']);
            return ['title'=>'Repasse — lote #'.$b['id'].' — '.$b['professional_name'],'columns'=>['Data','Unidade','Paciente','Serviço','Regra','Base','Repasse','Observação'],
                'rows'=>array_map(function($i) { $r=json_decode($i['rule_snapshot'],true); return [brDate($i['reference_date']),$i['unit_name'],$i['patient_name']??'',$i['service_name']??'',($r['kind']==='fixed'?'Fixo R$ ':'').str_replace('.',',',rtrim(rtrim($r['value'],'0'),'.')).($r['kind']==='percent'?'% ':' ').'· '.PAYOUT_BASES[$r['base']].' (regra #'.$r['id'].')',money($i['base_amount']),money($i['amount']),$i['note']]; },$items),
                'summary'=>['Período'=>brDate($b['period_from']).' a '.brDate($b['period_to']),'Situação'=>BATCH_STATUSES[$b['status']],'Total'=>money($b['total']),'Fechado por'=>$b['closed_by_name']??'—','Aprovado por'=>$b['approved_by_name']??'—']];
        case 'stock':
            if (!can($c,'stock.read')) fail(403,'Sem permissão.','forbidden'); $al=stockAlerts($c,$f['unit']);
            [$uw,$ua]=unitScope($c,'b.unit_id'); $rows=rows("SELECT i.sku,i.name,i.measure_unit,un.name unit_name,b.lot,b.expires_on,b.qty FROM mg_inventory_balances b JOIN mg_inventory_items i ON i.tenant_id=b.tenant_id AND i.id=b.item_id JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id WHERE b.tenant_id=? AND b.qty<>0 AND $uw".($f['unit']?' AND b.unit_id=?':'').' ORDER BY i.name,un.name,b.lot',array_merge([$t],$ua,$f['unit']?[$f['unit']]:[]));
            return ['title'=>'Posição de estoque','columns'=>['Código','Item','Unidade','Lote','Validade','Quantidade','Medida'],'rows'=>array_map(fn($r)=>[$r['sku'],$r['name'],$r['unit_name'],$r['lot'],brDate($r['expires_on']),str_replace('.',',',$r['qty']),$r['measure_unit']],$rows),
                'summary'=>['Itens abaixo do mínimo'=>count($al['low']),'Lotes vencidos ou vencendo em 30 dias'=>count($al['expiring'])]];
    }
    fail(404,'Relatório não encontrado.');
}
const REPORT_TYPES=['appointments'=>'Agendamentos','no_shows'=>'Faltas','occupancy'=>'Ocupação','receivables'=>'Contas a receber','payments'=>'Recebimentos','expenses'=>'Despesas','cash'=>'Caixa','payout_batch'=>'Lote de repasse','stock'=>'Estoque'];

function alertList(array $c): array {
    $t=$c['tenant_id']; $out=[]; $today=today($c); $s=tenantSettings($t);
    if (can($c,'finance.read')) {
        [$uw,$ua]=unitScope($c,'unit_id');
        $n=(int)scalar("SELECT COUNT(*) FROM mg_billing_entries WHERE tenant_id=? AND status IN ('open','partial') AND due_date<? AND $uw",array_merge([$t,$today],$ua)); if ($n) $out[]=['key'=>"overdue:$today",'level'=>'warning','text'=>"$n lançamento(s) a receber em atraso.",'route'=>'financeiro','params'=>['status'=>'overdue']];
        $lim=(new \DateTimeImmutable($today))->modify('+'.(int)$s['alert_days_due'].' days')->format('Y-m-d');
        $n=(int)scalar("SELECT COUNT(*) FROM mg_expenses WHERE tenant_id=? AND status='open' AND due_date<=? AND $uw",array_merge([$t,$lim],$ua)); if ($n) $out[]=['key'=>"expenses_due:$today",'level'=>'info','text'=>"$n despesa(s) vencendo em até {$s['alert_days_due']} dia(s) ou vencidas.",'route'=>'financeiro','params'=>['view'=>'expenses','status'=>'open']];
    }
    if (can($c,'payouts.approve')) { $n=(int)scalar("SELECT COUNT(*) FROM mg_payout_batches WHERE tenant_id=? AND status='closed'",[$t]); if ($n) $out[]=['key'=>"payout_approve:$n:$today",'level'=>'info','text'=>"$n lote(s) de repasse aguardando aprovação.",'route'=>'repasses','params'=>['status'=>'closed']]; }
    if (can($c,'stock.read')) { $al=stockAlerts($c);
        foreach ($al['low'] as $r) $out[]=['key'=>"stock_low:{$r['item_id']}:{$r['unit_id']}",'level'=>'warning','text'=>"{$r['name']} abaixo do mínimo em {$r['unit_name']}.",'route'=>'estoque','params'=>['unit_id'=>$r['unit_id']]];
        foreach ($al['expiring'] as $r) $out[]=['key'=>"stock_exp:{$r['item_id']}:{$r['unit_id']}:{$r['lot']}",'level'=>$r['expired']?'danger':'warning','text'=>"{$r['name']} lote {$r['lot']} ".($r['expired']?'vencido':'vence').' em '.brDate($r['expires_on']).", {$r['unit_name']}.",'route'=>'estoque','params'=>['unit_id'=>$r['unit_id']]];
        foreach ($al['negative'] as $r) $out[]=['key'=>"stock_neg:{$r['name']}:{$r['unit_id']}:{$r['lot']}",'level'=>'danger','text'=>"Saldo negativo: {$r['name']} em {$r['unit_name']}.",'route'=>'estoque','params'=>['unit_id'=>$r['unit_id']]]; }
    if (can($c,'resources.manage')) { $lim=(new \DateTimeImmutable($today))->modify('+'.(int)$s['alert_days_maintenance'].' days')->format('Y-m-d');
        foreach (rows("SELECT id,name,availability,maintenance_until FROM mg_resources WHERE tenant_id=? AND active=1 AND availability='maintenance' AND maintenance_until IS NOT NULL AND maintenance_until<=?",[$t,$lim]) as $r) $out[]=['key'=>"maint:{$r['id']}:{$r['maintenance_until']}",'level'=>'info','text'=>"{$r['name']}: manutenção prevista até ".brDate($r['maintenance_until']).'.','route'=>'salas','params'=>[]]; }
    if (can($c,'schedule.write')) { [$a,$b]=dayBounds($c,(new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d'),(new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d')); [$uw,$ua]=unitScope($c,'unit_id');
        $n=(int)scalar("SELECT COUNT(*) FROM mg_appointments WHERE tenant_id=? AND kind='appointment' AND status='requested' AND start_at>=? AND start_at<? AND $uw",array_merge([$t,$a,$b],$ua)); if ($n) $out[]=['key'=>"unconfirmed:$today",'level'=>'info','text'=>"$n atendimento(s) de amanhã ainda não confirmados.",'route'=>'agenda','params'=>['status'=>'requested']]; }
    if (isManager($c)) { $n=(int)scalar("SELECT COUNT(*) FROM mg_notification_jobs WHERE tenant_id=? AND status='failed'",[$t]); if ($n) $out[]=['key'=>"jobs_failed:$n",'level'=>'warning','text'=>"$n notificação(ões) falharam após as retentativas.",'route'=>'configuracoes','params'=>[]]; }
    $dis=array_flip(array_map('strval',query('SELECT alert_key FROM mg_alert_dismissals WHERE tenant_id=? AND user_id=?',[$t,$c['id']])->fetchAll(\PDO::FETCH_COLUMN)));
    return array_values(array_filter($out,fn($x)=>!isset($dis[$x['key']])));
}
function renderExport(array $c,array $data,string $format,string $file,string $from,string $to): never {
    if ($format==='csv') sendFile(csvBytes($data['columns'],$data['rows']),'text/csv; charset=utf-8',$file.'.csv');
    $html='<h1>'.esc($data['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Período '.esc(brDate($from)).' a '.esc(brDate($to)).' · Gerado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p>';
    if ($data['summary']) { $html.='<table>'; foreach ($data['summary'] as $k=>$v) $html.='<tr><th style="width:30%">'.esc($k).'</th><td>'.esc($v).'</td></tr>'; $html.='</table><br>'; }
    $html.='<table><thead><tr>'; foreach ($data['columns'] as $col) $html.='<th>'.esc($col).'</th>'; $html.='</tr></thead><tbody>';
    foreach ($data['rows'] as $r) { $html.='<tr>'; foreach ($r as $v) $html.='<td>'.esc($v).'</td>'; $html.='</tr>'; }
    if (!$data['rows']) $html.='<tr><td colspan="'.count($data['columns']).'">Sem dados no período.</td></tr>';
    $html.='</tbody></table><p class="muted" style="margin-top:18px">Relatório gerencial. Não substitui escrituração contábil ou fiscal nem emissão de nota fiscal. Não contém conteúdo clínico.</p>';
    sendFile(pdfBytes($html,count($data['columns'])>6),'application/pdf',$file.'.pdf');
}

function reportsRoute(string $route,string $method): mixed {
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='dashboard' && $method==='GET') { if (!can($c,'dashboard')) fail(403,'Sem permissão.','forbidden'); return dashboard($c,$_GET); }
    if ($route==='alerts' && $method==='GET') return ['items'=>alertList($c)];
    if ($route==='alerts/dismiss' && $method==='POST') {
        $d=body(); $key=text($d,'key',3,160); if (!in_array($key,array_column(alertList($c),'key'),true)) fail(404,'Alerta não encontrado ou já resolvido.','not_found');
        return write($c,function() use($c,$t,$key) { query('INSERT IGNORE INTO mg_alert_dismissals(tenant_id,user_id,alert_key) VALUES (?,?,?)',[$t,$c['id'],$key]); trail($c,'alert.dismissed','alert',null,['key'=>$key]); return ['ok'=>true]; });
    }
    if (!can($c,'reports') && !($route==='reports/payout_batch' && can($c,'payouts.read')) && !str_starts_with($route,'reports/exports')) fail(403,'Sem permissão para relatórios.','forbidden');
    if (preg_match('#^reports/([a-z_]+)$#',$route,$m) && $method==='GET' && isset(REPORT_TYPES[$m[1]])) { $f=dashFilters($c,$_GET); return reportData($c,$m[1],$_GET)+['from'=>$f['from'],'to'=>$f['to']]; }
    // Exportação protegida em duas etapas: pedido (gera token de 10 min, até 3 downloads) e download na mesma sessão.
    if ($route==='reports/exports' && $method==='POST') {
        $d=body(); $type=choice($d['type']??'',array_keys(REPORT_TYPES)); $format=choice($d['format']??'csv',['csv','pdf']);
        if (!can($c,'reports') && !($type==='payout_batch' && can($c,'payouts.read'))) fail(403,'Sem permissão para exportar.','forbidden'); recentAuth($c);
        $params=array_intersect_key($d,array_flip(['from','to','unit_id','specialty_id','professional_id','status','batch_id'])); reportData($c,$type,$params);   // valida escopo antes de emitir o token
        $token=bin2hex(random_bytes(24));
        return write($c,function() use($c,$t,$type,$format,$params,$token) { $id=insert('mg_exports',['tenant_id'=>$t,'kind'=>$type,'format'=>$format,'params_json'=>json($params),'token_hash'=>hash('sha256',$token),'expires_at'=>gmdate('Y-m-d H:i:s',time()+600),'created_by'=>$c['id']]);
            trail($c,'export.requested','mg_export',$id,['type'=>$type,'format'=>$format,'params'=>$params]); return ['token'=>$token,'expires_in'=>600,'download'=>'api/management.php?r=reports/exports/download&token='.$token]; });
    }
    if ($route==='reports/exports/download' && $method==='GET') {
        $token=(string)($_GET['token']??''); if (!preg_match('/^[a-f0-9]{48}$/',$token)) fail(404,'Exportação não encontrada.','not_found');
        $e=write($c,function() use($c,$t,$token) { $e=row('SELECT * FROM mg_exports WHERE tenant_id=? AND token_hash=? FOR UPDATE',[$t,hash('sha256',$token)]);
            if (!$e || (int)$e['created_by']!==$c['id']) fail(404,'Exportação não encontrada.','not_found');
            if (strtotime($e['expires_at'].' UTC')<time() || (int)$e['downloads']>=3) fail(410,'Link de exportação expirado. Gere outro.','export_expired');
            query('UPDATE mg_exports SET downloads=downloads+1 WHERE tenant_id=? AND id=?',[$t,$e['id']]); trail($c,'export.downloaded','mg_export',(int)$e['id'],['type'=>$e['kind'],'format'=>$e['format']]); return $e; });
        $params=json_decode($e['params_json'],true); $data=reportData($c,$e['kind'],$params); $f=dashFilters($c,$params);
        renderExport($c,$data,$e['format'],'management-'.$e['kind'].'-'.$f['from'].'-'.$f['to'],$f['from'],$f['to']);
    }
    if ($route==='reports' && $method==='GET') return ['types'=>REPORT_TYPES];
    fail(404,'Operação não encontrada.');
}
