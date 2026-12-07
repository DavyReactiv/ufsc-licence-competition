<?php
/**
 * FFST staged import assistance. Never creates or overwrites UFSC licences.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class UFSC_LC_FFST_Resolution_Admin {
    const OPTION_KEY = 'ufsc_lc_ffst_club_alias_v1';

    public static function register() {
        add_action( 'admin_post_ufsc_lc_ffst_club_alias', array( __CLASS__, 'save_alias' ) );
        add_action( 'admin_post_ufsc_lc_ffst_remove_club_alias', array( __CLASS__, 'remove_alias' ) );
        add_action( 'admin_post_ufsc_lc_ffst_manual_match', array( __CLASS__, 'save_match' ) );
        add_action( 'admin_post_ufsc_lc_ffst_create_missing', array( __CLASS__, 'create_missing' ) );
        add_action( 'admin_post_ufsc_lc_ffst_export_unmatched', array( __CLASS__, 'export_unmatched' ) );
        add_action( 'admin_post_ufsc_lc_ffst_export_report', array( __CLASS__, 'export_report' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_css' ) );
        add_action( 'wp_ajax_ufsc_lc_ffst_club_search', array( __CLASS__, 'ajax_club_search' ) );
        add_action( 'admin_footer', array( __CLASS__, 'draft_prefill' ) );
        add_action( 'ufsc_licence_created', array( __CLASS__, 'attach_created_draft' ), 90, 2 );
        add_action( 'admin_notices', array( __CLASS__, 'created_draft_notice' ) );
    }

    public static function enqueue_css() {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( UFSC_LC_FFST_Import_Page::PAGE_SLUG !== $page ) { return; }
        wp_enqueue_style( 'ufsc-lc-ffst-resolution', UFSC_LC_URL . 'assets/css/ffst-resolution-center.css', array(), '1.1.0' );
        wp_enqueue_script( 'ufsc-lc-ffst-club-search', UFSC_LC_URL . 'assets/js/ffst-club-search.js', array(), '1.1.0', true );
        wp_localize_script( 'ufsc-lc-ffst-club-search', 'UFSCFFSTClubSearch', array(
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'ufsc_ffst_search_clubs' ),
        ) );
    }

    public static function allowed() {
        return is_user_logged_in() && current_user_can( 'manage_options' ) && UFSC_LC_Capabilities::user_can_import();
    }

    private static function key( $source ) {
        return sanitize_title( remove_accents( trim( (string) $source ) ) );
    }

    private static function name_column() {
        static $name_col = null;
        if ( null !== $name_col ) { return $name_col; }
        global $wpdb;
        $table = $wpdb->prefix . 'ufsc_clubs';
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
        $name_col = in_array( 'nom', $columns, true ) ? 'nom' : ( in_array( 'name', $columns, true ) ? 'name' : '' );
        return $name_col;
    }

    public static function club_options() {
        static $cache = null;
        if ( null !== $cache ) { return $cache; }
        global $wpdb;
        $table = $wpdb->prefix . 'ufsc_clubs';
        $name_col = self::name_column();
        if ( ! $name_col ) { return array(); }
        // Keep existing no-JS fallback and first-500 ordering unchanged.
        // Remote search below allows accessing EVERY club beyond this list.
        $cache = $wpdb->get_results( "SELECT id, {$name_col} AS club_name FROM {$table} ORDER BY {$name_col} ASC LIMIT 500" );
        return (array) $cache;
    }

    public static function club_by_id( $club_id ) {
        global $wpdb;
        $club_id = absint( $club_id );
        $name_col = self::name_column();
        if ( ! $club_id || ! $name_col ) { return null; }
        $table = $wpdb->prefix . 'ufsc_clubs';
        // Unlike the previous first-500 check, look up the canonical ID
        // directly so remote-search results beyond 500 remain selectable.
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id, {$name_col} AS club_name FROM {$table} WHERE id=%d LIMIT 1",
            $club_id
        ) );
    }

    public static function club_exists( $club_id ) {
        return (bool) self::club_by_id( $club_id );
    }

    public static function ajax_club_search() {
        if ( ! self::allowed() ) {
            wp_send_json_error( array( 'message' => 'Accès réservé aux administrateurs UFSC.' ), 403 );
        }
        check_ajax_referer( 'ufsc_ffst_search_clubs', 'nonce' );
        $query = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';
        $query = trim( $query );
        if ( strlen( $query ) < 2 ) {
            wp_send_json_success( array( 'clubs' => array(), 'message' => 'Saisissez au moins deux caractères.' ) );
        }
        $query = substr( $query, 0, 80 );
        $col = self::name_column();
        if ( ! $col ) {
            wp_send_json_error( array( 'message' => 'La table UFSC Clubs est indisponible.' ), 503 );
        }
        global $wpdb;
        $table = $wpdb->prefix . 'ufsc_clubs';
        $like = '%' . $wpdb->esc_like( $query ) . '%';
        $found = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, {$col} AS club_name FROM {$table} WHERE {$col} LIKE %s ORDER BY {$col} ASC LIMIT 30",
            $like
        ) );
        $clubs = array();
        foreach ( (array) $found as $club ) {
            $clubs[] = array( 'id' => absint( $club->id ), 'name' => (string) $club->club_name );
        }
        wp_send_json_success( array( 'clubs' => $clubs, 'message' => $clubs ? '' : 'Aucun club UFSC correspondant.' ) );
    }

    private static function render_club_options( $selected_id ) {
        $selected_id = absint( $selected_id );
        $found = false;
        foreach ( self::club_options() as $club ) {
            $id = absint( $club->id );
            if ( $id === $selected_id ) { $found = true; }
            echo '<option value="' . esc_attr( $id ) . '"' . selected( $selected_id, $id, false ) . '>' . esc_html( $club->club_name ) . '</option>';
        }
        if ( $selected_id && ! $found ) {
            // Retain aliases targeting clubs beyond the initial 500.
            $selected = self::club_by_id( $selected_id );
            if ( $selected ) {
                echo '<option selected value="' . esc_attr( $selected_id ) . '">' . esc_html( $selected->club_name ) . '</option>';
            }
        }
    }

    public static function target_club_id( $name ) {
        $map = get_option( self::OPTION_KEY, array() );
        $id = absint( $map[ self::key( $name ) ]['club_id'] ?? 0 );
        return $id && self::club_exists( $id ) ? $id : 0;
    }

    private static function url( $batch, $extra = array() ) {
        return add_query_arg( array_merge( array( 'page' => UFSC_LC_FFST_Import_Page::PAGE_SLUG, 'batch_id' => absint( $batch ) ), $extra ), admin_url( 'admin.php' ) );
    }

    private static function row( $batch, $row_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'ufsc_lc_ffst_import_rows';
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id=%d AND id=%d LIMIT 1", absint( $batch ), absint( $row_id ) ) );
    }

    public static function save_alias() {
        if ( ! self::allowed() ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
        $batch_id = absint( $_POST['batch_id'] ?? 0 );
        $row_id = absint( $_POST['row_id'] ?? 0 );
        $club_id = absint( $_POST['club_id'] ?? 0 );
        check_admin_referer( 'ufsc_ffst_club_' . $batch_id );
        $service = new UFSC_LC_FFST_Import_Service();
        $row = $service->get_batch( $batch_id ) ? self::row( $batch_id, $row_id ) : null;
        if ( ! $row || ! self::club_exists( $club_id ) || ! trim( (string) $row->club_name ) ) {
            wp_die( 'Lot, club ou nom source invalide.', '', array( 'response' => 400 ) );
        }
        $key = self::key( $row->club_name );
        if ( ! $key ) { wp_die( 'Nom FFST inexploitable.', '', array( 'response' => 400 ) ); }
        $map = get_option( self::OPTION_KEY, array() );
        if ( ! is_array( $map ) ) { $map = array(); }
        $map[ $key ] = array( 'club_id' => $club_id, 'source' => (string) $row->club_name, 'actor' => get_current_user_id(), 'date' => current_time( 'mysql' ) );
        update_option( self::OPTION_KEY, $map, false );
        $verified = get_option( self::OPTION_KEY, array() );
        if ( absint( $verified[ $key ]['club_id'] ?? 0 ) !== $club_id ) { wp_die( 'Association non enregistrée.', '', array( 'response' => 500 ) ); }
        // Reanalysis only touches the staged FFST import. An administrator
        // can resume after this first bounded chunk, even for >500 cases.
        $res = $service->reanalyse_not_found_chunk( $batch_id, 0, true );
        $args = array( 'ffst_resolved' => is_wp_error( $res ) ? 'club_saved' : 'rescanned' );
        if ( ! is_wp_error( $res ) ) {
            $args['ffst_found'] = absint( $res['matched'] );
            $args['ffst_reanalyse_matched'] = absint( $res['matched'] );
            $args['ffst_reanalyse_processed'] = absint( $res['processed'] );
            $args['ffst_reanalyse_more'] = ! empty( $res['has_more'] ) ? 1 : 0;
            $args['ffst_reanalyse_cursor'] = absint( $res['next_cursor'] );
        }
        wp_safe_redirect( self::url( $batch_id, $args ) );
        exit;
    }

    /**
     * An incorrect club alias can always be removed without touching any
     * source PDF rows or UFSC Gestion records.
     */
    public static function remove_alias() {
        if ( ! self::allowed() ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
        $batch_id = absint( $_POST['batch_id'] ?? 0 );
        $row_id = absint( $_POST['row_id'] ?? 0 );
        check_admin_referer( 'ufsc_ffst_remove_club_' . $batch_id . '_' . $row_id );
        $service = new UFSC_LC_FFST_Import_Service();
        $row = $service->get_batch( $batch_id ) ? self::row( $batch_id, $row_id ) : null;
        if ( ! $row || ! trim( (string) $row->club_name ) ) {
            wp_die( 'Ligne ou lot FFST introuvable.', '', array( 'response' => 404 ) );
        }
        $key = self::key( $row->club_name );
        $map = get_option( self::OPTION_KEY, array() );
        if ( ! is_array( $map ) ) { $map = array(); }
        if ( isset( $map[ $key ] ) ) {
            unset( $map[ $key ] );
            update_option( self::OPTION_KEY, $map, false );
        }
        $current = get_option( self::OPTION_KEY, array() );
        if ( isset( $current[ $key ] ) ) { wp_die( 'Impossible de retirer la correspondance.', '', array( 'response' => 500 ) ); }
        wp_safe_redirect( self::url( $batch_id, array( 'ffst_club_row' => $row_id, 'ffst_resolved' => 'alias_removed' ) ) . '#ufsc-ffst-club-tools' );
        exit;
    }

    private static function match_error( $batch_id, $row_id, $message ) {
        $key = 'ufsc_ffst_match_error_' . get_current_user_id() . '_' . absint( $batch_id ) . '_' . absint( $row_id );
        set_transient( $key, sanitize_text_field( (string) $message ), 300 );
        wp_safe_redirect( self::url( $batch_id, array( 'ffst_resolve_row' => $row_id, 'ffst_resolved' => 'error' ) ) . '#ffst-resolve-panel' );
        exit;
    }

    /** Create only after an administrator confirms identity, role and target club. */
    public static function create_missing() {
        if ( ! self::allowed() || ! class_exists( 'UFSC_Missing_Licence_Admin' ) || ! UFSC_Missing_Licence_Admin::allowed() ) { wp_die( 'Création sécurisée UFSC Gestion indisponible.', '', array( 'response'=>403 ) ); }
        $batch_id=absint($_POST['batch_id']??0); $row_id=absint($_POST['row_id']??0); $club_id=absint($_POST['club_id']??0);
        check_admin_referer('ufsc_ffst_create_'.$batch_id.'_'.$row_id.'_'.$club_id);
        $service=new UFSC_LC_FFST_Import_Service();
        $batch=$service->get_batch($batch_id); $row=$batch?self::row($batch_id,$row_id):null;
        $role=ufsc_normalize_club_role(sanitize_text_field(wp_unslash($_POST['role']??'')));
        if(!$row || 'not_found'!==$row->match_status || !self::club_exists($club_id) || !$role || empty($_POST['confirmed'])){self::match_error($batch_id,$row_id,'Dossier, club, fonction ou confirmation invalide.');}
        $club=self::club_by_id($club_id);
        $mapped=self::target_club_id($row->club_name);
        if( ($mapped && $mapped!==$club_id) || (!$mapped && self::key($club->club_name)!==self::key($row->club_name)) ){self::match_error($batch_id,$row_id,'Associez d’abord le nom FFST au bon club UFSC.');}
        $number=strtoupper(trim((string)$row->ffst_number)); $sex=strtoupper(trim((string)$row->sex));
        if(''===$sex){$sex=substr($number,0,1);}
        $season=((int)$batch->season_end_year-1).'-'.$batch->season_end_year;
        global $wpdb;
        $table=$wpdb->prefix.'ufsc_lc_ffst_import_rows';
        $batch_table=$wpdb->prefix.'ufsc_lc_ffst_import_batches';
        $attach=static function($id)use($wpdb,$table,$batch_table,$batch_id,$row_id,$number,$row){
            $fresh=$wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d AND batch_id=%d FOR UPDATE",$row_id,$batch_id));
            if(!$fresh||$wpdb->last_error||'not_found'!==$fresh->match_status||$fresh->ffst_number!==$row->ffst_number||$fresh->last_name!==$row->last_name||$fresh->first_name!==$row->first_name||$fresh->birthdate!==$row->birthdate||$fresh->club_name!==$row->club_name){return new WP_Error('ffst_stale','La ligne FFST a changé.');}
            $collision=$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE batch_id=%d AND id<>%d AND UPPER(TRIM(ffst_number))=%s",$batch_id,$row_id,$number));
            if($wpdb->last_error||null===$collision||(int)$collision>0){return new WP_Error('ffst_duplicate','Numéro FFST répété dans le lot.');}
            $written=$wpdb->update($table,array('match_status'=>'matched','match_licence_id'=>$id,'match_message'=>'Licence UFSC créée en brouillon sur confirmation administrative ; numéro fédéral conservé.','previous_ffst_number'=>$number),array('id'=>$row_id,'batch_id'=>$batch_id,'match_status'=>'not_found'));
            if(1!==$written){return new WP_Error('ffst_attach','Rattachement non confirmé.');}
            $updated=$wpdb->query($wpdb->prepare("UPDATE $batch_table SET matched_rows=(SELECT COUNT(*) FROM $table WHERE batch_id=%d AND match_status='matched'), not_found_rows=(SELECT COUNT(*) FROM $table WHERE batch_id=%d AND match_status='not_found') WHERE id=%d",$batch_id,$batch_id,$batch_id));
            return false!==$updated;
        };
        $id=UFSC_Missing_Licence_Admin::create(array('club_id'=>$club_id,'nom'=>$row->last_name,'prenom'=>$row->first_name,'date_naissance'=>$row->birthdate,'sexe'=>$sex,'role'=>$role,'numero_licence_ffst'=>$number,'adresse'=>$row->address,'code_postal'=>$row->postal_code,'ville'=>$row->city),$season,'ffst',$attach,array($table,$batch_table));
        if(is_wp_error($id)){self::match_error($batch_id,$row_id,$id->get_error_message());}
        wp_safe_redirect(self::url($batch_id,array('ffst_resolved'=>'created','ffst_created_id'=>$id)));exit;
    }

    public static function save_match() {
        if ( ! self::allowed() ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
        $batch_id = absint( $_POST['batch_id'] ?? 0 );
        $row_id = absint( $_POST['row_id'] ?? 0 );
        $licence_id = absint( $_POST['licence_id'] ?? 0 );
        $club_id = absint( $_POST['club_id'] ?? 0 );
        check_admin_referer( 'ufsc_ffst_match_' . $batch_id . '_' . $row_id );
        if ( empty( $_POST['identity_confirmed'] ) || ! self::club_exists( $club_id ) ) {
            self::match_error( $batch_id, $row_id, 'Confirmez la vérification de l’identité et choisissez le club avant de poursuivre.' );
        }
        $service = new UFSC_LC_FFST_Import_Service();
        $row = self::row( $batch_id, $row_id );
        if ( ! $row ) { self::match_error( $batch_id, $row_id, 'Ligne FFST introuvable : rechargez le lot.' ); }
        $audit_key = 'ufsc_ffst_manual_link_' . $batch_id . '_' . $row_id;
        $previous = get_option( $audit_key, null );
        $audit = array(
            'actor' => get_current_user_id(),
            'date' => current_time( 'mysql' ),
            'batch' => $batch_id,
            'licence' => $licence_id,
            'ffst' => (string) $row->ffst_number,
        );
        // Persist and verify the operator before changing even staging state.
        update_option( $audit_key, $audit, false );
        if ( get_option( $audit_key, null ) !== $audit ) {
            self::match_error( $batch_id, $row_id, 'Traçabilité indisponible : aucun rapprochement effectué.' );
        }
        $match = $service->manual_stage_match( $batch_id, $row_id, $licence_id, $club_id );
        if ( is_wp_error( $match ) ) {
            if ( null === $previous ) { delete_option( $audit_key ); }
            else { update_option( $audit_key, $previous, false ); }
            self::match_error( $batch_id, $row_id, $match->get_error_message() );
        }
        // Continue to the next unresolved case without making another manual
        // selection or changing any other licence.
        $next = $service->get_next_unresolved_row( $batch_id, $row_id );
        $args = array( 'ffst_resolved' => 'linked' );
        if ( $next ) { $args['ffst_resolve_row'] = absint( $next->id ); }
        wp_safe_redirect( self::url( $batch_id, $args ) . ( $next ? '#ffst-resolve-panel' : '#ufsc-ffst-club-tools' ) );
        exit;
    }

    public static function render_tools( $batch, $rows ) {
        if ( ! self::allowed() || ! $batch || ! $rows ) { return; }
        $source = null;
        $requested_row = absint( $_GET['ffst_club_row'] ?? 0 );
        if ( $requested_row ) {
            $requested = self::row( absint( $batch->id ), $requested_row );
            if ( $requested && trim( (string) $requested->club_name ) ) { $source = $requested; }
        }
        if ( ! $source ) {
            foreach ( $rows as $row ) {
                if ( trim( (string) $row->club_name ) && 'not_found' === $row->match_status ) { $source = $row; break; }
            }
        }
        if ( ! $source ) {
            foreach ( $rows as $row ) { if ( trim( (string) $row->club_name ) ) { $source = $row; break; } }
        }
        if ( ! $source ) { return; }
        $mapped = self::target_club_id( $source->club_name );
        echo '<section class="ufsc-ffst-resolve-tools" id="ufsc-ffst-club-tools"><div class="ufsc-ffst-tool-head"><div><h3>Résoudre les licences introuvables</h3><p>Associez le nom FFST au club UFSC pour reprendre la recherche dans le bon club.</p></div>';
        echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ufsc_lc_ffst_export_unmatched&batch_id=' . absint( $batch->id ) ), 'ufsc_ffst_export_' . absint( $batch->id ) ) ) . '">Exporter les introuvables (CSV)</a></div>';
        $messages = array(
            'rescanned' => absint( $_GET['ffst_found'] ?? 0 ) . ' correspondance(s) supplémentaire(s) trouvée(s). Vérifiez avant application.',
            'created' => 'Licence UFSC #'.absint($_GET['ffst_created_id']??0).' créée et rattachée. Vérifiez le dossier puis appliquez le rapprochement.',
            'linked' => 'Correspondance préparée dans le lot : aucune licence UFSC encore modifiée.',
            'club_saved' => 'Association du club enregistrée. Relancez la recherche si nécessaire.',
            'alias_removed' => 'Correspondance de club retirée. Les licences et numéros FFST existants sont inchangés.',
        );
        $message = isset( $_GET['ffst_resolved'] ) ? sanitize_key( wp_unslash( $_GET['ffst_resolved'] ) ) : '';
        if ( isset( $messages[ $message ] ) ) { echo '<p class="ufsc-ffst-info">' . esc_html( $messages[ $message ] ) . '</p>'; }
        echo '<form class="ufsc-ffst-club-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'ufsc_ffst_club_' . absint( $batch->id ) );
        echo '<input type="hidden" name="action" value="ufsc_lc_ffst_club_alias"><input type="hidden" name="batch_id" value="' . esc_attr( $batch->id ) . '"><input type="hidden" name="row_id" value="' . esc_attr( $source->id ) . '">';
        echo '<div><label>Club indiqué sur le PDF</label><strong>' . esc_html( $source->club_name ) . '</strong></div>';
        echo '<div class="ufsc-ffst-club-search"><label for="ffst-target-club">Club UFSC correspondant</label>';
        echo '<input type="search" class="ufsc-ffst-remote-club-search" aria-label="Rechercher un club UFSC" placeholder="Rechercher par nom de club (tous les clubs)" autocomplete="off">';
        echo '<span class="ufsc-ffst-club-feedback" role="status" aria-live="polite"></span>';
        echo '<select id="ffst-target-club" name="club_id" required><option value="">Rechercher et sélectionner…</option>';
        self::render_club_options( $mapped );
        echo '</select></div><button class="button button-primary" type="submit">Associer le club et rechercher</button></form>';
        if ( $mapped ) {
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ufsc-ffst-unmap-form">';
            wp_nonce_field( 'ufsc_ffst_remove_club_' . absint( $batch->id ) . '_' . absint( $source->id ) );
            echo '<input type="hidden" name="action" value="ufsc_lc_ffst_remove_club_alias"><input type="hidden" name="batch_id" value="' . esc_attr( $batch->id ) . '"><input type="hidden" name="row_id" value="' . esc_attr( $source->id ) . '">';
            echo '<button type="submit" class="button button-secondary" onclick="return confirm(\'Retirer cette association de club pour les prochains rapprochements ? Les licences UFSC déjà rapprochées ne seront pas modifiées.\')">Retirer cette association de club</button></form>';
        }
        echo '<p class="description">Association mémorisée pour les prochains imports. Aucune identité, date de naissance ou licence n’est écrasée.</p></section>';
    }

    public static function render_row_link( $batch, $row ) {
        if ( ! self::allowed() || ! in_array( $row->match_status, array( 'not_found', 'ambiguous' ), true ) ) { return; }
        echo '<div class="ufsc-ffst-inline-actions"><a class="button button-small" href="' . esc_url( self::url( $batch->id, array( 'ffst_resolve_row' => absint( $row->id ) ) ) . '#ffst-resolve-panel' ) . '">Rechercher / associer</a> ';
        echo '<a class="button button-small" href="' . esc_url( self::url( $batch->id, array( 'ffst_club_row' => absint( $row->id ) ) ) . '#ufsc-ffst-club-tools' ) . '">Associer ce club</a>';
        if ( 'not_found' === $row->match_status ) {
            // Reuse the existing resolution panel and native draft form.
            // Never create a licence from the list or bypass candidate checks.
            echo ' <a class="button button-small" href="' . esc_url( self::url( $batch->id, array( 'ffst_resolve_row' => absint( $row->id ), 'ffst_prepare_draft' => 1 ) ) . '#ffst-resolve-panel' ) . '">Vérifier avant de créer une licence</a>';
        }
        echo '</div>';
    }

    public static function render_panel( $batch ) {
        if ( ! self::allowed() || ! $batch ) { return; }
        $row_id = absint( $_GET['ffst_resolve_row'] ?? 0 );
        $row = $row_id ? self::row( $batch->id, $row_id ) : null;
        if ( ! $row || ! in_array( $row->match_status, array( 'not_found', 'ambiguous' ), true ) ) { return; }
        $club_id = absint( $_GET['ffst_target_club'] ?? self::target_club_id( $row->club_name ) );
        if ( ! $club_id && ! empty( $row->match_licence_id ) ) {
            global $wpdb;
            $master = $wpdb->prefix . 'ufsc_licences';
            $club_id = absint( $wpdb->get_var( $wpdb->prepare( "SELECT club_id FROM {$master} WHERE id=%d LIMIT 1", absint( $row->match_licence_id ) ) ) );
        }
        echo '<section class="ufsc-ffst-resolve-panel" id="ffst-resolve-panel"><h3>Rapprochement assisté : ' . esc_html( $row->first_name . ' ' . $row->last_name ) . '</h3>';
        if ( 'not_found' === $row->match_status && ! empty( $_GET['ffst_prepare_draft'] ) ) {
            echo '<p class="ufsc-ffst-info">Pour créer une licence, sélectionnez le club UFSC, vérifiez les candidats existants, puis ouvrez le formulaire natif de création en brouillon. Aucune licence n’est créée à cette étape.</p>';
        }
        $service = new UFSC_LC_FFST_Import_Service();
        $next_unresolved = $service->get_next_unresolved_row( $batch->id, $row_id );
        if ( $next_unresolved && absint( $next_unresolved->id ) !== $row_id ) {
            echo '<p><a class="button button-secondary" href="' . esc_url( self::url( $batch->id, array( 'ffst_resolve_row' => absint( $next_unresolved->id ) ) ) . '#ffst-resolve-panel' ) . '">Passer au prochain dossier introuvable ou ambigu</a></p>';
        }
        $error_key = 'ufsc_ffst_match_error_' . get_current_user_id() . '_' . absint( $batch->id ) . '_' . $row_id;
        $error = get_transient( $error_key );
        if ( $error ) {
            echo '<div class="ufsc-ffst-warning" role="alert"><strong>Association non effectuée :</strong> ' . esc_html( $error ) . '</div>';
            delete_transient( $error_key );
        }
        echo '<p>FFST <strong>' . esc_html( $row->ffst_number ) . '</strong> · Naissance ' . esc_html( $row->birthdate ) . ' · Saison ' . esc_html( ( $batch->season_end_year - 1 ) . '–' . $batch->season_end_year ) . '</p>';
        echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( UFSC_LC_FFST_Import_Page::PAGE_SLUG ) . '"><input type="hidden" name="batch_id" value="' . esc_attr( $batch->id ) . '"><input type="hidden" name="ffst_resolve_row" value="' . esc_attr( $row->id ) . '">';
        if ( ! empty( $_GET['ffst_prepare_draft'] ) ) { echo '<input type="hidden" name="ffst_prepare_draft" value="1">'; }
        echo '<div class="ufsc-ffst-club-search"><label for="ffst-manual-club">Rechercher dans le club UFSC</label>';
        echo '<input type="search" class="ufsc-ffst-remote-club-search" aria-label="Rechercher un club pour le rapprochement" placeholder="Rechercher tous les clubs…" autocomplete="off">';
        echo '<span class="ufsc-ffst-club-feedback" role="status" aria-live="polite"></span>';
        echo '<select name="ffst_target_club" id="ffst-manual-club" required><option value="">Sélectionner le club…</option>';
        self::render_club_options( $club_id );
        echo '</select></div> <button type="submit" class="button">Chercher les candidats</button></form>';
        if ( $club_id && self::club_exists( $club_id ) ) {
            // A known UFSC Gestion ID is a safer targeted lookup when the
            // initial automatic search misses a legitimate current licence.
            // This form only reads the candidate. Linking still requires the
            // existing explicit POST confirmation and all server safeguards.
            $direct_id = isset( $_GET['ffst_licence_id'] ) && ! is_array( $_GET['ffst_licence_id'] )
                ? absint( wp_unslash( $_GET['ffst_licence_id'] ) ) : 0;
            echo '<div class="ufsc-ffst-manual-id"><h4>Recherche directe par numéro de licence UFSC Gestion</h4>';
            echo '<p class="description">Saisissez le numéro interne affiché dans UFSC Gestion (exemple : 1433), et non le numéro fédéral FFST. Une saisie ne crée aucune association.</p>';
            echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
            echo '<input type="hidden" name="page" value="' . esc_attr( UFSC_LC_FFST_Import_Page::PAGE_SLUG ) . '">';
            echo '<input type="hidden" name="batch_id" value="' . esc_attr( $batch->id ) . '">';
            echo '<input type="hidden" name="ffst_resolve_row" value="' . esc_attr( $row->id ) . '">';
            echo '<input type="hidden" name="ffst_target_club" value="' . esc_attr( $club_id ) . '">';
            echo '<label for="ffst-direct-ufsc-id">N° licence UFSC Gestion</label> ';
            echo '<input type="number" id="ffst-direct-ufsc-id" name="ffst_licence_id" min="1" step="1" required value="' . esc_attr( $direct_id ?: '' ) . '" style="max-width:190px"> ';
            echo '<button type="submit" class="button button-secondary">Vérifier la licence</button></form>';
            if ( $direct_id ) {
                $direct = $service->get_manual_candidate_by_id( $batch->id, $row->id, $direct_id, $club_id );
                if ( is_wp_error( $direct ) ) {
                    echo '<p class="ufsc-ffst-warning" role="alert">' . esc_html( $direct->get_error_message() ) . '</p>';
                } else {
                    $previous_ffst = trim( (string) ( $direct->numero_licence_ffst ?? '' ) );
                    $incoming_ffst = trim( (string) $row->ffst_number );
                    $number_ok = '' !== $incoming_ffst && ( '' === $previous_ffst || 0 === strcasecmp( $previous_ffst, $incoming_ffst ) );
                    echo '<div class="ufsc-ffst-direct-review"><p><strong>Licence UFSC #' . esc_html( $direct->id ) . '</strong> — ' .
                        esc_html( $direct->first_name . ' ' . $direct->last_name ) . ' — Naissance ' .
                        esc_html( $direct->date_naissance ?? '' ) . '</p>';
                    echo '<p>' . esc_html( $direct->match_explanation ) . '</p>';
                    if ( ! $number_ok ) {
                        echo '<p class="ufsc-ffst-warning" role="alert">Cette licence possède déjà un autre numéro FFST : rapprochement bloqué.</p>';
                    } elseif ( ! empty( $direct->eligible ) ) {
                        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
                        wp_nonce_field( 'ufsc_ffst_match_' . absint( $batch->id ) . '_' . absint( $row->id ) );
                        echo '<input type="hidden" name="action" value="ufsc_lc_ffst_manual_match">';
                        echo '<input type="hidden" name="batch_id" value="' . esc_attr( $batch->id ) . '">';
                        echo '<input type="hidden" name="row_id" value="' . esc_attr( $row->id ) . '">';
                        echo '<input type="hidden" name="licence_id" value="' . esc_attr( $direct->id ) . '">';
                        echo '<input type="hidden" name="club_id" value="' . esc_attr( $club_id ) . '">';
                        echo '<label><input type="checkbox" name="identity_confirmed" value="1" required> Je confirme le contrôle du nom, du prénom, de la date de naissance, du club, de la saison et du numéro FFST ' . esc_html( $incoming_ffst ) . '.</label> ';
                        echo '<button type="submit" class="button button-primary">Préparer le rapprochement avec cette licence</button></form>';
                        echo '<p class="description">La liaison est d’abord enregistrée dans le lot. Le numéro FFST ne sera écrit qu’après validation explicite des lignes rapprochées.</p>';
                    }
                    echo '</div>';
                }
            }
            echo '</div>';
            $candidates = $service->get_manual_candidates( $batch->id, $row->id, $club_id );
            if ( is_wp_error( $candidates ) ) {
                echo '<p class="ufsc-ffst-warning">' . esc_html( $candidates->get_error_message() ) . '</p>';
            } elseif ( ! $candidates ) {
                echo '<p class="ufsc-ffst-warning">Aucune fiche avec cette date de naissance dans ce club pour la saison choisie. Vérifiez le club ou préparez un brouillon.</p>';
            } else {
                $exact_count = count( array_filter( $candidates, static function ( $candidate ) {
                    return ! empty( $candidate->eligible );
                } ) );
                if ( $exact_count > 1 ) {
                    echo '<div class="ufsc-ffst-warning" role="alert"><strong>Doublon d’identité :</strong> plusieurs licences UFSC sont identiques pour ce club et cette saison. Corrigez le doublon avant toute association ; aucun numéro ne sera écrit.</div>';
                } elseif ( 0 === $exact_count ) {
                    echo '<div class="ufsc-ffst-warning">Date de naissance commune, mais aucun nom et prénom exactement concordants. Ne forcez pas une identité différente : vérifiez ou corrigez la fiche UFSC.</div>';
                }
                echo '<div class="ufsc-ffst-candidate-table"><table class="widefat striped"><thead><tr><th>UFSC</th><th>Nom et prénom</th><th>Naissance</th><th>Contrôle</th><th>Action</th></tr></thead><tbody>';
                foreach ( $candidates as $person ) {
                    echo '<tr><td>#' . esc_html( $person->id ) . '</td><td>' . esc_html( $person->first_name . ' ' . $person->last_name ) . '</td><td>' . esc_html( $person->date_naissance ) . '</td><td>' . ( $person->eligible ? 'Identité concordante' : 'Identité différente' ) . '</td><td>';
                    if ( $person->eligible && 1 === $exact_count ) {
                        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
                        wp_nonce_field( 'ufsc_ffst_match_' . absint( $batch->id ) . '_' . absint( $row->id ) );
                        echo '<input type="hidden" name="action" value="ufsc_lc_ffst_manual_match"><input type="hidden" name="batch_id" value="' . esc_attr( $batch->id ) . '"><input type="hidden" name="row_id" value="' . esc_attr( $row->id ) . '"><input type="hidden" name="licence_id" value="' . esc_attr( $person->id ) . '"><input type="hidden" name="club_id" value="' . esc_attr( $club_id ) . '"><label><input type="checkbox" name="identity_confirmed" value="1" required> Identité et club vérifiés</label> <button type="submit" class="button button-primary">Associer</button></form>';
                    } else { echo 'Corriger la fiche UFSC avant association'; }
                    echo '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
            if ( 'not_found' === $row->match_status && class_exists('UFSC_Missing_Licence_Admin') && UFSC_Missing_Licence_Admin::allowed() && !is_wp_error($candidates) && !$direct_id ) {
                $default=ufsc_normalize_club_role((string)$row->role_name);
                if ( !$default ) {
                    global $wpdb;
                    $club_record=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ufsc_clubs WHERE id=%d",$club_id));
                    $roles=array();
                    foreach(array('president','secretaire','tresorier') as $officer){
                        if($club_record && self::key($club_record->{$officer.'_nom'}??'')===self::key($row->last_name) && self::key($club_record->{$officer.'_prenom'}??'')===self::key($row->first_name) && !empty($row->birthdate) && (string)($club_record->{$officer.'_date_naissance'}??'')===(string)$row->birthdate){$roles[]=$officer;}
                    }
                    if(count($roles)===1){$default=$roles[0];}
                }
                echo '<h4>Créer et rattacher une licence absente</h4><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
                wp_nonce_field('ufsc_ffst_create_'.$batch->id.'_'.$row->id.'_'.$club_id);
                echo '<input type="hidden" name="action" value="ufsc_lc_ffst_create_missing"><input type="hidden" name="batch_id" value="'.esc_attr($batch->id).'"><input type="hidden" name="row_id" value="'.esc_attr($row->id).'"><input type="hidden" name="club_id" value="'.esc_attr($club_id).'">';
                echo '<label>Fonction <select name="role" required><option value="">Choisir…</option>';
                foreach(array('adherent'=>'Pratiquant','president'=>'Président','secretaire'=>'Secrétaire','tresorier'=>'Trésorier','entraineur'=>'Entraîneur','dirigeant'=>'Dirigeant','coach'=>'Coach','arbitre'=>'Arbitre','officiel'=>'Officiel') as $key=>$label){echo '<option value="'.esc_attr($key).'"'.selected($default,$key,false).'>'.esc_html($label).'</option>';}
                echo '</select></label> <label><input type="checkbox" name="confirmed" value="1" required> Je confirme l’identité, la naissance, le sexe, la fonction, la saison et le club.</label> <button class="button button-primary" type="submit">Créer et rattacher la licence</button></form>';
                echo '<p class="description">Création en brouillon, numéro FFST conservé, sans paiement ni quota automatique. Le contrôle serveur bloque tout dossier potentiel, y compris en corbeille.</p>';
            }
            $draft_url = add_query_arg( array( 'page' => 'ufsc_lc_licences', 'action' => 'new', 'ffst_draft_batch' => absint( $batch->id ), 'ffst_draft_row' => absint( $row->id ), 'ffst_target_club' => $club_id, 'ffst_draft_nonce' => wp_create_nonce( 'ffst_draft_' . absint( $batch->id ) . '_' . absint( $row->id ) ) ), admin_url( 'admin.php' ) );
            // Fail closed on lookup errors and potential same-season duplicates.
            if ( ! class_exists( 'UFSC_Missing_Licence_Admin' ) && 'not_found' === $row->match_status && ! is_wp_error( $candidates ) && ! $direct_id && self::draft_absence_confirmed( $row, $batch ) ) {
                echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( $draft_url ) . '">Préparer une nouvelle licence brouillon</a></p>';
            } elseif ( ! class_exists( 'UFSC_Missing_Licence_Admin' ) ) {
                echo '<p class="ufsc-ffst-warning">Création non proposée : vérifiez les fiches candidates ou résolvez le conflit avant de créer une licence.</p>';
            }
            if ( ! class_exists( 'UFSC_Missing_Licence_Admin' ) ) { echo '<p class="description">Ouvre le formulaire officiel UFSC Gestion prérempli. Aucune licence n’est créée avant vérification et enregistrement par l’administrateur.</p>'; }
        }
        echo '<p><a href="' . esc_url( self::url( $batch->id ) ) . '">Fermer cette recherche</a></p></section>';
    }
    public static function escape_csv_cell( $value ) {
        $value = (string) $value;
        // Prevent formula injection when CSV is opened with spreadsheet apps.
        return preg_match( '/^[\s]*[=+\-@]/u', $value ) ? "'" . $value : $value;
    }

    public static function export_report() {
        if ( ! self::allowed() ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
        $batch_id = absint( $_GET['batch_id'] ?? 0 );
        check_admin_referer( 'ufsc_ffst_report_' . $batch_id );
        $service = new UFSC_LC_FFST_Import_Service();
        if ( ! $service->get_batch( $batch_id ) ) { wp_die( 'Lot introuvable.', '', array( 'response' => 404 ) ); }
        global $wpdb;
        $table = $wpdb->prefix . 'ufsc_lc_ffst_import_rows';
        $master = $wpdb->prefix . 'ufsc_licences';
        // Write to a temporary stream first: never deliver a silently truncated report.
        $stream = fopen( 'php://temp/maxmemory:2097152', 'w+' );
        if ( ! $stream ) { wp_die( 'Rapport indisponible.', '', array( 'response' => 500 ) ); }
        fputcsv( $stream, array( 'Lot', 'Numero FFST', 'Nom', 'Prenom', 'Naissance', 'Club FFST', 'Licence UFSC candidate', 'Etat du rapprochement', 'Numero UFSC concordant', 'Statut actuel UFSC', 'Controle' ), ';' );
        $cursor = 0;
        $written = 0;
        $expected = $service->get_batch_row_count( $batch_id );
        do {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE batch_id=%d AND id>%d ORDER BY id ASC LIMIT 250", $batch_id, $cursor ) );
            if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) { fclose( $stream ); wp_die( 'Lecture du lot interrompue.', '', array( 'response' => 500 ) ); }
            $ids = array_values( array_unique( array_filter( array_map( static function($row){ return absint($row->match_licence_id); }, $rows ) ) ) );
            $people = array();
            if ( $ids ) {
                $records = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$master} WHERE id IN (" . implode(',',array_fill(0,count($ids),'%d')) . ")", ...$ids ) );
                if ( ! is_array( $records ) || ! empty( $wpdb->last_error ) ) { fclose( $stream ); wp_die( 'Lecture UFSC interrompue.', '', array( 'response' => 500 ) ); }
                foreach ( $records as $person ) { $people[absint($person->id)] = $person; }
            }
            foreach ( $rows as $row ) {
                $cursor = absint( $row->id );
                $person = $people[absint($row->match_licence_id)] ?? null;
                $number_ok = $person && !empty($row->ffst_number) && 0===strcasecmp(trim((string)$row->ffst_number),trim((string)($person->numero_licence_ffst??'')));
                $status = $person && function_exists('ufsc_get_licence_status_from_record') ? ufsc_get_licence_status_from_record($person) : 'indisponible';
                $fields=array($batch_id,$row->ffst_number,$row->last_name,$row->first_name,$row->birthdate,$row->club_name,$row->match_licence_id,$row->match_status,$person?($number_ok?'oui':'non'):'indisponible',$status,$row->match_message);
                if ( false === fputcsv($stream,array_map(array(__CLASS__,'escape_csv_cell'),$fields),';') ) { fclose($stream);wp_die('Ecriture du rapport interrompue.','',array('response'=>500)); }
                $written++;
            }
        } while(count($rows)===250);
        if($written!==$expected || $service->get_batch_row_count($batch_id)!==$expected){fclose($stream);wp_die('Le lot a changé pendant la lecture. Actualisez puis recommencez.','',array('response'=>409));}
        rewind($stream);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="ufsc-ffst-rapport-'.$batch_id.'.csv"');
        fpassthru($stream);fclose($stream);exit;
    }

    public static function export_unmatched() {
        if ( ! self::allowed() ) { wp_die( 'Accès refusé.', '', array( 'response' => 403 ) ); }
        $batch_id = absint( $_GET['batch_id'] ?? 0 );
        check_admin_referer( 'ufsc_ffst_export_' . $batch_id );
        $service = new UFSC_LC_FFST_Import_Service();
        if ( ! $service->get_batch( $batch_id ) ) {
            wp_die( 'Lot introuvable.', '', array( 'response' => 404 ) );
        }
        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="ufsc-ffst-introuvables-' . $batch_id . '.csv"' );
        $stream = fopen( 'php://output', 'w' );
        fputcsv( $stream, array( 'Lot', 'Numero FFST', 'Nom', 'Prenom', 'Naissance', 'Club FFST', 'Etat', 'Controle' ), ';' );
        global $wpdb;
        $table = $wpdb->prefix . 'ufsc_lc_ffst_import_rows';
        $offset = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} WHERE batch_id=%d AND match_status IN (%s,%s,%s) ORDER BY row_index ASC LIMIT 250 OFFSET %d",
                $batch_id, UFSC_LC_FFST_Import_Service::NOT_FOUND,
                UFSC_LC_FFST_Import_Service::AMBIGUOUS,
                UFSC_LC_FFST_Import_Service::CONFLICT, $offset
            ) );
            foreach ( $rows as $row ) {
                $fields = array( $batch_id, $row->ffst_number, $row->last_name, $row->first_name, $row->birthdate, $row->club_name, $row->match_status, $row->match_message );
                fputcsv( $stream, array_map( array( __CLASS__, 'escape_csv_cell' ), $fields ), ';' );
            }
            $offset += count( $rows );
        } while ( count( $rows ) === 250 && $offset < 20000 );
        fclose( $stream );
        exit;
    }

    /**
     * Pre-fill existing UFSC Gestion native "new licence" screen. A separate
     * user confirmation and its own validation are still required to create.
     */
    private static function draft_absence_confirmed( $row, $batch ) {
        global $wpdb;
        if ( ! $row || ! $batch || 'not_found' !== $row->match_status || empty( $row->birthdate ) || empty( $row->last_name ) || empty( $row->first_name ) || empty( $row->ffst_number ) ) { return false; }
        $table = $wpdb->prefix . 'ufsc_licences';
        // Check the federal number across all seasons and compare identities
        // across all clubs. A shared birth date alone is not a duplicate.
        $matches = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE date_naissance=%s OR UPPER(numero_licence_ffst)=%s LIMIT 501",
            $row->birthdate, strtoupper( trim( $row->ffst_number ) )
        ) );
        if ( ! is_array( $matches ) || ! empty( $wpdb->last_error ) || count( $matches ) > 500 ) { return false; }
        $normal = static function ( $value ) {
            return strtoupper( trim( preg_replace( '/[^\\p{L}\\p{N}]+/u', ' ', remove_accents( (string) $value ) ) ) );
        };
        $last = $normal( $row->last_name );
        $first = $normal( $row->first_name );
        if ( '' === $last || '' === $first ) { return false; }
        foreach ( $matches as $person ) {
            if ( 0 === strcasecmp( trim( (string) ( $person->numero_licence_ffst ?? '' ) ), trim( (string) $row->ffst_number ) ) ) { return false; }
            $person_last = $normal( $person->nom ?? $person->nom_licence ?? '' );
            $person_first = $normal( $person->prenom ?? '' );
            if ( '' === $person_last || '' === $person_first ) { return false; }
            // Potential compound surname or swapped name: retain manual review.
            $same_last = $last === $person_last || strpos( $last, $person_last . ' ' ) === 0 || strpos( $person_last, $last . ' ' ) === 0;
            if ( ( $same_last && $first === $person_first ) || ( $last === $person_first && $first === $person_last ) ) { return false; }
        }
        return true;
    }

    public static function created_draft_notice() {
        if ( ! self::allowed() ) { return; }
        $key = 'ufsc_ffst_created_notice_' . get_current_user_id();
        $notice = get_transient( $key );
        if ( ! is_array( $notice ) ) { return; }
        delete_transient( $key );
        echo '<div class="notice notice-success"><p>Licence UFSC #' . esc_html( $notice['licence'] ) . ' créée et rapprochement préparé. <a href="' . esc_url( self::url( $notice['batch'] ) ) . '">Retourner au lot FFST pour appliquer le numéro</a>.</p></div>';
    }

    public static function attach_created_draft( $licence_id, $club_id ) {
        if ( ! self::allowed() || ! is_admin() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { return; }
        $token = isset( $_POST['ufsc_ffst_creation_token'] ) && is_string( $_POST['ufsc_ffst_creation_token'] ) ? sanitize_text_field( wp_unslash( $_POST['ufsc_ffst_creation_token'] ) ) : '';
        if ( ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) { return; }
        $key = 'ufsc_ffst_draft_' . get_current_user_id() . '_' . $token;
        $context = get_transient( $key );
        if ( ! is_array( $context ) || absint( $context['club'] ?? 0 ) !== absint( $club_id ) ) { return; }
        $batch_id = absint( $context['batch'] );
        $row_id = absint( $context['row'] );
        $service = new UFSC_LC_FFST_Import_Service();
        $row = self::row( $batch_id, $row_id );
        if ( ! $row || 'not_found' !== $row->match_status ) { return; }
        $candidate = $service->get_manual_candidate_by_id( $batch_id, $row_id, $licence_id, $club_id );
        if ( is_wp_error( $candidate ) || empty( $candidate->eligible ) ) { return; }
        // Native creation has already succeeded. Only prepare the staging
        // association; the independent Apply step still verifies live data.
        $result = $service->manual_stage_match( $batch_id, $row_id, $licence_id, $club_id );
        if ( ! is_wp_error( $result ) ) {
            delete_transient( $key );
            set_transient( 'ufsc_ffst_created_notice_' . get_current_user_id(), array( 'batch' => $batch_id, 'licence' => absint( $licence_id ) ), 300 );
        }
    }

    public static function draft_prefill() {
        if ( ! self::allowed() ) { return; }
        $page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
        $action = sanitize_key( wp_unslash( $_GET['action'] ?? '' ) );
        if ( 'ufsc_lc_licences' !== $page || 'new' !== $action ) { return; }
        $batch_id = absint( $_GET['ffst_draft_batch'] ?? 0 );
        $row_id = absint( $_GET['ffst_draft_row'] ?? 0 );
        $club_id = absint( $_GET['ffst_target_club'] ?? 0 );
        $nonce = sanitize_text_field( wp_unslash( $_GET['ffst_draft_nonce'] ?? '' ) );
        if ( ! $batch_id || ! $row_id || ! self::club_exists( $club_id )
            || ! wp_verify_nonce( $nonce, 'ffst_draft_' . $batch_id . '_' . $row_id ) ) { return; }
        $service = new UFSC_LC_FFST_Import_Service();
        $batch = $service->get_batch( $batch_id );
        $row = $batch ? self::row( $batch_id, $row_id ) : null;
        if ( ! self::draft_absence_confirmed( $row, $batch ) ) {
            echo '<div class="notice notice-error"><p>Création FFST non préremplie : une fiche potentielle existe ou le contrôle global est indisponible. Retournez au lot pour vérifier avant toute création.</p></div>';
            return;
        }
        $token = str_replace( '-', '', wp_generate_uuid4() );
        set_transient( 'ufsc_ffst_draft_' . get_current_user_id() . '_' . $token, array( 'batch' => $batch_id, 'row' => $row_id, 'club' => $club_id ), 1800 );
        $data = array(
            'club_id' => $club_id,
            'nom' => (string) $row->last_name,
            'prenom' => (string) $row->first_name,
            'date_naissance' => (string) $row->birthdate,
            'statut' => 'brouillon',
        );
        echo '<script>(function(){var fields=' . wp_json_encode( $data ) . ';';
        echo 'Object.keys(fields).forEach(function(k){var el=document.querySelector("[name="+JSON.stringify(k)+"]");';
        echo 'if(!el)return;if(el.value && k!=="club_id" && k!=="statut")return;';
        echo 'el.value=fields[k];el.dispatchEvent(new Event("change",{bubbles:true}));});';
        echo 'var nameField=document.querySelector("[name=nom]");var form=nameField&&nameField.closest("form");if(form){var hidden=document.createElement("input");hidden.type="hidden";hidden.name="ufsc_ffst_creation_token";hidden.value=' . wp_json_encode( $token ) . ';form.appendChild(hidden);}';
        echo 'var root=document.querySelector(".wrap");if(root){var note=document.createElement("div");note.className="notice notice-warning";';
        echo 'note.textContent="Proposition basée sur le fichier FFST : vérifiez soigneusement la fiche avant toute création en brouillon. Après enregistrement, revenez au lot et relancez le rapprochement. Aucun paiement ni contrôle réglementaire n’a été validé automatiquement.";root.insertBefore(note,root.firstChild);}})();</script>';
    }

}
