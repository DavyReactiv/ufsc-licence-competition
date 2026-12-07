<?php
$src=file_get_contents(dirname(__DIR__).'/includes/import/class-ufsc-lc-ffst-resolution-admin.php');
$assert=static function($ok,$msg){if(!$ok){fwrite(STDERR,"FAIL: $msg\n");exit(1);}};
foreach(array('admin_post_ufsc_lc_ffst_create_missing','check_admin_referer','UFSC_Missing_Licence_Admin::create','FOR UPDATE','ffst_stale','ffst_duplicate','ffst_attach','Créer et rattacher la licence','not_found','confirmed') as $needle){$assert(strpos($src,$needle)!==false,$needle);}
echo "FFST guarded creation integration checks OK\n";
