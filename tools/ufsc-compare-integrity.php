<?php
// Offline comparison: php tools/ufsc-compare-integrity.php before.json after.json
if ( PHP_SAPI !== 'cli' ) { exit; }
if ( $argc !== 3 ) { fwrite(STDERR,"Usage: php compare.php avant.json apres.json\n"); exit(2); }
$reports=array();
foreach ( array($argv[1],$argv[2]) as $file ) {
    $raw=@file_get_contents($file); $r=is_string($raw)?json_decode($raw,true):null;
    if(!is_array($r)||($r['format']??null)!==1||!is_string($r['prefix']??null)||empty($r['tables'])||!is_array($r['tables'])){fwrite(STDERR,"Rapport invalide.\n");exit(2);}
    $reports[]=$r;
}
list($before,$after)=$reports;
if($before['prefix']!==$after['prefix']){fwrite(STDERR,"Préfixes différents.\n");exit(2);}
$changed=false;
foreach($before['tables'] as $name=>$old){
    $new=$after['tables'][$name]??null;
    if(!is_array($new)){echo "ALERTE table absente: $name\n";$changed=true;continue;}
    foreach(array($old,$new) as $entry){if(!is_array($entry)||!isset($entry['count'],$entry['columns'],$entry['primary_key'])||!array_key_exists('id_sha256',$entry)||!array_key_exists('content_sha256',$entry)){fwrite(STDERR,"Entrée invalide.\n");exit(2);}}
    $issues=array();
    if($old['count']!==$new['count'])$issues[]='quantité modifiée';
    if($old['columns']!==$new['columns'])$issues[]='schéma modifié';
    if($old['primary_key']!==$new['primary_key'])$issues[]='clé primaire modifiée';
    if($old['id_sha256']===null||$new['id_sha256']===null)$issues[]='identités non vérifiables';
    elseif($old['id_sha256']!==$new['id_sha256'])$issues[]='identifiants modifiés';
    if($old['content_sha256']===null||$new['content_sha256']===null)$issues[]='contenu non vérifiable';
    elseif($old['content_sha256']!==$new['content_sha256'])$issues[]='contenu modifié';
    if($issues){$changed=true;echo "A VERIFIER $name: ".implode(', ',$issues)."\n";}else{echo "OK $name\n";}
}
foreach(array_diff_key($after['tables'],$before['tables']) as $name=>$entry){echo "NOUVELLE TABLE $name\n";$changed=true;}
echo $changed?"Comparaison à examiner avant ouverture.\n":"Aucune différence détectée dans les tables inventoriées.\n";
exit($changed?1:0);
