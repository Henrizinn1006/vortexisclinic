<?php
declare(strict_types=1);
namespace VC;

function platformControls(): array {
    static $data;
    if ($data===null) $data=json_decode((string)scalar('SELECT settings_json FROM admin_controls WHERE id=1'),true,32,JSON_THROW_ON_ERROR);
    return $data;
}
function platformRegistrationEnabled(): bool { return (bool)(platformControls()['registration_enabled']??config()['registration_enabled']); }
function platformSystemGuard(bool $anonymous=false): void {
    $system=row("SELECT status,maintenance_message FROM managed_systems WHERE slug='clinic'");
    if ($system && $system['status']==='maintenance') {
        if ($anonymous) fail(503,$system['maintenance_message'],'maintenance');
        $c=context(); if ($c['role']!=='platform_admin') fail(503,$system['maintenance_message'],'maintenance');
    }
}
function siteDefaults(string $page): array {
    if ($page==='home') return [
        'page_title'=>'Vortexis Clinic | Saúde, tecnologia e pessoas',
        'meta_description'=>'Conheça a Vortexis Clinic, a frente de saúde da VORTEXIS. Tecnologia, profissionais e clínicas conectados por um propósito: quem cuida de pessoas.',
        'hero_title'=>"Tecnologia\na favor de",'hero_accent'=>'quem cuida.',
        'hero_description'=>'A Vortexis Clinic é a frente de saúde da VORTEXIS. Uma marca que aproxima tecnologia, profissionais e clínicas.',
        'about_title'=>"Nossa origem é a tecnologia.\nNosso olhar está nas pessoas.",
        'about_description'=>'A Vortexis Clinic nasce da VORTEXIS, empresa de desenvolvimento de software e soluções digitais, com um olhar voltado aos profissionais e às clínicas da área da saúde.',
        'contact_title'=>"Toda conexão\ncomeça com um olá.",'contact_description'=>'Quer saber mais sobre a Vortexis Clinic? Este é o espaço para conversar com a gente.',
        'email'=>'','whatsapp'=>'','instagram'=>'','linkedin'=>'',
    ];
    if ($page==='therapists') return [
        'page_title'=>'Vortexis Therapy | Vortexis Clinic',
        'meta_description'=>'Organize pacientes, agenda, sessões e financeiro em um ambiente privado. Conheça o Vortexis Therapy, sistema da Vortexis Clinic para psicólogos e terapeutas.',
        'hero_title'=>"Mais clareza\nna rotina.",'hero_accent'=>"Mais espaço\npara cuidar.",
        'hero_description'=>'Pacientes, agenda, registros e financeiro em um só lugar. Uma organização pensada para acompanhar o trabalho de psicólogos e terapeutas.',
        'cta_title'=>"Uma rotina organizada.\nUm cuidado com continuidade.",
    ];
    fail(404,'Página não encontrada.');
}
function adminSafeUrl(string $url,bool $relative=true,bool $empty=true): string {
    if ($url==='' && $empty) return '';
    if (preg_match('/[\x00-\x20\\\\]/',$url)) fail(422,'Use uma URL válida, sem espaços.');
    if ($relative && preg_match('#^[a-zA-Z0-9][a-zA-Z0-9/_-]*/?$#D',$url) && !str_contains($url,'..')) return $url;
    if (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https' || parse_url($url,PHP_URL_USER) || parse_url($url,PHP_URL_PASS)) fail(422,'Use um endereço HTTPS válido.');
    return $url;
}
function siteValidate(string $page,array $d): array {
    $result=[];
    foreach (siteDefaults($page) as $key=>$value) {
        $max=in_array($key,['hero_description','about_description','contact_description'],true)?1200:($key==='meta_description'?300:500);
        $result[$key]=text($d,$key,in_array($key,['email','whatsapp','instagram','linkedin'],true)?0:2,$max);
    }
    if ($page==='home') {
        if ($result['email']!=='' && !filter_var($result['email'],FILTER_VALIDATE_EMAIL)) fail(422,'Informe um e-mail público válido.');
        if ($result['whatsapp']!=='' && !preg_match('/^\d{10,15}$/D',$result['whatsapp'])) fail(422,'WhatsApp deve conter país e DDD, somente números.');
        foreach (['instagram','linkedin'] as $key) $result[$key]=adminSafeUrl($result[$key],false);
    }
    return $result;
}
function publicSite(bool $preview=false,?string $page=null): array {
    $content=[];
    foreach (['home','therapists'] as $name) {
        $r=row('SELECT draft_json,published_json FROM admin_content WHERE page=?',[$name]);
        $encoded=$preview && $page===$name?($r['draft_json']??null):($r['published_json']??null);
        $content[$name]=$encoded?json_decode($encoded,true,32,JSON_THROW_ON_ERROR):null;
        if ($preview && $name===$page && !$content[$name]) $content[$name]=siteDefaults($name);
    }
    $controls=platformControls();
    $plans=[];
    foreach (SUITE_PRODUCTS as $slug=>$p) $plans[$slug]=['monthly'=>isset($controls[$p['prefix'].'_monthly_cents'])?(int)$controls[$p['prefix'].'_monthly_cents']:null,'annual'=>isset($controls[$p['prefix'].'_annual_cents'])?(int)$controls[$p['prefix'].'_annual_cents']:null];
    return ['pages'=>$content,'systems'=>rows('SELECT slug,name,description,launch_url,landing_url,status,maintenance_message FROM managed_systems WHERE visible=1 ORDER BY id'),'plans'=>$plans,'preview'=>$preview];
}
