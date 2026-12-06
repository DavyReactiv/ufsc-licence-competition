<?php
define('ABSPATH', __DIR__.'/');
function remove_accents($value){return $value;}
require dirname(__DIR__).'/includes/import/class-ufsc-lc-ffst-import-service.php';
$service=(new ReflectionClass('UFSC_LC_FFST_Import_Service'))->newInstanceWithoutConstructor();
$cases=array(
 array('Alex, Louis','Alex',true,true),
 array('Alex, Louis','Alex',false,false),
 array('Alex, Louis','Louis',true,false),
 array('Alex-Louis','Alex',true,false),
 array('Alex Louis','Alex',true,false),
 array('Alex,','Alex',true,false),
 array('Alex','Alex',false,true),
 array('Alex, Louis','Alex, Marc',true,false),
 array('Alex','',true,false)
);
foreach($cases as $c){if($service->given_names_match($c[0],$c[1],$c[2])!==$c[3]){fwrite(STDERR,"Given name guard failed\n");exit(1);}}
echo "FFST given name guards OK\n";
