<?php

namespace UFSC\Competitions\Front\Shortcodes;

use UFSC\Competitions\Access\CompetitionAccess;
use UFSC\Competitions\Front\Front;
use UFSC\Competitions\Front\Repositories\CompetitionReadRepository;
use UFSC\Competitions\Services\CompetitionFilters;
use UFSC\Competitions\Services\DateTimeDisplay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CompetitionDetailsShortcode {
	public function register(): void {
		add_shortcode( 'ufsc_competition', array( $this, 'render' ) );
	}

	public function render( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'id'            => '',
				'require_login' => 0,
				'require_club'  => 0,
			),
			$atts,
			'ufsc_competition'
		);

		$id = absint( $atts['id'] );
		if ( ! $id ) {
			$request_id = Front::get_competition_id_from_request();
			$id         = $request_id ? $request_id : 0;
		}

		if ( ! $id ) {
			return $this->render_notice( esc_html__( 'Aucune compétition sélectionnée.', 'ufsc-licence-competition' ) );
		}

		$repository  = new CompetitionReadRepository();
		$competition = $repository->get( $id );

		if ( ! $competition ) {
			return $this->render_notice( esc_html__( 'Compétition introuvable.', 'ufsc-licence-competition' ) );
		}

		// Anonymous public detail uses only explicitly published public events.
		if ( ! is_user_logged_in() && ( (int) $atts['require_login'] === 1 || (int) $atts['require_club'] === 1 ||
			! in_array( (string) $competition->status, array( 'open', 'closed' ), true ) ||
			empty( \UFSC\Competitions\Services\CompetitionMeta::get( $id )['public_read'] ) ) ) {
			return $this->render_notice( esc_html__( 'Cette compétition n’est pas accessible publiquement.', 'ufsc-licence-competition' ) );
		}

		$access      = new CompetitionAccess();
		$user_id     = is_user_logged_in() ? (int) get_current_user_id() : 0;
		$club_id     = function_exists( 'ufsc_lc_get_current_club_id' ) ? (int) ufsc_lc_get_current_club_id( $user_id ) : 0;
		$view_result = $access->can_view_competition( (int) $competition->id, $club_id, $user_id );

		if ( ! $view_result->can_view_details ) {
			if ( function_exists( 'ufsc_lc_render_access_denied_notice' ) ) {
				return (string) ufsc_lc_render_access_denied_notice( $view_result );
			}
			return $this->render_notice( $access->get_denied_message( $view_result ) );
		}

		ob_start();

		$info_rows   = array();
		$photo_html  = '';
		$photo_url   = '';
		$photo_id    = absint( $competition->photo_evenement_id ?? 0 );

		if ( $photo_id && function_exists( 'wp_attachment_is_image' ) && wp_attachment_is_image( $photo_id ) ) {
			$photo_html = wp_get_attachment_image( $photo_id, 'large', false, array( 'class' => 'ufsc-competition-photo' ) );
			$photo_url  = (string) wp_get_attachment_image_url( $photo_id, 'full' );
		}

		if ( ! empty( $competition->lieu_name ) ) {
			$info_rows[ __( 'Lieu', 'ufsc-licence-competition' ) ] = (string) $competition->lieu_name;
		}
		if ( ! empty( $competition->lieu_address ) ) {
			$info_rows[ __( 'Adresse', 'ufsc-licence-competition' ) ] = (string) $competition->lieu_address;
		}

		$weighin_start = (string) ( $competition->weighin_start ?? '' );
		$weighin_end   = (string) ( $competition->weighin_end ?? '' );

		$weighin_start = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $weighin_start, '', 'datetime' ) : $weighin_start;
		$weighin_end   = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $weighin_end, '', 'datetime' ) : $weighin_end;

		if ( $weighin_start || $weighin_end ) {
			$label = trim( $weighin_start . ( $weighin_end ? ' → ' . $weighin_end : '' ) );
			$info_rows[ __( 'Pesée', 'ufsc-licence-competition' ) ] = $label;
		}

		if ( ! empty( $competition->briefing_time ) ) {
			$briefing = (string) $competition->briefing_time;
			$briefing = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $briefing, $briefing, 'datetime' ) : $briefing;
			$info_rows[ __( 'Briefing', 'ufsc-licence-competition' ) ] = $briefing;
		}

		if ( ! empty( $competition->fights_start ) ) {
			$fights_start = (string) $competition->fights_start;
			$fights_start = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $fights_start, $fights_start, 'datetime' ) : $fights_start;
			$info_rows[ __( 'Début combats', 'ufsc-licence-competition' ) ] = $fights_start;
		}

		if ( ! empty( $competition->event_start_datetime ) ) {
			$event_start = (string) $competition->event_start_datetime;
			$event_start = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $event_start, $event_start, 'datetime' ) : $event_start;
			$info_rows[ __( 'Début événement', 'ufsc-licence-competition' ) ] = $event_start;
		}

		if ( ! empty( $competition->event_end_datetime ) ) {
			$event_end = (string) $competition->event_end_datetime;
			$event_end = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $event_end, $event_end, 'datetime' ) : $event_end;
			$info_rows[ __( 'Fin événement', 'ufsc-licence-competition' ) ] = $event_end;
		}

		if ( ! empty( $competition->event_end_estimated ) ) {
			$event_estimated = (string) $competition->event_end_estimated;
			$event_estimated = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $event_estimated, $event_estimated, 'datetime' ) : $event_estimated;
			$info_rows[ __( 'Fin prévisionnelle', 'ufsc-licence-competition' ) ] = $event_estimated;
		}

		$registration_deadline = '';
		if ( ! empty( $competition->registration_deadline ) ) {
			$registration_deadline = (string) $competition->registration_deadline;
			$registration_deadline = class_exists( DateTimeDisplay::class ) ? DateTimeDisplay::format( $registration_deadline, $registration_deadline, 'datetime' ) : $registration_deadline;
		}

		$contact_bits = array();
		if ( ! empty( $competition->organizer_contact_name ) ) {
			$contact_bits[] = (string) $competition->organizer_contact_name;
		}
		if ( ! empty( $competition->organizer_phone ) ) {
			$contact_bits[] = (string) $competition->organizer_phone;
		}
		if ( ! empty( $competition->organizer_email ) ) {
			$contact_bits[] = (string) $competition->organizer_email;
		}
		if ( $contact_bits && is_user_logged_in() ) {
			$info_rows[ __( 'Contact organisateur', 'ufsc-licence-competition' ) ] = implode( ' · ', $contact_bits );
		}

		$club_notes       = (string) ( $competition->club_notes ?? '' );
		$note_format      = ! empty( $competition->notes_club_format ) ? (string) $competition->notes_club_format : 'auto';
		$club_notes_html  = function_exists( 'ufsc_render_club_note' ) ? ufsc_render_club_note( $club_notes, $note_format ) : '';
		?>
		<div class="ufsc-competition-page">
			<div class="ufsc-competition-container">
				<div class="ufsc-competition-details">
					<section class="ufsc-competition-hero">
						<div class="ufsc-competition-hero__media">
							<?php if ( $photo_html ) : ?>
								<?php echo wp_kses_post( $photo_html ); ?>
							<?php endif; ?>
						</div>
						<div class="ufsc-competition-hero__content">
							<span class="ufsc-badge"><?php echo esc_html( CompetitionFilters::get_type_label( (string) ( $competition->type ?? '' ) ) ); ?></span>
							<h1><?php echo esc_html( (string) ( $competition->name ?? '' ) ); ?></h1>
							<p>
								<?php echo esc_html( CompetitionFilters::get_discipline_label( (string) ( $competition->discipline ?? '' ) ) ); ?>
								• <?php echo esc_html( (string) ( $competition->season ?? '' ) ); ?>
								<?php if ( ! empty( $competition->lieu_name ) ) : ?>• <?php echo esc_html( (string) $competition->lieu_name ); ?><?php endif; ?>
							</p>
							<div class="ufsc-competition-main">
						<span class="ufsc-pill"><?php echo esc_html( CompetitionFilters::get_discipline_label( (string) ( $competition->discipline ?? '' ) ) ); ?></span>
						<span class="ufsc-pill ufsc-pill--soft"><?php echo esc_html( CompetitionFilters::get_type_label( (string) ( $competition->type ?? '' ) ) ); ?></span>
						<span class="ufsc-pill ufsc-pill--soft"><?php echo esc_html( (string) ( $competition->season ?? '' ) ); ?></span>
						<span class="ufsc-status-badge ufsc-status-badge--<?php echo esc_attr( sanitize_key( (string) ( $competition->status ?? '' ) ) ); ?>">
							<?php echo esc_html( CompetitionFilters::get_status_label( (string) ( $competition->status ?? '' ) ) ); ?>
						</span>
					</div>
				</div>
			</section>



			<?php if ( $photo_url ) : ?>
				<section class="ufsc-event-poster-card">
					<div class="ufsc-event-poster-card__image">
						<img src="<?php echo esc_url( $photo_url ); ?>" alt="<?php echo esc_attr( sprintf( __( 'Affiche officielle - %s', 'ufsc-licence-competition' ), (string) ( $competition->name ?? '' ) ) ); ?>" loading="lazy" />
					</div>
					<div class="ufsc-event-poster-card__content">
						<span class="ufsc-event-poster-card__badge"><?php echo esc_html__( 'Affiche officielle', 'ufsc-licence-competition' ); ?></span>
						<h2><?php echo esc_html__( 'Affiche de l’événement', 'ufsc-licence-competition' ); ?></h2>
						<p><?php echo esc_html__( 'Consultez ou téléchargez l’affiche officielle de cette compétition.', 'ufsc-licence-competition' ); ?></p>
						<div class="ufsc-event-poster-card__actions">
							<a class="ufsc-event-poster-card__btn" href="<?php echo esc_url( $photo_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Voir l’affiche', 'ufsc-licence-competition' ); ?></a>
							<a class="ufsc-event-poster-card__btn ufsc-event-poster-card__btn--secondary" href="<?php echo esc_url( $photo_url ); ?>" download><?php echo esc_html__( 'Télécharger l’affiche', 'ufsc-licence-competition' ); ?></a>
						</div>
					</div>
				</section>
			<?php endif; ?>

			<?php if ( $registration_deadline ) : ?>
				<p class="ufsc-competition-deadline" style="color:#b32d2e;font-weight:600;">
					<?php echo esc_html__( '⚠️ Date limite d’inscription :', 'ufsc-licence-competition' ); ?>
					<?php echo esc_html( $registration_deadline ); ?>
				</p>
			<?php endif; ?>

			<?php if ( $info_rows ) : ?>
				<section class="ufsc-competition-section ufsc-competition-practical">
					<h2><?php echo esc_html__( 'Infos pratiques', 'ufsc-licence-competition' ); ?></h2>
					<div class="ufsc-practical-grid">
						<?php foreach ( $info_rows as $label => $value ) : ?>
							<div class="ufsc-practical-item"><strong><?php echo esc_html( $label ); ?></strong><span><?php echo esc_html( $value ); ?></span></div>
						<?php endforeach; ?>
					</div>
				</section>
			<?php endif; ?>

			<?php if ( is_user_logged_in() && '' !== $club_notes_html ) : ?>
				<section class="ufsc-competition-section ufsc-competition-section--notes">
					<?php echo wp_kses_post( $club_notes_html ); ?>
				</section>
			<?php endif; ?>

			<div class="ufsc-competition-grid ufsc-competition-grid--two">
					<section class="ufsc-info-card">
						<h3><?php echo esc_html__( 'Règlement & obligations', 'ufsc-licence-competition' ); ?></h3>
						<ul>
							<li><?php echo esc_html__( 'Passeport sportif obligatoire pour les compétitions fédérales (disponible dans la Boutique Club).', 'ufsc-licence-competition' ); ?></li>
							<li><?php echo esc_html__( 'Certificat médical requis selon l’engagement (Loisir / Assaut / Combat) conformément à la réglementation en vigueur.', 'ufsc-licence-competition' ); ?></li>
							<li><?php echo esc_html__( 'Autorisation parentale obligatoire pour les mineurs.', 'ufsc-licence-competition' ); ?></li>
							<li><?php echo esc_html__( 'Respect strict des catégories de poids et des catégories d’âge.', 'ufsc-licence-competition' ); ?></li>
						</ul>
					</section>

					<section class="ufsc-info-card">
						<h3><?php echo esc_html__( 'Documents utiles', 'ufsc-licence-competition' ); ?></h3>
						<ul class="ufsc-doc-links">
							<li>
								<a href="<?php echo esc_url( 'https://ufsc-france.fr/documents-clubs-a-telecharger/' ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html__( 'Documents clubs', 'ufsc-licence-competition' ); ?>
								</a>
							</li>
							<li>
								<a href="<?php echo esc_url( 'https://ufsc-france.fr/ufsc-reglements-sportifs-techniques-interieur/' ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html__( 'Règlements UFSC', 'ufsc-licence-competition' ); ?>
								</a>
							</li>
							<li>
								<a href="<?php echo esc_url( defined( 'UFSC_COMPETITION_WEIGHT_CATEGORIES_PDF_URL' ) ? UFSC_COMPETITION_WEIGHT_CATEGORIES_PDF_URL : 'https://ufsc-france.fr/wp-content/uploads/2026/04/AGES-CATEGORIES-DE-POIDS-TATAMI-SAISON-2025-2026-V2_2026.pdf' ); ?>" target="_blank" rel="noopener noreferrer">
									<?php echo esc_html__( 'Catégories de poids (PDF)', 'ufsc-licence-competition' ); ?>
								</a>
							</li>
						</ul>
					</section>
			</div>

			<?php if ( is_user_logged_in() ) { do_action( 'ufsc_competitions_front_after_details', $competition ); } ?>

			<section class="ufsc-competition-section ufsc-competition-registration">
				<h3><?php echo esc_html__( 'Inscrire votre club', 'ufsc-licence-competition' ); ?></h3>
				<p><?php echo esc_html__( 'Inscriptions clubs UFSC.', 'ufsc-licence-competition' ); ?></p>
				<p>
					<?php echo esc_html__( 'Pour toute information, contactez le secrétariat UFSC :', 'ufsc-licence-competition' ); ?>
					<a href="mailto:secretaire@ufsc-france.org">secretaire@ufsc-france.org</a>
					<?php echo esc_html__( 'ou via le formulaire de contact.', 'ufsc-licence-competition' ); ?>
				</p>

				<?php
				$register_result = $access->can_register( (int) $competition->id, $club_id, $user_id );
				if ( is_user_logged_in() && $register_result->can_register ) :
					do_action( 'ufsc_competitions_front_registration_box', $competition );
				else :
					?>
					<div class="ufsc-competition-entries-locked">
						<?php echo wp_kses_post( $this->render_restricted_notice( $register_result ) ); ?>
					</div>
				<?php endif; ?>
			</section>
				</div>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	private function render_notice( string $message ): string {
		return sprintf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	private function render_restricted_notice( $access_result ): string {
		if ( ! is_user_logged_in() ) {
			return '<div class="notice notice-info"><p>' . esc_html__( 'Les inscriptions sont réservées aux clubs autorisés. Connectez-vous pour vérifier votre éligibilité.', 'ufsc-licence-competition' ) . '</p><p><a class="button button-primary" href="' . esc_url( wp_login_url( Front::get_competition_details_url( Front::get_competition_id_from_request() ?: 0 ) ) ) . '">' . esc_html__( 'Se connecter', 'ufsc-licence-competition' ) . '</a></p></div>';
		}
		$message        = __( 'Inscriptions non disponibles pour votre club.', 'ufsc-licence-competition' );
		$reason_message = '';
		$list_url       = function_exists( 'ufsc_lc_get_competitions_list_url' ) ? ufsc_lc_get_competitions_list_url() : '';

		$buttons = array();
		if ( $list_url ) {
			$buttons[] = sprintf(
				'<a class="button" href="%s">%s</a>',
				esc_url( $list_url ),
				esc_html__( 'Retour à la liste', 'ufsc-licence-competition' )
			);
		}

		$reason_code = is_object( $access_result ) ? (string) ( $access_result->reason_code ?? '' ) : '';

		switch ( $reason_code ) {
			case 'club_not_allowed':
			case 'not_affiliated':
			case 'not_allowed_by_rule':
				$reason_message = __( 'Votre club n’est pas éligible pour cette compétition.', 'ufsc-licence-competition' );
				break;

			case 'club_not_linked':
			case 'club_not_resolved':
				$reason_message = __( 'Votre compte n’est pas rattaché à un club UFSC.', 'ufsc-licence-competition' );
				break;

			case 'region_mismatch':
				$reason_message = __( 'Compétition réservée à certaines régions.', 'ufsc-licence-competition' );
				break;

			case 'club_region_missing':
				$reason_message = __( 'Votre région club n’est pas renseignée.', 'ufsc-licence-competition' );
				break;

			case 'discipline_mismatch':
				$reason_message = __( 'Compétition réservée à certaines disciplines.', 'ufsc-licence-competition' );
				break;

			case 'registration_closed':
				$reason_message = __( 'Les inscriptions sont actuellement closes.', 'ufsc-licence-competition' );
				break;

			case 'invalid_license':
				$reason_message = __( 'Une licence valide est requise pour s’inscrire.', 'ufsc-licence-competition' );
				break;

			default:
				break;
		}

		if ( 'club_region_missing' === $reason_code ) {
			$buttons[] = sprintf(
				'<a class="button" href="%s">%s</a>',
				esc_url( 'mailto:secretariat@ufsc-france.org' ),
				esc_html__( 'Contacter l’administration UFSC', 'ufsc-licence-competition' )
			);
		}

		return sprintf(
			'<div class="notice notice-warning ufsc-access-restricted"><p>%s</p>%s%s</div>',
			esc_html( $message ),
			$reason_message ? '<p>' . esc_html( $reason_message ) . '</p>' : '',
			$buttons ? '<p>' . implode( ' ', $buttons ) . '</p>' : ''
		);
	}
}
