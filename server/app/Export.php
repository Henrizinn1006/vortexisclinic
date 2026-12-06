<?php
declare(strict_types=1);
namespace VC;
function csvDownload(array $columns,array $items,string $name): never {
    header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.$name.'"');$out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
    foreach(array_merge([$columns],$items) as $line){$safe=array_map(function($value){$text=(string)$value;return preg_match('/^[\s]*[=+@\-\t\r]/u',$text)?"'".$text:$text;},$line);fputcsv($out,$safe,';','"','');}fclose($out);exit;
}
function pdfDownload(string $title,array $columns,array $items,string $filename,string $note='Relatório administrativo. Não contém informações de prontuário ou registro documental restrito.'): never {
    require_once __DIR__.'/../vendor/pdf-package/dompdf/autoload.inc.php';
    $temp=config()['storage'].'/pdf-cache';if(!is_dir($temp))mkdir($temp,0700,true);
    $options=new \Dompdf\Options();$options->set('isRemoteEnabled',false);$options->set('isPhpEnabled',false);$options->set('isJavascriptEnabled',false);$options->set('defaultFont','DejaVu Sans');$options->set('tempDir',$temp);$options->set('fontCache',$temp);$options->set('chroot',realpath(__DIR__.'/../vendor/pdf-package'));
    $escape=fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $html='<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><style>@page{margin:32px}body{font-family:DejaVu Sans;font-size:9px;color:#1C2B33}h1{color:#173B63;font-size:20px}p{line-height:1.6}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border-bottom:1px solid #DFEAE7;text-align:left;padding:9px;word-wrap:break-word;vertical-align:top}th{background:#E6F6F0}tr{page-break-inside:avoid}.brand{font-size:11px;letter-spacing:3px;color:#173B63}</style></head><body><p class="brand">VORTEXIS CLINIC</p><h1>'.$escape($title).'</h1><p>Gerado em '.gmdate('d/m/Y H:i').' UTC · '.$escape(context()['name']).'</p><p>'.$escape($note).'</p><table><thead><tr>';
    foreach($columns as $col)$html.='<th>'.$escape($col).'</th>';$html.='</tr></thead><tbody>';
    foreach($items as $item){$html.='<tr>';foreach($item as $value)$html.='<td>'.nl2br($escape($value)).'</td>';$html.='</tr>';}$html.='</tbody></table></body></html>';
    $pdf=new \Dompdf\Dompdf($options);$pdf->loadHtml($html,'UTF-8');$pdf->setPaper('A4',count($columns)>5?'landscape':'portrait');$pdf->render();$bytes=$pdf->output();
    header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.$filename.'"');header('Content-Length: '.strlen($bytes));echo $bytes;exit;
}
