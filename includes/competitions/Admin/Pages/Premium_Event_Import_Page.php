<?php
namespace UFSC\Competitions\Admin\Pages;

use UFSC\Competitions\Db;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Premium CSV event import (one event per file).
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
        if (is_array($draft) && isset($draft['row']) && is_array($draft['row'])) {
            $draft['row']['status'] = self::normalize_status((string)($draft['row']['status'] ?? 'draft'));
            $draft['errors'] = self::validate($draft['row']);
        } else { $draft = null; }
        echo '<div class="wrap"><h1>Import événements premium</h1>';
        echo '<p>Créez un événement à partir d’un CSV, puis complétez sa fiche avant publication. Aucun combat ni inscription n’est importé ici.</p>';
        echo '<p><strong>1. Choisir le CSV &nbsp; → &nbsp; 2. Contrôler &nbsp; → &nbsp; 3. Créer le brouillon &nbsp; → &nbsp; 4. Configurer et ouvrir les inscriptions</strong></p>';
        if (is_array($notice) && !empty($notice['id'])) {
            $id = absint($notice['id']);
            echo '<div class="notice notice-success inline"><p><strong>Événement créé en brouillon (#' . esc_html((string)$id) . ').</strong> Vérifiez la fiche, le périmètre des inscriptions, les catégories et les tarifs avant ouverture.</p><p><a class="button button-primary" href="' . esc_url(add_query_arg(array('page'=>'ufsc-competitions','ufsc_action'=>'edit','id'=>$id),admin_url('admin.php'))) . '">Ouvrir et configurer l’événement</a> <a class="button" href="' . esc_url(admin_url('admin.php?page=ufsc-competitions')) . '">Voir les compétitions</a></p></div>';
        } elseif (is_string($notice) && $notice !== '') { echo '<div class="notice notice-info inline"><p>' . esc_html($notice) . '</p></div>'; }
        echo '<div class="card" style="max-width:900px"><h2>1. Sélectionner le fichier CSV</h2><p>Une fiche par fichier, 2 Mo maximum. Les statuts brouillon, ouvert et fermé sont acceptés ; chaque import crée toujours un brouillon.</p>';
        echo '<p><a class="button" href="' . esc_url(self::endpoint('ufsc_premium_event_template')) . '">Télécharger le modèle CSV</a></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" enctype="multipart/form-data">';
        echo '<input type="hidden" name="action" value="ufsc_premium_event_preview">';
        wp_nonce_field('ufsc_premium_event_preview');
        echo '<p><label for="ufsc-event-csv">Fichier événement</label><br><input id="ufsc-event-csv" type="file" name="event_csv" accept=".csv,text/csv" required></p>';
        submit_button('Prévisualiser et contrôler');
        echo '</form></div>';
        if ($draft) {
            echo '<h2>2. Contrôler la fiche événement</h2>';
            if (empty($draft['errors'])) {
                echo '<div class="notice notice-success inline"><p><strong>Fichier conforme.</strong> Aucun événement n’a encore été créé. Vérifiez les informations ci-dessous puis confirmez la création.</p></div>';
            } else {
                echo '<div class="notice notice-error inline" role="alert"><p><strong>Import bloqué : ' . count($draft['errors']) . ' erreur(s).</strong> Aucun événement n’a été créé. Corrigez le CSV, sélectionnez-le à nouveau puis relancez le contrôle.</p><ul style="list-style:disc;padding-left:22px">';
                foreach($draft['errors'] as $error) { echo '<li>' . esc_html($error) . '</li>'; }
                echo '</ul></div>';
            }
            $labels = self::labels();
            $statuses = array('draft'=>'Brouillon','open'=>'Ouvert','closed'=>'Fermé');
            echo '<table class="widefat striped" style="max-width:1000px"><tbody>';
            foreach ($draft['row'] as $k=>$v) {
                if ($k === 'status') { $v = $statuses[$v] ?? $v; }
                echo '<tr><th scope="row" style="width:35%">' . esc_html($labels[$k] ?? $k) . '</th><td style="overflow-wrap:anywhere">' . esc_html($v !== '' ? $v : '—') . '</td></tr>';
            }
            echo '</tbody></table><h2>3. Créer le brouillon</h2>';
            if (empty($draft['errors'])) {
                echo '<p>La compétition ne sera pas publiée automatiquement. Vous pourrez ensuite compléter et ouvrir sa fiche.</p>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                echo '<input type="hidden" name="action" value="ufsc_premium_event_create">';
                wp_nonce_field('ufsc_premium_event_create');
                submit_button('Créer l’événement en brouillon');
                echo '</form>';
            } else { echo '<p><button class="button button-primary" disabled>Créer l’événement en brouillon</button> Corrigez d’abord les erreurs indiquées à l’étape 2.</p>'; }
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
        $file=$_FILES['event_csv']??array();
        if((int)($file['error']??1)!==UPLOAD_ERR_OK || (int)($file['size']??0)>self::MAX_BYTES ||
           (int)($file['size']??0)<1 || !is_uploaded_file($file['tmp_name']??'') ||
           strtolower(pathinfo($file['name']??'',PATHINFO_EXTENSION))!=='csv') {
            wp_die('Fichier CSV invalide.', '', array('response'=>400));
        }
        $f=fopen($file['tmp_name'],'rb');
        $first=$f?fgets($f):false;
        if(!$first){ if($f)fclose($f); wp_die('CSV vide.', '', array('response'=>400)); }
        $sep=substr_count($first,';')>=substr_count($first,',')?';':',';
        rewind($f);
        $heads=fgetcsv($f,0,$sep);
        $heads=is_array($heads)?array_map('trim',$heads):array();
        if(isset($heads[0])) $heads[0]=preg_replace('/^\xEF\xBB\xBF/','',$heads[0]);
        if($heads!==self::columns()){ fclose($f); wp_die('Colonnes non conformes au modèle premium.', '', array('response'=>400)); }
        $values=fgetcsv($f,0,$sep);
        $extra=false;
        while (($next=fgetcsv($f,0,$sep))!==false) {
            if (count(array_filter($next,static function($v){return trim((string)$v)!=='';}))>0) { $extra=$next; break; }
        }
        fclose($f);
        if(!is_array($values)||count($values)!==count($heads) || ($extra!==false && count(array_filter($extra,static function($v){return trim((string)$v)!=='';}))>0)) {
            wp_die('Une et une seule ligne événement est attendue.', '', array('response'=>400));
        }
        $row=array_combine($heads,array_map('sanitize_text_field',$values));
        $row['status']=self::normalize_status($row['status']);
        $errors=self::validate($row);
        set_transient('ufsc_premium_event_draft_'.get_current_user_id(),
           array('row'=>$row,'errors'=>$errors),15*MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page='.self::SLUG)); exit;
    }
    public static function create(): void {
        self::auth(); check_admin_referer('ufsc_premium_event_create');
        if (!\UFSC\Competitions\Capabilities::user_can_create()) wp_die('Création non autorisée.','',array('response'=>403));
        $key='ufsc_premium_event_draft_'.get_current_user_id();
        $draft=get_transient($key);
        if(!is_array($draft)||!isset($draft['row'])||!is_array($draft['row'])) wp_die('Prévisualisation valide requise.', '', array('response'=>400));
        $row=$draft['row'];
        $row['status']=self::normalize_status((string)($row['status']??'draft'));
        $errors=self::validate($row);
        if($errors) wp_die(esc_html(implode(' / ',$errors)),'',array('response'=>400));
        global $wpdb;
        $table=Db::competitions_table();
        // Idempotence guard: never create a duplicate event with the same title, season and start date.
        $existing=$wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE name=%s AND season=%s AND event_start_datetime=%s AND discipline=%s AND deleted_at IS NULL LIMIT 1",
            $row['name'], $row['season'], $row['event_start_datetime'], $row['discipline']
        ));
        if ($existing) wp_die('Événement déjà présent (ID '.absint($existing).'). Import annulé pour éviter un doublon.', '', array('response'=>409));
        if(!empty($wpdb->last_error))wp_die('Contrôle des doublons indisponible.','',array('response'=>500));
        $repo=new \UFSC\Competitions\Repositories\CompetitionRepository();
        $id=$repo->save(array('name'=>$row['name'],'discipline'=>$row['discipline'],'type'=>$row['type'],'season'=>$row['season'],'event_start_datetime'=>$row['event_start_datetime'],'status'=>'draft'));
        if(!$id || is_wp_error($id) || !is_numeric($id) || (int)$id <= 0)wp_die('Création native impossible.','',array('response'=>500));
        $id = (int)$id;
        $persisted = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id=%d AND deleted_at IS NULL LIMIT 1", $id));
        if (!empty($wpdb->last_error) || (int)$persisted !== $id) {
            wp_die('Création non confirmée en base. Vérifiez la liste des compétitions avant toute nouvelle tentative.', '', array('response'=>500));
        }
        $meta=array(
            'lieu_name'=>$row['venue_name'],
            'lieu_address'=>implode(', ',array_filter(array($row['venue_address1'],$row['venue_address2'],$row['venue_postcode'],$row['venue_city'],$row['venue_region']))),
            'weighin_start'=>$row['weighin_start_datetime'],'weighin_end'=>$row['weighin_end_datetime'],
            'event_end_estimated'=>$row['event_end_datetime'],
            'registration_deadline'=>$row['registration_close_datetime'] ?: ($row['registration_deadline'] ? $row['registration_deadline'].' 23:59:59' : ''),
            'organizer_contact_name'=>$row['contact_name'],'organizer_phone'=>$row['contact_phone'],'organizer_email'=>$row['contact_email'],
            'club_notes'=>$row['notes_complementaires'],'notes_club_format'=>'plain','require_valid_license'=>true,'public_read'=>false
        );
        $saved=\UFSC\Competitions\Services\CompetitionMeta::save($id,$meta);
        // Preserve the full original import for fields not supported by native metadata.
        $source_key='ufsc_competition_premium_meta_'.$id;
        update_option($source_key,$row,false);
        $source_saved = get_option($source_key, null) === $row;
        if(!$saved || !$source_saved){
            delete_transient($key);
            wp_die('Événement brouillon #'.absint($id).' créé, mais métadonnées incomplètes. Ouvrez la fiche native pour corriger ; ne réimportez pas.','',array('response'=>500));
        }
        delete_transient($key);
        set_transient('ufsc_premium_event_notice_'.get_current_user_id(),array('id'=>$id),120);
        wp_safe_redirect(admin_url('admin.php?page='.self::SLUG)); exit;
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
