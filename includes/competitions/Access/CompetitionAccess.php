<?php

namespace UFSC\Competitions\Access;

use UFSC\Competitions\Capabilities;
use UFSC\Competitions\Front\Repositories\CompetitionReadRepository;
use UFSC\Competitions\Repositories\ClubRepository;
use UFSC\Competitions\Services\CompetitionMeta;
use UFSC\Competitions\Services\DisciplineRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CompetitionAccess {
	private const MODE_AFFILIATED = 'affiliated';
	private const MODE_ALL_CLUBS = 'all_clubs';
	private const MODE_CLUBS = 'clubs';
	private const MODE_REGIONS = 'regions';
	private const MODE_DISCIPLINES = 'disciplines';
	private const MODE_REGION_DISCIPLINE = 'region_discipline';

	public function can_view_competition( int $competition_id, int $club_id = 0, int $user_id = 0 ): AccessResult {
		$user_id = $this->resolve_user_id( $user_id );

		if ( $this->is_admin_bypass( $user_id ) ) {
			return $this->apply_capabilities( AccessResult::allow( array( 'scope' => 'view', 'admin' => true ) ), 'view' );
		}

		$settings = $this->get_settings( $competition_id );

		if ( $settings['public_read'] ) {
			$result = AccessResult::allow( array( 'scope' => 'view', 'public_read' => true ) );
			$result = $this->apply_capabilities( $result, 'view' );
			$this->debug_log( 'view', $competition_id, $user_id, $club_id, $settings, $result );
			return $result;
		}

		$result = $this->evaluate_access( $competition_id, $settings, $club_id, $user_id, 'view' );
		$result = $this->apply_capabilities( $result, 'view', $this->allow_details_on_denied( $result, $settings, $user_id ) );
		$this->debug_log( 'view', $competition_id, $user_id, $club_id, $settings, $result );

		return $result;
	}

	public function can_register( int $competition_id, int $club_id = 0, int $user_id = 0 ): AccessResult {
		$user_id = $this->resolve_user_id( $user_id );
		if ( $user_id <= 0 ) {
			return $this->apply_capabilities( AccessResult::deny( 'not_logged_in', array( 'scope' => 'register' ) ), 'register' );
		}

		if ( $this->is_admin_bypass( $user_id ) ) {
			return $this->apply_capabilities( AccessResult::allow( array( 'scope' => 'register', 'admin' => true ) ), 'register' );
		}

		$settings = $this->get_settings( $competition_id );
		$result = $this->evaluate_access( $competition_id, $settings, $club_id, $user_id, 'register' );
		if ( ! $result->allowed ) {
			$result = $this->apply_capabilities( $result, 'register' );
			$this->debug_log( 'register', $competition_id, $user_id, $club_id, $settings, $result );
			return $result;
		}

		if ( ! $this->is_registration_open( $competition_id, $result->context['club_id'] ?? 0 ) ) {
			$result = AccessResult::deny( 'registration_closed', array( 'scope' => 'register' ) );
			$result = $this->apply_capabilities( $result, 'register' );
			$this->debug_log( 'register', $competition_id, $user_id, $club_id, $settings, $result );
			return $result;
		}

		if ( $settings['require_valid_license'] && ! $this->has_valid_license( $competition_id, $result->context['club_id'] ?? 0, $user_id ) ) {
			$result = AccessResult::deny( 'invalid_license', array( 'scope' => 'register' ) );
			$result = $this->apply_capabilities( $result, 'register' );
			$this->debug_log( 'register', $competition_id, $user_id, $club_id, $settings, $result );
			return $result;
		}

		$result = $this->apply_capabilities( $result, 'register' );
		$this->debug_log( 'register', $competition_id, $user_id, $club_id, $settings, $result );
		return $result;
	}

	public function can_view_competition_for_club( int $competition_id, int $club_id, int $user_id = 0 ): AccessResult {
		$user_id = $this->resolve_user_id( $user_id );
		$settings = $this->get_settings( $competition_id );

		$result = $this->evaluate_access( $competition_id, $settings, $club_id, $user_id, 'view' );
		return $this->apply_capabilities( $result, 'view', $this->allow_details_on_denied( $result, $settings, $user_id ) );
	}

	public function can_register_for_club( int $competition_id, int $club_id, int $user_id = 0 ): AccessResult {
		$user_id = $this->resolve_user_id( $user_id );
		if ( $user_id <= 0 ) {
			return $this->apply_capabilities( AccessResult::deny( 'not_logged_in', array( 'scope' => 'register' ) ), 'register' );
		}
		$settings = $this->get_settings( $competition_id );
		$result = $this->evaluate_access( $competition_id, $settings, $club_id, $user_id, 'register' );

		if ( ! $result->allowed ) {
			return $this->apply_capabilities( $result, 'register' );
		}

		if ( ! $this->is_registration_open( $competition_id, $result->context['club_id'] ?? 0 ) ) {
			$result = AccessResult::deny( 'registration_closed', array( 'scope' => 'register' ) );
			return $this->apply_capabilities( $result, 'register' );
		}

		if ( $settings['require_valid_license'] && ! $this->has_valid_license( $competition_id, $result->context['club_id'] ?? 0, $user_id ) ) {
			$result = AccessResult::deny( 'invalid_license', array( 'scope' => 'register' ) );
			return $this->apply_capabilities( $result, 'register' );
		}

		return $this->apply_capabilities( $result, 'register' );
	}

	public function can_view_engaged_list( int $competition_id, int $club_id = 0, int $user_id = 0 ): AccessResult {
		$result = $this->can_register( $competition_id, $club_id, $user_id );
		$result->context['scope'] = 'engaged_list';
		return $this->apply_capabilities( $result, 'engaged_list' );
	}

	public function get_denied_message( AccessResult $result ): string {
		$scope = $result->context['scope'] ?? '';

		switch ( $result->reason_code ) {
			case 'not_logged_in':
				return 'register' === $scope
					? __( 'Vous devez être connecté pour vous inscrire à cette compétition.', 'ufsc-licence-competition' )
					: __( 'Vous devez être connecté pour accéder à cette compétition.', 'ufsc-licence-competition' );
			case 'not_club':
				return __( 'Accès réservé : aucun club associé à votre compte.', 'ufsc-licence-competition' );
			case 'club_not_linked':
			case 'club_not_resolved':
				return __( 'Accès réservé : impossible d’identifier votre club.', 'ufsc-licence-competition' );
			case 'not_affiliated':
				return __( 'Accès réservé aux clubs affiliés UFSC.', 'ufsc-licence-competition' );
			case 'club_region_missing':
				return __( 'Votre club n’a pas de région renseignée. Merci de contacter l’administration UFSC pour mise à jour.', 'ufsc-licence-competition' );
			case 'club_not_allowed':
				return __( 'Accès réservé : votre club ne fait pas partie des clubs autorisés pour cette compétition.', 'ufsc-licence-competition' );
			case 'region_mismatch':
				$regions = $this->format_list( $result->context['allowed_regions'] ?? array() );
				if ( $regions ) {
					return sprintf(
						/* translators: %s: regions list */
						__( 'Accès réservé aux clubs de la région : %s.', 'ufsc-licence-competition' ),
						$regions
					);
				}
				return __( 'Accès réservé aux clubs de la région autorisée.', 'ufsc-licence-competition' );
			case 'discipline_mismatch':
				$disciplines = $this->format_list( $result->context['allowed_disciplines_labels'] ?? array() );
				if ( $disciplines ) {
					return sprintf(
						/* translators: %s: disciplines list */
						__( 'Accès réservé aux clubs de la discipline : %s.', 'ufsc-licence-competition' ),
						$disciplines
					);
				}
				return __( 'Accès réservé aux clubs de la discipline autorisée.', 'ufsc-licence-competition' );
			case 'registration_closed':
				return __( 'Les inscriptions sont fermées pour cette compétition.', 'ufsc-licence-competition' );
			case 'invalid_license':
				return __( 'Accès réservé : une licence valide est requise pour s’inscrire.', 'ufsc-licence-competition' );
			case 'not_allowed_by_rule':
				return __( 'Accès réservé : vous ne remplissez pas les conditions définies pour cette compétition.', 'ufsc-licence-competition' );
			default:
				return __( 'Accès refusé.', 'ufsc-licence-competition' );
		}
	}

	public function get_access_settings( int $competition_id ): array {
		return $this->get_settings( $competition_id );
	}

	public function get_access_summary( int $competition_id ): string {
		$settings = $this->get_settings( $competition_id );

		$labels = array();
		if ( $settings['public_read'] ) {
			$labels[] = __( 'Public (lecture)', 'ufsc-licence-competition' );
		}

		switch ( $settings['access_mode'] ) {
			case self::MODE_ALL_CLUBS:
				$labels[] = __( 'Tous les clubs', 'ufsc-licence-competition' );
				break;
			case self::MODE_CLUBS:
				$labels[] = __( 'Clubs sélectionnés', 'ufsc-licence-competition' );
				break;
			case self::MODE_REGIONS:
				$labels[] = __( 'Par régions', 'ufsc-licence-competition' );
				break;
			case self::MODE_DISCIPLINES:
				$labels[] = __( 'Par disciplines', 'ufsc-licence-competition' );
				break;
			case self::MODE_REGION_DISCIPLINE:
				$labels[] = __( 'Région + discipline', 'ufsc-licence-competition' );
				break;
			case self::MODE_AFFILIATED:
			default:
				$labels[] = __( 'Clubs affiliés', 'ufsc-licence-competition' );
				break;
		}

		if ( $settings['require_affiliated'] && self::MODE_AFFILIATED !== $settings['access_mode'] ) {
			$labels[] = __( 'Affiliation requise', 'ufsc-licence-competition' );
		}

		return implode( ' · ', array_filter( $labels ) );
	}

	private function evaluate_access( int $competition_id, array $settings, int $club_id, int $user_id, string $scope ): AccessResult {
		if ( $this->rules_empty( $competition_id ) ) {
			return AccessResult::allow( array( 'scope' => $scope, 'legacy' => true ) );
		}

		$club_id = $club_id ?: $this->resolve_club_id( $user_id );

		if ( $settings['require_logged_in_club'] && ! $user_id ) {
			return AccessResult::deny( 'not_logged_in', array( 'scope' => $scope ) );
		}

		$mode = $settings['access_mode'];
		$requires_club = $settings['require_logged_in_club'] || in_array(
			$mode,
			array(
				self::MODE_AFFILIATED,
				self::MODE_ALL_CLUBS,
				self::MODE_CLUBS,
				self::MODE_REGIONS,
				self::MODE_DISCIPLINES,
				self::MODE_REGION_DISCIPLINE,
			),
			true
		);

		if ( $requires_club && ! $club_id ) {
			return AccessResult::deny( 'club_not_linked', array( 'scope' => $scope ) );
		}

		$club_repo = new ClubRepository();
		$club = $club_id ? $club_repo->get( $club_id ) : null;
		if ( $requires_club && ! $club ) {
			return AccessResult::deny( 'not_club', array( 'scope' => $scope, 'club_id' => $club_id ) );
		}

		if ( $settings['require_affiliated'] && ! $this->is_affiliated( $user_id, $club_id ) ) {
			return AccessResult::deny( 'not_affiliated', array( 'scope' => $scope, 'club_id' => $club_id ) );
		}

		$club_region_raw = $this->extract_club_region_raw( $club );
		$club_region_norm = $this->normalize_region_value( $club_region_raw );

		$context = array(
			'scope' => $scope,
			'club_id' => $club_id,
			'club_region' => $club_region_raw,
			'club_region_normalized' => $club_region_norm,
		);

		switch ( $mode ) {
			case self::MODE_ALL_CLUBS:
				return AccessResult::allow( $context );
			case self::MODE_CLUBS:
				if ( in_array( $club_id, $settings['allowed_club_ids'], true ) ) {
					return AccessResult::allow( $context );
				}
				return AccessResult::deny( 'club_not_allowed', $context );
			case self::MODE_REGIONS:
				if ( '' === $club_region_norm ) {
					return AccessResult::deny( 'club_region_missing', $context );
				}
				if ( $this->club_matches_region( $club, $settings['allowed_regions_keys'] ) ) {
					return AccessResult::allow( $context );
				}
				return AccessResult::deny(
					'region_mismatch',
					array_merge(
						$context,
						array(
							'allowed_regions' => $settings['allowed_regions_labels'],
						)
					)
				);
			case self::MODE_DISCIPLINES:
				if ( $this->club_matches_disciplines( $club, $settings['allowed_disciplines'] ) ) {
					return AccessResult::allow( $context );
				}
				return AccessResult::deny(
					'discipline_mismatch',
					array_merge(
						$context,
						array(
							'allowed_disciplines' => $settings['allowed_disciplines'],
							'allowed_disciplines_labels' => $this->get_discipline_labels( $settings['allowed_disciplines'] ),
						)
					)
				);
			case self::MODE_REGION_DISCIPLINE:
				if ( '' === $club_region_norm ) {
					return AccessResult::deny( 'club_region_missing', $context );
				}
				$region_ok = $this->club_matches_region( $club, $settings['allowed_regions_keys'] );
				$discipline_ok = $this->club_matches_disciplines( $club, $settings['allowed_disciplines'] );
				if ( $region_ok && $discipline_ok ) {
					return AccessResult::allow( $context );
				}
				$reason = $region_ok ? 'discipline_mismatch' : 'region_mismatch';
				$extra_context = array(
					'allowed_regions' => $settings['allowed_regions_labels'],
					'allowed_disciplines' => $settings['allowed_disciplines'],
					'allowed_disciplines_labels' => $this->get_discipline_labels( $settings['allowed_disciplines'] ),
				);
				return AccessResult::deny( $reason, array_merge( $context, $extra_context ) );
			case self::MODE_AFFILIATED:
			default:
				return AccessResult::allow( $context );
		}
	}

	private function get_settings( int $competition_id ): array {
		$meta = CompetitionMeta::get( $competition_id );

		$access_mode = sanitize_key( (string) ( $meta['access_mode'] ?? self::MODE_AFFILIATED ) );
		$allowed_modes = array(
			self::MODE_AFFILIATED,
			self::MODE_ALL_CLUBS,
			self::MODE_CLUBS,
			self::MODE_REGIONS,
			self::MODE_DISCIPLINES,
			self::MODE_REGION_DISCIPLINE,
		);
		if ( ! in_array( $access_mode, $allowed_modes, true ) ) {
			$access_mode = self::MODE_AFFILIATED;
		}

		$allowed_regions_labels = $this->normalize_region_labels( $meta['allowed_regions'] ?? array() );
		$allowed_regions_keys = $this->normalize_region_list( $meta['allowed_regions_keys'] ?? array() );
		$allowed_regions_map = $this->build_region_map( $allowed_regions_labels, $allowed_regions_keys );
		$allowed_regions_keys = array_keys( $allowed_regions_map );
		$allowed_regions_labels = array_values( $allowed_regions_map );
		$allowed_disciplines = $this->normalize_discipline_list( $meta['allowed_disciplines'] ?? array() );
		$allowed_club_ids = $this->normalize_int_list( $meta['allowed_club_ids'] ?? array() );

		return array(
			'access_mode' => $access_mode,
			'allowed_regions_labels' => $allowed_regions_labels,
			'allowed_regions_keys' => $allowed_regions_keys,
			'allowed_disciplines' => $allowed_disciplines,
			'allowed_club_ids' => $allowed_club_ids,
			'public_read' => ! empty( $meta['public_read'] ),
			'require_affiliated' => isset( $meta['require_affiliated'] ) ? (bool) $meta['require_affiliated'] : true,
			'require_logged_in_club' => isset( $meta['require_logged_in_club'] ) ? (bool) $meta['require_logged_in_club'] : true,
			'require_valid_license' => ! empty( $meta['require_valid_license'] ),
		);
	}

	private function allow_details_on_denied( AccessResult $result, array $settings, int $user_id ): bool {
		if ( $result->allowed ) {
			return true;
		}

		if ( $user_id <= 0 ) {
			return false;
		}

		$blocked_reasons = array(
			'not_logged_in',
			'not_club',
		);

		$allow = ! in_array( $result->reason_code, $blocked_reasons, true );
		return (bool) apply_filters( 'ufsc_competitions_access_allow_details_on_denied', $allow, $result, $settings );
	}

	private function apply_capabilities( AccessResult $result, string $scope, bool $allow_details_override = false ): AccessResult {
		$allowed = (bool) $result->allowed;
		$result->can_view_details = $allowed || $allow_details_override;
		$result->can_register = $allowed && 'register' === $scope;
		$can_view_engaged = $allowed && in_array( $scope, array( 'register', 'engaged_list' ), true );
		$result->can_view_engaged_list = $can_view_engaged;
		$result->can_view_engaged = $can_view_engaged;
		$result->can_export_engaged = $allowed && in_array( $scope, array( 'register', 'engaged_list' ), true );

		return $result;
	}

	private function resolve_user_id( int $user_id ): int {
		if ( $user_id > 0 ) {
			return $user_id;
		}

		return is_user_logged_in() ? (int) get_current_user_id() : 0;
	}

	private function resolve_club_id( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}

		if ( function_exists( 'ufsc_lc_get_current_club_id' ) ) {
			return (int) ufsc_lc_get_current_club_id( $user_id );
		}

		return 0;
	}

	private function is_admin_bypass( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( class_exists( Capabilities::class ) && Capabilities::user_can_manage() ) {
			return true;
		}

		return false;
	}

	private function is_affiliated( int $user_id, int $club_id ): bool {
		if ( $user_id <= 0 || $club_id <= 0 ) {
			return false;
		}

		$required_capability = class_exists( 'UFSC_LC_Settings_Page' ) ? \UFSC_LC_Settings_Page::get_club_access_capability() : '';
		$required_capability = apply_filters( 'ufsc_competitions_access_affiliation_capability', $required_capability, $club_id, $user_id );

		if ( '' === $required_capability ) {
			return true;
		}

		return ufsc_lc_user_can( $required_capability, $user_id );
	}

	private function club_matches_region( $club, array $allowed_regions ): bool {
		if ( ! is_object( $club ) ) {
			return false;
		}

		if ( empty( $allowed_regions ) ) {
			return false;
		}

		$club_region = $this->normalize_region_value( $this->extract_club_region_raw( $club ) );
		if ( '' === $club_region ) {
			return false;
		}

		foreach ( $allowed_regions as $region ) {
			if ( $region === $club_region ) {
				return true;
			}
		}

		return false;
	}

	private function club_matches_disciplines( $club, array $allowed_disciplines ): bool {
		if ( ! is_object( $club ) ) {
			return false;
		}

		if ( empty( $allowed_disciplines ) ) {
			return false;
		}

		$club_disciplines = $this->extract_club_disciplines( $club );
		if ( empty( $club_disciplines ) ) {
			return false;
		}

		return (bool) array_intersect( $club_disciplines, $allowed_disciplines );
	}

	private function extract_club_disciplines( $club ): array {
		if ( ! is_object( $club ) ) {
			return array();
		}

		if ( function_exists( 'ufsc_lc_extract_club_disciplines' ) ) {
			return ufsc_lc_extract_club_disciplines( $club );
		}

		$raw = '';
		if ( isset( $club->discipline ) ) {
			$raw = (string) $club->discipline;
		} elseif ( isset( $club->disciplines ) ) {
			$raw = (string) $club->disciplines;
		}

		$raw = trim( $raw );
		if ( '' === $raw ) {
			return array();
		}

		$parts = array_map( 'trim', preg_split( '/[;,]/', $raw ) );
		$parts = array_filter( $parts );

		$disciplines = array();
		foreach ( $parts as $part ) {
			$key = $this->normalize_discipline_value( (string) $part );
			if ( '' !== $key ) {
				$disciplines[] = $key;
			}
		}

		return array_values( array_unique( $disciplines ) );
	}

	private function normalize_string_list( $values, bool $use_keys = false ): array {
		if ( ! is_array( $values ) ) {
			$values = array( $values );
		}

		$out = array();
		foreach ( $values as $value ) {
			$value = is_scalar( $value ) ? (string) $value : '';
			$value = trim( $value );
			if ( '' === $value ) {
				continue;
			}
			$clean = $use_keys ? sanitize_key( $value ) : sanitize_text_field( $value );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}

		return array_values( array_unique( $out ) );
	}

	private function normalize_region_value( string $value ): string {
		if ( function_exists( 'ufsc_lc_normalize_region_key' ) ) {
			return ufsc_lc_normalize_region_key( $value );
		}

		$value = trim( $value );
		return '' !== $value ? strtolower( $value ) : '';
	}

	private function normalize_discipline_value( string $value ): string {
		if ( function_exists( 'ufsc_lc_normalize_discipline' ) ) {
			return ufsc_lc_normalize_discipline( $value );
		}

		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		return sanitize_key( $value );
	}

	private function normalize_region_list( $values ): array {
		if ( ! is_array( $values ) ) {
			$values = array( $values );
		}

		$out = array();
		foreach ( $values as $value ) {
			$value = is_scalar( $value ) ? (string) $value : '';
			$clean = $this->normalize_region_value( $value );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}

		return array_values( array_unique( $out ) );
	}

	private function normalize_region_labels( $values ): array {
		return $this->normalize_string_list( $values, false );
	}

	private function build_region_map( array $labels, array $keys ): array {
		$map = array();

		foreach ( $labels as $label ) {
			$key = $this->normalize_region_value( (string) $label );
			if ( '' === $key ) {
				continue;
			}
			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = (string) $label;
			}
		}

		foreach ( $keys as $key ) {
			$key = $this->normalize_region_value( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = (string) $key;
			}
		}

		return $map;
	}

	private function extract_club_region_raw( $club ): string {
		if ( ! is_object( $club ) ) {
			return '';
		}

		$region_fields = array( 'region', 'ufsc_region', 'club_region', 'region_name' );
		foreach ( $region_fields as $field ) {
			if ( isset( $club->{$field} ) ) {
				$value = trim( (string) $club->{$field} );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	private function normalize_discipline_list( $values ): array {
		if ( ! is_array( $values ) ) {
			$values = array( $values );
		}

		$out = array();
		foreach ( $values as $value ) {
			$value = is_scalar( $value ) ? (string) $value : '';
			$clean = $this->normalize_discipline_value( $value );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}

		return array_values( array_unique( $out ) );
	}

	private function normalize_int_list( $values ): array {
		if ( ! is_array( $values ) ) {
			$values = array( $values );
		}

		$out = array();
		foreach ( $values as $value ) {
			$id = absint( $value );
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}

		return array_values( array_unique( $out ) );
	}

	private function format_list( array $values ): string {
		$values = array_filter( array_map( 'trim', $values ) );
		if ( empty( $values ) ) {
			return '';
		}

		return implode( ' / ', $values );
	}

	private function get_discipline_labels( array $disciplines ): array {
		$labels = array();
		foreach ( $disciplines as $discipline ) {
			$labels[] = DisciplineRegistry::get_label( $discipline );
		}

		return $labels;
	}

	private function is_registration_open( int $competition_id, int $club_id = 0 ): bool {
		if ( ! class_exists( CompetitionReadRepository::class ) ) {
			return false;
		}

		$repo = new CompetitionReadRepository();
		$competition = $repo->get( $competition_id );
		if ( ! $competition ) {
			return false;
		}

		if ( class_exists( '\UFSC\\Competitions\\Front\\Entries\\EntriesModule' ) ) {
			return \UFSC\Competitions\Front\Entries\EntriesModule::is_registration_open( $competition, $club_id );
		}

		if ( empty( $competition->status ) || 'open' !== (string) $competition->status ) {
			return false;
		}

		return true;
	}

	private function has_valid_license( int $competition_id, int $club_id, int $user_id ): bool {
		$native_result = $this->has_valid_license_native( $club_id );
		$filtered      = apply_filters( 'ufsc_competitions_access_valid_license', $native_result, $competition_id, $club_id, $user_id );
		$allowed       = (bool) $filtered;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $native_result !== $allowed ) {
			error_log(
				'UFSC Competitions access valid license overridden: ' . wp_json_encode(
					array(
						'competition_id' => $competition_id,
						'club_id'        => $club_id,
						'user_id'        => $user_id,
						'native'         => $native_result,
						'filtered'       => $allowed,
					)
				)
			);
		}

		return $allowed;
	}

	private function has_valid_license_native( int $club_id ): bool {
		$club_id = absint( $club_id );
		if ( $club_id <= 0 ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'ufsc_licences';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $found !== $table ) {
			return false;
		}

		$columns_raw = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
		$columns = is_array( $columns_raw ) ? array_map( 'strtolower', $columns_raw ) : array();
		if ( empty( $columns ) ) {
			return false;
		}

		$where  = array( '1=1' );
		$params = array();

		if ( in_array( 'club_id', $columns, true ) ) {
			$where[]  = 'club_id = %d';
			$params[] = $club_id;
		}

		if ( in_array( 'deleted_at', $columns, true ) ) {
			$where[] = "(deleted_at IS NULL OR deleted_at = '')";
		}

		$status_column = $this->resolve_first_existing_column(
			$columns,
			array( 'status', 'statut', 'etat', 'state', 'license_status', 'licence_status' )
		);
		if ( '' !== $status_column ) {
			$invalid_statuses = array(
				'inactive',
				'inactif',
				'invalide',
				'invalid',
				'expired',
				'expire',
				'suspended',
				'suspendu',
				'cancelled',
				'annule',
				'deleted',
				'supprime',
				'rejected',
				'refused',
				'blocked',
				'bloque',
			);
			$placeholders = implode( ', ', array_fill( 0, count( $invalid_statuses ), '%s' ) );
			$where[] = "( {$status_column} IS NULL OR {$status_column} = '' OR LOWER({$status_column}) NOT IN ({$placeholders}) )";
			$params  = array_merge( $params, $invalid_statuses );
		}

		$expiry_column = $this->resolve_first_existing_column(
			$columns,
			array(
				'date_fin_validite',
				'date_validite',
				'valid_until',
				'expires_at',
				'expiration_date',
				'date_expiration',
				'date_fin_licence',
				'date_fin_licence_asptt',
				'date_echeance',
			)
		);
		if ( '' !== $expiry_column ) {
			$where[]  = "( {$expiry_column} IS NULL OR {$expiry_column} = '' OR {$expiry_column} >= %s )";
			$params[] = current_time( 'Y-m-d' );
		}

		$sql = "SELECT id FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT 1';
		if ( ! empty( $params ) ) {
			$sql = $wpdb->prepare( $sql, $params );
		}

		return (int) $wpdb->get_var( $sql ) > 0;
	}

	private function resolve_first_existing_column( array $columns, array $candidates ): string {
		foreach ( $candidates as $candidate ) {
			$name = strtolower( (string) $candidate );
			if ( in_array( $name, $columns, true ) ) {
				return $name;
			}
		}

		return '';
	}

	private function debug_log( string $scope, int $competition_id, int $user_id, int $club_id, array $settings, AccessResult $result ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		if ( ! Capabilities::user_can_manage() ) {
			return;
		}

		static $logged = false;
		if ( $logged ) {
			return;
		}
		$logged = true;

		$normalized_region = $result->context['club_region_normalized'] ?? $this->normalize_region_value( (string) ( $result->context['club_region'] ?? '' ) );
		$allowed_regions_labels = $settings['allowed_regions_labels'] ?? array();
		$allowed_regions_keys = $settings['allowed_regions_keys'] ?? array();

		$payload = array(
			'scope' => $scope,
			'competition_id' => $competition_id,
			'club_id' => $result->context['club_id'] ?? $club_id,
			'club_region_raw' => $result->context['club_region'] ?? '',
			'normalized_region' => $normalized_region,
			'allowed_regions_labels' => $allowed_regions_labels,
			'allowed_regions_keys' => $allowed_regions_keys,
			'access_mode' => $settings['access_mode'] ?? '',
			'allowed' => $result->allowed,
			'reason_code' => $result->reason_code,
			'can_view_details' => $result->can_view_details,
			'can_register' => $result->can_register,
			'can_view_engaged_list' => $result->can_view_engaged_list,
			'can_export_engaged' => $result->can_export_engaged,
		);

		error_log( 'UFSC Competitions access: ' . wp_json_encode( $payload ) );
	}

	private function rules_empty( int $competition_id ): bool {
		if ( $competition_id <= 0 ) {
			return false;
		}

		if ( ! class_exists( CompetitionMeta::class ) ) {
			return false;
		}

		return ! CompetitionMeta::has_rules( $competition_id );
	}
}
