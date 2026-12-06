<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
require dirname(__DIR__).'/server/app/Core.php';
require dirname(__DIR__).'/server/app/Admin.php';
// Executável somente pelo operador da hospedagem, sem rota de bootstrap pública.
$d=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$result=VC\adminInvitation($d,null);
if (isset($argv[1])) {
    $parent=realpath(dirname($argv[1]));$public=realpath(dirname(__DIR__).'/public_html');
    if (!$parent || str_starts_with(strtolower(str_replace('\\','/',$parent)).'/',strtolower(str_replace('\\','/',$public)).'/')) throw new RuntimeException('Use uma pasta privada existente fora de public_html.');
    $handle=fopen($parent.DIRECTORY_SEPARATOR.basename($argv[1]),'x');if (!$handle) throw new RuntimeException('O arquivo já existe ou não pode ser criado.');
    fwrite($handle,VC\json($result));fclose($handle);echo "Convite salvo no arquivo privado indicado. Validade: 48 horas.\n";
} else echo VC\json($result)."\n";
