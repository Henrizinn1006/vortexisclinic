<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
// Exporta tamanhos técnicos a partir da logo original, sem modificar a marca.
$root=dirname(__DIR__);
$source=$root.'/../Vortexisclinic/Sitevortexisclinic/assets/images/icone-512.png';
if (!is_file($source)) throw new RuntimeException('Ícone original da marca não encontrado.');
$logo=imagecreatefrompng($source);
$folder=$root.'/public_html/sistema/icons';
if (!is_dir($folder)) mkdir($folder,0755,true);
foreach ([192=>'clinic-192.png',512=>'clinic-512.png',180=>'apple-touch-icon.png'] as $size=>$name) {
    $canvas=imagecreatetruecolor($size,$size);
    imagefill($canvas,0,0,imagecolorallocate($canvas,246,250,249));
    // Marca dentro de 68% da largura: preserva a área segura circular dos ícones maskable.
    $edge=(int)round($size*.68);$offset=(int)floor(($size-$edge)/2);
    imagecopyresampled($canvas,$logo,$offset,$offset,0,0,$edge,$edge,imagesx($logo),imagesy($logo));
    imagepng($canvas,$folder.'/'.$name,9);
    imagedestroy($canvas);
}
imagedestroy($logo);
echo "Ícones PWA exportados com a logo original.\n";
