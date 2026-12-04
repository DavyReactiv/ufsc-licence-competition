<?php

namespace UFSC\Competitions\Admin\Pages;

use UFSC\Competitions\Admin\Menu;
use UFSC\Competitions\Admin\Exports\Entries_Export_Controller;
use UFSC\Competitions\Repositories\CompetitionRepository;
use UFSC\Competitions\Repositories\ClubRepository;
use UFSC\Competitions\Services\CompetitionFilters;
use UFSC\Competitions\Services\CompetitionMeta;
use UFSC\Competitions\Services\DisciplineRegistry;
use UFSC\Competitions\Services\LogService;
use UFSC\Competitions\Services\GenerationSnapshotService;
use UFSC\Competitions\Services\CompetitionSafetyService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Competitions_Page {
	/** @var bool */
	private static $actions_registered = false;

	/** @var CompetitionRepository|null */
	private $repository;

	/** @var ClubRepository|null */
	private $club_repository;

	public function __construct() {
		$this->repository = class_exists( '\\UFSC\\Competitions\\Repositories\\CompetitionRepository' )
			? new CompetitionRepository()
			: null;

		$this->club_repository = class_exists( '\\UFSC\\Competitions\\Repositories\\ClubRepository' )
			? new ClubRepository()
			: null;

		add_action( 'wp_ajax_ufsc_get_club', array( $this, 'ajax_get_club' ) );
		$this->register_actions();
	}

	/**
	 * Hook admin_post handlers.
	 * Ideally called once by Menu registration.
	 */
	public function register_actions() {
		if ( self::$actions_registered ) {
			return;
		}
		self::$actions_registered = true;

		add_action( 'admin_post_ufsc_competitions_save_competition', array( $this, 'handle_save' ) );
		add_action( 'admin_post_ufsc_competitions_trash_competition', array( $this, 'handle_trash' ) );
		add_action( 'admin_post_ufsc_competitions_restore_competition', array( $this, 'handle_restore' ) );
		add_action( 'admin_post_ufsc_competitions_delete_competition', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_ufsc_competitions_archive_competition', array( $this, 'handle_archive' ) );
		add_action( 'admin_post_ufsc_competitions_unarchive_competition', array( $this, 'handle_unarchive' ) );
		add_action( 'admin_post_ufsc_competitions_bulk', array( $this, 'handle_bulk_actions' ) );
	}

	/**
	 * Standard public render() expected by admin menu callbacks.
	 */
	public function render() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_read() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		if ( ! $this->repository ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Compétitions', 'ufsc-licence-competition' ) . '</h1>';
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'Repository indisponible. Vérifiez l’autoload / bootstrap du module Compétitions.', 'ufsc-licence-competition' ) .
			'</p></div></div>';
			return;
		}

		$action = isset( $_GET['ufsc_action'] ) ? sanitize_key( wp_unslash( $_GET['ufsc_action'] ) ) : '';
		$notice = isset( $_GET['ufsc_notice'] ) ? sanitize_key( wp_unslash( $_GET['ufsc_notice'] ) ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		$this->render_notice( $notice );
		$this->render_permission_notices();

		if ( in_array( $action, array( 'add', 'edit' ), true ) ) {
			if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
				wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
			}

			$item = null;

			if ( 'edit' === $action ) {
				if ( ! $id ) {
					$this->redirect_notice( 'invalid' );
				}
				if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
					$this->repository->assert_competition_in_scope( $id );
				}
				$item = $this->repository->get( $id, true );
				if ( ! $item ) {
					$this->redirect_notice( 'not_found' );
				}
			}

			$this->render_form( $item );
			return;
		}

		$this->render_list();
	}

	private function render_permission_notices() {
		if ( function_exists( 'ufsc_lc_is_readonly_context' ) && ufsc_lc_is_readonly_context( 'competitions' ) ) {
			echo '<div class="notice notice-info"><p><span class="dashicons dashicons-lock" aria-hidden="true"></span> <strong>' . esc_html__( 'Lecture seule', 'ufsc-licence-competition' ) . '</strong> — ' . esc_html__( 'Votre compte dispose d’un accès en lecture seule aux compétitions.', 'ufsc-licence-competition' ) . '</p></div>';
		}

		$regions = function_exists( 'ufsc_lc_current_user_allowed_regions' ) ? ufsc_lc_current_user_allowed_regions() : null;
		if ( is_array( $regions ) && ! empty( $regions ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Affichage limité aux régions autorisées pour votre compte.', 'ufsc-licence-competition' ) . '</p></div>';
		}
	}

	/**
	 * LIST VIEW
	 */
	private function render_list() {
		if ( ! class_exists( '\\UFSC\\Competitions\\Admin\\Tables\\Competitions_Table' ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Compétitions', 'ufsc-licence-competition' ) . '</h1>';
			echo '<div class="notice notice-warning"><p>' .
				esc_html__( 'Tableau introuvable : la classe Competitions_Table est manquante.', 'ufsc-licence-competition' ) .
			'</p></div></div>';
			return;
		}

		$list_table = new \UFSC\Competitions\Admin\Tables\Competitions_Table();

		$list_table->prepare_items();
		$total_competitions  = method_exists( $this->repository, 'count' ) ? (int) $this->repository->count( array( 'view' => 'all' ) ) : 0;
		$open_competitions   = method_exists( $this->repository, 'count' ) ? (int) $this->repository->count( array( 'view' => 'all', 'status' => 'open' ) ) : 0;
		$archived_competions = method_exists( $this->repository, 'count' ) ? (int) $this->repository->count( array( 'view' => 'archived' ) ) : 0;
		$entries_count       = class_exists( '\\UFSC\\Competitions\\Repositories\\EntryRepository' ) ? ( new \UFSC\Competitions\Repositories\EntryRepository() )->count( array( 'view' => 'all' ) ) : 0;
		$fights_count        = class_exists( '\\UFSC\\Competitions\\Repositories\\FightRepository' ) ? ( new \UFSC\Competitions\Repositories\FightRepository() )->count( array( 'view' => 'all' ) ) : 0;

		$current_view = isset( $_GET['ufsc_view'] ) ? sanitize_key( wp_unslash( $_GET['ufsc_view'] ) ) : 'all';
		$search       = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$is_edit      = false;

		?>
		<div class="wrap ufsc-competitions-admin">
			<header class="ufsc-admin-page-header">
				<div>
					<p class="ufsc-admin-page-kicker"><?php esc_html_e( 'Pilotage compétition UFSC', 'ufsc-licence-competition' ); ?></p>
					<h1 class="wp-heading-inline"><?php esc_html_e( 'Compétitions', 'ufsc-licence-competition' ); ?></h1>
					<p class="ufsc-admin-page-description"><?php esc_html_e( 'Gérez les compétitions, leur statut, leur discipline et leur préparation opérationnelle.', 'ufsc-licence-competition' ); ?></p>
				</div>
				<?php if ( \UFSC\Competitions\Capabilities::user_can_create() ) : ?>
					<div class="ufsc-admin-page-actions">
						<a href="<?php echo esc_url( add_query_arg( array( 'page' => Menu::MENU_SLUG, 'ufsc_action' => 'add' ), admin_url( 'admin.php' ) ) ); ?>" class="button button-primary">
							<?php esc_html_e( 'Ajouter une compétition', 'ufsc-licence-competition' ); ?>
						</a>
					</div>
				<?php endif; ?>
			</header>

			<section class="ufsc-kpis ufsc-kpis--premium" aria-label="<?php esc_attr_e( 'Synthèse compétitions', 'ufsc-licence-competition' ); ?>">
				<article class="ufsc-kpi"><span class="ufsc-kpi__label"><?php esc_html_e( 'Total compétitions', 'ufsc-licence-competition' ); ?></span><strong class="ufsc-kpi__value"><?php echo esc_html( number_format_i18n( $total_competitions ) ); ?></strong></article>
				<article class="ufsc-kpi"><span class="ufsc-kpi__label"><?php esc_html_e( 'Compétitions ouvertes', 'ufsc-licence-competition' ); ?></span><strong class="ufsc-kpi__value"><?php echo esc_html( number_format_i18n( $open_competitions ) ); ?></strong></article>
				<article class="ufsc-kpi"><span class="ufsc-kpi__label"><?php esc_html_e( 'Compétitions archivées', 'ufsc-licence-competition' ); ?></span><strong class="ufsc-kpi__value"><?php echo esc_html( number_format_i18n( $archived_competions ) ); ?></strong></article>
				<article class="ufsc-kpi"><span class="ufsc-kpi__label"><?php esc_html_e( 'Inscriptions liées', 'ufsc-licence-competition' ); ?></span><strong class="ufsc-kpi__value"><?php echo esc_html( number_format_i18n( (int) $entries_count ) ); ?></strong></article>
				<article class="ufsc-kpi"><span class="ufsc-kpi__label"><?php esc_html_e( 'Combats générés', 'ufsc-licence-competition' ); ?></span><strong class="ufsc-kpi__value"><?php echo esc_html( number_format_i18n( (int) $fights_count ) ); ?></strong></article>
			</section>

			<section class="ufsc-admin-surface ufsc-admin-listing-surface">
			<?php $list_table->views(); ?>

			<!-- Search (GET) -->
			<form method="get" class="ufsc-admin-toolbar">
				<input type="hidden" name="page" value="<?php echo esc_attr( Menu::MENU_SLUG ); ?>" />
				<input type="hidden" name="ufsc_view" value="<?php echo esc_attr( $current_view ); ?>" />
				<?php $list_table->search_box( __( 'Rechercher', 'ufsc-licence-competition' ), 'ufsc-competitions-search' ); ?>
			</form>

			<!-- Table + bulk actions (POST) -->
			<form method="post" action="<?php echo esc_url( add_query_arg( array( 'action' => 'ufsc_competitions_bulk' ), admin_url( 'admin-post.php' ) ) ); ?>">
				<?php
				echo '<input type="hidden" name="page" value="' . esc_attr( Menu::MENU_SLUG ) . '" />';
				echo '<input type="hidden" name="ufsc_view" value="' . esc_attr( $current_view ) . '" />';
				if ( $search !== '' ) {
					echo '<input type="hidden" name="s" value="' . esc_attr( $search ) . '" />';
				}

				$list_table->display();
				?>
			</form>
			</section>

			<?php if ( $is_edit && class_exists( Entries_Export_Controller::class ) ) : ?>
				<?php
				$export_controller = new Entries_Export_Controller();
				$history = $export_controller->get_exports_history( (int) $item->id );
				?>
				<h2><?php esc_html_e( 'Historique des exports PDF (inscriptions)', 'ufsc-licence-competition' ); ?></h2>
				<?php if ( empty( $history ) ) : ?>
					<p><?php esc_html_e( 'Aucun export enregistré.', 'ufsc-licence-competition' ); ?></p>
				<?php else : ?>
					<ul>
						<?php foreach ( array_reverse( $history ) as $export ) : ?>
							<?php
							$export_id = (string) ( $export['id'] ?? '' );
							$filename = (string) ( $export['filename'] ?? '' );
							$generated_at = (string) ( $export['generated_at'] ?? '' );
							$download_url = wp_nonce_url(
								add_query_arg(
									array(
										'action' => 'ufsc_competitions_download_entries_export',
										'competition_id' => (int) $item->id,
										'export_id' => $export_id,
										'mode' => 'download',
									),
									admin_url( 'admin-post.php' )
								),
								'ufsc_competitions_download_entries_export_' . $export_id
							);
							$view_url = wp_nonce_url(
								add_query_arg(
									array(
										'action' => 'ufsc_competitions_download_entries_export',
										'competition_id' => (int) $item->id,
										'export_id' => $export_id,
										'mode' => 'inline',
									),
									admin_url( 'admin-post.php' )
								),
								'ufsc_competitions_download_entries_export_' . $export_id
							);
							$display_date = function_exists( 'ufsc_lc_format_datetime' ) ? ufsc_lc_format_datetime( $generated_at ) : $generated_at;
							?>
							<li>
								<strong><?php echo esc_html( $filename ?: $export_id ); ?></strong>
								<?php if ( $display_date ) : ?>
									— <?php echo esc_html( $display_date ); ?>
								<?php endif; ?>
								<a href="<?php echo esc_url( $view_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Consulter', 'ufsc-licence-competition' ); ?></a>
								|
								<a href="<?php echo esc_url( $download_url ); ?>"><?php esc_html_e( 'Télécharger', 'ufsc-licence-competition' ); ?></a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * FORM VIEW (add/edit)
	 *
	 * @param object|null $item
	 */
	private function render_form( $item ) {
		$is_edit = ( is_object( $item ) && ! empty( $item->id ) );

		$action_url = admin_url( 'admin-post.php' );
		$back_url   = add_query_arg( array( 'page' => Menu::MENU_SLUG ), admin_url( 'admin.php' ) );

		$name       = $is_edit ? (string) ( $item->name ?? '' ) : '';
		$discipline = $is_edit ? (string) ( $item->discipline ?? '' ) : '';
		$type       = $is_edit ? (string) ( $item->type ?? '' ) : '';
		$season     = $is_edit ? (string) ( $item->season ?? '' ) : '';
		$status     = $is_edit ? (string) ( $item->status ?? '' ) : 'open';

		// Optional datetime fields if present in schema.
		$event_start = $is_edit ? (string) ( $item->event_start_datetime ?? '' ) : '';
		$event_end   = $is_edit ? (string) ( $item->event_end_datetime ?? '' ) : '';
		$event_start_local = $this->to_datetime_local_value( $event_start );
		$event_end_local   = $this->to_datetime_local_value( $event_end );

		$event_meta = $is_edit ? CompetitionMeta::get( (int) $item->id ) : CompetitionMeta::get( 0 );
		$event_meta = is_array( $event_meta ) ? $event_meta : array();

		$lieu_name              = (string) ( $event_meta['lieu_name'] ?? '' );
		$lieu_address           = (string) ( $event_meta['lieu_address'] ?? '' );
		$photo_evenement_id     = absint( $event_meta['photo_evenement_id'] ?? 0 );
		$weighin_start           = (string) ( $event_meta['weighin_start'] ?? '' );
		$weighin_end             = (string) ( $event_meta['weighin_end'] ?? '' );
		$briefing_time           = (string) ( $event_meta['briefing_time'] ?? '' );
		$fights_start            = (string) ( $event_meta['fights_start'] ?? '' );
		$event_end_estimated     = (string) ( $event_meta['event_end_estimated'] ?? '' );
		$registration_deadline   = (string) ( $event_meta['registration_deadline'] ?? '' );
		$weighin_start_local      = $this->to_datetime_local_value( $weighin_start );
		$weighin_end_local        = $this->to_datetime_local_value( $weighin_end );
		$briefing_time_local      = $this->to_datetime_local_value( $briefing_time );
		$fights_start_local       = $this->to_datetime_local_value( $fights_start );
		$event_end_estimated_local = $this->to_datetime_local_value( $event_end_estimated );
		$registration_deadline_local = $this->to_datetime_local_value( $registration_deadline );
		$organizer_contact_name  = (string) ( $event_meta['organizer_contact_name'] ?? '' );
		$organizer_phone         = (string) ( $event_meta['organizer_phone'] ?? '' );
		$organizer_email         = (string) ( $event_meta['organizer_email'] ?? '' );
		$club_notes              = (string) ( $event_meta['club_notes'] ?? '' );
		$notes_club_format       = (string) ( $event_meta['notes_club_format'] ?? 'auto' );
		if ( ! in_array( $notes_club_format, array( 'auto', 'html', 'plain' ), true ) ) {
			$notes_club_format = 'auto';
		}
		$access_mode             = (string) ( $event_meta['access_mode'] ?? 'affiliated' );
		$allowed_regions          = is_array( $event_meta['allowed_regions'] ?? null ) ? $event_meta['allowed_regions'] : array();
		$allowed_disciplines      = is_array( $event_meta['allowed_disciplines'] ?? null ) ? $event_meta['allowed_disciplines'] : array();
		$allowed_club_ids         = is_array( $event_meta['allowed_club_ids'] ?? null ) ? $event_meta['allowed_club_ids'] : array();
		$public_read              = ! $is_edit || ! empty( $event_meta['public_read'] );
		$require_affiliated       = isset( $event_meta['require_affiliated'] ) ? (bool) $event_meta['require_affiliated'] : true;
		$require_logged_in_club   = isset( $event_meta['require_logged_in_club'] ) ? (bool) $event_meta['require_logged_in_club'] : true;
		$require_valid_license    = ! empty( $event_meta['require_valid_license'] );
		$photo_evenement_url      = '';
		if ( $photo_evenement_id && function_exists( 'wp_attachment_is_image' ) && wp_attachment_is_image( $photo_evenement_id ) ) {
			$photo_evenement_url = function_exists( 'wp_get_attachment_image_url' )
				? (string) wp_get_attachment_image_url( $photo_evenement_id, 'medium' )
				: '';
		}
		$allowed_regions_map = array();
		if ( function_exists( 'ufsc_lc_normalize_region_key' ) ) {
			foreach ( $allowed_regions as $region_label ) {
				$key = ufsc_lc_normalize_region_key( $region_label );
				if ( '' === $key ) {
					continue;
				}
				if ( ! isset( $allowed_regions_map[ $key ] ) ) {
					$allowed_regions_map[ $key ] = (string) $region_label;
				}
			}
		} else {
			foreach ( $allowed_regions as $region_label ) {
				$label = trim( (string) $region_label );
				if ( '' !== $label ) {
					$allowed_regions_map[ $label ] = $label;
				}
			}
		}

		$allowed_regions = array_values( $allowed_regions_map );
		$allowed_region_keys = array_keys( $allowed_regions_map );

		$club_regions = $this->club_repository ? $this->club_repository->list_regions() : array();
		$club_select  = $this->club_repository ? $this->club_repository->list_for_select() : array();
		$regions_for_select = array();
		if ( function_exists( 'ufsc_lc_normalize_region_key' ) ) {
			foreach ( $club_regions as $region ) {
				$key = ufsc_lc_normalize_region_key( $region );
				if ( '' === $key ) {
					continue;
				}
				if ( ! isset( $regions_for_select[ $key ] ) ) {
					$regions_for_select[ $key ] = (string) $region;
				}
			}
		} else {
			foreach ( $club_regions as $region ) {
				$label = trim( (string) $region );
				if ( '' !== $label && ! isset( $regions_for_select[ $label ] ) ) {
					$regions_for_select[ $label ] = $label;
				}
			}
		}

		foreach ( $allowed_regions_map as $key => $label ) {
			if ( ! isset( $regions_for_select[ $key ] ) ) {
				$regions_for_select[ $key ] = $label;
			}
		}
		$disciplines  = class_exists( DisciplineRegistry::class ) ? DisciplineRegistry::get_disciplines() : array();
		$show_all_clubs_mode = (bool) apply_filters( 'ufsc_competitions_access_show_all_clubs_mode', true );
		$preview_mode_label = __( 'Clubs affiliés', 'ufsc-licence-competition' );
		switch ( $access_mode ) {
			case 'all_clubs':
				$preview_mode_label = __( 'Tous les clubs', 'ufsc-licence-competition' );
				break;
			case 'regions':
				$preview_mode_label = __( 'Régions', 'ufsc-licence-competition' );
				break;
			case 'clubs':
				$preview_mode_label = __( 'Clubs sélectionnés', 'ufsc-licence-competition' );
				break;
			case 'disciplines':
				$preview_mode_label = __( 'Disciplines', 'ufsc-licence-competition' );
				break;
			case 'region_discipline':
				$preview_mode_label = __( 'Région + discipline', 'ufsc-licence-competition' );
				break;
		}
		$preview_regions_count = count( array_filter( $allowed_regions ) );
		$preview_clubs_count = count( array_filter( $allowed_club_ids ) );
		$preview_affiliation_label = $require_affiliated ? __( 'Oui', 'ufsc-licence-competition' ) : __( 'Non', 'ufsc-licence-competition' );
		$clubs_mode_empty_warning = ( 'clubs' === $access_mode && empty( $allowed_club_ids ) );

		?>
		<div class="wrap ufsc-competitions-admin">
			<div class="ufsc-admin-page-header ufsc-competition-editor-header">
				<div>
					<p class="ufsc-admin-page-kicker"><?php esc_html_e( 'Administration des compétitions', 'ufsc-licence-competition' ); ?></p>
					<h1><?php echo esc_html( $is_edit ? __( 'Modifier une compétition', 'ufsc-licence-competition' ) : __( 'Créer une compétition', 'ufsc-licence-competition' ) ); ?></h1>
					<p class="ufsc-admin-page-description"><?php esc_html_e( 'Renseignez l’essentiel, organisez l’événement puis vérifiez les règles d’accès avant l’enregistrement.', 'ufsc-licence-competition' ); ?></p>
				</div>
				<div class="ufsc-admin-page-actions">
					<a class="button" href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Retour aux compétitions', 'ufsc-licence-competition' ); ?></a>
				</div>
			</div>

			<form method="post" action="<?php echo esc_url( $action_url ); ?>" class="ufsc-competition-editor" data-ufsc-competition-editor>
				<input type="hidden" name="action" value="ufsc_competitions_save_competition" />
				<?php wp_nonce_field( 'ufsc_competitions_save_competition' ); ?>

				<?php if ( $is_edit ) : ?>
					<input type="hidden" name="id" value="<?php echo esc_attr( (int) $item->id ); ?>" />
				<?php endif; ?>

				<nav class="ufsc-editor-stepper" aria-label="<?php esc_attr_e( 'Étapes de création de la compétition', 'ufsc-licence-competition' ); ?>">
					<button type="button" class="ufsc-editor-step is-active" data-ufsc-editor-step="0" aria-controls="ufsc-editor-panel-essential" aria-current="step">
						<span class="ufsc-editor-step__number">1</span><span><strong><?php esc_html_e( 'Essentiel', 'ufsc-licence-competition' ); ?></strong><small><?php esc_html_e( 'Identité et dates', 'ufsc-licence-competition' ); ?></small></span>
					</button>
					<button type="button" class="ufsc-editor-step" data-ufsc-editor-step="1" aria-controls="ufsc-editor-panel-organization">
						<span class="ufsc-editor-step__number">2</span><span><strong><?php esc_html_e( 'Organisation', 'ufsc-licence-competition' ); ?></strong><small><?php esc_html_e( 'Lieu et horaires', 'ufsc-licence-competition' ); ?></small></span>
					</button>
					<button type="button" class="ufsc-editor-step" data-ufsc-editor-step="2" aria-controls="ufsc-editor-panel-access">
						<span class="ufsc-editor-step__number">3</span><span><strong><?php esc_html_e( 'Accès clubs', 'ufsc-licence-competition' ); ?></strong><small><?php esc_html_e( 'Visibilité et conditions', 'ufsc-licence-competition' ); ?></small></span>
					</button>
					<button type="button" class="ufsc-editor-step" data-ufsc-editor-step="3" aria-controls="ufsc-editor-panel-review">
						<span class="ufsc-editor-step__number">4</span><span><strong><?php esc_html_e( 'Vérification', 'ufsc-licence-competition' ); ?></strong><small><?php esc_html_e( 'Résumé et validation', 'ufsc-licence-competition' ); ?></small></span>
					</button>
				</nav>
				<p class="screen-reader-text" data-ufsc-editor-status aria-live="polite"></p>

				<section id="ufsc-editor-panel-essential" class="ufsc-editor-panel is-active" data-ufsc-editor-panel="0" aria-labelledby="ufsc-editor-title-essential">
					<header class="ufsc-editor-panel__header">
						<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
						<div><h2 id="ufsc-editor-title-essential"><?php esc_html_e( 'Informations essentielles', 'ufsc-licence-competition' ); ?></h2><p><?php esc_html_e( 'Commencez par les informations nécessaires pour identifier et planifier la compétition.', 'ufsc-licence-competition' ); ?></p></div>
					</header>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="name"><?php esc_html_e( 'Nom', 'ufsc-licence-competition' ); ?></label></th>
							<td><input name="name" id="name" type="text" class="regular-text" value="<?php echo esc_attr( $name ); ?>" required /></td>
						</tr>

						<tr>
							<th scope="row"><label for="discipline"><?php esc_html_e( 'Discipline', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<?php
								$discipline_choices = class_exists( DisciplineRegistry::class ) ? DisciplineRegistry::get_disciplines() : array();
								$discipline_key = $discipline ? DisciplineRegistry::normalize( $discipline ) : '';
								$discipline_selected = ( $discipline_key && isset( $discipline_choices[ $discipline_key ] ) ) ? $discipline_key : $discipline;
								?>
								<select name="discipline" id="discipline" class="regular-text">
									<option value=""><?php esc_html_e( 'Sélectionner', 'ufsc-licence-competition' ); ?></option>
									<?php foreach ( $discipline_choices as $value => $label ) : ?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $discipline_selected, $value ); ?>>
											<?php echo esc_html( $label ); ?>
										</option>
									<?php endforeach; ?>
									<?php if ( $discipline && ! isset( $discipline_choices[ $discipline_selected ] ) ) : ?>
										<option value="<?php echo esc_attr( $discipline ); ?>" selected>
											<?php echo esc_html( sprintf( __( 'Valeur existante : %s', 'ufsc-licence-competition' ), $discipline ) ); ?>
										</option>
									<?php endif; ?>
								</select>
								<p class="description"><?php esc_html_e( 'La discipline est utilisée pour les filtres, les catégories et le timing.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="type"><?php esc_html_e( 'Type', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<?php
								$type_choices = CompetitionFilters::get_type_choices();
								$type_key = $type ? CompetitionFilters::normalize_type_key( $type ) : '';
								$type_selected = ( $type_key && isset( $type_choices[ $type_key ] ) ) ? $type_key : $type;
								?>
								<select name="type" id="type" class="regular-text">
									<option value=""><?php esc_html_e( 'Sélectionner', 'ufsc-licence-competition' ); ?></option>
									<?php foreach ( $type_choices as $value => $label ) : ?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type_selected, $value ); ?>>
											<?php echo esc_html( $label ); ?>
										</option>
									<?php endforeach; ?>
									<?php if ( $type && ! isset( $type_choices[ $type_selected ] ) ) : ?>
										<option value="<?php echo esc_attr( $type ); ?>" selected>
											<?php echo esc_html( sprintf( __( 'Valeur existante : %s', 'ufsc-licence-competition' ), $type ) ); ?>
										</option>
									<?php endif; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Le type alimente les filtres et le profil de timing.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="season"><?php esc_html_e( 'Saison', 'ufsc-licence-competition' ); ?></label></th>
							<td><input name="season" id="season" type="text" class="regular-text" value="<?php echo esc_attr( $season ); ?>" placeholder="2025-2026" /></td>
						</tr>

						<tr>
							<th scope="row"><label for="status"><?php esc_html_e( 'Statut', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<select name="status" id="status">
									<?php
									$choices = array(
										'open'     => __( 'Ouverte', 'ufsc-licence-competition' ),
										'draft'    => __( 'Brouillon', 'ufsc-licence-competition' ),
										'closed'   => __( 'Clôturée', 'ufsc-licence-competition' ),
										'archived' => __( 'Archivée', 'ufsc-licence-competition' ),
									);
									foreach ( $choices as $k => $label ) {
										printf(
											'<option value="%s"%s>%s</option>',
											esc_attr( $k ),
											selected( $status, $k, false ),
											esc_html( $label )
										);
									}
									?>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="event_start_datetime"><?php esc_html_e( 'Début (datetime)', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="event_start_datetime" id="event_start_datetime" type="datetime-local" class="regular-text"
									value="<?php echo esc_attr( $event_start_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Format simple : JJ/MM/AAAA + heure (stockage interne inchangé).', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="event_end_datetime"><?php esc_html_e( 'Fin (datetime)', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="event_end_datetime" id="event_end_datetime" type="datetime-local" class="regular-text"
									value="<?php echo esc_attr( $event_end_local ); ?>" />
							</td>
						</tr>
					</tbody>
				</table>
				</section>

				<section id="ufsc-editor-panel-organization" class="ufsc-editor-panel" data-ufsc-editor-panel="1" aria-labelledby="ufsc-editor-title-organization">
					<header class="ufsc-editor-panel__header">
						<span class="dashicons dashicons-location-alt" aria-hidden="true"></span>
						<div><h2 id="ufsc-editor-title-organization"><?php esc_html_e( 'Organisation de l’événement', 'ufsc-licence-competition' ); ?></h2><p><?php esc_html_e( 'Ajoutez le lieu, le déroulé et les informations pratiques visibles par les clubs.', 'ufsc-licence-competition' ); ?></p></div>
					</header>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="lieu_name"><?php esc_html_e( 'Lieu (nom salle / complexe)', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="lieu_name" id="lieu_name" type="text" class="regular-text" value="<?php echo esc_attr( $lieu_name ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – affiché aux clubs sur la page détail.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="lieu_address"><?php esc_html_e( 'Adresse complète', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<textarea name="lieu_address" id="lieu_address" class="large-text" rows="3"><?php echo esc_textarea( $lieu_address ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Optionnel – affichée aux clubs sur la page détail.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Photo événement', 'ufsc-licence-competition' ); ?></th>
							<td>
								<div class="ufsc-competition-photo-field">
									<input type="hidden" name="photo_evenement_id" id="ufsc_photo_evenement_id" value="<?php echo esc_attr( $photo_evenement_id ); ?>" />
									<div class="ufsc-competition-photo-preview" data-ufsc-photo-preview>
										<?php if ( $photo_evenement_url ) : ?>
											<img src="<?php echo esc_url( $photo_evenement_url ); ?>" alt="" />
										<?php endif; ?>
									</div>
									<p>
										<button type="button" class="button ufsc-photo-select" data-ufsc-photo-select><?php esc_html_e( 'Choisir une photo', 'ufsc-licence-competition' ); ?></button>
										<button type="button" class="button ufsc-photo-remove" data-ufsc-photo-remove <?php echo $photo_evenement_id ? '' : 'style="display:none;"'; ?>>
											<?php esc_html_e( 'Supprimer la photo', 'ufsc-licence-competition' ); ?>
										</button>
									</p>
									<p class="description"><?php esc_html_e( 'Optionnel – image uniquement (JPEG/PNG/WebP). Les PDF sont refusés.', 'ufsc-licence-competition' ); ?></p>
								</div>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="weighin_start"><?php esc_html_e( 'Pesée – début', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="weighin_start" id="weighin_start" type="datetime-local" class="regular-text" value="<?php echo esc_attr( $weighin_start_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – horaire de début de la pesée.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="weighin_end"><?php esc_html_e( 'Pesée – fin', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="weighin_end" id="weighin_end" type="datetime-local" class="regular-text" value="<?php echo esc_attr( $weighin_end_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – horaire de fin de la pesée.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="briefing_time"><?php esc_html_e( 'Briefing', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="briefing_time" id="briefing_time" type="datetime-local" class="regular-text" value="<?php echo esc_attr( $briefing_time_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – horaire de briefing.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="fights_start"><?php esc_html_e( 'Début combats', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="fights_start" id="fights_start" type="datetime-local" class="regular-text" value="<?php echo esc_attr( $fights_start_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – horaire de début des combats.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="event_end_estimated"><?php esc_html_e( 'Fin prévisionnelle', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="event_end_estimated" id="event_end_estimated" type="datetime-local" class="regular-text" value="<?php echo esc_attr( $event_end_estimated_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – fin prévisionnelle de l’événement.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="registration_deadline"><?php esc_html_e( 'Date limite d’inscription', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="registration_deadline" id="registration_deadline" type="datetime-local" class="regular-text" value="<?php echo esc_attr( $registration_deadline_local ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – date/heure limite des inscriptions.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="organizer_contact_name"><?php esc_html_e( 'Contact organisateur (nom)', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="organizer_contact_name" id="organizer_contact_name" type="text" class="regular-text" value="<?php echo esc_attr( $organizer_contact_name ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – affiché aux clubs sur la page détail.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="organizer_phone"><?php esc_html_e( 'Contact organisateur (téléphone)', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="organizer_phone" id="organizer_phone" type="text" class="regular-text" value="<?php echo esc_attr( $organizer_phone ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – affiché aux clubs sur la page détail.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="organizer_email"><?php esc_html_e( 'Contact organisateur (email)', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<input name="organizer_email" id="organizer_email" type="email" class="regular-text" value="<?php echo esc_attr( $organizer_email ); ?>" />
								<p class="description"><?php esc_html_e( 'Optionnel – affiché aux clubs sur la page détail.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="notes_club_format"><?php esc_html_e( 'Format d’affichage de la note club', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<select name="notes_club_format" id="notes_club_format" class="regular-text">
									<option value="auto" <?php selected( $notes_club_format, 'auto' ); ?>><?php esc_html_e( 'Auto – mise en page intelligente recommandée', 'ufsc-licence-competition' ); ?></option>
									<option value="html" <?php selected( $notes_club_format, 'html' ); ?>><?php esc_html_e( 'HTML sécurisé – pour une note personnalisée avec balises autorisées', 'ufsc-licence-competition' ); ?></option>
									<option value="plain" <?php selected( $notes_club_format, 'plain' ); ?>><?php esc_html_e( 'Texte brut – affichage simple', 'ufsc-licence-competition' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Le mode Auto transforme un texte simple en fiche lisible côté clubs. Le mode HTML sécurisé est réservé aux administrateurs avancés.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="club_notes"><?php esc_html_e( 'Notes clubs', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<textarea name="club_notes" id="club_notes" class="large-text" rows="4"><?php echo esc_textarea( $club_notes ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Optionnel – message affiché sur la page détail.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				</section>

				<section id="ufsc-editor-panel-access" class="ufsc-editor-panel" data-ufsc-editor-panel="2" aria-labelledby="ufsc-editor-title-access">
					<header class="ufsc-editor-panel__header">
						<span class="dashicons dashicons-groups" aria-hidden="true"></span>
						<div><h2 id="ufsc-editor-title-access"><?php esc_html_e( 'Accès et éligibilité', 'ufsc-licence-competition' ); ?></h2><p><?php esc_html_e( 'Définissez qui peut consulter la compétition et inscrire des participants. Les administrateurs conservent toujours l’accès total.', 'ufsc-licence-competition' ); ?></p></div>
					</header>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
                            <th scope="row"><label for="ufsc_admin_regions">Territoires administrateurs</label></th>
                            <td>
                                <?php
                                $admin_regions = (array) ( $event_meta['administrative_regions'] ?? array() );
                                $scope_regions = function_exists( 'ufsc_lc_current_user_allowed_regions' ) ? ufsc_lc_current_user_allowed_regions() : array();
                                if ( null === $scope_regions || ! $is_edit ) :
                                    $choices = null === $scope_regions ? array_values( $regions_for_select ) : $scope_regions;
                                    if ( function_exists( 'ufsc_get_regions' ) && null === $scope_regions ) { $choices = array_merge( $choices, array_values( (array) ufsc_get_regions() ) ); }
                                    $choices = array_unique( array_merge( $choices, $admin_regions ) );
                                ?>
                                <select id="ufsc_admin_regions" name="administrative_regions[]" multiple size="6">
                                    <?php foreach ( $choices as $region ) : if ( ! is_string( $region ) ) { continue; } ?>
                                    <option value="<?php echo esc_attr( $region ); ?>" <?php selected( in_array( $region, $admin_regions, true ) ); ?>><?php echo esc_html( $region ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php else : ?>
                                    <p><?php echo esc_html( implode( ', ', $admin_regions ) ?: 'Territoire historique' ); ?></p>
                                <?php endif; ?>
                                <p class="description">Droits de gestion uniquement. Une ouverture nationale des inscriptions ne modifie pas ces droits. Sans territoire, la gestion est réservée au national.</p>
                            </td>
                        </tr>
						<tr>
							<th scope="row"><label for="access_mode"><?php esc_html_e( 'Mode d’accès clubs', 'ufsc-licence-competition' ); ?></label></th>
							<td>
								<select name="access_mode" id="access_mode">
									<option value="affiliated" <?php selected( $access_mode, 'affiliated' ); ?>>
										<?php esc_html_e( 'National — tous les clubs affiliés (métropole et DROM-COM)', 'ufsc-licence-competition' ); ?>
									</option>
									<?php if ( $show_all_clubs_mode ) : ?>
										<option value="all_clubs" <?php selected( $access_mode, 'all_clubs' ); ?>>
											<?php esc_html_e( 'Tous les clubs (même non affiliés)', 'ufsc-licence-competition' ); ?>
										</option>
									<?php endif; ?>
									<option value="clubs" <?php selected( $access_mode, 'clubs' ); ?>>
										<?php esc_html_e( 'Seulement certains clubs', 'ufsc-licence-competition' ); ?>
									</option>
									<option value="regions" <?php selected( $access_mode, 'regions' ); ?>>
										<?php esc_html_e( 'Par région', 'ufsc-licence-competition' ); ?>
									</option>
									<option value="disciplines" <?php selected( $access_mode, 'disciplines' ); ?>>
										<?php esc_html_e( 'Par discipline', 'ufsc-licence-competition' ); ?>
									</option>
									<option value="region_discipline" <?php selected( $access_mode, 'region_discipline' ); ?>>
										<?php esc_html_e( 'Par région + discipline (AND)', 'ufsc-licence-competition' ); ?>
									</option>
								</select>
								<p class="description"><?php esc_html_e( 'Appliqué aux inscriptions et à la lecture lorsque l’accès public n’est pas activé.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Régions autorisées à participer', 'ufsc-licence-competition' ); ?></th>
							<td>
								<select name="allowed_regions[]" multiple="multiple" class="regular-text" size="6">
									<?php foreach ( $regions_for_select as $region_key => $region_label ) : ?>
										<?php $selected = in_array( $region_key, $allowed_region_keys, true ); ?>
										<option value="<?php echo esc_attr( $region_label ); ?>" <?php selected( $selected ); ?>>
											<?php echo esc_html( $region_label ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Utilisé lorsque le mode d’accès est basé sur les régions.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Disciplines autorisées', 'ufsc-licence-competition' ); ?></th>
							<td>
								<select name="allowed_disciplines[]" multiple="multiple" class="regular-text" size="6">
									<?php foreach ( $disciplines as $discipline_key => $discipline_label ) : ?>
										<option value="<?php echo esc_attr( $discipline_key ); ?>" <?php selected( in_array( $discipline_key, $allowed_disciplines, true ) ); ?>>
											<?php echo esc_html( $discipline_label ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Utilisé lorsque le mode d’accès est basé sur les disciplines.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Clubs autorisés', 'ufsc-licence-competition' ); ?></th>
							<td>
								<select name="allowed_club_ids[]" multiple="multiple" class="regular-text" size="8">
									<?php foreach ( $club_select as $club_id => $club_label ) : ?>
										<option value="<?php echo esc_attr( (int) $club_id ); ?>" <?php selected( in_array( (int) $club_id, $allowed_club_ids, true ) ); ?>>
											<?php echo esc_html( $club_label ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Utilisé lorsque le mode d’accès est “certains clubs”.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Options lecture', 'ufsc-licence-competition' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="public_read" value="1" <?php checked( $public_read ); ?> />
									<?php esc_html_e( 'Accès public (lecture seule)', 'ufsc-licence-competition' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Affiche les événements ouverts ou clôturés dans le calendrier public, indépendamment de la région. Les inscriptions restent soumises aux règles ci-dessus.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Conditions inscriptions', 'ufsc-licence-competition' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="require_logged_in_club" value="1" <?php checked( $require_logged_in_club ); ?> />
									<?php esc_html_e( 'Exiger un club connecté', 'ufsc-licence-competition' ); ?>
								</label><br />
								<label>
									<input type="checkbox" name="require_affiliated" value="1" <?php checked( $require_affiliated ); ?> />
									<?php esc_html_e( 'Exiger un club affilié', 'ufsc-licence-competition' ); ?>
								</label><br />
								<label>
									<input type="checkbox" name="require_valid_license" value="1" <?php checked( $require_valid_license ); ?> />
									<?php esc_html_e( 'Exiger une licence valide', 'ufsc-licence-competition' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Appliqué avant la création ou la validation d’une inscription.', 'ufsc-licence-competition' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				</section>

				<section id="ufsc-editor-panel-review" class="ufsc-editor-panel" data-ufsc-editor-panel="3" aria-labelledby="ufsc-editor-title-review">
					<header class="ufsc-editor-panel__header">
						<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<div><h2 id="ufsc-editor-title-review"><?php esc_html_e( 'Vérification avant enregistrement', 'ufsc-licence-competition' ); ?></h2><p><?php esc_html_e( 'Relisez les informations clés. Vous pouvez revenir à chaque étape sans perdre vos saisies.', 'ufsc-licence-competition' ); ?></p></div>
					</header>
					<div class="ufsc-editor-review" data-ufsc-editor-review>
						<div><span><?php esc_html_e( 'Compétition', 'ufsc-licence-competition' ); ?></span><strong data-ufsc-review-name><?php echo esc_html( $name ? $name : __( 'À renseigner', 'ufsc-licence-competition' ) ); ?></strong></div>
						<div><span><?php esc_html_e( 'Discipline', 'ufsc-licence-competition' ); ?></span><strong data-ufsc-review-discipline><?php echo esc_html( $discipline ? $discipline : __( 'Non définie', 'ufsc-licence-competition' ) ); ?></strong></div>
						<div><span><?php esc_html_e( 'Début', 'ufsc-licence-competition' ); ?></span><strong data-ufsc-review-date><?php echo esc_html( $event_start_local ? $event_start_local : __( 'Non défini', 'ufsc-licence-competition' ) ); ?></strong></div>
						<div><span><?php esc_html_e( 'Statut', 'ufsc-licence-competition' ); ?></span><strong data-ufsc-review-status><?php echo esc_html( $status ); ?></strong></div>
					</div>

					<h3><?php esc_html_e( 'Aperçu des règles d’accès', 'ufsc-licence-competition' ); ?></h3>
				<?php if ( $clubs_mode_empty_warning ) : ?>
					<div class="notice notice-warning inline">
						<p><?php esc_html_e( 'Mode “clubs sélectionnés” sans club : accès refusé pour tous (hors administrateurs).', 'ufsc-licence-competition' ); ?></p>
					</div>
				<?php endif; ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Mode', 'ufsc-licence-competition' ); ?></th>
							<td><?php echo esc_html( $preview_mode_label ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Nombre de régions sélectionnées', 'ufsc-licence-competition' ); ?></th>
							<td><?php echo esc_html( (string) $preview_regions_count ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Nombre de clubs sélectionnés', 'ufsc-licence-competition' ); ?></th>
							<td><?php echo esc_html( (string) $preview_clubs_count ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Condition affiliation', 'ufsc-licence-competition' ); ?></th>
							<td><?php echo esc_html( $preview_affiliation_label ); ?></td>
						</tr>
					</tbody>
				</table>

					<div class="ufsc-editor-submit">
						<p><strong><?php esc_html_e( 'Prêt à enregistrer ?', 'ufsc-licence-competition' ); ?></strong><br /><span><?php esc_html_e( 'L’enregistrement utilise les mêmes contrôles et règles métier que précédemment.', 'ufsc-licence-competition' ); ?></span></p>
						<?php submit_button( $is_edit ? __( 'Mettre à jour la compétition', 'ufsc-licence-competition' ) : __( 'Créer la compétition', 'ufsc-licence-competition' ), 'primary button-hero', 'submit', false ); ?>
					</div>
				</section>

				<div class="ufsc-editor-actions" data-ufsc-editor-actions>
					<button type="button" class="button" data-ufsc-editor-previous>&larr; <?php esc_html_e( 'Étape précédente', 'ufsc-licence-competition' ); ?></button>
					<span data-ufsc-editor-position><?php esc_html_e( 'Étape 1 sur 4', 'ufsc-licence-competition' ); ?></span>
					<button type="button" class="button button-primary" data-ufsc-editor-next><?php esc_html_e( 'Continuer', 'ufsc-licence-competition' ); ?> &rarr;</button>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Bulk actions: admin-post handler with nonce + capability.
	 */
	public function handle_bulk_actions() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		if ( empty( $_REQUEST['_wpnonce'] ) ) {
			$this->redirect_notice( 'invalid' );
		}

		$nonce_action = 'bulk-ufsc-competitions';
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), $nonce_action ) ) {
			$this->redirect_notice( 'invalid' );
		}

		$action = '';
		if ( isset( $_REQUEST['ufsc_bulk_action'] ) && '-1' !== $_REQUEST['ufsc_bulk_action'] ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['ufsc_bulk_action'] ) );
		}
		if ( isset( $_REQUEST['ufsc_bulk_action2'] ) && '-1' !== $_REQUEST['ufsc_bulk_action2'] ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['ufsc_bulk_action2'] ) );
		}
		if ( empty( $action ) ) {
			$this->redirect_notice( 'invalid' );
		}

		$ids = array();
		if ( ! empty( $_REQUEST['ids'] ) && is_array( $_REQUEST['ids'] ) ) {
			$ids = array_map( 'absint', wp_unslash( $_REQUEST['ids'] ) );
		} elseif ( ! empty( $_REQUEST['id'] ) ) {
			$ids = array( absint( wp_unslash( $_REQUEST['id'] ) ) );
		}
		$ids = array_filter( $ids );

		if ( empty( $ids ) || ! $this->repository ) {
			$this->redirect_notice( 'invalid' );
		}

		if ( in_array( $action, array( 'make_public', 'make_private' ), true ) ) {
			if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->redirect_notice( 'invalid' );
			}
			$ids = array_unique( $ids );
			// Validate the full selection before making any change.
			foreach ( $ids as $id ) {
				$this->repository->assert_competition_in_scope( $id );
				$item = $this->repository->get( $id );
				if ( ! $item || ! in_array( (string) $item->status, array( 'draft', 'open', 'closed' ), true ) || ! CompetitionMeta::has_rules( $id ) ) {
					$this->redirect_notice( 'visibility_invalid' );
				}
			}
			$public = 'make_public' === $action;
			foreach ( $ids as $id ) {
				$meta = CompetitionMeta::get( $id );
				if ( (bool) $meta['public_read'] === $public ) { continue; }
				$meta['public_read'] = $public;
				if ( ! CompetitionMeta::save( $id, $meta ) || (bool) CompetitionMeta::get( $id )['public_read'] !== $public ) {
					$this->redirect_notice( 'visibility_partial' );
				}
			}
			$this->redirect_notice( 'visibility_saved' );
		}

		foreach ( $ids as $id ) {
			if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->repository->assert_competition_in_scope( $id );
			}
			if ( 'trash' === $action && method_exists( $this->repository, 'trash' ) ) {
				$this->repository->trash( $id );
			} elseif ( 'restore' === $action && method_exists( $this->repository, 'restore' ) ) {
				$this->repository->restore( $id );
			} elseif ( 'delete' === $action && method_exists( $this->repository, 'delete' ) ) {
				( new CompetitionSafetyService() )->log_blocked_action( $id, 'bulk_delete_competition', 'bulk_permanent_delete_disabled', array( 'ids' => $ids ) );
				$this->redirect_notice( 'production_delete_blocked' );
			} elseif ( 'archive' === $action && method_exists( $this->repository, 'archive' ) ) {
				$this->repository->archive( $id );
			} elseif ( 'unarchive' === $action && method_exists( $this->repository, 'unarchive' ) ) {
				$this->repository->unarchive( $id );
			}
		}

		$redirect_args = array( 'page' => Menu::MENU_SLUG, 'ufsc_notice' => 'saved' );
		if ( isset( $_REQUEST['ufsc_view'] ) ) {
			$redirect_args['ufsc_view'] = sanitize_key( wp_unslash( $_REQUEST['ufsc_view'] ) );
		}
		if ( isset( $_REQUEST['s'] ) ) {
			$redirect_args['s'] = sanitize_text_field( wp_unslash( $_REQUEST['s'] ) );
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * AJAX: get club snapshot.
	 */
	public function ajax_get_club() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
			wp_send_json_error( 'forbidden', 403 );
		}

		check_ajax_referer( 'ufsc_get_club', 'nonce' );

		$club_id = isset( $_POST['club_id'] ) ? absint( wp_unslash( $_POST['club_id'] ) ) : 0;
		if ( ! $club_id ) {
			wp_send_json_error( 'missing', 400 );
		}

		if ( ! $this->club_repository || ! method_exists( $this->club_repository, 'get' ) ) {
			wp_send_json_error( 'club_repo_missing', 500 );
		}

		$club = $this->club_repository->get( $club_id );
		if ( ! $club ) {
			wp_send_json_error( 'not_found', 404 );
		}

		if ( function_exists( 'ufsc_lc_current_user_can_access_club' ) && ! ufsc_lc_current_user_can_access_club( $club_id ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}

		wp_send_json_success(
			array(
				'id'     => (int) ( $club->id ?? 0 ),
				'nom'    => sanitize_text_field( $club->nom ?? '' ),
				'region' => sanitize_text_field( $club->region ?? '' ),
			)
		);
	}

	/**
	 * Handlers (admin-post)
	 */
	public function handle_save() {
		$competition_id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$can_save = $competition_id
			? \UFSC\Competitions\Capabilities::user_can_edit()
			: \UFSC\Competitions\Capabilities::user_can_create();
		if ( ! $can_save ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'ufsc_competitions_save_competition' );

		if ( ! $this->repository || ! method_exists( $this->repository, 'save' ) ) {
			$this->redirect_notice( 'invalid' );
		}

		$raw_discipline = isset( $_POST['discipline'] ) ? sanitize_text_field( wp_unslash( $_POST['discipline'] ) ) : '';
		$raw_type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';

		if ( $competition_id && method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
			$this->repository->assert_competition_in_scope( $competition_id );
		}

		$data = array(
			'id'                  => $competition_id,
			'name'                => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'discipline'           => $this->normalize_discipline_value( $raw_discipline ),
			'type'                => $this->normalize_type_value( $raw_type ),
			'season'              => isset( $_POST['season'] ) ? sanitize_text_field( wp_unslash( $_POST['season'] ) ) : '',
			'status'              => isset( $_POST['status'] ) ? sanitize_text_field( wp_unslash( $_POST['status'] ) ) : '',
			'event_start_datetime' => $this->to_sql_datetime_from_request( 'event_start_datetime' ),
			'event_end_datetime'   => $this->to_sql_datetime_from_request( 'event_end_datetime' ),
		);

		$allowed_regions = isset( $_POST['allowed_regions'] ) ? wp_unslash( $_POST['allowed_regions'] ) : array();
		$allowed_regions_keys = array();
		if ( function_exists( 'ufsc_lc_normalize_region_key' ) ) {
			foreach ( (array) $allowed_regions as $region_label ) {
				$key = ufsc_lc_normalize_region_key( $region_label );
				if ( '' !== $key && ! in_array( $key, $allowed_regions_keys, true ) ) {
					$allowed_regions_keys[] = $key;
				}
			}
		}
        $current_allowed_regions = function_exists( 'ufsc_lc_current_user_allowed_regions' ) ? ufsc_lc_current_user_allowed_regions() : array();
        $old_meta = CompetitionMeta::get( $competition_id );
        $administrative_regions = isset( $_POST['administrative_regions'] ) && is_array( $_POST['administrative_regions'] )
            ? array_values( array_unique( array_filter( array_map( 'sanitize_text_field', array_filter( wp_unslash( $_POST['administrative_regions'] ), 'is_string' ) ) ) ) )
            : array();
        if ( is_array( $current_allowed_regions ) ) {
            if ( ! $current_allowed_regions ) { wp_die( 'Aucun territoire attribué.', '', array( 'response' => 403 ) ); }
            if ( $competition_id ) {
                $administrative_regions = (array) ( $old_meta['administrative_regions'] ?? array() );
            } else {
                if ( ! $administrative_regions ) { wp_die( 'Sélectionnez un territoire administrateur.', '', array( 'response' => 400 ) ); }
                foreach ( $administrative_regions as $region ) {
                    if ( ! function_exists( 'ufsc_lc_user_can_access_region' ) || ! ufsc_lc_user_can_access_region( $region ) ) {
                        wp_die( 'Territoire administrateur hors périmètre.', '', array( 'response' => 403 ) );
                    }
                }
            }
        }
        // Participant regions are independent of administrative ownership.

		$allowed_formats   = array( 'auto', 'html', 'plain' );
		$notes_club_format = isset( $_POST['notes_club_format'] ) ? sanitize_key( wp_unslash( $_POST['notes_club_format'] ) ) : 'auto';
		if ( ! in_array( $notes_club_format, $allowed_formats, true ) ) {
			$notes_club_format = 'auto';
		}

		$saved_id = $this->repository->save( $data );
		if ( $saved_id ) {
			CompetitionMeta::save(
				(int) $saved_id,
				array(
					'lieu_name'             => isset( $_POST['lieu_name'] ) ? wp_unslash( $_POST['lieu_name'] ) : '',
					'lieu_address'          => isset( $_POST['lieu_address'] ) ? wp_unslash( $_POST['lieu_address'] ) : '',
					'photo_evenement_id'    => isset( $_POST['photo_evenement_id'] ) ? absint( wp_unslash( $_POST['photo_evenement_id'] ) ) : 0,
					'weighin_start'         => $this->to_sql_datetime_from_request( 'weighin_start' ),
					'weighin_end'           => $this->to_sql_datetime_from_request( 'weighin_end' ),
					'briefing_time'         => $this->to_sql_datetime_from_request( 'briefing_time' ),
					'fights_start'          => $this->to_sql_datetime_from_request( 'fights_start' ),
					'event_end_estimated'   => $this->to_sql_datetime_from_request( 'event_end_estimated' ),
					'registration_deadline' => $this->to_sql_datetime_from_request( 'registration_deadline' ),
					'organizer_contact_name' => isset( $_POST['organizer_contact_name'] ) ? wp_unslash( $_POST['organizer_contact_name'] ) : '',
					'organizer_phone'       => isset( $_POST['organizer_phone'] ) ? wp_unslash( $_POST['organizer_phone'] ) : '',
					'organizer_email'       => isset( $_POST['organizer_email'] ) ? wp_unslash( $_POST['organizer_email'] ) : '',
					'club_notes'            => isset( $_POST['club_notes'] ) ? wp_unslash( $_POST['club_notes'] ) : '',
					'notes_club_format'     => $notes_club_format,
					'access_mode'           => isset( $_POST['access_mode'] ) ? wp_unslash( $_POST['access_mode'] ) : '',
					'administrative_regions' => $administrative_regions,
					'allowed_regions'       => $allowed_regions,
					'allowed_regions_keys'  => $allowed_regions_keys,
					'allowed_disciplines'   => isset( $_POST['allowed_disciplines'] ) ? wp_unslash( $_POST['allowed_disciplines'] ) : array(),
					'allowed_club_ids'      => isset( $_POST['allowed_club_ids'] ) ? wp_unslash( $_POST['allowed_club_ids'] ) : array(),
					'public_read'           => isset( $_POST['public_read'] ),
					'require_affiliated'    => isset( $_POST['require_affiliated'] ),
					'require_logged_in_club' => isset( $_POST['require_logged_in_club'] ),
					'require_valid_license' => isset( $_POST['require_valid_license'] ),
				)
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => Menu::MENU_SLUG,
					'ufsc_notice' => $saved_id ? 'saved' : 'invalid',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_trash() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ufsc_competitions_trash_competition_' . $id );

		if ( $id && $this->repository && method_exists( $this->repository, 'trash' ) ) {
			$old_competition = $this->repository->get( $id, true );
			if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->repository->assert_competition_in_scope( $id );
			}
			$this->repository->trash( $id );
			( new LogService() )->audit( 'competition_trashed', $id, 'competition', $id, array( 'old_payload' => $old_competition ) );
		}

		$this->redirect_notice( 'saved' );
	}

	public function handle_restore() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ufsc_competitions_restore_competition_' . $id );

		if ( $id && $this->repository && method_exists( $this->repository, 'restore' ) ) {
			$old_competition = $this->repository->get( $id, true );
			if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->repository->assert_competition_in_scope( $id );
			}
			$this->repository->restore( $id );
			( new LogService() )->audit( 'competition_restored', $id, 'competition', $id, array( 'old_payload' => $old_competition ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => Menu::MENU_SLUG,
					'ufsc_view'   => 'trash',
					'ufsc_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_delete() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_permanently_delete() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ufsc_competitions_delete_competition_' . $id );
		if ( empty( $_GET['confirm_permanent_delete'] ) || '1' !== (string) wp_unslash( $_GET['confirm_permanent_delete'] ) ) {
			( new LogService() )->audit( 'sensitive_action_blocked', $id, 'competition', $id, array( 'reason' => 'missing_permanent_delete_confirmation' ) );
			$this->redirect_notice( 'permanent_delete_confirmation_required' );
		}

		if ( $id && $this->repository && method_exists( $this->repository, 'delete' ) ) {
			$old_competition = $this->repository->get( $id, true );
			$safety_summary = ( new CompetitionSafetyService() )->get_protection_summary( $id );
			if ( ! empty( $safety_summary['is_real_data'] ) && ( empty( $_GET['confirm_real_data_delete'] ) || 'SUPPRIMER-DEFINITIVEMENT' !== (string) wp_unslash( $_GET['confirm_real_data_delete'] ) ) ) {
				( new CompetitionSafetyService() )->log_blocked_action( $id, 'delete_competition', 'missing_real_data_delete_confirmation', $safety_summary );
				$this->redirect_notice( 'production_delete_blocked' );
			}
			$snapshot_id = class_exists( GenerationSnapshotService::class ) ? ( new GenerationSnapshotService() )->create_snapshot( $id, 'before_competition_permanent_delete', array( 'safety_summary' => $safety_summary ) ) : '';
			if ( '' === $snapshot_id ) {
				( new CompetitionSafetyService() )->log_blocked_action( $id, 'delete_competition', 'snapshot_failed_before_delete', $safety_summary );
				$this->redirect_notice( 'production_delete_blocked' );
			}
			if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->repository->assert_competition_in_scope( $id );
			}
			$this->repository->delete( $id );
			( new LogService() )->audit( 'competition_deleted_permanently', $id, 'competition', $id, array( 'old_payload' => $old_competition, 'snapshot_id' => $snapshot_id, 'safety_summary' => $safety_summary ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => Menu::MENU_SLUG,
					'ufsc_view'   => 'trash',
					'ufsc_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function normalize_discipline_value( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		if ( class_exists( DisciplineRegistry::class ) ) {
			$normalized = DisciplineRegistry::normalize( $value );
			$choices = DisciplineRegistry::get_disciplines();
			if ( $normalized && isset( $choices[ $normalized ] ) ) {
				return $normalized;
			}
		}

		return $value;
	}

	private function normalize_type_value( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		$normalized = CompetitionFilters::normalize_type_key( $value );
		$choices = CompetitionFilters::get_type_choices();
		if ( $normalized && isset( $choices[ $normalized ] ) ) {
			return $normalized;
		}

		return $value;
	}

	private function to_datetime_local_value( string $sql_datetime ): string {
		$sql_datetime = trim( $sql_datetime );
		if ( '' === $sql_datetime ) {
			return '';
		}

		$sql_datetime = str_replace( ' ', 'T', $sql_datetime );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $sql_datetime ) ) {
			return substr( $sql_datetime, 0, 16 );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $sql_datetime ) ) {
			return $sql_datetime;
		}

		return '';
	}

	private function to_sql_datetime_from_request( string $field ): string {
		$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		if ( '' === $value ) {
			return '';
		}

		$value = str_replace( 'T', ' ', $value );
		if ( class_exists( '\\UFSC\\Competitions\\Services\\DateTimeInputAdapter' ) ) {
			return \UFSC\Competitions\Services\DateTimeInputAdapter::normalize_sql_datetime( $value );
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
			$value .= ':00';
		}

		return $value;
	}

	public function handle_archive() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ufsc_competitions_archive_competition_' . $id );

		if ( $id && $this->repository && method_exists( $this->repository, 'archive' ) ) {
			if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->repository->assert_competition_in_scope( $id );
			}
			$this->repository->archive( $id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => Menu::MENU_SLUG,
					'ufsc_view'   => 'archived',
					'ufsc_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_unarchive() {
		if ( ! \UFSC\Competitions\Capabilities::user_can_edit() ) {
			wp_die( esc_html__( 'Accès refusé.', 'ufsc-licence-competition' ), '', array( 'response' => 403 ) );
		}

		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'ufsc_competitions_unarchive_competition_' . $id );

		if ( $id && $this->repository && method_exists( $this->repository, 'unarchive' ) ) {
			if ( method_exists( $this->repository, 'assert_competition_in_scope' ) ) {
				$this->repository->assert_competition_in_scope( $id );
			}
			$this->repository->unarchive( $id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => Menu::MENU_SLUG,
					'ufsc_view'   => 'all',
					'ufsc_notice' => 'saved',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function render_notice( $notice ) {
		if ( ! $notice ) {
			return;
		}

		$map = array(
			'visibility_saved' => array( 'success', __( 'Visibilité mise à jour. Les règles d’inscription sont conservées.', 'ufsc-licence-competition' ) ),
			'visibility_invalid' => array( 'error', __( 'Sélection invalide : vérifiez les statuts et les règles d’accès des compétitions. Aucune visibilité modifiée.', 'ufsc-licence-competition' ) ),
			'visibility_partial' => array( 'error', __( 'Mise à jour interrompue. Vérifiez la colonne Visibilité avant de réessayer.', 'ufsc-licence-competition' ) ),
			'saved'     => array( 'success', __( 'Sauvegardé.', 'ufsc-licence-competition' ) ),
			'invalid'   => array( 'error', __( 'Données invalides.', 'ufsc-licence-competition' ) ),
			'not_found' => array( 'error', __( 'Élément introuvable.', 'ufsc-licence-competition' ) ),
			'pdf_no_entries' => array( 'warning', __( 'Aucune inscription approuvée à exporter pour cette compétition.', 'ufsc-licence-competition' ) ),
			'pdf_generation_failed' => array( 'error', __( 'Impossible de générer le PDF pour le moment. Utilisez la page “Impression” comme fallback immédiat.', 'ufsc-licence-competition' ) ),
				'permanent_delete_confirmation_required' => array( 'error', __( 'Suppression définitive protégée : confirmation forte requise.', 'ufsc-licence-competition' ) ),
			'production_delete_blocked' => array( 'error', __( 'Suppression définitive bloquée : données réelles détectées ou snapshot de sécurité impossible. Aucune donnée n’a été supprimée.', 'ufsc-licence-competition' ) ),
		);

		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}

		$type = $map[ $notice ][0];
		$msg  = $map[ $notice ][1];

		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}

	private function redirect_notice( $notice ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => Menu::MENU_SLUG,
					'ufsc_notice' => sanitize_key( $notice ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
