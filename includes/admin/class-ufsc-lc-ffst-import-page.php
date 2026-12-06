<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

class UFSC_LC_FFST_Import_Page {
	const PAGE_SLUG='ufsc-lc-import-ffst';

	public function register(){
		add_action('admin_menu',array($this,'register_menu'),35);
		add_action('admin_post_ufsc_lc_ffst_stage',array($this,'handle_stage'));
		add_action('admin_post_ufsc_lc_ffst_apply',array($this,'handle_apply'));
		add_action('admin_post_ufsc_lc_ffst_reanalyse',array($this,'handle_reanalyse'));
	}

	public function register_menu(){
		$hook=add_submenu_page(
			UFSC_LC_Plugin::PARENT_SLUG,
			__('Import FFST','ufsc-licence-competition'),
			__('Import FFST','ufsc-licence-competition'),
			UFSC_LC_Capabilities::get_import_capability(),
			self::PAGE_SLUG,
			array($this,'render')
		);
		if($hook) UFSC_LC_Admin_Assets::register_page($hook);
	}

	public function handle_stage(){
		if(!UFSC_LC_Capabilities::user_can_import()) wp_die(esc_html__('Accès refusé.','ufsc-licence-competition'),'',array('response'=>403));
		check_admin_referer('ufsc_lc_ffst_stage','ufsc_lc_ffst_nonce');
		$file=isset($_FILES['ffst_file'])?$_FILES['ffst_file']:array();
		$season=isset($_POST['season_end_year'])?absint($_POST['season_end_year']):$this->active_season_end_year();
		$service=new UFSC_LC_FFST_Import_Service();
		$result=$service->stage_upload($file,$season);
		if(is_wp_error($result)) $this->redirect_notice('error',$result->get_error_message());
		wp_safe_redirect(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>absint($result),'ufsc_lc_notice'=>'preview'),admin_url('admin.php')));
		exit;
	}

	/**
	 * Existing batches can be reassessed without reuploading the PDF.
	 * This endpoint only changes staging match status, never master licences.
	 */
	public function handle_reanalyse(){
		if(!UFSC_LC_Capabilities::user_can_import())wp_die(esc_html__('Accès refusé.','ufsc-licence-competition'),'',array('response'=>403));
		$batch_id=isset($_POST['batch_id'])?absint($_POST['batch_id']):0;
		check_admin_referer('ufsc_lc_ffst_reanalyse_'.$batch_id,'ufsc_lc_ffst_reanalyse_nonce');
		$service=new UFSC_LC_FFST_Import_Service();
        $cursor=isset($_POST['after_id'])?absint($_POST['after_id']):0;
        $previous_total=isset($_POST['matched_total'])?min(1000000,absint($_POST['matched_total'])):0;
        $result=$service->reanalyse_not_found_chunk($batch_id,$cursor,true);
        if(is_wp_error($result))$this->redirect_notice('error',$result->get_error_message(),$batch_id);
        if (isset($_POST['ffst_json']) && '1' === $_POST['ffst_json']) {
            wp_send_json_success(array('matched'=>absint($result['matched']),'processed'=>absint($result['processed']),'cursor'=>absint($result['next_cursor']),'done'=>empty($result['has_more'])));
        }
        $args=array(
            'page'=>self::PAGE_SLUG,'batch_id'=>$batch_id,
            'ffst_reanalyse_matched'=>min(1000000,$previous_total+absint($result['matched'])),
            'ffst_reanalyse_processed'=>absint($result['processed']),
            'ffst_reanalyse_more'=>!empty($result['has_more'])?1:0,
            'ffst_reanalyse_cursor'=>absint($result['next_cursor']),
        );
        wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));
        exit;
	}

	public function handle_apply(){
		if(!UFSC_LC_Capabilities::user_can_import()) wp_die(esc_html__('Accès refusé.','ufsc-licence-competition'),'',array('response'=>403));
		$batch_id=isset($_POST['batch_id'])?absint($_POST['batch_id']):0;
		check_admin_referer('ufsc_lc_ffst_apply_'.$batch_id,'ufsc_lc_ffst_apply_nonce');
		$service=new UFSC_LC_FFST_Import_Service();
        // Explicit scope: checked rows on this page OR all verified matches
        // across every page of this batch, within the existing 500-row cap.
        // Never trust a client-provided global ID list or filter.
        $selection_scope=isset($_POST['ffst_selection_scope'])?sanitize_key(wp_unslash($_POST['ffst_selection_scope'])):'page';
        if(!in_array($selection_scope,array('page','all_filtered','next_chunk'),true)){
            $this->redirect_notice('error','Mode de sélection FFST invalide : aucune modification.',$batch_id);
        }
        $ids=isset($_POST['selected_row_ids'])?(array)wp_unslash($_POST['selected_row_ids']):array();
        if(in_array($selection_scope,array('all_filtered','next_chunk'),true)){
            $batch=$service->get_batch($batch_id);
            $source_total=$service->get_batch_row_count($batch_id);
            if(!$batch || (int)$batch->total_rows!==$source_total){
                $this->redirect_notice('error','Intégrité du lot FFST incohérente : aucune modification.',$batch_id);
            }
            $search=isset($_POST['ffst_search'])&&is_string($_POST['ffst_search'])
                ?sanitize_text_field(wp_unslash($_POST['ffst_search'])):'';
            $search=function_exists('mb_substr')?mb_substr(trim($search),0,100):substr(trim($search),0,100);
            $club=isset($_POST['ffst_club'])&&is_string($_POST['ffst_club'])
                ?sanitize_text_field(wp_unslash($_POST['ffst_club'])):'';
            if(''!==$club && !$service->batch_club_in_summary($service->get_batch_club_summary($batch_id,250),$club)){
                $this->redirect_notice('error','Filtre club FFST non reconnu : aucune modification.',$batch_id);
            }
            $review_filter=isset($_POST['ffst_review'])?sanitize_key(wp_unslash($_POST['ffst_review'])):'';
            $source_filter=isset($_POST['ffst_source'])?sanitize_key(wp_unslash($_POST['ffst_source'])):'';
            $review_ids=null;
            if(''!==$review_filter || ''!==$source_filter){
                $live=$service->get_batch_live_review($batch_id);
                if(empty($live['available']) || array_sum($live['counts'])!==$source_total){
                    $this->redirect_notice('error','État administratif indisponible : aucune modification.',$batch_id);
                }
                $review_ids=$service->live_review_ids($live,$review_filter,$source_filter);
            }
            $count=$service->count_batch_rows_filtered($batch_id,UFSC_LC_FFST_Import_Service::MATCHED,$search,$club,$review_ids);
            // A large lot is intentionally split into bounded, explicitly
            // confirmed requests. Successful rows become "applied" and cannot
            // be selected on the next request. No silent background writes.
            $chunk_size='next_chunk'===$selection_scope?100:500;
            if (0 === $count && 'next_chunk' === $selection_scope && isset($_POST['ffst_json']) && '1' === $_POST['ffst_json']) {
                wp_send_json_success(array('applied'=>0,'remaining'=>0,'done'=>true));
            }
            if($count<1 || ('all_filtered'===$selection_scope && $count>500)){
                $this->redirect_notice('error','Sélection invalide : choisissez un lot de 100 ou réduisez les filtres à 500 correspondances maximum.',$batch_id);
            }
            $expected_rows=min($count,$chunk_size);
            $all_rows=$service->get_batch_rows_filtered($batch_id,UFSC_LC_FFST_Import_Service::MATCHED,$search,$chunk_size,0,$club,$review_ids);
            if(count($all_rows)!==$expected_rows){
                $this->redirect_notice('error','La sélection du lot a changé : aucune modification. Actualisez la page.',$batch_id);
            }
            $ids=array_map(static function($row){return absint($row->id);},$all_rows);
        }
        try{
            $result=$service->apply_batch($batch_id,$ids);
        }catch(Throwable $error){
            // The exception can occur after some writes: NEVER retry silently.
            // Do not log sensitive person details or source file contents.
            error_log('UFSC FFST apply exception '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());
            $this->redirect_notice('error','Erreur technique pendant le rapprochement. Vérifiez les résultats déjà enregistrés avant toute nouvelle tentative et consultez le journal PHP.',$batch_id);
        }
		if(is_wp_error($result)) $this->redirect_notice('error',$result->get_error_message(),$batch_id);
        if ('next_chunk' === $selection_scope && isset($_POST['ffst_json']) && '1' === $_POST['ffst_json']) {
            $remaining=$service->count_batch_rows_filtered($batch_id,UFSC_LC_FFST_Import_Service::MATCHED,$search,$club,$review_ids);
            wp_send_json_success(array('applied'=>(int)$result,'remaining'=>(int)$remaining,'done'=>0===(int)$remaining));
        }
        // Rapprochement FFST = numéro inscrit, PAS encore statut UFSC validé.
        // Passage immédiat à l'écran de confirmation pour les administrateurs.
        if ( (int) $result > 0 && 0 === $service->get_batch_status_count($batch_id,UFSC_LC_FFST_Import_Service::MATCHED) && class_exists( 'UFSC_FFST_Batch_Validation', false ) && current_user_can( 'manage_options' ) ) {
            wp_safe_redirect( add_query_arg( array(
                'page' => 'ufsc-ffst-validation',
                'batch_id' => $batch_id,
                'ufsc_ffst_synced' => (int) $result,
            ), admin_url( 'admin.php' ) ) );
            exit;
        }
		$this->redirect_notice('success',sprintf(_n('%d licence FFST synchronisée.','%d licences FFST synchronisées.',(int)$result,'ufsc-licence-competition'),(int)$result),$batch_id);
	}

	public function render(){
		if(!UFSC_LC_Capabilities::user_can_import()) wp_die(esc_html__('Accès refusé.','ufsc-licence-competition'));
		$service=new UFSC_LC_FFST_Import_Service();
		$service->create_tables();
		$batch_id=isset($_GET['batch_id'])?absint($_GET['batch_id']):0;
		$batch=$batch_id?$service->get_batch($batch_id):null;
		$per_page=100;
		$current_page=isset($_GET['ffst_page'])?max(1,absint($_GET['ffst_page'])):1;
		$offset=($current_page-1)*$per_page;
		$allowed_filters = array('matched','applied','not_found','ambiguous','conflict');
        $status_filter = isset($_GET['ffst_status']) ? sanitize_key(wp_unslash($_GET['ffst_status'])) : '';
        if(!in_array($status_filter,$allowed_filters,true))$status_filter='';
        $lot_search = isset($_GET['ffst_search']) ? sanitize_text_field(wp_unslash($_GET['ffst_search'])) : '';
        $lot_search = function_exists('mb_substr') ? mb_substr(trim($lot_search),0,100) : substr(trim($lot_search),0,100);
        $club_summary=$batch?$service->get_batch_club_summary($batch_id,250):array();
        $club_filter=isset($_GET['ffst_club'])?sanitize_text_field(wp_unslash($_GET['ffst_club'])):'';
        // The club must exist in this exact import batch; never trust a
        // forged query parameter or a club name from a different batch.
        if(''!==$club_filter && !$service->batch_club_in_summary($club_summary,$club_filter))$club_filter='';
        $actual_rows=$batch?$service->get_batch_row_count($batch_id):0;
        $display_rows=$batch?$service->count_batch_rows_filtered($batch_id,$status_filter,$lot_search,$club_filter):0;
        $pages=$display_rows?max(1,(int)ceil($display_rows/$per_page)):1;
        if($current_page>$pages)$current_page=$pages;
        $offset=($current_page-1)*$per_page;
        $rows=$batch?$service->get_batch_rows_filtered($batch_id,$status_filter,$lot_search,$per_page,$offset,$club_filter):array();
		$counts_consistent=$batch?((int)$batch->total_rows===(int)$actual_rows):true;
        $matched_count=0;$unknown_count=0;$applied_count=0;
        $master_summary=array('available'=>false);
        $live_review=array('available'=>false,'rows'=>array(),'counts'=>array());
        $review_filter=isset($_GET['ffst_review'])?sanitize_key(wp_unslash($_GET['ffst_review'])):'';
        $source_filter=isset($_GET['ffst_source'])?sanitize_key(wp_unslash($_GET['ffst_source'])):'';
        $review_labels=array('validated_same'=>'Validée — numéro identique','validated_missing'=>'Validée — numéro manquant','pending_same'=>'À valider — numéro identique','pending_missing'=>'À rapprocher puis valider','review'=>'Contrôle manuel nécessaire','unmatched'=>'Correspondance non confirmée');
        if($batch){
            $matched_count=$service->get_batch_status_count($batch_id,UFSC_LC_FFST_Import_Service::MATCHED);
            $applied_count=$service->get_batch_status_count($batch_id,UFSC_LC_FFST_Import_Service::APPLIED);
            $unknown_count=$service->get_batch_unknown_status_count($batch_id);
            $master_summary=$service->get_batch_master_status_summary($batch_id);
            $live_review=$service->get_batch_live_review($batch_id);
        }
        $source_labels=array('active'=>'Active / validée dans le fichier','review'=>'Autre statut FFST — à contrôler','unknown'=>'Statut FFST non renseigné');
        if(!isset($review_labels[$review_filter]))$review_filter='';
        if(!isset($source_labels[$source_filter]))$source_filter='';
        $review_ids=null;
        if($batch && (''!==$review_filter || ''!==$source_filter)){
            $review_ids=$service->live_review_ids($live_review,$review_filter,$source_filter);
            $display_rows=$service->count_batch_rows_filtered($batch_id,$status_filter,$lot_search,$club_filter,$review_ids);
            $pages=max(1,(int)ceil($display_rows/$per_page));
            $current_page=min($current_page,$pages);
            $rows=$service->get_batch_rows_filtered($batch_id,$status_filter,$lot_search,$per_page,($current_page-1)*$per_page,$club_filter,$review_ids);
        }
		$season=$this->active_season_end_year();
		?>
		<div class="wrap ufsc-lc-admin">
			<h1><?php esc_html_e('Import FFST — prévisualisation sécurisée','ufsc-licence-competition'); ?></h1>
			<?php ufsc_lc_render_scope_badge(); ?>
			<?php $this->render_notice(); ?>
			<div class="notice notice-info inline"><p><strong><?php esc_html_e('Flux sécurisé :','ufsc-licence-competition'); ?></strong>
			<?php esc_html_e('fichier → analyse → rapprochement avec UFSC Gestion → contrôle → validation. Aucune licence UFSC n’est créée automatiquement et aucun N° FFST existant différent n’est écrasé.','ufsc-licence-competition'); ?></p></div>
            <?php if ( class_exists( 'UFSC_FFST_Batch_Validation', false ) && current_user_can( 'manage_options' ) ) : ?>
                <p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=ufsc-ffst-validation' ) ); ?>"><?php esc_html_e( 'Voir les lots prêts à valider dans UFSC Gestion', 'ufsc-licence-competition' ); ?></a></p>
            <?php endif; ?>
            <?php if ( $batch && (int) $applied_count !== (int) $batch->applied_rows ) : ?>
                <div class="notice notice-warning inline"><p>Compteurs d'import désynchronisés suite à une interruption : le tableau affiche les lignes réellement enregistrées. Vérifiez chaque licence avant de reprendre le lot.</p></div>
            <?php endif; ?>
            <?php if ( $batch && (int) $applied_count > 0 ) : ?>
                <div class="notice notice-<?php echo class_exists( 'UFSC_FFST_Batch_Validation', false ) && current_user_can( 'manage_options' ) ? 'success' : 'warning'; ?> inline" style="padding:12px 16px">
                    <p><strong><?php echo esc_html( sprintf( _n( '%d numéro FFST rapproché.', '%d numéros FFST rapprochés.', (int) $applied_count, 'ufsc-licence-competition' ), (int) $applied_count ) ); ?></strong>
                    <?php esc_html_e( 'Le statut des licences UFSC reste inchangé tant que la validation groupée n’est pas confirmée.', 'ufsc-licence-competition' ); ?></p>
                    <?php if ( class_exists( 'UFSC_FFST_Batch_Validation', false ) && current_user_can( 'manage_options' ) ) : ?>
                        <p><a class="button button-primary button-hero" href="<?php echo esc_url( add_query_arg( array( 'page' => 'ufsc-ffst-validation', 'batch_id' => absint( $batch->id ) ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Étape suivante : passer les statuts UFSC à « Validée »', 'ufsc-licence-competition' ); ?></a></p>
                    <?php elseif ( ! class_exists( 'UFSC_FFST_Batch_Validation', false ) ) : ?>
                        <p><?php esc_html_e( 'Le centre de validation UFSC Gestion n’est pas chargé sur ce site. Vérifiez la version installée et l’activation du plugin UFSC Gestion.', 'ufsc-licence-competition' ); ?></p>
                    <?php else : ?>
                        <p><?php esc_html_e( 'Seul un administrateur WordPress peut confirmer le passage du statut UFSC à « Validée ». Contactez votre administrateur.', 'ufsc-licence-competition' ); ?></p>
                    <?php endif; ?>
                </div>
            <?php elseif ( $batch && (int) $matched_count > 0 ) : ?>
                <div class="notice notice-info inline"><p><?php esc_html_e( 'Prochaine étape : sélectionnez les licences trouvées, puis cliquez sur « Rapprocher les lignes sélectionnées ». Vous pourrez ensuite valider leur statut UFSC.', 'ufsc-licence-competition' ); ?></p></div>
            <?php endif; ?>

			<div class="card" style="max-width:1100px;padding:20px;margin-top:18px">
				<h2><?php esc_html_e('1. Charger le fichier fourni par la FFST','ufsc-licence-competition'); ?></h2>
				<p><?php esc_html_e('Formats acceptés : CSV, XLSX ou PDF texte. Pour un PDF scanné/non structuré, utilisez de préférence le tableur FFST.','ufsc-licence-competition'); ?></p>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<input type="hidden" name="action" value="ufsc_lc_ffst_stage">
					<?php wp_nonce_field('ufsc_lc_ffst_stage','ufsc_lc_ffst_nonce'); ?>
					<table class="form-table"><tbody>
						<tr><th><label for="ffst_file"><?php esc_html_e('Fichier FFST','ufsc-licence-competition'); ?></label></th>
						<td><input type="file" id="ffst_file" name="ffst_file" accept=".csv,.xlsx,.pdf" required></td></tr>
						<tr><th><label for="season_end_year"><?php esc_html_e('Saison','ufsc-licence-competition'); ?></label></th>
						<td><input type="number" id="season_end_year" name="season_end_year" min="2020" max="2100" value="<?php echo esc_attr($season); ?>">
						<p class="description"><?php echo esc_html(sprintf(__('Saison active : %d–%d (01/08 → 31/07).','ufsc-licence-competition'),$season-1,$season)); ?></p></td></tr>
					</tbody></table>
					<?php submit_button(__('Analyser sans modifier les licences','ufsc-licence-competition'),'primary','submit',false); ?>
				</form>
			</div>

			<?php if($batch): ?>
				<div class="card" style="max-width:1400px;padding:20px;margin-top:18px">
					<h2><?php echo esc_html(sprintf(__('2. Contrôle du lot #%d — %s','ufsc-licence-competition'),$batch->id,$batch->file_name)); ?></h2>
                    <p class="ufsc-ffst-step-description">Vérifiez les correspondances, résolvez les introuvables, puis rapprochez les licences et validez-les dans UFSC Gestion.</p>
                    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="ufsc-ffst-global-search" role="search">
                        <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>">
                        <input type="hidden" name="batch_id" value="<?php echo esc_attr($batch_id); ?>">
                        <input type="hidden" name="ffst_status" value="<?php echo esc_attr($status_filter); ?>">
                        <label for="ffst-review"><strong>Action administrative</strong></label>
                        <select name="ffst_review" id="ffst-review"><option value="">Toutes les actions</option><?php foreach($review_labels as $key=>$label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($review_filter,$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                        <label for="ffst-source"><strong>Statut dans le fichier FFST</strong></label>
                        <select name="ffst_source" id="ffst-source"><option value="">Tous les statuts FFST</option><?php foreach($source_labels as $key=>$label): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($source_filter,$key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                        <label for="ffst-source-club"><strong>Club FFST du lot</strong></label>
                        <select name="ffst_club" id="ffst-source-club">
                            <option value="">Tous les clubs du lot</option>
                            <?php foreach($club_summary as $club): ?>
                                <option value="<?php echo esc_attr($club->club_name); ?>" <?php selected($club_filter,(string)$club->club_name); ?>><?php echo esc_html($club->club_name); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label for="ffst-global-search"><strong>Rechercher dans tout le lot</strong></label>
                        <input id="ffst-global-search" type="search" name="ffst_search" value="<?php echo esc_attr($lot_search); ?>" maxlength="100" placeholder="Nom, prénom, N° FFST, club, naissance…" aria-describedby="ffst-global-search-help">
                        <button type="submit" class="button button-primary">Rechercher</button>
                        <?php if(''!==$lot_search || ''!==$club_filter || ''!==$review_filter || ''!==$source_filter): ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$batch_id,'ffst_status'=>$status_filter,'ffst_page'=>1),admin_url('admin.php'))); ?>">Effacer les filtres</a>
                        <?php endif; ?>
                        <span id="ffst-global-search-help" class="description">Recherche sur toutes les pages, avec le filtre d’état sélectionné.</span>
                    </form>
                    <?php if(''!==$lot_search || ''!==$club_filter || ''!==$review_filter || ''!==$source_filter): ?>
                        <div class="ufsc-ffst-search-summary" role="status">
                            <?php echo esc_html(sprintf('%d ligne(s) trouvée(s) dans ce lot.',$display_rows)); ?>
                            <?php if(''!==$club_filter): ?>Club FFST : <strong><?php echo esc_html($club_filter); ?></strong>.<?php endif; ?>
                            <?php if(''!==$lot_search): ?>Recherche : <strong><?php echo esc_html($lot_search); ?></strong>.<?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <section class="ufsc-ffst-live-review" style="border:1px solid #dcdcde;border-radius:10px;padding:16px;margin:16px 0;background:#fff">
                    <h3>Priorités de mise à jour UFSC — avant rapprochement</h3>
                    <p>État actuel des licences associées dans UFSC Gestion, sur l’ensemble du lot. Ces indications sont en lecture seule : les correspondances doivent encore être revérifiées avant toute écriture.</p>
                    <?php if(!empty($live_review['available']) && array_sum($live_review['counts'])===$actual_rows): ?>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px">
                    <?php foreach($review_labels as $key=>$label): ?><a style="display:block;padding:12px;border:1px solid #dce6f1;border-radius:8px" href="<?php echo esc_url(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$batch_id,'ffst_review'=>$key,'ffst_page'=>1),admin_url('admin.php'))); ?>" <?php echo $review_filter===$key?'aria-current="true"':''; ?>><strong style="display:block;font-size:24px"><?php echo esc_html($live_review['counts'][$key]); ?></strong><?php echo esc_html($label); ?></a><?php endforeach; ?>
                    </div>
                    <p>Une licence déjà validée avec le même numéro ne nécessite normalement aucune modification de sa fiche. Les brouillons et attentes doivent suivre le parcours de validation UFSC Gestion. Les conflits, licences désactivées et correspondances incertaines restent à contrôler.</p>
                    <?php else: ?><p role="status">Lecture des statuts réels indisponible ou lot incohérent. Aucun résultat estimé.</p><?php endif; ?>
                    </section>
                    <section class="ufsc-ffst-master-summary" aria-label="État réel des licences UFSC" style="border:1px solid #dcdcde;border-radius:10px;padding:16px;margin:16px 0;background:#fff">
                        <h3 style="margin-top:0">Centre de synchronisation — état réel du lot</h3>
                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:12px">
                        <?php foreach(array('Lignes importées'=>$actual_rows,'Numéros rapprochés'=>$applied_count,'À rapprocher'=>$matched_count) as $label=>$value): ?>
                            <div style="padding:12px;border:1px solid #e2e8f0;border-radius:8px"><strong style="font-size:24px;display:block"><?php echo esc_html($value); ?></strong><?php echo esc_html($label); ?></div>
                        <?php endforeach; ?>
                        <?php if(!empty($master_summary['available'])): ?>
                            <?php foreach(array('Rapprochées et validées UFSC'=>'validated','Rapprochées en attente ou brouillon'=>'pending','Rapprochées à contrôler'=>'review') as $label=>$key): ?>
                            <div style="padding:12px;border:1px solid #e2e8f0;border-radius:8px"><strong style="font-size:24px;display:block"><?php echo esc_html($master_summary[$key]); ?></strong><?php echo esc_html($label); ?></div>
                            <?php endforeach; ?>
                        <?php else: ?><p>Statuts UFSC Gestion indisponibles : aucun chiffre de validation estimé.</p><?php endif; ?>
                        </div>
                        <p class="description">Compteurs du lot entier, indépendants des filtres. Un numéro rapproché ne vaut pas validation administrative.</p>
                        <?php if(class_exists('UFSC_LC_FFST_Resolution_Admin',false) && UFSC_LC_FFST_Resolution_Admin::allowed()): ?>
                            <p><a class="button button-secondary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=ufsc_lc_ffst_export_report&batch_id='.absint($batch_id)),'ufsc_ffst_report_'.absint($batch_id))); ?>">Exporter le rapport complet de synchronisation (CSV)</a></p>
                        <?php endif; ?>
                    </section>
                    <nav class="ufsc-ffst-metrics" aria-label="Filtrer les lignes du lot">
                        <?php
                        $metric_items = array(
                            '' => array( 'Toutes', (int) $batch->total_rows ),
                            'matched' => array( 'Trouvées', (int) $matched_count ),
                            'not_found' => array( 'Introuvables', (int) $batch->not_found_rows ),
                            'ambiguous' => array( 'Ambiguës', (int) $batch->ambiguous_rows ),
                            'conflict' => array( 'Conflits', (int) $batch->conflict_rows ),
                            'applied' => array( 'Appliquées', (int) $applied_count ),
                        );
                        foreach( $metric_items as $key => $metric ) :
                            $url = add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$batch->id,'ffst_status'=>$key,'ffst_search'=>$lot_search,'ffst_club'=>$club_filter,'ffst_page'=>1),admin_url('admin.php'));
                        ?>
                            <a class="ufsc-ffst-metric <?php echo $status_filter===$key?'is-active':''; ?>" href="<?php echo esc_url($url); ?>" <?php echo $status_filter===$key?'aria-current="true"':''; ?>>
                                <strong><?php echo esc_html($metric[1]); ?></strong>
                                <span><?php echo esc_html($metric[0]); ?></span>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <?php if($club_summary): ?>
                        <details class="ufsc-ffst-club-workqueue">
                            <summary><strong>Voir les clubs du lot et leurs dossiers à traiter</strong> <span class="description">(<?php echo esc_html(count($club_summary)); ?> club(s) affiché(s))</span></summary>
                            <div class="ufsc-ffst-workqueue-scroll"><table class="widefat striped">
                                <thead><tr><th>Club FFST</th><th>Total</th><th>Introuvables</th><th>Ambiguës</th><th>Conflits</th><th>À rapprocher</th><th>Appliquées</th><th>Action</th></tr></thead>
                                <tbody>
                                <?php foreach($club_summary as $club): ?>
                                    <?php $pending=(int)$club->not_found_rows+(int)$club->ambiguous_rows+(int)$club->conflict_rows; ?>
                                    <tr>
                                        <td><strong><?php echo esc_html($club->club_name); ?></strong></td>
                                        <td><?php echo esc_html((int)$club->total_rows); ?></td>
                                        <td><?php echo esc_html((int)$club->not_found_rows); ?></td>
                                        <td><?php echo esc_html((int)$club->ambiguous_rows); ?></td>
                                        <td><?php echo esc_html((int)$club->conflict_rows); ?></td>
                                        <td><?php echo esc_html((int)$club->matched_rows); ?></td>
                                        <td><?php echo esc_html((int)$club->applied_rows); ?></td>
                                        <td><a class="button button-small" href="<?php echo esc_url(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$batch_id,'ffst_club'=>(string)$club->club_name,'ffst_status'=>'','ffst_page'=>1),admin_url('admin.php'))); ?>">Ouvrir ce club</a></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table></div>
                            <p class="description">Les compteurs sont en lecture seule. Aucun rapprochement ni changement de statut n’est effectué par ce tableau. Maximum 250 clubs affichés par lot.</p>
                        </details>
                    <?php endif; ?>
                    <?php if(class_exists('UFSC_LC_FFST_Resolution_Admin',false)): ?>
                        <?php UFSC_LC_FFST_Resolution_Admin::render_tools($batch,$rows); ?>
                    <?php endif; ?>
                    <?php if(isset($_GET['ffst_reanalyse_processed'])): ?>
                        <div class="notice notice-info inline" role="status">
                            <p><strong><?php echo esc_html(absint($_GET['ffst_reanalyse_matched']??0)); ?> correspondance(s) retrouvée(s) depuis le début de cette réanalyse.</strong>
                            <?php echo esc_html(absint($_GET['ffst_reanalyse_processed'])); ?> ligne(s) examinée(s) dans la dernière étape.
                            <?php if(!empty($_GET['ffst_reanalyse_more'])): ?>
                                Il reste des lignes à parcourir. Utilisez « Continuer la réanalyse » ; les licences déjà rapprochées ne seront pas retraitées.
                            <?php else: ?>
                                Parcours terminé. Les introuvables restants nécessitent un autre club, une correction des données ou un rapprochement manuel.
                            <?php endif; ?>
                            </p>
                        </div>
                    <?php endif; ?>
                    <?php if($counts_consistent && ((int)$batch->not_found_rows+(int)$batch->ambiguous_rows+(int)$batch->conflict_rows)>0): ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:12px 0" id="ufsc-ffst-reanalyse-form">
                            <input type="hidden" name="action" value="ufsc_lc_ffst_reanalyse">
                            <input type="hidden" name="batch_id" value="<?php echo esc_attr(absint($batch->id)); ?>">
                            <input type="hidden" name="after_id" value="<?php echo esc_attr(!empty($_GET['ffst_reanalyse_more'])?absint($_GET['ffst_reanalyse_cursor']??0):0); ?>">
                            <input type="hidden" name="matched_total" value="<?php echo esc_attr(!empty($_GET['ffst_reanalyse_more'])?absint($_GET['ffst_reanalyse_matched']??0):0); ?>">
                            <?php wp_nonce_field('ufsc_lc_ffst_reanalyse_'.$batch->id,'ufsc_lc_ffst_reanalyse_nonce'); ?>
                            <?php $resume_reanalyse=!empty($_GET['ffst_reanalyse_more']) && absint($_GET['ffst_reanalyse_cursor']??0)>0; ?>
                            <?php submit_button($resume_reanalyse?__('Continuer la réanalyse (100 lignes suivantes)','ufsc-licence-competition'):__('Réanalyser les anomalies (100 lignes par étape)','ufsc-licence-competition'),'secondary','submit',false,array('onclick'=>"return confirm('Vérifier les lignes non résolues de cette étape, sans modifier les fiches UFSC ?');")); ?>
                            <button type="button" class="button button-primary" id="ffst-reanalyse-all">Réanalyser toutes les anomalies</button>
                            <?php if($resume_reanalyse): ?>
                                <a class="button" href="<?php echo esc_url(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$batch_id,'ffst_status'=>'not_found','ffst_page'=>1),admin_url('admin.php'))); ?>">Recommencer depuis le début</a>
                            <?php endif; ?>
                            <p class="description"><?php esc_html_e('Vérifie les introuvables, les ambiguïtés et les conflits ; les doublons réels restent bloqués. L’identité complète, la date de naissance et la saison restent vérifiées ; aucune licence n’est créée ou validée automatiquement.','ufsc-licence-competition'); ?></p>
                        </form>
                    <?php endif; ?>
					<style>
						.ufsc-lc-ffst-import-grid{min-width:1150px;font-size:12px}
						.ufsc-lc-ffst-import-record{display:grid!important;grid-template-columns:55px 45px 105px 135px 110px 100px minmax(150px,1.4fr) 110px 110px minmax(180px,1.4fr);align-items:start;visibility:visible!important;opacity:1!important;height:auto!important;min-height:42px;position:relative;box-sizing:border-box;border-bottom:1px solid #dcdcde;background:#fff}
						.ufsc-lc-ffst-import-record:nth-of-type(even){background:#f6f7f7}
						.ufsc-lc-ffst-import-record>div{padding:11px 9px;word-break:break-word}
						.ufsc-lc-ffst-import-header{font-weight:700;background:#f0f0f1!important;border-bottom:2px solid #c3c4c7}
						.ufsc-lc-ffst-import-record:first-of-type{display:grid!important;visibility:visible!important}
					</style>
					<?php if(!$counts_consistent): ?>
						<div class="notice notice-error inline"><p><?php echo esc_html(sprintf(__('Attention : %1$d licences annoncées, mais %2$d lignes enregistrées. Validation désactivée jusqu’à résolution.','ufsc-licence-competition'),(int)$batch->total_rows,(int)$actual_rows)); ?></p></div>
					<?php endif; ?>
					<p class="description">
                        <?php echo esc_html(sprintf(__('Lignes stockées : %1$d — résultat filtré : %2$d — affichage %3$d à %4$d (page %5$d sur %6$d).','ufsc-licence-competition'),(int)$actual_rows,(int)$display_rows,$display_rows?$offset+1:0,min($display_rows,$offset+count($rows)),$current_page,$pages)); ?>
                    </p>
                    <?php if(''!==$lot_search && 0===$display_rows): ?>
                        <div class="notice notice-info inline"><p>Aucune licence ne correspond à votre recherche. Effacez le terme ou changez le filtre d’état. Les lignes du lot sont conservées.</p></div>
                    <?php endif; ?>
                    <div class="ufsc-ffst-toolbar">
                        <label for="ffst-live-search">Affiner les résultats de cette page</label>
                        <input type="search" id="ffst-live-search" placeholder="Nom, prénom, N° FFST, club…">
                        <label><input type="checkbox" id="ffst-select-all"> Sélectionner toutes les lignes trouvées de cette page</label>
                        <span id="ffst-live-count" aria-live="polite"></span>
                        <strong id="ffst-selected-count" aria-live="polite">0 licence sélectionnée</strong>
                    </div>
					<?php if($unknown_count): ?>
						<div class="notice notice-warning inline"><p><?php echo esc_html(sprintf(__('%d ancienne(s) ligne(s) possèdent un statut invalide (0). Elles ne peuvent pas être appliquées : réimportez le PDF pour créer un nouveau lot fiable. Aucune ancienne donnée n’est modifiée.','ufsc-licence-competition'),$unknown_count)); ?></p></div>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="ufsc-ffst-apply-form">
						<input type="hidden" name="action" value="ufsc_lc_ffst_apply">
						<input type="hidden" name="batch_id" value="<?php echo esc_attr($batch->id); ?>">
						<?php wp_nonce_field('ufsc_lc_ffst_apply_'.$batch->id,'ufsc_lc_ffst_apply_nonce'); ?>
                        <input type="hidden" name="ffst_search" value="<?php echo esc_attr($lot_search); ?>">
                        <input type="hidden" name="ffst_club" value="<?php echo esc_attr($club_filter); ?>">
                        <input type="hidden" name="ffst_review" value="<?php echo esc_attr($review_filter); ?>">
                        <input type="hidden" name="ffst_source" value="<?php echo esc_attr($source_filter); ?>">
                        <?php $eligible_global_count=$counts_consistent?$service->count_batch_rows_filtered($batch_id,UFSC_LC_FFST_Import_Service::MATCHED,$lot_search,$club_filter,$review_ids):0; ?>
                        <fieldset class="ufsc-ffst-selection-mode" style="border:1px solid #c3c4c7;border-radius:8px;background:#f6f7f7;padding:12px 16px;margin:12px 0">
                            <legend><strong>Portée de la sélection</strong></legend>
                            <label style="display:block;margin:6px 0"><input type="radio" name="ffst_selection_scope" value="page" checked> Licences cochées sur cette page</label>
                            <label style="display:block;margin:6px 0"><input type="radio" name="ffst_selection_scope" value="all_filtered" <?php disabled(!$counts_consistent || $eligible_global_count<1 || $eligible_global_count>500); ?>>
                                Toutes les correspondances vérifiées de ce lot, sur toutes les pages<?php echo esc_html(' ('.$eligible_global_count.' éligible(s)'.(''!==$lot_search || ''!==$club_filter?' selon les filtres globaux':'').')'); ?>
                            </label>
                            <label style="display:block;margin:6px 0"><input type="radio" name="ffst_selection_scope" value="next_chunk" <?php disabled(!$counts_consistent || $eligible_global_count<1); ?>>
                                Traiter les 100 prochaines correspondances vérifiées (<?php echo esc_html($eligible_global_count); ?> encore éligible(s) dans les filtres)
                            </label>
                            <p class="description">Import de grande taille : répétez l'opération par tranches de 100 après vérification du résultat. Les lignes déjà appliquées, introuvables ou conflictuelles sont automatiquement exclues. Aucune génération PDF durant le rapprochement.</p>
                        </fieldset>
                        <?php if($eligible_global_count>0): ?>
                            <p><button type="button" class="button button-primary" id="ffst-apply-all" data-total="<?php echo esc_attr($eligible_global_count); ?>">Rapprocher toutes les correspondances éligibles de la recherche</button></p>
                        <?php endif; ?>
						<p class="description"><?php esc_html_e('Confirmez uniquement les correspondances certaines. Le choix global est recalculé côté serveur avant toute écriture.','ufsc-licence-competition'); ?></p>
					<div style="overflow-x:auto;max-height:600px;overflow-y:auto">
						<div class="ufsc-lc-ffst-import-grid" role="table" aria-label="<?php esc_attr_e('Prévisualisation des licences FFST','ufsc-licence-competition'); ?>">
							<div class="ufsc-lc-ffst-import-record ufsc-lc-ffst-import-header" role="row">
								<div role="columnheader"><?php esc_html_e('Choix','ufsc-licence-competition'); ?></div><div role="columnheader">#</div><div role="columnheader"><?php esc_html_e('N° FFST','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('Nom','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('Prénom','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('Naissance','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('Club','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('Licence UFSC','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('État','ufsc-licence-competition'); ?></div>
								<div role="columnheader"><?php esc_html_e('Contrôle','ufsc-licence-competition'); ?></div>
							</div>
							<?php foreach($rows as $row): ?>
								<div class="ufsc-lc-ffst-import-record" role="row" data-ffst-row="<?php echo esc_attr(absint($row->row_index)); ?>" data-state="<?php echo esc_attr($row->match_status); ?>">
									<div role="cell"><?php if('matched'===$row->match_status && $counts_consistent): ?><label><input type="checkbox" name="selected_row_ids[]" value="<?php echo esc_attr(absint($row->id)); ?>" aria-label="<?php echo esc_attr(sprintf(__('Sélectionner la ligne %d','ufsc-licence-competition'),absint($row->row_index))); ?>"></label><?php else: ?>—<?php endif; ?></div>
									<div role="cell"><?php echo esc_html($row->row_index); ?></div>
									<div role="cell"><strong><?php echo esc_html($row->ffst_number?:'—'); ?></strong></div>
									<div role="cell"><?php echo esc_html($row->last_name?:'—'); ?></div>
									<div role="cell"><?php echo esc_html($row->first_name?:'—'); ?></div>
									<div role="cell"><?php echo esc_html($row->birthdate?:'—'); ?></div>
									<div role="cell"><?php echo esc_html($row->club_name?:'—'); ?></div>
									<div role="cell"><?php if($row->match_licence_id && current_user_can('manage_options') && class_exists('UFSC_SQL_Admin',false)): ?><a href="<?php echo esc_url(add_query_arg(array('page'=>'ufsc_lc_licences','action'=>'view','licence_id'=>absint($row->match_licence_id)),admin_url('admin.php'))); ?>" target="_blank" rel="noopener"><?php echo esc_html('#'.(int)$row->match_licence_id); ?></a><?php else: ?><?php echo $row->match_licence_id?esc_html('#'.(int)$row->match_licence_id):'—'; ?><?php endif; ?></div>
									<div role="cell"><?php echo $this->status_badge($row->match_status); ?>
                                        <?php if(!empty($live_review['available']) && isset($live_review['rows'][$row->id])): $live=$live_review['rows'][$row->id]; ?><br><strong><?php echo esc_html($review_labels[$live['category']]); ?></strong><?php if($live['status']): ?><br><small>Statut UFSC : <?php echo esc_html($live['status']); ?></small><?php endif; ?><br><small>FFST source : <?php echo esc_html($source_labels[$live['source']]); ?></small><?php endif; ?>
                                        <?php if ('matched' === $row->match_status && !empty($row->previous_ffst_number) && 0 === strcasecmp(trim((string)$row->previous_ffst_number), trim((string)$row->ffst_number))) : ?>
                                            <br><strong><?php echo esc_html__('Numéro déjà enregistré lors de l’analyse — confirmation du lot distincte', 'ufsc-licence-competition'); ?></strong>
                                        <?php endif; ?></div>
									<div role="cell"><?php echo esc_html($row->match_message); ?>
                                        <?php if(class_exists('UFSC_LC_FFST_Resolution_Admin',false)) UFSC_LC_FFST_Resolution_Admin::render_row_link($batch,$row); ?>
                                    </div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
					<?php if($pages>1): ?>
						<nav aria-label="<?php esc_attr_e('Pages des licences du lot','ufsc-licence-competition'); ?>" style="margin-top:14px">
							<?php for($page_number=1;$page_number<=$pages;$page_number++): ?>
								<a class="button <?php echo $page_number===$current_page?'button-primary':''; ?>" href="<?php echo esc_url(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$batch_id,'ffst_status'=>$status_filter,'ffst_search'=>$lot_search,'ffst_club'=>$club_filter,'ffst_review'=>$review_filter,'ffst_source'=>$source_filter,'ffst_page'=>$page_number),admin_url('admin.php'))); ?>"><?php echo esc_html($page_number); ?></a>
							<?php endfor; ?>
						</nav>
					<?php endif; ?>
					<?php if($counts_consistent && $matched_count>0): ?>
						<div style="margin-top:18px">
							<?php submit_button(__('Rapprocher les lignes sélectionnées','ufsc-licence-competition'),'primary','submit',false,array('onclick'=>"return confirm('Confirmer le rapprochement des licences sélectionnées avec UFSC Gestion ?');")); ?>
							<p class="description"><?php esc_html_e('Le N° FFST est conservé en texte. Les N° UFSC existants ne sont jamais remplacés. Les lignes non sélectionnées restent en attente.','ufsc-licence-competition'); ?></p>
						</div>
					<?php elseif('applied'===$batch->status): ?>
						<div class="notice notice-success inline"><p><?php echo esc_html(sprintf(__('%d ligne(s) déjà appliquée(s).','ufsc-licence-competition'),$applied_count)); ?></p></div>
					<?php endif; ?>
					</form>
                    <section style="margin:16px 0;padding:16px;border:1px solid #dcdcde;border-radius:8px" aria-label="Progression des traitements FFST">
                        <strong>Suivi des traitements groupés</strong>
                        <progress id="ffst-operation-progress" max="1" value="0" style="width:100%;display:block;margin:10px 0" hidden></progress>
                        <p id="ffst-operation-message" role="status" aria-live="polite">Aucun traitement groupé en cours.</p>
                        <button type="button" class="button" id="ffst-operation-stop" hidden>Arrêter après le lot en cours</button>
                        <p class="description">Gardez cette page ouverte. En cas d’interruption, actualisez le lot avant de reprendre. Les statuts UFSC ne sont pas validés ici.</p>
                    </section>
                    <?php if(class_exists('UFSC_LC_FFST_Resolution_Admin',false)) UFSC_LC_FFST_Resolution_Admin::render_panel($batch); ?>
                    <script>
                    (function(){
                        var apply=document.getElementById('ffst-apply-all'), reanalyse=document.getElementById('ffst-reanalyse-all');
                        var bar=document.getElementById('ffst-operation-progress'), msg=document.getElementById('ffst-operation-message'), stop=document.getElementById('ffst-operation-stop');
                        if(!bar||!msg||!stop)return;
                        var busy=false,halt=false;
                        var forms=[document.getElementById('ufsc-ffst-apply-form'),document.getElementById('ufsc-ffst-reanalyse-form')].filter(Boolean);
                        forms.forEach(function(f){f.addEventListener('submit',function(e){if(busy)e.preventDefault();});});
                        stop.addEventListener('click',function(){halt=true;stop.disabled=true;msg.textContent='Arrêt demandé, attente de la réponse du serveur…';});
                        async function run(mode,button){
                            if(busy)return;
                            var form=document.getElementById(mode==='apply'?'ufsc-ffst-apply-form':'ufsc-ffst-reanalyse-form');
                            if(!form||!window.confirm(mode==='apply'?'Rapprocher toutes les correspondances éligibles de la recherche ? Aucun statut UFSC ne sera validé.':'Réanalyser toutes les anomalies du lot sans modifier les licences UFSC ?'))return;
                            var data=new FormData(form);
                            data.set('ffst_json','1');
                            data.delete('selected_row_ids[]');
                            data.set('ffst_selection_scope','next_chunk');
                            data.set('after_id','0');
                            data.set('matched_total','0');
                            busy=true;halt=false;stop.hidden=false;stop.disabled=false;
                            if(apply)apply.disabled=true;if(reanalyse)reanalyse.disabled=true;
                            var total=mode==='apply'?Number(button.dataset.total):0, count=0, scanned=0,cursor=0;
                            bar.hidden=false;
                            if(total>0){bar.max=total;bar.value=0;}else{bar.removeAttribute('value');}
                            try{
                                while(!halt){
                                    msg.textContent='Traitement en cours — '+count+' correspondance(s) confirmée(s).';
                                    var response=await fetch(form.action,{method:'POST',body:data,credentials:'same-origin',redirect:'error',cache:'no-store'});
                                    if(!response.ok)throw new Error('HTTP');
                                    var json=await response.json();
                                    if(!json.success||!json.data)throw new Error('Réponse invalide');
                                    var item=json.data;
                                    if(mode==='apply'){
                                        count+=Number(item.applied)||0;
                                        bar.max=Math.max(1,count+Number(item.remaining));bar.value=count;
                                        msg.textContent=count+' rapprochement(s) confirmé(s) ; '+item.remaining+' restant(s).';
                                        if(!item.done&&!Number(item.applied))throw new Error('Aucun progrès');
                                    }else{
                                        count+=Number(item.matched)||0;scanned+=Number(item.processed)||0;
                                        msg.textContent=scanned+' ligne(s) examinée(s), '+count+' correspondance(s) retrouvée(s).';
                                        if(!item.done&&Number(item.cursor)<=cursor)throw new Error('Curseur bloqué');
                                        cursor=Number(item.cursor);data.set('after_id',String(cursor));
                                    }
                                    if(item.done){if(mode!=='apply'){bar.max=1;bar.value=1;}msg.textContent+=' Terminé. Actualisez pour consulter les résultats.';break;}
                                }
                                if(halt)msg.textContent+=' Arrêt demandé. Actualisez avant de reprendre.';
                            }catch(e){msg.textContent=count+' correspondance(s) confirmée(s) avant interruption. Vérifiez le dernier lot et actualisez avant de reprendre. Aucun nouvel essai automatique.';}
                            finally{busy=false;stop.hidden=true;stop.disabled=false;}
                        }
                        if(apply)apply.addEventListener('click',function(){run('apply',apply);});
                        if(reanalyse)reanalyse.addEventListener('click',function(){run('reanalyse',reanalyse);});
                    })();
                    </script>
                    <script>
                    (function(){
                        var search=document.getElementById('ffst-live-search');
                        var selectAll=document.getElementById('ffst-select-all');
                        var counter=document.getElementById('ffst-live-count');
                        var selectedCounter=document.getElementById('ffst-selected-count');
                        var rows=Array.prototype.slice.call(document.querySelectorAll('.ufsc-lc-ffst-import-record[data-ffst-row]'));
                        function refresh(){
                            var q=(search.value||'').trim().toLocaleLowerCase();
                            var count=0;
                            rows.forEach(function(row){
                                var show=!q||row.textContent.toLocaleLowerCase().indexOf(q)!==-1;
                                row.hidden=!show;
                                // Hidden rows must never remain selected for the
                                // Apply action: it only acts on visible choices.
                                if(!show){
                                    var hiddenCheck=row.querySelector('input[name="selected_row_ids[]"]');
                                    if(hiddenCheck)hiddenCheck.checked=false;
                                }
                                if(show)count++;
                            });
                            counter.textContent=count+' ligne(s) visibles sur cette page';
                            refreshSelection();
                        }
                        function refreshSelection(){
                            var selected=0;
                            rows.forEach(function(row){
                                var checkbox=row.querySelector('input[name="selected_row_ids[]"]');
                                if(checkbox && checkbox.checked) selected++;
                            });
                            if(selectedCounter)selectedCounter.textContent=selected+' licence(s) sélectionnée(s) sur cette page';
                        }
                        if(search)search.addEventListener('input',refresh);
                        rows.forEach(function(row){
                            var checkbox=row.querySelector('input[name="selected_row_ids[]"]');
                            if(checkbox)checkbox.addEventListener('change',refreshSelection);
                        });
                        var scopeControls=Array.prototype.slice.call(document.querySelectorAll('input[name="ffst_selection_scope"]'));
                        var applyForm=document.getElementById('ufsc-ffst-apply-form');
                        if(applyForm)applyForm.addEventListener('submit',function(event){
                            var globalSelected=scopeControls.some(function(c){return c.checked&&(c.value==='all_filtered'||c.value==='next_chunk');});
                            var selected=rows.some(function(r){var c=r.querySelector('input[name="selected_row_ids[]"]');return c&&c.checked;});
                            if(!globalSelected&&!selected){event.preventDefault();window.alert('Sélectionnez au moins une correspondance à rapprocher.');}
                        });
                        if(selectAll)selectAll.addEventListener('change',function(){
                            rows.forEach(function(row){
                                if(!row.hidden){
                                    var checkbox=row.querySelector('input[name="selected_row_ids[]"]');
                                    if(checkbox && !checkbox.disabled)checkbox.checked=selectAll.checked;
                                }
                            });
                            refreshSelection();
                        });
                        refresh();
                    })();
                    </script>
				</div>
			<?php endif; ?>

			<div class="card" style="max-width:1100px;padding:20px;margin-top:18px">
				<h2><?php esc_html_e('Historique récent','ufsc-licence-competition'); ?></h2>
				<table class="widefat striped"><thead><tr><th>ID</th><th><?php esc_html_e('Fichier','ufsc-licence-competition'); ?></th><th><?php esc_html_e('Saison','ufsc-licence-competition'); ?></th><th><?php esc_html_e('État','ufsc-licence-competition'); ?></th><th><?php esc_html_e('Date','ufsc-licence-competition'); ?></th></tr></thead><tbody>
				<?php foreach($service->get_recent_batches(10) as $item): ?>
					<tr><td><a href="<?php echo esc_url(add_query_arg(array('page'=>self::PAGE_SLUG,'batch_id'=>$item->id),admin_url('admin.php'))); ?>">#<?php echo esc_html($item->id); ?></a></td>
					<td><?php echo esc_html($item->file_name); ?></td><td><?php echo esc_html(($item->season_end_year-1).'-'.$item->season_end_year); ?></td>
					<td><?php echo esc_html($item->status); ?></td><td><?php echo esc_html($item->created_at); ?></td></tr>
				<?php endforeach; ?></tbody></table>
			</div>
		</div>
		<?php
	}

	private function status_badge($status){
		$map=array('matched'=>array('Trouvée','#e7f6ec','#166534'),'applied'=>array('Appliquée','#dcfce7','#166534'),'ambiguous'=>array('À contrôler','#fff7d6','#92400e'),'conflict'=>array('Conflit','#fee2e2','#991b1b'),'not_found'=>array('Introuvable','#f3f4f6','#4b5563'),'0'=>array('Ancien statut invalide','#fee2e2','#991b1b'));
		$v=isset($map[$status])?$map[$status]:array($status,'#f3f4f6','#374151');
		return '<span style="display:inline-block;padding:4px 8px;border-radius:999px;background:'.esc_attr($v[1]).';color:'.esc_attr($v[2]).';font-weight:700">'.esc_html($v[0]).'</span>';
	}
	private function active_season_end_year(){return function_exists('ufsc_lc_get_active_season_end_year')?absint(ufsc_lc_get_active_season_end_year()):2027;}
	private function render_notice(){
		if(empty($_GET['ufsc_lc_notice'])&&empty($_GET['message']))return;
		$type=isset($_GET['type'])?sanitize_key(wp_unslash($_GET['type'])):'success';$msg=isset($_GET['message'])?sanitize_text_field(wp_unslash($_GET['message'])):__('Analyse terminée : vérifiez les lignes avant validation.','ufsc-licence-competition');
		printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>',esc_attr(in_array($type,array('success','error','warning','info'),true)?$type:'info'),esc_html($msg));
	}
	private function redirect_notice($type,$message,$batch_id=0){
		$args=array('page'=>self::PAGE_SLUG,'type'=>$type,'message'=>$message);if($batch_id)$args['batch_id']=$batch_id;
		wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));exit;
	}
}
