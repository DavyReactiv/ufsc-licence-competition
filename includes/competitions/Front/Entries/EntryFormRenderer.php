<?php

namespace UFSC\Competitions\Front\Entries;

use UFSC\Competitions\Access\AccessResult;
use UFSC\Competitions\Access\CompetitionAccess;
use UFSC\Competitions\Entries\EntriesWorkflow;
use UFSC\Competitions\Front\Front;
use UFSC\Competitions\Front\Repositories\EntryFrontRepository;
use UFSC\Competitions\Repositories\CategoryRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EntryFormRenderer {

	public static function render( array $context ): string {
		$competition              = $context['competition'] ?? null;
		$club_id                  = absint( $context['club_id'] ?? 0 );
		$entries                  = $context['entries'] ?? array();
		$editing_entry            = $context['editing_entry'] ?? null;
		$club_label               = (string) ( $context['club_label'] ?? '' );
		$registration_open        = (bool) ( $context['registration_open'] ?? true );
		$license_results          = $context['license_results'] ?? array();
		$selected_license         = $context['selected_license'] ?? null;
		$license_term             = (string) ( $context['license_term'] ?? '' );
		$license_number           = (string) ( $context['license_number'] ?? '' );
		$license_birthdate        = (string) ( $context['license_birthdate'] ?? '' );
		$license_id               = absint( $context['license_id'] ?? 0 );
		$return_url               = (string) ( $context['return_url'] ?? '' );
		$prefill                  = is_array( $context['prefill'] ?? null ) ? $context['prefill'] : array();
		$access_result            = ( $context['access_result'] ?? null ) instanceof AccessResult ? $context['access_result'] : null;
		$license_search_available = has_filter( 'ufsc_competitions_front_license_search_results' )
			|| has_filter( 'ufsc_competitions_front_license_by_id' );
		$license_notice = '';

		$repo = ( $context['entry_repo'] ?? null ) instanceof EntryFrontRepository
			? $context['entry_repo']
			: new EntryFrontRepository();

		if ( ! $competition ) {
			return '';
		}

		self::debug_log(
			'entry_form_render_context',
			array(
				'competition_id'        => (int) ( $competition->id ?? 0 ),
				'club_id'               => $club_id,
				'editing_entry_id'      => (int) ( $editing_entry->id ?? 0 ),
				'license_term'          => $license_term,
				'license_number'        => $license_number,
				'license_birthdate'     => $license_birthdate,
				'license_id'            => $license_id,
				'license_results_count' => is_array( $license_results ) ? count( $license_results ) : 0,
			)
		);

		if ( '' === $return_url ) {
			$return_url = Front::get_competition_details_url( (int) ( $competition->id ?? 0 ) );
		}

		if ( ! empty( $license_results ) && count( $license_results ) > 1 && ! $license_id ) {
			$license_notice = __( 'Plusieurs licenciés correspondent à votre recherche. Vérifiez la date de naissance et sélectionnez la bonne personne avant de continuer.', 'ufsc-licence-competition' );
		}

		$workflow_status = $editing_entry ? EntriesWorkflow::normalize_status( (string) $repo->get_entry_status( $editing_entry ) ) : 'draft';
		$workflow_steps  = array(
			'draft'        => __( 'Brouillon', 'ufsc-licence-competition' ),
			'submitted'    => __( 'Soumise', 'ufsc-licence-competition' ),
			'approved'     => __( 'Approuvée', 'ufsc-licence-competition' ),
			'rejected'     => __( 'Rejetée', 'ufsc-licence-competition' ),
			'review_queue' => __( 'En validation', 'ufsc-licence-competition' ),
		);

		ob_start();
		?>
		<div class="ufsc-competition-entries" id="ufsc-inscriptions">
			<span id="ufsc-competition-entries"></span>

			<h3 class="ufsc-section-title"><?php echo esc_html__( 'Inscriptions', 'ufsc-licence-competition' ); ?></h3>

			<p class="ufsc-competition-entries-status">
				<?php if ( $registration_open ) : ?>
					<span class="ufsc-badge ufsc-badge-open"><?php echo esc_html__( 'Inscriptions ouvertes', 'ufsc-licence-competition' ); ?></span>
				<?php else : ?>
					<span class="ufsc-badge ufsc-badge-closed"><?php echo esc_html__( 'Inscriptions fermées', 'ufsc-licence-competition' ); ?></span>
				<?php endif; ?>
			</p>

			<div class="ufsc-entry-stepper ufsc-panel ufsc-panel--soft" aria-label="<?php esc_attr_e( 'Parcours inscription', 'ufsc-licence-competition' ); ?>">
				<span class="ufsc-entry-stepper__title"><?php echo esc_html__( 'Parcours inscription', 'ufsc-licence-competition' ); ?></span>
				<ol class="ufsc-entry-stepper__list">
					<li class="is-current"><?php echo esc_html__( '1. Recherche licencié UFSC', 'ufsc-licence-competition' ); ?></li>
					<li><?php echo esc_html__( '2. Vérification identité', 'ufsc-licence-competition' ); ?></li>
					<li><?php echo esc_html__( '3. Données sportives', 'ufsc-licence-competition' ); ?></li>
					<li><?php echo esc_html__( '4. Validation club', 'ufsc-licence-competition' ); ?></li>
				</ol>
				<p class="ufsc-entry-stepper__status">
					<?php echo esc_html__( 'Statut courant :', 'ufsc-licence-competition' ) . ' '; ?>
					<span class="ufsc-status-badge ufsc-status-badge--<?php echo esc_attr( $workflow_status ); ?>">
						<?php echo esc_html( $workflow_steps[ $workflow_status ] ?? EntriesWorkflow::get_status_label( $workflow_status ) ); ?>
					</span>
				</p>
			</div>

			<?php if ( ! $club_id ) : ?>
				<p><?php echo esc_html__( 'Accès réservé aux clubs affiliés.', 'ufsc-licence-competition' ); ?></p>
			</div>
				<?php
				return (string) ob_get_clean();
			endif;
			?>

			<div class="ufsc-competition-entries-list ufsc-panel">
				<h4><?php echo esc_html__( 'Vos inscriptions', 'ufsc-licence-competition' ); ?></h4>

				<?php
				$show_export = $club_id
					? (bool) apply_filters( 'ufsc_competitions_show_club_export', true, $competition, $club_id )
					: false;

				if ( $show_export ) :
					$export_url = wp_nonce_url(
						add_query_arg(
							array(
								'action'         => 'ufsc_competitions_export_club_csv',
								'competition_id' => (int) ( $competition->id ?? 0 ),
							),
							admin_url( 'admin-post.php' )
						),
						'ufsc_competitions_export_club_csv_' . (int) ( $competition->id ?? 0 )
					);
					?>
					<p class="ufsc-competition-entries-export">
						<a class="button" href="<?php echo esc_url( $export_url ); ?>">
							<?php echo esc_html__( 'Exporter CSV approuvées', 'ufsc-licence-competition' ); ?>
						</a>
					</p>
				<?php endif; ?>

				<?php
				$official_notice = '';
				if ( $club_id && ! empty( $entries ) && ! empty( $competition->event_start_datetime ) ) {
					$event_start = (string) $competition->event_start_datetime;
					$event_ts    = strtotime( $event_start );
					if ( $event_ts ) {
						$publish_ts   = $event_ts - ( 15 * DAY_IN_SECONDS );
						$publish_date = function_exists( 'ufsc_lc_format_datetime' )
							? ufsc_lc_format_datetime( date_i18n( 'Y-m-d H:i:s', $publish_ts ) )
							: date_i18n( 'Y-m-d H:i:s', $publish_ts );
						if ( current_time( 'timestamp' ) < $publish_ts ) {
							$official_notice = sprintf(
								/* translators: %s: date */
								__( 'La liste officielle sera publiée le %s.', 'ufsc-licence-competition' ),
								$publish_date
							);
						} else {
							$official_notice = __( 'La liste officielle est publiée.', 'ufsc-licence-competition' );
						}
					}
				}
				?>
				<?php if ( $official_notice ) : ?>
					<p class="ufsc-competition-official-list"><?php echo esc_html( $official_notice ); ?></p>
				<?php endif; ?>

				<?php
				$can_view_engaged_list = $access_result ? (bool) $access_result->can_view_engaged_list : true;
				$can_export_engaged    = $access_result ? (bool) $access_result->can_export_engaged : true;

				$engaged_status = isset( $_GET['ufsc_engaged_status'] ) ? sanitize_key( wp_unslash( $_GET['ufsc_engaged_status'] ) ) : 'approved';
				if ( 'submitted' === $engaged_status ) {
					$engaged_status = 'review_queue';
				}
				if ( ! in_array( $engaged_status, array( 'approved', 'review_queue' ), true ) ) {
					$engaged_status = 'approved';
				}

				$engaged_view     = $can_view_engaged_list && isset( $_GET['ufsc_engaged_view'] ) ? absint( $_GET['ufsc_engaged_view'] ) : 0;
				$engaged_page     = isset( $_GET['ufsc_engaged_page'] ) ? max( 1, absint( $_GET['ufsc_engaged_page'] ) ) : 1;
				$engaged_per_page = 20;
				$engaged_total    = 0;
				$engaged_entries  = array();

				if ( $engaged_view ) {
					$engaged_total = $repo->count_by_competition(
						(int) ( $competition->id ?? 0 ),
						array(
							'status' => $engaged_status,
						)
					);
					$engaged_entries = $repo->list_by_competition(
						(int) ( $competition->id ?? 0 ),
						array(
							'status' => $engaged_status,
						),
						$engaged_per_page,
						( $engaged_page - 1 ) * $engaged_per_page
					);
				}

				$engaged_base_url = Front::get_competition_details_url( (int) ( $competition->id ?? 0 ) );
				$engaged_base_url = $engaged_base_url ? $engaged_base_url : $return_url;
				$engaged_list_url = add_query_arg(
					array(
						'ufsc_engaged_view'   => 1,
						'ufsc_engaged_status' => $engaged_status,
					),
					$engaged_base_url
				);
				$engaged_list_url .= '#ufsc-engaged-list';

				$engaged_hide_url = $engaged_base_url . '#ufsc-engaged-list';

				$engaged_export_url = wp_nonce_url(
					add_query_arg(
						array(
							'action'         => 'ufsc_competitions_export_engaged_csv',
							'competition_id' => (int) ( $competition->id ?? 0 ),
							'club_id'        => (int) $club_id,
							'status'         => $engaged_status,
						),
						admin_url( 'admin-post.php' )
					),
					'ufsc_competitions_export_engaged_csv_' . (int) ( $competition->id ?? 0 )
				);
				?>

				<?php if ( $can_view_engaged_list ) : ?>
					<div class="ufsc-competition-engaged-actions" id="ufsc-engaged-list">
						<?php if ( ! $engaged_view ) : ?>
							<a class="button" href="<?php echo esc_url( $engaged_list_url ); ?>">
								<?php echo esc_html__( 'Consulter la liste des licenciés engagés', 'ufsc-licence-competition' ); ?>
							</a>
						<?php else : ?>
							<a class="button" href="<?php echo esc_url( $engaged_hide_url ); ?>">
								<?php echo esc_html__( 'Masquer la liste des licenciés engagés', 'ufsc-licence-competition' ); ?>
							</a>
						<?php endif; ?>

						<?php if ( $can_export_engaged ) : ?>
							<a class="button" href="<?php echo esc_url( $engaged_export_url ); ?>">
								<?php echo esc_html__( 'Télécharger CSV des engagés', 'ufsc-licence-competition' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php elseif ( $access_result && function_exists( 'ufsc_lc_render_access_denied_notice' ) ) : ?>
					<?php echo wp_kses_post( ufsc_lc_render_access_denied_notice( $access_result ) ); ?>
				<?php endif; ?>

				<?php if ( $engaged_view ) : ?>
					<div class="ufsc-competition-engaged-table ufsc-panel">
						<h4><?php echo esc_html__( 'Licenciés engagés', 'ufsc-licence-competition' ); ?></h4>
						<?php if ( empty( $engaged_entries ) ) : ?>
							<p><?php echo esc_html__( 'Aucun licencié engagé trouvé.', 'ufsc-licence-competition' ); ?></p>
						<?php else : ?>
							<table>
								<thead>
									<tr>
										<th><?php echo esc_html__( 'Nom / Prénom', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Club', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Date de naissance', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Catégorie', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Poids', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Catégorie poids', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Niveau / Classe', 'ufsc-licence-competition' ); ?></th>
										<th><?php echo esc_html__( 'Statut', 'ufsc-licence-competition' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $engaged_entries as $entry ) : ?>
										<?php
										$engaged_name = self::get_entry_value( $entry, array( 'athlete_name', 'full_name', 'name', 'licensee_name' ) );
										if ( '' === $engaged_name ) {
											$engaged_first = self::get_entry_value( $entry, array( 'first_name', 'firstname', 'prenom', 'licensee_first_name' ) );
											$engaged_last  = self::get_entry_value( $entry, array( 'last_name', 'lastname', 'nom', 'licensee_last_name' ) );
											$engaged_name  = trim( $engaged_first . ' ' . $engaged_last );
										}

										$engaged_birthdate    = self::get_entry_value( $entry, array( 'birth_date', 'birthdate', 'date_of_birth', 'dob', 'licensee_birthdate' ) );
										$engaged_category     = self::resolve_category_label( $entry, $competition );
										$engaged_weight       = self::get_entry_value( $entry, array( 'weight', 'weight_kg', 'poids' ) );
										$engaged_weight_class = self::get_entry_value( $entry, array( 'weight_class', 'weight_cat', 'weight_category', 'weight_class_label', 'weight_category_label', 'weight_cat_label' ) );
										$engaged_level        = self::get_entry_value( $entry, array( 'level', 'class', 'classe' ) );
										$engaged_club         = (string) ( $entry->club_name ?? $club_label );
										$engaged_status_raw   = (string) $repo->get_entry_status( $entry );
										$engaged_status_norm  = EntriesWorkflow::normalize_status( $engaged_status_raw );
										$engaged_status_label = EntriesWorkflow::get_status_label( $engaged_status_norm );
										?>
										<tr>
											<td><?php echo esc_html( self::format_display_value( $engaged_name ) ); ?></td>
											<td><?php echo esc_html( self::format_display_value( $engaged_club ) ); ?></td>
											<td><?php echo esc_html( self::format_display_value( $engaged_birthdate ) ); ?></td>
											<td><?php echo wp_kses_post( self::format_value_with_empty_badge( $engaged_category, __( 'Non renseignée', 'ufsc-licence-competition' ) ) ); ?></td>
											<td><?php echo esc_html( self::format_display_value( $engaged_weight ) ); ?></td>
											<td><?php echo esc_html( self::format_display_value( $engaged_weight_class ) ); ?></td>
											<td><?php echo wp_kses_post( self::format_value_with_empty_badge( $engaged_level, __( 'Non défini', 'ufsc-licence-competition' ) ) ); ?></td>
											<td><?php echo esc_html( self::format_display_value( $engaged_status_label ) ); ?></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>

							<?php
							$total_pages = $engaged_total ? (int) ceil( $engaged_total / $engaged_per_page ) : 1;
							if ( $total_pages > 1 ) :
								?>
								<nav class="ufsc-competition-engaged-pagination">
									<?php for ( $page = 1; $page <= $total_pages; $page++ ) : ?>
										<?php
										$page_url = add_query_arg(
											array(
												'ufsc_engaged_view'   => 1,
												'ufsc_engaged_status' => $engaged_status,
												'ufsc_engaged_page'   => $page,
											),
											$engaged_base_url
										);
										$page_url .= '#ufsc-engaged-list';
										?>
										<a class="<?php echo $page === $engaged_page ? 'is-active' : ''; ?>" href="<?php echo esc_url( $page_url ); ?>">
											<?php echo esc_html( (string) $page ); ?>
										</a>
									<?php endfor; ?>
								</nav>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<?php if ( empty( $entries ) ) : ?>
					<div class="ufsc-empty-state">
						<p><?php echo esc_html__( 'Aucune inscription trouvée.', 'ufsc-licence-competition' ); ?></p>
						<a href="#ufsc-entry-form" class="button button-primary"><?php echo esc_html__( 'Ajouter une inscription', 'ufsc-licence-competition' ); ?></a>
					</div>
				<?php else : ?>
					<?php
					$license_keys = array(
						'license_number',
						'licence_number',
						'licensee_number',
						'licence',
						'license',
					);

					$license_id_keys = array( 'licensee_id', 'licence_id', 'license_id' );

					$get_license_number = static function( $entry ) use ( $license_keys, $license_id_keys, $club_id ): string {
						static $license_number_cache = array();

						$license_value = EntryFormRenderer::get_entry_value( $entry, $license_keys );
						if ( '' !== $license_value ) {
							return $license_value;
						}

						$license_id = 0;
						foreach ( $license_id_keys as $key ) {
							if ( isset( $entry->{$key} ) && '' !== (string) $entry->{$key} ) {
								$license_id = absint( $entry->{$key} );
								if ( $license_id ) {
									break;
								}
							}
						}

						if ( ! $license_id ) {
							return '';
						}

						if ( ! array_key_exists( $license_id, $license_number_cache ) ) {
							$license_data = apply_filters( 'ufsc_competitions_front_license_by_id', null, $license_id, $club_id );

							if ( is_array( $license_data ) ) {
								$license_number_cache[ $license_id ] = (string) (
									$license_data['license_number']
									?? $license_data['licence_number']
									?? $license_data['licensee_number']
									?? $license_data['licence']
									?? $license_data['license']
									?? ''
								);
							} elseif ( is_scalar( $license_data ) ) {
								$license_number_cache[ $license_id ] = (string) $license_data;
							} else {
								$license_number_cache[ $license_id ] = '';
							}
						}

						return (string) $license_number_cache[ $license_id ];
					};

					$show_license_column = false;
					foreach ( $entries as $entry ) {
						$license_value = $get_license_number( $entry );
						if ( '' !== $license_value ) {
							$show_license_column = true;
							break;
						}
					}
					?>
					<div class="ufsc-competition-entries-table">
						<table>
							<thead>
								<tr>
									<th><?php echo esc_html__( 'Nom / Prénom', 'ufsc-licence-competition' ); ?></th>
									<?php if ( $show_license_column ) : ?>
										<th><?php echo esc_html__( 'N° licence', 'ufsc-licence-competition' ); ?></th>
									<?php endif; ?>
									<th><?php echo esc_html__( 'Club', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Date de naissance', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Année', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Catégorie', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Poids', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Catégorie poids', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Niveau / Classe', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Statut', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Dernière maj.', 'ufsc-licence-competition' ); ?></th>
									<th><?php echo esc_html__( 'Actions', 'ufsc-licence-competition' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $entries as $entry ) : ?>
									<?php
									$entry_id = absint( $entry->id ?? 0 );

									$status = function_exists( 'ufsc_lc_is_entry_eligible' )
										? (string) ( ufsc_lc_is_entry_eligible( $entry_id, 'front_club' )['status'] ?? '' )
										: (string) $repo->get_entry_status( $entry );

									$status = EntriesWorkflow::normalize_status( $status );

									$name = self::get_entry_value( $entry, array( 'athlete_name', 'full_name', 'name', 'licensee_name' ) );
									if ( '' === $name ) {
										$first = self::get_entry_value( $entry, array( 'first_name', 'firstname', 'prenom', 'licensee_first_name' ) );
										$last  = self::get_entry_value( $entry, array( 'last_name', 'lastname', 'nom', 'licensee_last_name' ) );
										$name  = trim( $first . ' ' . $last );
									}

									$birth_date     = self::get_entry_value( $entry, array( 'birth_date', 'birthdate', 'date_of_birth', 'dob', 'licensee_birthdate' ) );
									$birth_year     = self::get_birth_year( $birth_date );
									$category       = self::resolve_category_label( $entry, $competition );
									$weight         = self::get_entry_value( $entry, array( 'weight', 'weight_kg', 'poids' ) );
									$weight_class   = self::get_entry_value( $entry, array( 'weight_class', 'weight_cat', 'weight_category', 'weight_class_label', 'weight_category_label', 'weight_cat_label' ) );
									$level          = self::get_entry_value( $entry, array( 'level', 'class', 'classe' ) );
									$license_number = $show_license_column ? $get_license_number( $entry ) : '';
									$club_name      = $club_label ?: (string) ( $entry->club_name ?? '' );

									$details_url = Front::get_competition_details_url( (int) ( $competition->id ?? 0 ) );
									$edit_url    = $details_url ? add_query_arg( 'ufsc_entry_edit', $entry_id, $details_url ) : '';
									$edit_url    = $edit_url ? $edit_url . '#ufsc-entry-form' : '';

									$post_action    = admin_url( 'admin-post.php' );
									$delete_nonce   = wp_create_nonce( 'ufsc_competitions_entry_delete' );
									$submit_nonce   = wp_create_nonce( 'ufsc_entry_submit' );
									$withdraw_nonce = wp_create_nonce( 'ufsc_entry_withdraw' );

									$status_label = EntriesWorkflow::get_status_label( $status );
									$status_class = EntriesWorkflow::get_status_badge_class( $status );

									$updated_at = isset( $entry->updated_at ) ? (string) $entry->updated_at : '';
									if ( '' === $updated_at && isset( $entry->created_at ) ) {
										$updated_at = (string) $entry->created_at;
									}
									if ( function_exists( 'ufsc_lc_format_datetime' ) ) {
										$updated_at = ufsc_lc_format_datetime( $updated_at );
									}

									$rejected_reason = isset( $entry->rejected_reason ) ? (string) $entry->rejected_reason : '';

									$can_withdraw = (bool) apply_filters( 'ufsc_entries_can_withdraw', true, $entry, $competition, $club_id );
									$can_withdraw = $can_withdraw && in_array( $status, array( 'draft', 'submitted', 'pending', 'rejected' ), true );
									?>
									<tr>
										<td><?php echo esc_html( self::format_display_value( $name ) ); ?><br><small><?php echo esc_html( 'UFSC-' . (int) $competition->id . '-' . $entry_id ); ?></small></td>
										<?php if ( $show_license_column ) : ?>
											<td><?php echo esc_html( self::format_display_value( $license_number ) ); ?></td>
										<?php endif; ?>
										<td><?php echo esc_html( self::format_display_value( $club_name ) ); ?></td>
										<td><?php echo esc_html( self::format_display_value( $birth_date ) ); ?></td>
										<td><?php echo esc_html( self::format_display_value( $birth_year ) ); ?></td>
										<td><?php echo wp_kses_post( self::format_value_with_empty_badge( $category, __( 'Non renseignée', 'ufsc-licence-competition' ) ) ); ?></td>
										<td><?php echo esc_html( self::format_display_value( $weight ) ); ?></td>
										<td><?php echo esc_html( self::format_display_value( $weight_class ) ); ?></td>
										<td><?php echo wp_kses_post( self::format_value_with_empty_badge( $level, __( 'Non défini', 'ufsc-licence-competition' ) ) ); ?></td>
										<td>
											<span class="ufsc-badge <?php echo esc_attr( $status_class ); ?>">
												<?php echo esc_html( $status_label ); ?>
											</span>

											<?php if ( 'draft' === $status ) : ?>
												<br /><small><?php echo esc_html__( 'Brouillon : non transmis à l’administration.', 'ufsc-licence-competition' ); ?></small>
											<?php elseif ( in_array( $status, array( 'submitted', 'pending' ), true ) ) : ?>
												<br /><small><?php echo esc_html__( 'En attente de validation par l’administration UFSC.', 'ufsc-licence-competition' ); ?></small>
											<?php elseif ( 'approved' === $status ) : ?>
												<br /><small><?php echo esc_html__( 'Validée : le licencié est engagé sur la compétition.', 'ufsc-licence-competition' ); ?></small>
											<?php elseif ( 'cancelled' === $status ) : ?>
												<br /><small><?php echo esc_html__( 'Annulée : inscription retirée du flux de validation.', 'ufsc-licence-competition' ); ?></small>
											<?php endif; ?>

											<?php if ( 'rejected' === $status && $rejected_reason ) : ?>
												<br /><small><?php echo esc_html( $rejected_reason ); ?></small>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( self::format_display_value( $updated_at ) ); ?></td>
										<td>
											<?php if ( $club_id && (int) ( $entry->club_id ?? 0 ) === $club_id && in_array( $status, array( 'submitted', 'pending', 'approved' ), true ) ) : ?>
												<?php $receipt_url = wp_nonce_url( add_query_arg( array( 'action' => 'ufsc_entry_receipt', 'competition_id' => (int) $competition->id, 'entry_id' => $entry_id ), admin_url( 'admin-post.php' ) ), 'ufsc_entry_receipt_' . (int) $competition->id . '_' . $entry_id ); ?>
												<a class="button" href="<?php echo esc_url( $receipt_url ); ?>"><?php esc_html_e( 'Télécharger le justificatif', 'ufsc-licence-competition' ); ?></a>
											<?php endif; ?>
											<?php if ( 'approved' === $status || 'validated' === $status || 'valid' === $status || 'valide' === $status ) : ?>
												<span class="ufsc-entry-action-disabled ufsc-entry-action-disabled--locked">
													<?php echo esc_html__( 'Inscription validée — pour toute modification, contactez l’administration UFSC.', 'ufsc-licence-competition' ); ?>
												</span>
											<?php elseif ( $registration_open ) : ?>
												<?php if ( 'draft' === $status ) : ?>
													<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html__( 'Modifier', 'ufsc-licence-competition' ); ?></a>

													<form method="post" action="<?php echo esc_url( $post_action ); ?>" class="ufsc-inline-form" style="display:inline;">
														<input type="hidden" name="action" value="ufsc_competitions_entry_delete" />
														<input type="hidden" name="competition_id" value="<?php echo esc_attr( (int) ( $competition->id ?? 0 ) ); ?>" />
														<input type="hidden" name="entry_id" value="<?php echo esc_attr( $entry_id ); ?>" />
														<input type="hidden" name="ufsc_return_url" value="<?php echo esc_url( $return_url ); ?>" />
														<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $delete_nonce ); ?>" />
														<button type="submit" class="button-link" onclick="return confirm('<?php echo esc_js( __( 'Supprimer cette inscription ?', 'ufsc-licence-competition' ) ); ?>');">
															<?php echo esc_html__( 'Supprimer', 'ufsc-licence-competition' ); ?>
														</button>
													</form>

													<form method="post" action="<?php echo esc_url( $post_action ); ?>" class="ufsc-inline-form" style="display:inline;">
														<input type="hidden" name="action" value="ufsc_entry_submit" />
														<input type="hidden" name="competition_id" value="<?php echo esc_attr( (int) ( $competition->id ?? 0 ) ); ?>" />
														<input type="hidden" name="entry_id" value="<?php echo esc_attr( $entry_id ); ?>" />
														<input type="hidden" name="ufsc_return_url" value="<?php echo esc_url( $return_url ); ?>" />
														<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $submit_nonce ); ?>" />
														<button type="submit" class="button-link" onclick="return confirm('<?php echo esc_js( __( 'Soumettre cette inscription ?', 'ufsc-licence-competition' ) ); ?>');">
															<?php echo esc_html__( 'Soumettre', 'ufsc-licence-competition' ); ?>
														</button>
													</form>
												<?php elseif ( in_array( $status, array( 'submitted', 'pending', 'rejected' ), true ) ) : ?>
													<?php if ( $can_withdraw ) : ?>
														<form method="post" action="<?php echo esc_url( $post_action ); ?>" class="ufsc-inline-form" style="display:inline;">
															<input type="hidden" name="action" value="ufsc_entry_withdraw" />
															<input type="hidden" name="competition_id" value="<?php echo esc_attr( (int) ( $competition->id ?? 0 ) ); ?>" />
															<input type="hidden" name="entry_id" value="<?php echo esc_attr( $entry_id ); ?>" />
															<input type="hidden" name="ufsc_return_url" value="<?php echo esc_url( $return_url ); ?>" />
															<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $withdraw_nonce ); ?>" />
															<button type="submit" class="button-link" onclick="return confirm('<?php echo esc_js( __( 'Retirer cette inscription ?', 'ufsc-licence-competition' ) ); ?>');">
																<?php echo 'rejected' === $status ? esc_html__( 'Ré-éditer', 'ufsc-licence-competition' ) : esc_html__( 'Retirer', 'ufsc-licence-competition' ); ?>
															</button>
														</form>
													<?php else : ?>
														<span class="ufsc-entry-action-disabled">—</span>
													<?php endif; ?>
												<?php else : ?>
													<span class="ufsc-entry-action-disabled">—</span>
												<?php endif; ?>
											<?php else : ?>
												<span class="ufsc-entry-action-disabled">—</span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>

			<div class="ufsc-competition-entry-form ufsc-panel" id="ufsc-entry-form">
				<h4>
					<?php echo $editing_entry ? esc_html__( 'Modifier une inscription', 'ufsc-licence-competition' ) : esc_html__( 'Ajouter une inscription', 'ufsc-licence-competition' ); ?>
				</h4>

				<div class="ufsc-entry-form-summary">
					<strong><?php echo esc_html__( 'Avant validation :', 'ufsc-licence-competition' ); ?></strong>
					<ul>
						<li><?php echo esc_html__( 'Vérifier identité (nom, prénom, naissance).', 'ufsc-licence-competition' ); ?></li>
						<li><?php echo esc_html__( 'Compléter poids, catégorie et niveau.', 'ufsc-licence-competition' ); ?></li>
						<li><?php echo esc_html__( 'Contrôler le statut avant soumission.', 'ufsc-licence-competition' ); ?></li>
					</ul>
				</div>

				<?php
				$editing_status = $editing_entry ? (string) $repo->get_entry_status( $editing_entry ) : 'draft';
				$editing_status = EntriesWorkflow::normalize_status( $editing_status );

				$editing_locked = $editing_entry && 'draft' !== $editing_status;
				$timeline_label = EntriesWorkflow::get_timeline_label( $editing_status );
				?>

				<p class="ufsc-competition-entry-timeline">
					<strong><?php echo esc_html__( 'Workflow', 'ufsc-licence-competition' ); ?>:</strong>
					<?php echo esc_html( $timeline_label ); ?>
				</p>

				<div class="ufsc-competition-entry-grid">
					<?php if ( $club_id ) : ?>
						<div class="ufsc-competition-license-prefill ufsc-panel ufsc-panel--soft">
							<label><?php echo esc_html__( 'Licencié UFSC (pré-remplir)', 'ufsc-licence-competition' ); ?></label>

							<?php if ( $license_search_available ) : ?>
								<form method="get" action="<?php echo esc_url( Front::get_competition_details_url( (int) ( $competition->id ?? 0 ) ) ); ?>#ufsc-inscriptions" class="ufsc-license-search-form">
									<input type="text" name="ufsc_license_term" value="<?php echo esc_attr( $license_term ); ?>" placeholder="<?php echo esc_attr__( 'Nom, prénom…', 'ufsc-licence-competition' ); ?>" />
									<input type="text" name="ufsc_license_number" value="<?php echo esc_attr( $license_number ); ?>" placeholder="<?php echo esc_attr__( 'N° ASPTT / licence (si connu)', 'ufsc-licence-competition' ); ?>" />
									<input type="text" name="ufsc_license_birthdate" value="<?php echo esc_attr( $license_birthdate ); ?>" placeholder="<?php echo esc_attr__( 'Date de naissance (JJ/MM/AAAA)', 'ufsc-licence-competition' ); ?>" />
									<?php if ( $editing_entry ) : ?>
										<input type="hidden" name="ufsc_entry_edit" value="<?php echo esc_attr( (int) ( $editing_entry->id ?? 0 ) ); ?>" />
									<?php endif; ?>
									<button type="submit" class="button"><?php echo esc_html__( 'Rechercher', 'ufsc-licence-competition' ); ?></button>
								</form>
								<p class="description">
									<?php echo esc_html__( 'La recherche interroge la base licences du club. Si aucun résultat ne remonte, vérifiez l’orthographe, le numéro de licence et la date de naissance.', 'ufsc-licence-competition' ); ?>
								</p>
							<?php else : ?>
								<p class="description"><?php echo esc_html__( 'Recherche de licence indisponible.', 'ufsc-licence-competition' ); ?></p>
							<?php endif; ?>

							<?php if ( $license_notice ) : ?>
								<p class="description"><?php echo esc_html( $license_notice ); ?></p>
							<?php endif; ?>

							<p class="ufsc-license-search-feedback" aria-live="polite"></p>

							<?php
							$has_license_results = ! empty( $license_results );
							$select_form_style   = $has_license_results ? '' : 'style="display:none;"';
							?>
							<form method="get" action="<?php echo esc_url( Front::get_competition_details_url( (int) ( $competition->id ?? 0 ) ) ); ?>#ufsc-inscriptions" class="ufsc-license-select-form" <?php echo $select_form_style; ?>>
								<input type="hidden" name="ufsc_license_term" value="<?php echo esc_attr( $license_term ); ?>" />
								<input type="hidden" name="ufsc_license_number" value="<?php echo esc_attr( $license_number ); ?>" />
								<input type="hidden" name="ufsc_license_birthdate" value="<?php echo esc_attr( $license_birthdate ); ?>" />
								<?php if ( $editing_entry ) : ?>
									<input type="hidden" name="ufsc_entry_edit" value="<?php echo esc_attr( (int) ( $editing_entry->id ?? 0 ) ); ?>" />
								<?php endif; ?>

								<select name="ufsc_license_id">
									<option value=""><?php echo esc_html__( 'Sélectionner un licencié', 'ufsc-licence-competition' ); ?></option>
									<?php if ( $has_license_results ) : ?>
										<?php foreach ( $license_results as $license_row ) : ?>
											<option value="<?php echo esc_attr( (int) ( $license_row['id'] ?? 0 ) ); ?>" <?php selected( (int) $license_id, (int) ( $license_row['id'] ?? 0 ) ); ?>>
												<?php echo esc_html( (string) ( $license_row['label'] ?? '' ) ); ?>
											</option>
										<?php endforeach; ?>
									<?php endif; ?>
								</select>

								<button type="submit" class="button"><?php echo esc_html__( 'Pré-remplir', 'ufsc-licence-competition' ); ?></button>
							</form>
						</div>
					<?php endif; ?>

					<div class="ufsc-entries-form-content">
						<?php if ( ! $registration_open ) : ?>
							<p class="ufsc-competition-entries-closed"><?php echo esc_html__( 'Les inscriptions sont fermées pour cette compétition.', 'ufsc-licence-competition' ); ?></p>
						<?php endif; ?>

						<?php if ( $editing_locked ) : ?>
							<p class="ufsc-competition-entries-locked">
								<?php echo esc_html__( 'Cette inscription est verrouillée. Retirez ou ré-éditez-la pour la modifier.', 'ufsc-licence-competition' ); ?>
							</p>
						<?php endif; ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( $editing_entry ? 'ufsc_competitions_entry_update' : 'ufsc_competitions_entry_create' ); ?>" />
							<input type="hidden" name="competition_id" value="<?php echo esc_attr( (int) ( $competition->id ?? 0 ) ); ?>" />
							<input type="hidden" name="ufsc_return_url" value="<?php echo esc_url( $return_url ); ?>" />
							<input type="hidden" name="category_id" value="<?php echo esc_attr( (int) ( $editing_entry->category_id ?? 0 ) ); ?>" />
							<?php if ( $editing_entry ) : ?>
								<input type="hidden" name="entry_id" value="<?php echo esc_attr( (int) ( $editing_entry->id ?? 0 ) ); ?>" />
							<?php endif; ?>
							<input type="hidden" name="ufsc_license_id" value="<?php echo esc_attr( $license_id ); ?>" />
							<?php if ( $license_term ) : ?>
								<input type="hidden" name="ufsc_license_term" value="<?php echo esc_attr( $license_term ); ?>" />
							<?php endif; ?>
							<?php if ( $license_number ) : ?>
								<input type="hidden" name="ufsc_license_number" value="<?php echo esc_attr( $license_number ); ?>" />
							<?php endif; ?>
							<?php if ( $license_birthdate ) : ?>
								<input type="hidden" name="ufsc_license_birthdate" value="<?php echo esc_attr( $license_birthdate ); ?>" />
							<?php endif; ?>

							<?php wp_nonce_field( $editing_entry ? 'ufsc_competitions_entry_update' : 'ufsc_competitions_entry_create' ); ?>
							<?php
							$participant_type = is_object( $editing_entry ) ? self::get_entry_value( $editing_entry, array( 'participant_type' ) ) : '';
							if ( '' === $participant_type ) {
								$participant_type = isset( $_REQUEST['participant_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['participant_type'] ) ) : 'licensed_ufsc';
							}
							if ( ! in_array( $participant_type, array( 'licensed_ufsc', 'external_non_licensed' ), true ) ) {
								$participant_type = 'licensed_ufsc';
							}
							?>
							<div class="ufsc-entry-participant-type">
								<label for="ufsc_participant_type"><strong><?php echo esc_html__( 'Type de participant', 'ufsc-licence-competition' ); ?></strong></label>
								<select name="participant_type" id="ufsc_participant_type">
									<option value="licensed_ufsc" <?php selected( $participant_type, 'licensed_ufsc' ); ?>><?php echo esc_html__( 'Licencié UFSC', 'ufsc-licence-competition' ); ?></option>
									<option value="external_non_licensed" <?php selected( $participant_type, 'external_non_licensed' ); ?>><?php echo esc_html__( 'Participant non licencié UFSC', 'ufsc-licence-competition' ); ?></option>
								</select>
								<p class="description"><?php echo esc_html__( 'Le mode licencié UFSC reste le parcours par défaut.', 'ufsc-licence-competition' ); ?></p>
							</div>

							<details class="ufsc-entry-external-fields">
								<summary><?php echo esc_html__( 'Informations complémentaires non licencié UFSC', 'ufsc-licence-competition' ); ?></summary>
								<p class="description"><?php echo esc_html__( 'À renseigner uniquement pour un participant non licencié UFSC.', 'ufsc-licence-competition' ); ?></p>
								<p>
									<label for="external_club_name"><?php echo esc_html__( 'Club / structure', 'ufsc-licence-competition' ); ?></label><br />
									<input type="text" name="external_club_name" id="external_club_name" value="" />
								</p>
								<p>
									<label for="external_structure_name"><?php echo esc_html__( 'Structure (optionnel)', 'ufsc-licence-competition' ); ?></label><br />
									<input type="text" name="external_structure_name" id="external_structure_name" value="" />
								</p>
								<p>
									<label for="external_city"><?php echo esc_html__( 'Ville', 'ufsc-licence-competition' ); ?></label><br />
									<input type="text" name="external_city" id="external_city" value="" />
								</p>
								<p>
									<label for="external_medical_notes"><?php echo esc_html__( 'Informations médicales', 'ufsc-licence-competition' ); ?></label><br />
									<textarea name="external_medical_notes" id="external_medical_notes" rows="2"></textarea>
								</p>
								<p>
									<label for="external_legal_guardian_name"><?php echo esc_html__( 'Responsable légal (si mineur)', 'ufsc-licence-competition' ); ?></label><br />
									<input type="text" name="external_legal_guardian_name" id="external_legal_guardian_name" value="" />
								</p>
								<p>
									<label for="external_legal_guardian_phone"><?php echo esc_html__( 'Téléphone responsable légal', 'ufsc-licence-competition' ); ?></label><br />
									<input type="text" name="external_legal_guardian_phone" id="external_legal_guardian_phone" value="" />
								</p>
								<p>
									<label for="external_legal_guardian_email"><?php echo esc_html__( 'Email responsable légal', 'ufsc-licence-competition' ); ?></label><br />
									<input type="email" name="external_legal_guardian_email" id="external_legal_guardian_email" value="" />
								</p>
							</details>

							<?php
							$schema = EntriesModule::get_fields_schema( $competition );

							$locked_fields = array();
							if ( $editing_entry && 'submitted' === $editing_status ) {
								$locked_fields = array_map(
									static function( $entry_field ) {
										return $entry_field['name'] ?? '';
									},
									$schema
								);

								$locked_fields = apply_filters( 'ufsc_entries_lock_fields_on_submitted', $locked_fields, $editing_entry, $competition );
								$locked_fields = array_filter( array_map( 'sanitize_key', (array) $locked_fields ) );
							}
							?>

							<?php
							$license_number_value = '';
							if ( $editing_entry ) {
								$license_number_value = self::get_entry_value(
									$editing_entry,
									array( 'license_number', 'licence_number', 'licensee_number', 'licence', 'license' )
								);
							} else {
								$license_number_value = (string) ( $prefill['license_number'] ?? '' );
							}

							if ( '' === $license_number_value && ! $editing_entry ) {
								$license_number_value = (string) ( $selected_license['license_number'] ?? $selected_license['licence_number'] ?? $selected_license['licensee_number'] ?? '' );
							}

							$license_number_selected = $club_id && ( $license_id || ! empty( $selected_license ) );
							$show_license_field      = $license_number_selected || '' !== $license_number_value;

							$section_titles = array(
								'identity' => __( 'Identité compétiteur', 'ufsc-licence-competition' ),
								'category' => __( 'Données sportives', 'ufsc-licence-competition' ),
							);

							$section_by_field = array(
								'first_name'     => 'identity',
								'last_name'      => 'identity',
								'license_number' => 'identity',
								'birth_date'     => 'identity',
								'sex'            => 'identity',
								'weight'         => 'category',
								'weight_class'   => 'category',
								'category'       => 'category',
								'level'          => 'category',
							);

							$current_section = '';
							?>
							<div class="ufsc-entries-sections">
								<?php foreach ( $schema as $field ) : ?>
									<?php
									$field_name        = (string) ( $field['name'] ?? '' );
									$field_label       = (string) ( $field['label'] ?? '' );
									$field_type        = (string) ( $field['type'] ?? 'text' );
									$is_readonly       = ! empty( $field['readonly'] );
									$field_required    = ! empty( $field['required'] ) && ! $is_readonly;
									$field_placeholder = (string) ( $field['placeholder'] ?? '' );
									$field_options     = is_array( $field['options'] ?? null ) ? $field['options'] : array();
									$field_section     = $section_by_field[ $field_name ] ?? '';

									$field_columns = (array) ( $field['columns'] ?? array( $field_name ) );

									$value = $editing_entry
										? self::get_entry_value( $editing_entry, $field_columns )
										: (string) ( $prefill[ $field_name ] ?? '' );

									$is_locked_field   = $editing_entry && in_array( $field_name, $locked_fields, true );
									$is_field_disabled = ( ! $registration_open ) || $editing_locked || $is_locked_field || $is_readonly;
									$disabled_attr     = $is_field_disabled ? 'disabled' : '';

									if ( 'license_number' === $field_name && ! $show_license_field ) {
										continue;
									}

									if ( 'weight' === $field_name && empty( $field_placeholder ) ) {
										$field_placeholder = __( 'ex: 67.5', 'ufsc-licence-competition' );
									}
									if ( 'license_number' === $field_name && $license_number_selected && '' === $value ) {
										$field_placeholder = __( 'Non disponible', 'ufsc-licence-competition' );
									}

									if ( $field_section && $field_section !== $current_section ) {
										if ( '' !== $current_section ) {
											echo '</div></div>';
										}
										$current_section = $field_section;
										echo '<div class="ufsc-entries-section">';
										echo '<div class="ufsc-entries-section-title">';
										echo '<h5>' . esc_html( $section_titles[ $field_section ] ?? $field_section ) . '</h5>';
										if ( 'identity' === $field_section ) {
											echo '<p class="description">' . esc_html__( 'Vérifiez les données d’état civil avant validation.', 'ufsc-licence-competition' ) . '</p>';
										}
										if ( 'category' === $field_section ) {
											echo '<p class="description">' . esc_html__( 'La catégorie est assistée automatiquement à partir des données sportives.', 'ufsc-licence-competition' ) . '</p>';
										}
										echo '</div><div class="ufsc-entries-section-fields">';
									}
									?>

									<div class="ufsc-field <?php echo esc_attr( 'weight' === $field_name ? 'ufsc-field-weight' : '' ); ?>">
										<label for="ufsc-entry-<?php echo esc_attr( $field_name ); ?>">
											<?php echo esc_html( $field_label ); ?>
											<?php if ( $field_required ) : ?> <span class="required">*</span><?php endif; ?>
										</label>

										<?php if ( 'select' === $field_type ) : ?>
											<select id="ufsc-entry-<?php echo esc_attr( $field_name ); ?>" name="<?php echo esc_attr( $field_name ); ?>" <?php echo esc_attr( $disabled_attr ); ?>>
												<option value=""><?php echo esc_html__( '—', 'ufsc-licence-competition' ); ?></option>
												<?php if ( '' !== $value && ! array_key_exists( $value, $field_options ) ) : ?>
													<option value="<?php echo esc_attr( $value ); ?>" selected>
														<?php echo esc_html( $value ); ?>
													</option>
												<?php endif; ?>
												<?php foreach ( $field_options as $option_value => $option_label ) : ?>
													<?php
													$category_option_id = 0;
													if ( 'category' === $field_name ) {
														$category_option_id = self::resolve_category_id_by_name( (string) $option_label, (int) ( $competition->id ?? 0 ) );
													}
													?>
													<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( (string) $value, (string) $option_value ); ?> <?php echo $category_option_id > 0 ? 'data-category-id="' . esc_attr( $category_option_id ) . '"' : ''; ?>>
														<?php echo esc_html( (string) $option_label ); ?>
													</option>
												<?php endforeach; ?>
											</select>
											<?php if ( 'category' === $field_name ) : ?>
												<small class="ufsc-entry-category-status" aria-live="polite"></small>
											<?php endif; ?>
											<?php if ( 'weight_class' === $field_name ) : ?>
												<small class="ufsc-entry-weight-status" aria-live="polite"></small>
											<?php endif; ?>
										<?php else : ?>
											<span class="ufsc-field-input">
												<input
													type="<?php echo esc_attr( $field_type ); ?>"
													id="ufsc-entry-<?php echo esc_attr( $field_name ); ?>"
													name="<?php echo esc_attr( $field_name ); ?>"
													value="<?php echo esc_attr( $value ); ?>"
													<?php if ( $field_placeholder ) : ?>placeholder="<?php echo esc_attr( $field_placeholder ); ?>"<?php endif; ?>
													<?php if ( $field_required ) : ?>required<?php endif; ?>
													<?php echo esc_attr( $disabled_attr ); ?>
													<?php echo 'weight' === $field_name ? 'style="max-width:140px;" step="0.1" min="0" inputmode="decimal" pattern="[0-9]+([\\.,][0-9]+)?"' : ''; ?>
												/>
												<?php if ( 'weight' === $field_name ) : ?>
													<span class="ufsc-field-suffix"><?php echo esc_html__( 'kg', 'ufsc-licence-competition' ); ?></span>
												<?php endif; ?>
												<?php if ( 'category' === $field_name ) : ?>
													<small class="ufsc-entry-category-status" aria-live="polite"></small>
												<?php endif; ?>
												<?php if ( 'license_number' === $field_name && $license_number_selected && '' === $value ) : ?>
													<small class="description"><?php echo esc_html__( 'Le numéro n’est pas remonté par la base licences.', 'ufsc-licence-competition' ); ?></small>
												<?php endif; ?>
											</span>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>

								<?php if ( '' !== $current_section ) : ?>
									</div></div>
								<?php endif; ?>
							</div>

							<div class="ufsc-competition-entry-actions">
								<button type="submit" class="button button-primary" <?php echo ( $registration_open && ! $editing_locked ) ? '' : 'disabled'; ?>>
									<?php echo $editing_entry ? esc_html__( 'Mettre à jour', 'ufsc-licence-competition' ) : esc_html__( 'Ajouter', 'ufsc-licence-competition' ); ?>
								</button>
								<a href="#ufsc-inscriptions" class="button button-secondary"><?php echo esc_html__( 'Retour à mes inscriptions', 'ufsc-licence-competition' ); ?></a>
							</div>
						</form>
					</div>
				</div>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	public static function render_notice( string $notice ): string {
		$notice_key = sanitize_key( $notice );
		if ( '' === $notice_key ) {
			return '';
		}

		$show_notice = (bool) apply_filters( 'ufsc_competitions_front_show_notices', true, $notice_key );
		if ( ! $show_notice ) {
			return '';
		}

		if ( 'access_denied' === $notice_key ) {
			$reason = isset( $_GET['ufsc_access_reason'] ) ? sanitize_key( wp_unslash( $_GET['ufsc_access_reason'] ) ) : '';
			$scope  = isset( $_GET['ufsc_access_scope'] ) ? sanitize_key( wp_unslash( $_GET['ufsc_access_scope'] ) ) : 'register';
			if ( $reason ) {
				$result = AccessResult::deny(
					$reason,
					array(
						'scope' => $scope,
					)
				);
				if ( function_exists( 'ufsc_lc_render_access_denied_notice' ) ) {
					return (string) ufsc_lc_render_access_denied_notice( $result );
				}
				if ( class_exists( CompetitionAccess::class ) ) {
					$access = new CompetitionAccess();
					return sprintf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html( $access->get_denied_message( $result ) )
					);
				}
			}

			return sprintf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Accès refusé.', 'ufsc-licence-competition' )
			);
		}

		$messages = array(
			'created'                  => array( 'success', __( 'Inscription ajoutée.', 'ufsc-licence-competition' ) ),
			'updated'                  => array( 'success', __( 'Inscription modifiée.', 'ufsc-licence-competition' ) ),
			'deleted'                  => array( 'success', __( 'Inscription supprimée.', 'ufsc-licence-competition' ) ),
			'entry_created'            => array( 'success', __( 'Inscription ajoutée.', 'ufsc-licence-competition' ) ),
			'entry_updated'            => array( 'success', __( 'Inscription modifiée.', 'ufsc-licence-competition' ) ),
			'entry_deleted'            => array( 'success', __( 'Inscription supprimée.', 'ufsc-licence-competition' ) ),
			'entry_submitted'          => array( 'success', __( 'Inscription soumise.', 'ufsc-licence-competition' ) ),
			'entry_validated'          => array( 'success', __( 'Inscription approuvée.', 'ufsc-licence-competition' ) ),
			'entry_rejected'           => array( 'success', __( 'Inscription rejetée.', 'ufsc-licence-competition' ) ),
			'entry_withdrawn'          => array( 'success', __( 'Inscription retirée.', 'ufsc-licence-competition' ) ),
			'entry_cancelled'          => array( 'success', __( 'Inscription annulée.', 'ufsc-licence-competition' ) ),
			'entry_reopened'           => array( 'success', __( 'Inscription réouverte.', 'ufsc-licence-competition' ) ),
			'error'                    => array( 'error', __( 'Une erreur est survenue. Merci de réessayer.', 'ufsc-licence-competition' ) ),
			'error_forbidden'          => array( 'error', __( 'Accès refusé.', 'ufsc-licence-competition' ) ),
			'error_invalid_fields'     => array( 'error', __( 'Certaines informations sont invalides ou incomplètes. Vérifiez les champs signalés puis réessayez.', 'ufsc-licence-competition' ) ),
			'error_license_status'     => array( 'error', __( 'Licence trouvée mais statut non éligible pour cette compétition.', 'ufsc-licence-competition' ) ),
			'error_external_not_allowed' => array( 'error', __( 'Participants non licenciés UFSC non autorisés pour cette compétition.', 'ufsc-licence-competition' ) ),
			'error_closed'             => array( 'error', __( 'Inscriptions fermées pour cette compétition. Aucune nouvelle soumission n’est possible.', 'ufsc-licence-competition' ) ),
			'error_not_found'          => array( 'error', __( 'Compétition introuvable.', 'ufsc-licence-competition' ) ),
			'error_invalid_status'     => array( 'error', __( 'Action impossible depuis le statut actuel de cette inscription.', 'ufsc-licence-competition' ) ),
			'error_duplicate_entry'    => array( 'error', __( 'Ce licencié est déjà inscrit à cette compétition.', 'ufsc-licence-competition' ) ),
			'error_withdraw_approved'  => array( 'error', __( 'Inscription validée — pour toute modification, contactez l’administration UFSC.', 'ufsc-licence-competition' ) ),
			'error_locked'             => array( 'error', __( 'Inscription verrouillée : retirez-la puis ré-éditez-la pour la modifier.', 'ufsc-licence-competition' ) ),
			'error_quota'              => array( 'error', __( 'Quota atteint pour cette compétition. Aucun engagement supplémentaire ne peut être soumis.', 'ufsc-licence-competition' ) ),
			'error_payment_required'   => array( 'error', __( 'Action indisponible : vérifiez les prérequis administratifs de la compétition.', 'ufsc-licence-competition' ) ),
			'error_weight_required'    => array( 'error', __( 'Validation bloquée : renseignez le poids pour déterminer la catégorie de poids.', 'ufsc-licence-competition' ) ),
			'export_empty'             => array( 'info', __( 'Aucune inscription validée disponible pour cet export.', 'ufsc-licence-competition' ) ),
			'error_export_unavailable' => array( 'error', __( 'Export indisponible pour le moment. Réessayez ou contactez l’administration UFSC.', 'ufsc-licence-competition' ) ),
		);

		$messages = apply_filters( 'ufsc_competitions_front_notice_map', $messages );
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}

		if ( ! isset( $messages[ $notice_key ] ) ) {
			if ( 0 === strpos( $notice_key, 'success_' ) ) {
				return sprintf(
					'<div class="notice notice-success"><p>%s</p></div>',
					esc_html__( 'Opération réalisée avec succès.', 'ufsc-licence-competition' )
				);
			}
			return '';
		}

		list( $class, $message ) = $messages[ $notice_key ];

		return sprintf(
			'<div class="notice notice-%s"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $message )
		);
	}

	private static function get_entry_value( $entry, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $entry->{$key} ) && '' !== (string) $entry->{$key} ) {
				return (string) $entry->{$key};
			}
		}

		return '';
	}

	private static function resolve_category_label( $entry, $competition = null ): string {
		$label = self::get_entry_value( $entry, array( 'category', 'category_name', 'category_label', 'category_title' ) );
		if ( '' !== $label ) {
			return $label;
		}

		$category_id = absint( $entry->category_id ?? 0 );
		if ( $category_id && class_exists( CategoryRepository::class ) ) {
			static $cache = array();
			if ( ! array_key_exists( $category_id, $cache ) ) {
				$repo                  = new CategoryRepository();
				$category              = $repo->get( $category_id, true );
				$cache[ $category_id ] = $category ? (string) ( $category->name ?? '' ) : '';
			}

			return (string) $cache[ $category_id ];
		}

		$birth_date = self::get_entry_value( $entry, array( 'birth_date', 'birthdate', 'date_of_birth', 'dob', 'licensee_birthdate' ) );
		if ( '' !== $birth_date && function_exists( 'ufsc_lc_compute_category_from_birthdate' ) ) {
			$season_end_year = '';
			if ( is_object( $competition ) && isset( $competition->season ) ) {
				$season_end_year = (string) $competition->season;
			}

			if ( '' !== $season_end_year ) {
				$computed = ufsc_lc_compute_category_from_birthdate( $birth_date, $season_end_year );
				if ( '' !== $computed ) {
					return $computed;
				}
			}
		}

		return '';
	}

	private static function format_display_value( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = trim( $value );

		return '' !== $value ? $value : '—';
	}

	private static function format_value_with_empty_badge( $value, string $empty_label ): string {
		$formatted = self::format_display_value( $value );
		if ( '—' !== $formatted ) {
			return esc_html( $formatted );
		}

		return sprintf(
			'<span class="ufsc-badge ufsc-badge-warning">⚠️ %s</span>',
			esc_html( $empty_label )
		);
	}

	private static function resolve_category_id_by_name( string $category_name, int $competition_id ): int {
		$category_name  = trim( sanitize_text_field( $category_name ) );
		$competition_id = absint( $competition_id );
		if ( '' === $category_name || ! $competition_id || ! class_exists( CategoryRepository::class ) ) {
			return 0;
		}

		static $cache = array();
		$cache_key = $competition_id . '::' . strtolower( $category_name );
		if ( isset( $cache[ $cache_key ] ) ) {
			return (int) $cache[ $cache_key ];
		}

		$repo = new CategoryRepository();
		$rows = $repo->list(
			array(
				'competition_id' => $competition_id,
				'view'           => 'all',
			),
			500,
			0
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$row_name = trim( sanitize_text_field( (string) ( $row->name ?? '' ) ) );
				if ( '' === $row_name ) {
					continue;
				}
				if ( 0 === strcasecmp( $row_name, $category_name ) ) {
					$cache[ $cache_key ] = (int) ( $row->id ?? 0 );
					return (int) $cache[ $cache_key ];
				}
			}
		}

		$cache[ $cache_key ] = 0;
		return 0;
	}

	private static function debug_log( string $message, array $context = array() ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		$payload = $context ? wp_json_encode( $context ) : '';
		error_log( 'UFSC Competitions EntryFormRenderer: ' . $message . ( $payload ? ' ' . $payload : '' ) );
	}

	private static function get_birth_year( string $birthdate ): string {
		$birthdate = trim( $birthdate );
		if ( preg_match( '/^(\\d{4})-\\d{2}-\\d{2}$/', $birthdate, $matches ) ) {
			return $matches[1];
		}
		if ( preg_match( '/^(\\d{2})\\/(\\d{2})\\/(\\d{4})$/', $birthdate, $matches ) ) {
			return $matches[3];
		}

		return '';
	}
}
