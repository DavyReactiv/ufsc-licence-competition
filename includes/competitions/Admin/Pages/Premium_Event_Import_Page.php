<?php
namespace UFSC\Competitions\Admin\Pages;

use UFSC\Competitions\Db;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Premium CSV event import (multiple events and files).
 * Exclusive event flow; never writes to fights or entries.
 */
final class Premium_Event_Import_Page {
    const SLUG = 'ufsc-premium-event-import';
    const MAX_BYTES = 2097152;

    public static function columns(): array {
        return array(
            'name', 'type', 'discipline', 'season',
            'event_start_datetime', 'event_end_datetime',
            'venue_name', 'venue_address1', 'venue_address2',
            'venue_postcode', 'venue_city', 'venue_region',
            'organizer_club_id', 'organizer_club_name',
            'contact_name', 'contact_phone', 'contact_email',
            'registration_open_datetime', 'registration_close_datetime',
            'registration_deadline', 'weighin_start_datetime', 'weighin_end_datetime',
            'description', 'notes_complementaires', 'categories_combat', 'status',
        );
    }
    private static function extras(): array {
        return array('contact_name','description','notes_complementaires','categories_combat');
    }
    public static function register(): void {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ), 31 );
        add_action( 'admin_post_ufsc_premium_event_template', array( __CLASS__, 'template' ) );
        add_action( 'admin_post_ufsc_premium_event_preview', array( __CLASS__, 'preview' ) );
        add_action( 'admin_post_ufsc_premium_event_create', array( __CLASS__, 'create' ) );
        add_action( 'admin_post_ufsc_premium_event_export', array( __CLASS__, 'export' ) );
    }
    private static function auth( int $id = 0 ): void {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( \UFSC\Competitions\Capabilities::get_edit_capability() ) ) {
            wp_die( 'Accès refusé.', '', array( 'response' => 403 ) );
        }
        if ( $id && function_exists( 'ufsc_lc_current_user_can_access_competition' ) &&
            ! ufsc_lc_current_user_can_access_competition( $id ) ) {
            wp_die( 'Événement hors périmètre.', '', array( 'response' => 403 ) );
        }
    }
    public static function menu(): void {
        add_submenu_page( 'ufsc-competitions', 'Import événements premium', 'Import événements premium',
            \UFSC\Competitions\Capabilities::get_edit_capability(), self::SLUG, array( __CLASS__, 'render' ) );
    }
    private static function endpoint( string $action, int $id = 0 ): string {
        $url = admin_url( 'admin-post.php?action=' . $action );
        if ($id) { $url = add_query_arg('competition_id', $id, $url); }
        return wp_nonce_url( $url, $action );
    }
    private static function normalize_status( string $status ): string {
        $key = strtolower(trim($status));
        $aliases = array(''=>'draft','brouillon'=>'draft','ouvert'=>'open','ouverte'=>'open','fermé'=>'closed','fermée'=>'closed','ferme'=>'closed','fermee'=>'closed');
        return $aliases[$key] ?? $key;
    }
    private static function labels(): array {
        return array_combine(self::columns(), array(
            'Nom de l’événement','Type','Discipline','Saison','Début de l’événement','Fin de l’événement',
            'Lieu','Adresse','Complément d’adresse','Code postal','Ville','Région','ID du club organisateur','Club organisateur',
            'Contact','Téléphone','E-mail','Ouverture des inscriptions','Clôture des inscriptions','Date de forclusion',
            'Début de la pesée','Fin de la pesée','Description','Informations complémentaires','Catégories de combat','Statut demandé'
        ));
    }
    public static function render(): void {
        self::auth();
        $user = get_current_user_id();
        $draft = get_transient( 'ufsc_premium_event_draft_' . $user );
        $notice = get_transient( 'ufsc_premium_event_notice_' . $user );
        delete_transient( 'ufsc_premium_event_notice_' . $user );
        $rows = is_array($draft) ? ($draft['rows'] ?? (isset($draft['row']) ? array($draft['row']) : array())) : array();
        $draft = $rows ? $draft : null;
        echo '<div class="wrap"><h1>Import événements premium</h1>';
        echo '<p>Importez un ou plusieurs fichiers CSV, contrôlez les événements, puis créez uniquement les brouillons sélectionnés. Aucun combat ni inscription n’est importé ici.</p>';
        echo '<p><strong>1. Choisir le CSV &nbsp; → &nbsp; 2. Contrôler &nbsp; → &nbsp; 3. Créer le brouillon &nbsp; → &nbsp; 4. Configurer et ouvrir les inscriptions</strong></p>';
        if (is_array($notice) && isset($notice['results'])) {
            echo '<h2>Rapport de création</h2><ul>';
            foreach ($notice['results'] as $result) {
                echo '<li>' . esc_html($result['message']);
                if (!empty($result['id']) && (!function_exists('ufsc_lc_current_user_can_access_competition') || ufsc_lc_current_user_can_access_competition($result['id']))) {
                    echo ' <a href="' . esc_url(add_query_arg(array('page'=>'ufsc-competitions','ufsc_action'=>'edit','id'=>$result['id']),admin_url('admin.php'))) . '">Ouvrir la fiche</a>';
                }
                echo '</li>';
            }
            echo '</ul>';
        } elseif (is_string($notice) && $notice !== '') { echo '<div class="notice notice-info inline"><p>' . esc_html($notice) . '</p></div>'; }
        echo '<div class="card" style="max-width:900px"><h2>1. Sélectionner le fichier CSV</h2><p>Plusieurs événements par fichier, 2 Mo par fichier, 10 fichiers et 100 événements maximum par lot. Les statuts brouillon, ouvert et fermé sont acceptés ; chaque import crée toujours un brouillon.</p>';
        echo '<p><a class="button" href="' . esc_url(self::endpoint('ufsc_premium_event_template')) . '">Télécharger le modèle CSV</a></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
        echo '<input type="hidden" name="action" value="ufsc_premium_event_preview">';
        wp_nonce_field('ufsc_premium_event_preview');
        echo '<p><label for="ufsc-event-csv">Fichier événement</label><br><input id="ufsc-event-csv" type="file" name="event_csv[]" multiple accept=".csv,text/csv" required></p>';
        submit_button('Prévisualiser et contrôler');
        echo '</form></div>';
        if ($draft) {
            echo '<h2>2. Contrôler les événements (' . count($rows) . ')</h2><p>Aucun événement créé à cette étape. Les dates de forclusion absentes sont proposées à J-5, 23h59, en heure locale de la manifestation.</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ufsc_premium_event_create">';
            wp_nonce_field('ufsc_premium_event_create');
            echo '<input type="hidden" name="batch_token" value="' . esc_attr($draft['token'] ?? '') . '">';
            $valid = 0;
            foreach ($rows as $index => $row) {
                $errors = self::validate($row);
                echo '<details' . ($errors || count($rows)===1 ? ' open' : '') . '><summary>' . esc_html(($errors ? 'À corriger — ' : 'Prêt — ') . $row['name'] . ' — ' . $row['discipline']) . '</summary>';
                if ($errors) { echo '<p>' . esc_html(implode(' / ', $errors)) . '</p>'; }
                else { $valid++; echo '<label><input type="checkbox" name="selected[]" value="' . (int)$index . '" checked> Créer cet événement en brouillon</label>'; }
                echo '<table class="widefat striped"><tbody>';
                foreach ($row as $k=>$v) { echo '<tr><th>' . esc_html(self::labels()[$k] ?? $k) . '</th><td>' . esc_html($v) . '</td></tr>'; }
                echo '</tbody></table></details>';
            }
            echo '<p><strong>' . esc_html((string)$valid) . ' événement(s) conforme(s) sur ' . esc_html((string)count($rows)) . '.</strong> Ouvrez chaque fiche pour vérifier sa sélection et ses données.</p>';
            if ($valid) submit_button('Créer les événements sélectionnés en brouillon');
            echo '</form>';
        }
        echo '<hr><h2>Export d’une fiche existante</h2><form method="get" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ufsc_premium_event_export">';
        wp_nonce_field('ufsc_premium_event_export');
        echo '<label>ID de l’événement <input type="number" name="competition_id" min="1" required></label> ';
        echo '<button class="button">Exporter CSV</button></form></div>';
    }
    private static function csv( string $file, array $rows ): void {
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        echo "\xEF\xBB\xBF";
        $f=fopen('php://output','w');
        foreach($rows as $row){ fputcsv($f,array_map(static function($v){$v=(string)$v;return preg_match('/^[\s]*[=+\-@]/u',$v)?"'".$v:$v;},$row),';'); }
        fclose($f); exit;
    }
    public static function template(): void {
        self::auth(); check_admin_referer('ufsc_premium_event_template');
        self::csv('ufsc-modele-evenement-premium.csv',array(self::columns()));
    }
    private static function is_datetime(string $v): bool {
        if ($v==='') return true;
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v);
        return $d && $d->format('Y-m-d H:i:s')===$v;
    }
    private static function is_date(string $v): bool {
        if ($v==='') return true;
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);
        return $d && $d->format('Y-m-d')===$v;
    }
    private static function validate(array $r): array {
        $errors=array();
        foreach(array('name','type','discipline','season','event_start_datetime') as $required) {
            if(trim((string)($r[$required]??''))==='') $errors[]='Champ obligatoire manquant : '.$required;
        }
        foreach(array('event_start_datetime','event_end_datetime','registration_open_datetime',
            'registration_close_datetime','weighin_start_datetime','weighin_end_datetime') as $k) {
            if(!self::is_datetime((string)($r[$k]??''))) $errors[]='Date/heure invalide : '.$k.' (AAAA-MM-JJ HH:MM:SS)';
        }
        if(!self::is_date((string)($r['registration_deadline']??''))) $errors[]='Date de forclusion invalide (AAAA-MM-JJ).';
        if(($r['event_end_datetime']??'')!=='' && ($r['event_start_datetime']??'')!=='' &&
            $r['event_end_datetime']<$r['event_start_datetime']) $errors[]='Fin avant début.';
        if(($r['registration_close_datetime']??'')!=='' && ($r['registration_open_datetime']??'')!=='' &&
            $r['registration_close_datetime']<$r['registration_open_datetime']) $errors[]='Clôture avant ouverture des inscriptions.';
        if(!preg_match('/^\d{4}-\d{4}$/',(string)($r['season']??''))) $errors[]='Saison attendue : 2026-2027.';
        if(($r['contact_email']??'')!=='' && !is_email($r['contact_email'])) $errors[]='Email de contact invalide.';
        if(($r['organizer_club_id']??'')!=='' && !ctype_digit((string)$r['organizer_club_id'])) $errors[]='ID club non numérique.';
        if(!in_array(self::normalize_status((string)($r['status']??'draft')),array('draft','open','closed'),true)) $errors[]='Statut invalide : utilisez brouillon, ouvert ou fermé (draft/open/closed).';
        return $errors;
    }
    public static function preview(): void {
        self::auth(); check_admin_referer('ufsc_premium_event_preview');
        $upload = $_FILES['event_csv'] ?? array();
        $names = (array)($upload['name'] ?? array());
        if (!$names || count($names)>10) wp_die('Sélectionnez 1 à 10 fichiers CSV.', '', array('response'=>400));
        $rows = array();
        foreach ($names as $i=>$name) {
            $tmp = ((array)($upload['tmp_name'] ?? array()))[$i] ?? '';
            $size = ((array)($upload['size'] ?? array()))[$i] ?? 0;
            $error = ((array)($upload['error'] ?? array()))[$i] ?? 1;
            if ((int)$error!==UPLOAD_ERR_OK || $size<1 || $size>self::MAX_BYTES || !is_uploaded_file($tmp) || strtolower(pathinfo($name,PATHINFO_EXTENSION))!=='csv') wp_die('Fichier CSV invalide.', '', array('response'=>400));
            $f=fopen($tmp,'rb');
            $first=$f?fgets($f):false;
            if (!$first) { if($f)fclose($f); wp_die('CSV vide.', '', array('response'=>400)); }
            $sep=substr_count($first,';')>=substr_count($first,',')?';':',';
            rewind($f);
            $heads=fgetcsv($f,0,$sep);
            $heads=is_array($heads)?array_map('trim',$heads):array();
            if(isset($heads[0])) $heads[0]=preg_replace('/^\xEF\xBB\xBF/','',$heads[0]);
            if($heads!==self::columns()){fclose($f);wp_die('Colonnes non conformes au modèle premium.', '', array('response'=>400));}
            $line=1;
            while (($values=fgetcsv($f,0,$sep))!==false) {
                $line++;
                if (!count(array_filter($values,static function($v){return trim((string)$v)!=='';}))) continue;
                if(count($values)!==count($heads) || count($rows)>=100){fclose($f);wp_die(esc_html('Colonnes invalides ou limite du lot atteinte : '.$name.' ligne '.$line), '', array('response'=>400));}
                $row=array_combine($heads,array_map('sanitize_text_field',$values));
                $row['status']=self::normalize_status($row['status']);
                if (!$row['registration_deadline'] && !$row['registration_close_datetime'] && $row['event_start_datetime'] && self::is_datetime($row['event_start_datetime'])) {
                    $date=new \DateTimeImmutable(substr($row['event_start_datetime'],0,10),new \DateTimeZone('UTC'));
                    $row['registration_deadline']=$date->modify('-5 days')->format('Y-m-d');
                    $row['registration_close_datetime']=$row['registration_deadline'].' 23:59:00';
                }
                $rows[]=$row;
            }
            fclose($f);
        }
        if (!$rows) wp_die('Aucun événement trouvé.', '', array('response'=>400));
        $stored=set_transient('ufsc_premium_event_draft_'.get_current_user_id(),array('rows'=>$rows,'token'=>wp_generate_uuid4()),30*MINUTE_IN_SECONDS);
        if (!$stored) wp_die('Impossible de conserver la prévisualisation. Aucun événement créé.', '', array('response'=>500));
        wp_safe_redirect(admin_url('admin.php?page='.self::SLUG)); exit;
    }
    public static function create(): void {
        self::auth(); check_admin_referer('ufsc_premium_event_create');
        if (!\UFSC\Competitions\Capabilities::user_can_create()) wp_die('Création non autorisée.','',array('response'=>403));
        $key='ufsc_premium_event_draft_'.get_current_user_id();
        $draft=get_transient($key);
        $token=sanitize_text_field(wp_unslash($_POST['batch_token']??''));
        if(!is_array($draft)||empty($draft['rows'])||empty($draft['token'])||!hash_equals($draft['token'],$token)) wp_die('Prévisualisation valide requise.', '', array('response'=>400));
        $selected=array_unique(array_map('absint',(array)($_POST['selected']??array())));
        if (!$selected) wp_die('Sélectionnez au moins un événement.', '', array('response'=>400));
        $results=array();
        foreach ($selected as $index) {
            if (!isset($draft['rows'][$index])) continue;
            $row=$draft['rows'][$index];
            $errors=self::validate($row);
            if ($errors) { $results[]=array('message'=>$row['name'].' : '.implode(' / ',$errors)); continue; }
            $results[]=self::create_row($row);
        }
        delete_transient($key);
        set_transient('ufsc_premium_event_notice_'.get_current_user_id(),array('results'=>$results),10*MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page='.self::SLUG)); exit;
    }
    private static function create_row(array $row): array {
        global $wpdb;
        $table=Db::competitions_table();
        // Serialize premium import writes, including different users and
        // repeated submissions. The SQL duplicate comparison stays canonical.
        $lock='ufsc:premium:'.substr(hash('sha256',DB_NAME.':'.$table),0,48);
        if ('1' !== (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)',$lock))) {
            return array('message'=>$row['name'].' : import occupé ou verrou indisponible. Aucune création pour cette ligne.');
        }
        try {
            return self::create_row_locked($row);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

    private static function create_row_locked(array $row): array {
        global $wpdb;
        $table=Db::competitions_table();
        // Idempotence guard: never create a duplicate event with the same title, season and start date.
        $existing=$wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE name=%s AND season=%s AND event_start_datetime=%s AND discipline=%s AND deleted_at IS NULL LIMIT 1",
            $row['name'], $row['season'], $row['event_start_datetime'], $row['discipline']
        ));
        if ($existing) return array('message'=>$row['name'].' : doublon ignoré.');
        if(!empty($wpdb->last_error))return array('message'=>$row['name'].' : contrôle des doublons indisponible.');
        $repo=new \UFSC\Competitions\Repositories\CompetitionRepository();
        $id=$repo->save(array('name'=>$row['name'],'discipline'=>$row['discipline'],'type'=>$row['type'],'season'=>$row['season'],'event_start_datetime'=>$row['event_start_datetime'],'status'=>'draft'));
        if(!$id || is_wp_error($id) || !is_numeric($id) || (int)$id <= 0)return array('message'=>$row['name'].' : création native impossible.');
        $id = (int)$id;
        $persisted = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id=%d AND deleted_at IS NULL LIMIT 1", $id));
        if (!empty($wpdb->last_error) || (int)$persisted !== $id) {
            return array('message'=>$row['name'].' : création non confirmée en base. Vérifiez la liste avant toute nouvelle tentative.');
        }
        $meta=array(
            'lieu_name'=>$row['venue_name'],
            'lieu_address'=>implode(', ',array_filter(array($row['venue_address1'],$row['venue_address2'],$row['venue_postcode'],$row['venue_city'],$row['venue_region']))),
            'weighin_start'=>$row['weighin_start_datetime'],'weighin_end'=>$row['weighin_end_datetime'],
            'event_end_estimated'=>$row['event_end_datetime'],
            'registration_deadline'=>$row['registration_close_datetime'] ?: ($row['registration_deadline'] ? $row['registration_deadline'].' 23:59:59' : ''),
            'organizer_contact_name'=>$row['contact_name'],'organizer_phone'=>$row['contact_phone'],'organizer_email'=>$row['contact_email'],
            'club_notes'=>$row['notes_complementaires'],'notes_club_format'=>'plain','require_valid_license'=>true,'public_read'=>true
        );
        $saved=\UFSC\Competitions\Services\CompetitionMeta::save($id,$meta);
        // Preserve the full original import for fields not supported by native metadata.
        $source_key='ufsc_competition_premium_meta_'.$id;
        update_option($source_key,$row,false);
        $source_saved = get_option($source_key, null) === $row;
        if(!$saved || !$source_saved){
            return array('id'=>$id,'message'=>$row['name'].' : brouillon créé, métadonnées incomplètes ; corriger la fiche, ne pas réimporter.');
        }
        return array('id'=>$id,'message'=>$row['name'].' : événement créé en brouillon #'.$id);
    }
    public static function export(): void {
        $id=isset($_GET['competition_id'])?absint($_GET['competition_id']):0;
        self::auth($id); check_admin_referer('ufsc_premium_event_export');
        if(!$id) wp_die('ID manquant.','',array('response'=>400));
        global $wpdb; $table=Db::competitions_table();
        $event=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND deleted_at IS NULL LIMIT 1",$id),ARRAY_A);
        if(!$event) wp_die('Événement introuvable.','',array('response'=>404));
        $meta=get_option('ufsc_competition_premium_meta_'.$id,array());
        $line=array();
        foreach(self::columns() as $col) $line[]=(string)($event[$col]??$meta[$col]??'');
        self::csv('ufsc-evenement-'.$id.'.csv',array(self::columns(),$line));
    }
}
