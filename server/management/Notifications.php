<?php
declare(strict_types=1);
// Fila de notificações e tarefas agendadas (cron). Cada job tem chave de deduplicação, tentativas e próxima tentativa
// com espera exponencial; após 5 falhas fica "failed" e vira alerta para a gestão. Sem conteúdo clínico.
// Canal "internal": a mensagem fica pronta para a recepção enviar (WhatsApp manual). Não há provedor externo configurado.
namespace VC\MG;

require_once __DIR__.'/Finance.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const MAX_ATTEMPTS=5;
/** Contexto de sistema para o cron (sem sessão): age em nome do titular do ambiente, com escopo total. */
function systemContext(int $tenant): array {
    $t=row("SELECT t.id,t.name tenant_name,t.timezone,t.owner_user_id FROM tenants t WHERE t.id=? AND t.product='management' AND t.status='active'",[$tenant]) ?? throw new \RuntimeException('tenant inativo');
    return ['id'=>(int)$t['owner_user_id'],'name'=>'Rotina automática','tenant_id'=>$tenant,'tenant'=>$t,'role'=>'owner','is_professional'=>false,'permissions'=>array_keys(PERMISSIONS),'all_units'=>true,'units'=>[],'system'=>true];
}
function enqueue(array $c,string $kind,string $dedupe,array $payload,string $channel='internal',?string $at=null): bool {
    return (bool)query('INSERT IGNORE INTO mg_notification_jobs(tenant_id,kind,channel,dedupe_key,payload_json,next_attempt_at) VALUES (?,?,?,?,?,?)',[$c['tenant_id'],$kind,$channel,$dedupe,json($payload),$at??now()])->rowCount();
}
/** Lembretes das próximas N horas (configuração do ambiente). Idempotente pela chave reminder:{uid}. */
function enqueueReminders(array $c): int {
    $h=(int)tenantSettings($c['tenant_id'])['reminder_hours']; $n=0;
    foreach (rows("SELECT id,uid FROM mg_appointments WHERE tenant_id=? AND kind='appointment' AND status IN ('requested','confirmed') AND start_at>? AND start_at<=?",[$c['tenant_id'],now(),gmdate('Y-m-d H:i:s',time()+$h*3600)]) as $a)
        $n+=enqueue($c,'reminder','reminder:'.$a['uid'],['appointment_id'=>(int)$a['id']])?1:0;
    return $n;
}
function runJob(array $c,array $job): string {
    $p=json_decode($job['payload_json'],true)?:[];
    switch ($job['kind']) {
        case 'reminder':
            $a=row('SELECT a.status,a.start_at,a.unit_id,p.name,p.phone,u.name unit_name FROM mg_appointments a JOIN mg_patients p ON p.tenant_id=a.tenant_id AND p.id=a.patient_id JOIN mg_units u ON u.tenant_id=a.tenant_id AND u.id=a.unit_id WHERE a.tenant_id=? AND a.id=?',[$c['tenant_id'],(int)($p['appointment_id']??0)]);
            if (!$a || !in_array($a['status'],['requested','confirmed'],true)) return 'skipped';
            if (!$a['phone']) return 'skipped';
            $l=utcToLocal($c,$a['start_at']); $msg=strtr(tenantSettings($c['tenant_id'])['reminder_template'],['{nome}'=>explode(' ',$a['name'])[0],'{data}'=>$l->format('d/m/Y'),'{hora}'=>$l->format('H:i'),'{unidade}'=>$a['unit_name']]);
            query('UPDATE mg_notification_jobs SET payload_json=? WHERE tenant_id=? AND id=?',[json($p+['message'=>$msg,'unit_id'=>(int)$a['unit_id']]),$c['tenant_id'],$job['id']]);
            return 'sent';
        case 'recurring':
            write($c,fn()=>generateRecurring($c,(new \DateTimeImmutable(today($c)))->modify('last day of next month')->format('Y-m-d'))); return 'sent';
        case 'fail_test':   // usado pelos testes para exercitar retentativas
            throw new \RuntimeException('falha simulada');
    }
    return 'skipped';
}
/** Processa jobs vencidos de todos os ambientes (ou de um). Trava por linha: dois crons simultâneos não repetem o mesmo job. */
function processJobs(?int $tenant=null,int $limit=200): array {
    $done=['sent'=>0,'skipped'=>0,'retry'=>0,'failed'=>0];
    for ($i=0;$i<$limit;$i++) {
        $job=\VC\tx(null,function() use($tenant) {
            $j=row("SELECT * FROM mg_notification_jobs WHERE status='pending' AND next_attempt_at<=?".($tenant?' AND tenant_id=?':'').' ORDER BY next_attempt_at,id LIMIT 1 FOR UPDATE SKIP LOCKED',$tenant?[now(),$tenant]:[now()]);
            if ($j) query('UPDATE mg_notification_jobs SET attempts=attempts+1,next_attempt_at=? WHERE id=?',[gmdate('Y-m-d H:i:s',time()+300),$j['id']]);   // lease de 5 min
            return $j;
        });
        if (!$job) break;
        try { $c=systemContext((int)$job['tenant_id']); $r=runJob($c,$job); query('UPDATE mg_notification_jobs SET status=?,sent_at=?,last_error=? WHERE id=?',[$r,$r==='sent'?now():null,'',$job['id']]); $done[$r]++; }
        catch (\Throwable $e) {
            $att=(int)$job['attempts']+1; $final=$att>=MAX_ATTEMPTS; $err=mb_substr(get_class($e).': '.$e->getMessage(),0,300);
            query('UPDATE mg_notification_jobs SET status=?,last_error=?,next_attempt_at=? WHERE id=?',[$final?'failed':'pending',$err,gmdate('Y-m-d H:i:s',time()+60*(2**$att)),$job['id']]); $done[$final?'failed':'retry']++;
        }
    }
    return $done;
}
/** Rotina diária/horária chamada pelo cron. */
function cronRun(): array {
    $out=['tenants'=>0,'reminders'=>0];
    foreach (rows("SELECT id FROM tenants WHERE product='management' AND status='active'") as $t) {
        try { $c=systemContext((int)$t['id']); $out['tenants']++; $out['reminders']+=\VC\tx((int)$t['id'],fn()=>enqueueReminders($c));
            enqueue($c,'recurring','recurring:'.today($c),[]); } catch (\Throwable $e) { error_log('mg cron tenant '.$t['id'].': '.get_class($e)); }
    }
    return $out+processJobs();
}

function notificationsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // Lembretes prontos para a recepção enviar (somente nome, data, hora e unidade).
    if ($route==='notifications/reminders' && $method==='GET') {
        if (!can($c,'reception.operate') && !can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        $rows=rows("SELECT j.id,j.status,j.payload_json,j.sent_at,a.start_at,a.unit_id,p.name patient_name,p.phone FROM mg_notification_jobs j JOIN mg_appointments a ON a.tenant_id=j.tenant_id AND a.id=JSON_VALUE(j.payload_json,'$.appointment_id') JOIN mg_patients p ON p.tenant_id=a.tenant_id AND p.id=a.patient_id
            WHERE j.tenant_id=? AND j.kind='reminder' AND j.status='sent' AND a.start_at>? AND a.status IN ('requested','confirmed') ORDER BY a.start_at LIMIT 300",[$t,now()]);
        $rows=array_values(array_filter($rows,fn($r)=>unitAllowed($c,(int)$r['unit_id'])));
        return ['items'=>array_map(function($r) { $msg=json_decode($r['payload_json'],true)['message']??''; unset($r['payload_json']); return $r+['message'=>$msg,'whatsapp'=>$r['phone']?waLink($r['phone'],$msg):null]; },$rows)];
    }
    if (!isManager($c)) fail(403,'Somente a gestão acompanha a fila.','forbidden');
    if ($route==='notifications' && $method==='GET') return ['items'=>rows('SELECT id,kind,channel,status,attempts,next_attempt_at,last_error,created_at,sent_at FROM mg_notification_jobs WHERE tenant_id=? ORDER BY id DESC LIMIT 200',[$t]),
        'note'=>'Processada pelo cron (scripts/management-cron.php). Falhas são repetidas com espera crescente, até '.MAX_ATTEMPTS.' tentativas.'];
    if (preg_match('#^notifications/(\d+)/retry$#',$route,$m) && $method==='POST')
        return write($c,function() use($c,$t,$m) { $j=lockOwned($c,'mg_notification_jobs',(int)$m[1],'Notificação'); if ($j['status']!=='failed') fail(422,'Só notificações com falha podem ser repetidas.');
            query("UPDATE mg_notification_jobs SET status='pending',attempts=0,next_attempt_at=?,last_error='' WHERE tenant_id=? AND id=?",[now(),$t,$j['id']]); trail($c,'notification.retry','mg_notification_job',(int)$j['id']); return ['status'=>'pending']; });
    if ($route==='notifications/run' && $method==='POST') { recentAuth($c); return write($c,fn()=>['reminders'=>enqueueReminders($c)])+processJobs($t,50); }
    fail(404,'Operação não encontrada.');
}
