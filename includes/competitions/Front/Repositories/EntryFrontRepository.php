<?php

namespace UFSC\Competitions\Front\Repositories;

use UFSC\Competitions\Db;
use UFSC\Competitions\Entries\EntriesWorkflow;
use UFSC\Competitions\Repositories\CategoryRepository;
use UFSC\Competitions\Repositories\EntryRepository;
use UFSC\Competitions\Repositories\RepositoryHelpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EntryFrontRepository {
	use RepositoryHelpers;

	private $columns = array();

	public function __construct() {
		$this->columns = $this->get_columns();
	}

	public function list_by_competition_and_club( int $competition_id, int $club_id ): array {
		global $wpdb;

		$competition_id = absint( $competition_id );
		$club_id = absint( $club_id );

		if ( ! $competition_id || ! $club_id ) {
			return array();
		}

		if ( ! $this->has_column( 'competition_id' ) || ! $this->has_column( 'club_id' ) ) {
			return array();
		}

		if ( class_exists( EntryRepository::class ) ) {
			$details_repo = new EntryRepository();
			if ( method_exists( $details_repo, 'list_with_details' ) ) {
				$rows = $details_repo->list_with_details(
					array(
						'competition_id' => $competition_id,
						'club_id' => $club_id,
						'view' => 'all',
					),
					0,
					0
				);
				if ( is_array( $rows ) ) {
					$rows = $this->normalize_entries_for_display( $rows );
					$this->maybe_log_entry_columns( $rows );
					return $rows;
				}
			}
		}

		$table = Db::entries_table();

		$where = array( 'competition_id = %d', 'club_id = %d' );
		if ( $this->has_column( 'deleted_at' ) ) {
			$where[] = 'deleted_at IS NULL';
		}

		$sql = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY created_at DESC',
			$competition_id,
			$club_id
		);

		$rows = $wpdb->get_results( $sql );

		$this->maybe_log_db_error( __METHOD__ . ':list' );

		$rows = is_array( $rows ) ? $rows : array();
		$rows = $this->normalize_entries_for_display( $rows );
		$this->maybe_log_entry_columns( $rows );

		return $rows;
	}

	public function list_by_competition( int $competition_id, array $filters = array(), int $limit = 0, int $offset = 0 ): array {
		global $wpdb;

		$competition_id = absint( $competition_id );
		if ( ! $competition_id ) {
			return array();
		}

		if ( class_exists( EntryRepository::class ) ) {
			$details_repo = new EntryRepository();
			if ( method_exists( $details_repo, 'list_with_details' ) ) {
				$details_filters = array(
					'competition_id' => $competition_id,
					'view'           => 'all',
				);
				if ( ! empty( $filters['status'] ) ) {
					$details_filters['status'] = (string) $filters['status'];
				}
				if ( function_exists( 'ufsc_lc_competitions_apply_scope_to_query_args' ) ) {
					$details_filters = ufsc_lc_competitions_apply_scope_to_query_args( $details_filters );
				}

				$rows = $details_repo->list_with_details( $details_filters, $limit, $offset );
				if ( is_array( $rows ) ) {
					$rows = $this->normalize_entries_for_display( $rows );
					$this->maybe_log_entry_columns( $rows );
					return $rows;
				}
			}
		}

		$table = Db::entries_table();
		$where = array( 'competition_id = %d' );
		$params = array( $competition_id );

		if ( $this->has_column( 'deleted_at' ) ) {
			$where[] = 'deleted_at IS NULL';
		}

		if ( ! empty( $filters['status'] ) && $this->has_column( 'status' ) ) {
			$where[] = 'status = %s';
			$params[] = (string) $filters['status'];
		}

		$limit_sql = '';
		if ( $limit > 0 ) {
			$offset = max( 0, $offset );
			$limit_sql = $wpdb->prepare( 'LIMIT %d OFFSET %d', $limit, $offset );
		}

		$sql = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . " ORDER BY created_at DESC {$limit_sql}",
			$params
		);

		$rows = $wpdb->get_results( $sql );
		$this->maybe_log_db_error( __METHOD__ . ':list_by_competition' );

		$rows = is_array( $rows ) ? $rows : array();
		$rows = $this->normalize_entries_for_display( $rows );
		$this->maybe_log_entry_columns( $rows );

		return $rows;
	}

	public function count_by_competition( int $competition_id, array $filters = array() ): int {
		global $wpdb;

		$competition_id = absint( $competition_id );
		if ( ! $competition_id ) {
			return 0;
		}

		if ( class_exists( EntryRepository::class ) ) {
			$details_repo = new EntryRepository();
			if ( method_exists( $details_repo, 'count_with_details' ) ) {
				$details_filters = array(
					'competition_id' => $competition_id,
					'view'           => 'all',
				);
				if ( ! empty( $filters['status'] ) ) {
					$details_filters['status'] = (string) $filters['status'];
				}
				if ( function_exists( 'ufsc_lc_competitions_apply_scope_to_query_args' ) ) {
					$details_filters = ufsc_lc_competitions_apply_scope_to_query_args( $details_filters );
				}

				return (int) $details_repo->count_with_details( $details_filters );
			}
		}

		$table = Db::entries_table();
		$where = array( 'competition_id = %d' );
		$params = array( $competition_id );

		if ( $this->has_column( 'deleted_at' ) ) {
			$where[] = 'deleted_at IS NULL';
		}

		if ( ! empty( $filters['status'] ) && $this->has_column( 'status' ) ) {
			$where[] = 'status = %s';
			$params[] = (string) $filters['status'];
		}

		$sql = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE " . implode( ' AND ', $where ),
			$params
		);

		$count = (int) $wpdb->get_var( $sql );
		$this->maybe_log_db_error( __METHOD__ . ':count_by_competition' );

		return $count;
	}

	public function get( int $entry_id ) {
		global $wpdb;

		$entry_id = absint( $entry_id );
		if ( ! $entry_id ) {
			return null;
		}

		$table = Db::entries_table();
		$where = array( 'id = %d' );
		if ( $this->has_column( 'deleted_at' ) ) {
			$where[] = 'deleted_at IS NULL';
		}

		$sql = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' LIMIT 1',
			$entry_id
		);

		$row = $wpdb->get_row( $sql );

		$this->maybe_log_db_error( __METHOD__ . ':get' );

		return $row ?: null;
	}

	public function find_active_by_competition_licensee( int $competition_id, int $licensee_id ) {
		global $wpdb;

		$competition_id = absint( $competition_id );
		$licensee_id = absint( $licensee_id );
		if ( ! $competition_id || ! $licensee_id ) {
			return null;
		}

		$licensee_column = $this->resolve_licensee_column();
		if ( '' === $licensee_column || ! $this->has_column( 'competition_id' ) ) {
			return null;
		}

		$table = Db::entries_table();
		$where = array(
			'competition_id = %d',
			"{$licensee_column} = %d",
		);

		if ( $this->has_column( 'deleted_at' ) ) {
			$where[] = 'deleted_at IS NULL';
		}

		$sql = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC LIMIT 1',
			$competition_id,
			$licensee_id
		);

		$row = $wpdb->get_row( $sql );
		$this->maybe_log_db_error( __METHOD__ );

		return $row ?: null;
	}

	public function insert( array $payload ): int {
		global $wpdb;

		$this->debug_payload_log(
			'insert_prepared_payload_before_mapping',
			array(
				'payload_keys' => array_keys( $payload ),
				'first_name'   => (string) ( $payload['first_name'] ?? $payload['prenom'] ?? '' ),
				'last_name'    => (string) ( $payload['last_name'] ?? $payload['nom'] ?? '' ),
				'birth_date'   => (string) ( $payload['birth_date'] ?? $payload['date_naissance'] ?? '' ),
				'license_number' => (string) ( $payload['license_number'] ?? $payload['numero_licence'] ?? '' ),
				'fighter_number' => (string) ( $payload['fighter_number'] ?? $payload['competition_number'] ?? $payload['dossard'] ?? '' ),
			)
		);

		$data = $this->prepare_payload( $payload, true );
		if ( empty( $data ) ) {
			return 0;
		}
		$this->debug_payload_log(
			'insert_prepared_payload_after_mapping',
			array(
				'payload_keys' => array_keys( $payload ),
				'prepared_keys' => array_keys( $data ),
				'licensee_id' => (int) ( $data['licensee_id'] ?? $data['licence_id'] ?? 0 ),
				'first_name' => (string) ( $data['first_name'] ?? $data['prenom'] ?? '' ),
				'last_name' => (string) ( $data['last_name'] ?? $data['nom'] ?? '' ),
				'birth_date' => (string) ( $data['birth_date'] ?? $data['birthdate'] ?? '' ),
				'birth_year' => (string) ( $data['birth_year'] ?? $data['annee_naissance'] ?? '' ),
				'license_number' => (string) ( $data['license_number'] ?? $data['licence_number'] ?? '' ),
				'category' => (string) ( $data['category'] ?? $data['category_name'] ?? '' ),
				'weight' => (string) ( $data['weight'] ?? $data['weight_kg'] ?? '' ),
				'weight_class' => (string) ( $data['weight_class'] ?? $data['weight_cat'] ?? '' ),
			)
		);
		$this->debug_payload_log(
			'insert_prepared_payload',
			array(
				'payload_keys' => array_keys( $payload ),
				'prepared_keys' => array_keys( $data ),
			)
		);

		$table = Db::entries_table();
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'UFSC INSERT PAYLOAD: ' . print_r( $data, true ) );
		}
		$id = \UFSC\Competitions\Services\EntryDeduplication::guarded_insert( $table, $data, $this->build_formats( $data ) );
		$this->maybe_log_db_error( __METHOD__ . ':insert' );
		if ( ! $id ) { return 0; }
		$confirmed = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id=%d AND competition_id=%d", $id, (int) ($data['competition_id'] ?? 0) ) );
		if ( ! empty( $wpdb->last_error ) || (int) $confirmed !== $id ) {
			$this->maybe_log_db_error( __METHOD__ . ':persistence_check' );
			return 0;
		}
		return $id;
	}

	public function update( int $entry_id, array $payload ): int {
		global $wpdb;

		$entry_id = absint( $entry_id );
		if ( ! $entry_id ) {
			return 0;
		}

		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return 0;
		}

		if ( 'draft' !== $this->get_entry_status( $entry ) ) {
			return 0;
		}

		$data = $this->prepare_payload( $payload, false );
		if ( empty( $data ) ) {
			return 0;
		}

		$table = Db::entries_table();
		$status_field = $this->get_status_storage_field();
		if ( ! $status_field ) return 0;
		$where = array( 'id' => $entry_id, $status_field => $entry->{$status_field} ?? null );
		$where_formats = array( '%d', '%s' );
		if ( $this->has_column( 'deleted_at' ) ) { $where['deleted_at'] = null; $where_formats[] = '%s'; }
		$updated = $wpdb->update(
			$table,
			$data,
			$where,
			$this->build_formats( $data ),
			$where_formats
		);

		$this->maybe_log_db_error( __METHOD__ . ':update' );

		return (int) $updated;
	}

	public function delete( int $entry_id ): int {
		global $wpdb;

		$entry_id = absint( $entry_id );
		if ( ! $entry_id ) {
			return 0;
		}

		$table = Db::entries_table();

		if ( $this->has_column( 'deleted_at' ) ) {
			$data = array(
				'deleted_at' => current_time( 'mysql' ),
			);
			if ( $this->has_column( 'deleted_by' ) ) {
				$data['deleted_by'] = get_current_user_id() ?: null;
			}
			if ( $this->has_column( 'updated_at' ) ) {
				$data['updated_at'] = current_time( 'mysql' );
			}
			if ( $this->has_column( 'updated_by' ) ) {
				$data['updated_by'] = get_current_user_id() ?: null;
			}

			$updated = $wpdb->update(
				$table,
				$data,
				array( 'id' => $entry_id ),
				$this->build_formats( $data ),
				array( '%d' )
			);

			$this->maybe_log_db_error( __METHOD__ . ':soft_delete' );
			if ( class_exists( '\\UFSC\\Competitions\\Services\\LogService' ) ) {
				( new \UFSC\Competitions\Services\LogService() )->audit(
					'entry_trashed',
					0,
					'entry',
					$entry_id,
					array( 'source' => 'front_repository_delete', 'soft_delete' => 1 )
				);
			}

			return (int) $updated;
		}

		if ( class_exists( '\\UFSC\\Competitions\\Services\\LogService' ) ) {
			( new \UFSC\Competitions\Services\LogService() )->audit(
				'entry_delete_blocked_no_trash_column',
				0,
				'entry',
				$entry_id,
				array( 'reason' => 'physical_delete_disabled_in_production' )
			);
		}

		return 0;
	}

	public function normalize_license_result( array $license ): array {
		$license_number = sanitize_text_field(
			(string) ( $license['license_number']
				?? $license['licence_number']
				?? $license['licensee_number']
				?? $license['license']
				?? $license['licence']
				?? $license['numero_licence']
				?? $license['numero_licence_asptt']
				?? $license['numero_asptt']
				?? $license['asptt_number']
				?? $license['numero_licence_delegataire']
				?? '' )
		);

		$fallback_label_parts = array_filter(
			array(
				trim(
					sanitize_text_field( (string) ( $license['last_name'] ?? $license['lastname'] ?? '' ) ) . ' ' .
					sanitize_text_field( (string) ( $license['first_name'] ?? $license['firstname'] ?? '' ) )
				),
				sanitize_text_field( (string) ( $license['birthdate'] ?? $license['birth_date'] ?? '' ) ),
				$license_number ? 'Licence ' . $license_number : '',
			)
		);

		$normalized = array(
			'id' => absint( $license['id'] ?? 0 ),
			'label' => sanitize_text_field( $license['label'] ?? implode( ' · ', $fallback_label_parts ) ),
			'first_name' => sanitize_text_field( $license['first_name'] ?? $license['firstname'] ?? '' ),
			'last_name' => sanitize_text_field( $license['last_name'] ?? $license['lastname'] ?? '' ),
			'birthdate' => sanitize_text_field( $license['birthdate'] ?? $license['birth_date'] ?? '' ),
			'sex' => sanitize_text_field( $license['sex'] ?? $license['gender'] ?? '' ),
			'weight' => isset( $license['weight'] ) ? $this->sanitize_float_value( $license['weight'] ) : null,
			'weight_class' => sanitize_text_field( $license['weight_class'] ?? '' ),
			'level' => sanitize_text_field( $license['level'] ?? '' ),
			'license_number' => $license_number,
			'asptt_number' => sanitize_text_field( $license['asptt_number'] ?? $license['numero_asptt'] ?? '' ),
			'club_id' => absint( $license['club_id'] ?? 0 ),
			'club_name' => sanitize_text_field( $license['club_name'] ?? $license['club_nom'] ?? '' ),
			'status' => sanitize_text_field( $license['status'] ?? $license['license_status'] ?? $license['statut'] ?? '' ),
			'is_selectable' => ! array_key_exists( 'is_selectable', $license ) || (bool) $license['is_selectable'],
			'warning' => sanitize_text_field( $license['warning'] ?? '' ),
		);

		if ( '' !== $normalized['birthdate'] && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $normalized['birthdate'] ) ) {
			$normalized['birthdate'] = '';
		}

		if ( '' === $normalized['label'] && ! empty( $normalized['id'] ) ) {
			$normalized['label'] = sprintf(
				/* translators: %d: licence id */
				__( 'Licencié #%d', 'ufsc-licence-competition' ),
				(int) $normalized['id']
			);
		}

		return $normalized;
	}

	private function normalize_entries_for_display( array $rows ): array {
		$normalized = array();

		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$row = (object) $row;
			}
			if ( ! is_object( $row ) ) {
				continue;
			}
			$normalized[] = $this->normalize_entry_for_display( $row );
		}

		return $normalized;
	}

	private function normalize_entry_for_display( object $entry ): object {
		$participant_type = isset( $entry->participant_type ) ? sanitize_key( (string) $entry->participant_type ) : '';
		if ( ! in_array( $participant_type, array( 'licensed_ufsc', 'external_non_licensed' ), true ) ) {
			$participant_type = 'licensed_ufsc';
		}
		$entry->participant_type = $participant_type;

		$license_last = $this->get_entry_value(
			$entry,
			array( 'licensee_last_name', 'last_name', 'lastname', 'nom' )
		);
		$license_first = $this->get_entry_value(
			$entry,
			array( 'licensee_first_name', 'first_name', 'firstname', 'prenom' )
		);

		$name = trim( $license_last . ' ' . $license_first );
		if ( '' === $name ) {
			$name = $this->get_entry_value( $entry, array( 'athlete_name', 'full_name', 'name', 'licensee_name' ) );
		}

		if ( '' !== $name ) {
			$entry->name = $name;
		}

		$birthdate = $this->get_entry_value(
			$entry,
			array( 'licensee_birthdate', 'birth_date', 'birthdate', 'date_of_birth', 'dob' )
		);
		if ( '' !== $birthdate ) {
			$entry->birth_date = $birthdate;
			$entry->birthdate = $birthdate;
		}

		$category_name = $this->get_entry_value(
			$entry,
			array( 'category_name', 'category_label', 'category_title', 'category' )
		);
		if ( '' === $category_name ) {
			$category_name = $this->resolve_category_name( $entry );
		}
		if ( '' !== $category_name ) {
			$entry->category_name = $category_name;
		}

		if ( ! isset( $entry->weight ) || '' === (string) $entry->weight ) {
			$weight = $this->get_entry_value( $entry, array( 'weight', 'weight_kg', 'poids' ) );
			if ( '' !== $weight ) {
				$entry->weight = $weight;
			}
		}

		if ( ( ! isset( $entry->updated_at ) || '' === (string) $entry->updated_at ) && isset( $entry->created_at ) ) {
			$entry->updated_at = $entry->created_at;
		}

		return $entry;
	}

	private function get_entry_value( object $entry, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $entry->{$key} ) && '' !== (string) $entry->{$key} ) {
				return (string) $entry->{$key};
			}
		}

		return '';
	}

	private function resolve_category_name( object $entry ): string {
		$category_id = absint( $entry->category_id ?? 0 );
		if ( ! $category_id || ! class_exists( CategoryRepository::class ) ) {
			return '';
		}

		static $cache = array();
		if ( ! array_key_exists( $category_id, $cache ) ) {
			$repo = new CategoryRepository();
			$category = $repo->get( $category_id, true );
			$cache[ $category_id ] = $category ? (string) ( $category->name ?? '' ) : '';
		}

		return (string) $cache[ $category_id ];
	}

	private function maybe_log_entry_columns( array $rows ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		if ( ! apply_filters( 'ufsc_competitions_front_debug_entries', false ) ) {
			return;
		}

		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}

		static $logged = false;
		if ( $logged ) {
			return;
		}

		$first = $rows[0] ?? null;
		if ( ! $first ) {
			return;
		}

		$columns = is_object( $first ) ? array_keys( get_object_vars( $first ) ) : array_keys( (array) $first );
		error_log( 'UFSC Front entries columns: ' . implode( ', ', $columns ) );
		$logged = true;
	}

	public function normalize_license_results( array $results, int $limit = 20 ): array {
		$normalized = array();
		$dropped = array(
			'non_array' => 0,
			'missing_id' => 0,
			'missing_label' => 0,
		);
		$dropped_samples = array(
			'missing_id' => array(),
			'missing_label' => array(),
		);

		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				$dropped['non_array']++;
				continue;
			}
			$item = $this->normalize_license_result( $result );
			if ( empty( $item['id'] ) ) {
				$dropped['missing_id']++;
				if ( count( $dropped_samples['missing_id'] ) < 5 ) {
					$dropped_samples['missing_id'][] = array(
						'raw_id' => $result['id'] ?? null,
						'raw_keys' => array_keys( $result ),
					);
				}
				continue;
			}
			if ( '' === $item['label'] ) {
				$dropped['missing_label']++;
				if ( count( $dropped_samples['missing_label'] ) < 5 ) {
					$dropped_samples['missing_label'][] = array(
						'id' => (int) $item['id'],
						'last_name' => (string) ( $item['last_name'] ?? '' ),
						'first_name' => (string) ( $item['first_name'] ?? '' ),
						'birthdate' => (string) ( $item['birthdate'] ?? '' ),
						'license_number' => (string) ( $item['license_number'] ?? '' ),
					);
				}
				continue;
			}
			$normalized[] = $item;
			if ( count( $normalized ) >= $limit ) {
				break;
			}
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log(
				'UFSC EntryFrontRepository normalize_license_results: ' .
				wp_json_encode(
					array(
						'raw_count' => count( $results ),
						'normalized_count' => count( $normalized ),
						'dropped' => $dropped,
						'dropped_samples' => $dropped_samples,
						'normalized_ids' => array_map(
							static function( $item ) {
								return (int) ( $item['id'] ?? 0 );
							},
							$normalized
						),
					)
				)
			);
		}

		return $normalized;
	}

	public function merge_license_payload( array $data, array $license ): array {
		if ( empty( $license['id'] ) ) {
			return $data;
		}

		$defaults = array(
			'first_name' => $license['first_name'] ?? '',
			'last_name' => $license['last_name'] ?? '',
			'birth_date' => $license['birthdate'] ?? '',
			'sex' => $license['sex'] ?? '',
			'weight' => $license['weight'] ?? '',
			'weight_class' => $license['weight_class'] ?? '',
			'license_number' => $license['license_number'] ?? '',
		);

		foreach ( $defaults as $key => $value ) {
			if ( '' === (string) ( $data[ $key ] ?? '' ) && '' !== (string) $value ) {
				$data[ $key ] = $value;
			}
		}

		if ( empty( $data['licensee_id'] ) ) {
			$data['licensee_id'] = (int) $license['id'];
		}

		return $data;
	}

	public function get_status_storage_field(): string {
		if ( $this->has_column( 'status' ) ) {
			return 'status';
		}
		if ( $this->has_column( 'notes' ) ) {
			return 'notes';
		}
		if ( $this->has_column( 'meta' ) ) {
			return 'meta';
		}
		if ( $this->has_column( 'metadata' ) ) {
			return 'metadata';
		}

		return '';
	}

	public function get_allowed_statuses(): array {
		$statuses = class_exists( EntriesWorkflow::class )
			? EntriesWorkflow::get_storage_statuses()
			: array( 'draft', 'submitted', 'pending', 'approved', 'rejected', 'cancelled' );
		$statuses = apply_filters( 'ufsc_entries_allowed_statuses', $statuses );
		if ( ! is_array( $statuses ) ) {
			return array( 'draft', 'submitted', 'pending', 'approved', 'rejected', 'cancelled' );
		}

		return array_values( array_unique( array_map( 'sanitize_key', $statuses ) ) );
	}

	public function get_entry_status( $entry ): string {
		if ( ! $entry ) {
			return 'draft';
		}

		$status_field = $this->get_status_storage_field();
		if ( 'status' === $status_field && isset( $entry->status ) ) {
			$status = sanitize_key( (string) $entry->status );
			return $this->normalize_status( $status );
		}

		if ( $status_field && isset( $entry->{$status_field} ) ) {
			$status = $this->extract_status_from_note( (string) $entry->{$status_field} );
			if ( $status ) {
				return $this->normalize_status( $status );
			}
		}

		return 'draft';
	}

	public function submit( int $entry_id, int $club_id ): array {
		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		if ( absint( $entry->club_id ?? 0 ) !== absint( $club_id ) ) {
			return $this->build_result( false, __( 'Action non autorisée.', 'ufsc-licence-competition' ) );
		}

		if ( 'draft' !== $this->get_entry_status( $entry ) ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}

		$data = array();
		if ( $this->has_column( 'submitted_at' ) ) {
			$data['submitted_at'] = current_time( 'mysql' );
		}

		return $this->update_status( $entry, 'submitted', $data );
	}

	public function withdraw( int $entry_id, int $club_id ): array {
		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		if ( absint( $entry->club_id ?? 0 ) !== absint( $club_id ) ) {
			return $this->build_result( false, __( 'Action non autorisée.', 'ufsc-licence-competition' ) );
		}

		$current = $this->get_entry_status( $entry );
		$can_reopen = (bool) apply_filters( 'ufsc_entries_allow_reopen_by_club', false, $entry, $club_id );
		if ( 'rejected' === $current && ! $can_reopen ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}
		if ( ! in_array( $current, array( 'submitted', 'pending', 'rejected' ), true ) ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}

		return $this->update_status( $entry, 'draft', array() );
	}

	public function cancel( int $entry_id, int $club_id ): array {
		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		if ( absint( $entry->club_id ?? 0 ) !== absint( $club_id ) ) {
			return $this->build_result( false, __( 'Action non autorisée.', 'ufsc-licence-competition' ) );
		}

		$current = $this->get_entry_status( $entry );
		if ( ! in_array( $current, array( 'draft', 'submitted', 'pending' ), true ) ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}

		return $this->update_status( $entry, 'cancelled', array() );
	}

	public function validate( int $entry_id, int $admin_user_id ): array {
		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		if ( ! in_array( $this->get_entry_status( $entry ), array( 'submitted', 'pending' ), true ) ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}

		$data = array();
		if ( $this->has_column( 'validated_at' ) ) {
			$data['validated_at'] = current_time( 'mysql' );
		}
		if ( $this->has_column( 'admin_note' ) ) {
			$data['admin_note'] = sprintf(
				/* translators: %d is the user id. */
				__( 'Validation UFSC par l’utilisateur #%d.', 'ufsc-licence-competition' ),
				$admin_user_id
			);
		}

		return $this->update_status( $entry, 'approved', $data, $admin_user_id );
	}

	public function reject( int $entry_id, int $admin_user_id, string $reason ): array {
		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		if ( ! in_array( $this->get_entry_status( $entry ), array( 'submitted', 'pending' ), true ) ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}

		$data = array();
		if ( $this->has_column( 'rejected_reason' ) ) {
			$data['rejected_reason'] = $this->sanitize_text_value( $reason );
		}
		if ( $this->has_column( 'admin_note' ) ) {
			$data['admin_note'] = sprintf(
				/* translators: %d is the user id. */
				__( 'Rejet UFSC par l’utilisateur #%d.', 'ufsc-licence-competition' ),
				$admin_user_id
			);
		}

		return $this->update_status( $entry, 'rejected', $data, $admin_user_id );
	}

	public function reopen( int $entry_id, int $admin_user_id ): array {
		$entry = $this->get( $entry_id );
		if ( ! $entry ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		if ( 'rejected' !== $this->get_entry_status( $entry ) ) {
			return $this->build_result( false, __( 'Statut invalide.', 'ufsc-licence-competition' ) );
		}

		return $this->update_status( $entry, 'draft', array(), $admin_user_id );
	}

	public function append_status_note( string $existing, string $status ): string {
		$existing = trim( $this->sanitize_text_value( $existing ) );
		$status = sanitize_key( $status );
		if ( '' === $status ) {
			return $existing;
		}

		if ( '' === $existing ) {
			return 'status:' . $status;
		}

		if ( false !== strpos( $existing, 'status:' . $status ) ) {
			return $existing;
		}

		return $existing . ' | status:' . $status;
	}

	public function has_entry_column( string $name ): bool {
		return $this->has_column( $name );
	}

	private function prepare_payload( array $payload, bool $is_insert ): array {
		$data = array();

		if ( isset( $payload['competition_id'] ) && $this->has_column( 'competition_id' ) ) {
			$data['competition_id'] = absint( $payload['competition_id'] );
		}

		if ( isset( $payload['club_id'] ) && $this->has_column( 'club_id' ) ) {
			$data['club_id'] = absint( $payload['club_id'] );
		}

		if ( isset( $payload['category_id'] ) && $this->has_column( 'category_id' ) ) {
			$data['category_id'] = absint( $payload['category_id'] );
		}

		$resolved_licensee_id = null;
		if ( isset( $payload['licensee_id'] ) ) {
			$resolved_licensee_id = absint( $payload['licensee_id'] );
		} elseif ( isset( $payload['licence_id'] ) ) {
			$resolved_licensee_id = absint( $payload['licence_id'] );
		}

		$has_licensee_column = $this->has_column( 'licensee_id' );
		$has_licence_column  = $this->has_column( 'licence_id' );
		if ( null !== $resolved_licensee_id ) {
			if ( $has_licensee_column ) {
				$data['licensee_id'] = $resolved_licensee_id;
			}
			if ( $has_licence_column ) {
				$data['licence_id'] = $resolved_licensee_id;
			}
		} elseif ( $is_insert ) {
			if ( $has_licensee_column ) {
				$data['licensee_id'] = 0;
			}
			if ( $has_licence_column ) {
				$data['licence_id'] = 0;
			}
		}

		if ( $this->has_column( 'status' ) ) {
			if ( $is_insert || array_key_exists( 'status', $payload ) ) {
				$default_status = $is_insert ? 'draft' : '';
				$status = sanitize_key( $payload['status'] ?? $default_status );
				$allowed_status = $this->get_allowed_statuses();
				if ( '' === $status || ! in_array( $status, $allowed_status, true ) ) {
					$status = $default_status;
				}
				if ( '' !== $status ) {
					$data['status'] = $status;
				}
			}
		}

		if ( isset( $payload['assigned_at'] ) && $this->has_column( 'assigned_at' ) ) {
			$data['assigned_at'] = sanitize_text_field( $payload['assigned_at'] );
		}

		$first_name = $this->sanitize_text_value( $payload['first_name'] ?? $payload['firstname'] ?? $payload['prenom'] ?? $payload['given_name'] ?? '' );
		$last_name = $this->sanitize_text_value( $payload['last_name'] ?? $payload['lastname'] ?? $payload['nom'] ?? $payload['family_name'] ?? '' );
		$participant_name = $this->sanitize_text_value( $payload['participant_name'] ?? $payload['athlete_name'] ?? $payload['full_name'] ?? $payload['name'] ?? $payload['licensee_name'] ?? '' );
		if ( '' === $first_name || '' === $last_name ) {
			$split = $this->split_participant_name( $participant_name );
			if ( '' === $first_name ) {
				$first_name = $split['first'];
			}
			if ( '' === $last_name ) {
				$last_name = $split['last'];
			}
		}
		$full_name = trim( $first_name . ' ' . $last_name );

		$this->map_string_value( $data, $first_name, array( 'first_name', 'firstname', 'prenom', 'given_name' ) );
		$this->map_string_value( $data, $last_name, array( 'last_name', 'lastname', 'nom', 'family_name' ) );

		if ( $full_name ) {
			$this->map_string_value( $data, $full_name, array( 'athlete_name', 'full_name', 'name', 'licensee_name', 'participant_name' ) );
		} elseif ( '' !== $participant_name ) {
			$this->map_string_value( $data, $participant_name, array( 'athlete_name', 'full_name', 'name', 'licensee_name', 'participant_name' ) );
		}

		$birth_date = $this->sanitize_date_value( $payload['birth_date'] ?? $payload['birthdate'] ?? $payload['date_of_birth'] ?? $payload['dob'] ?? $payload['date_naissance'] ?? '' );
		$this->map_string_value( $data, $birth_date, array( 'birth_date', 'birthdate', 'date_of_birth', 'dob', 'date_naissance' ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $birth_date ) ) {
			$birth_year = substr( $birth_date, 0, 4 );
			$this->map_string_value( $data, $birth_year, array( 'birth_year', 'year_of_birth', 'annee_naissance', 'year' ) );
		}

		$sex = $this->sanitize_text_value( $payload['sex'] ?? $payload['gender'] ?? $payload['sexe'] ?? '' );
		$this->map_string_value( $data, $sex, array( 'sex', 'gender', 'sexe' ) );

		$weight = $this->sanitize_float_value( $payload['weight'] ?? '' );
		$this->map_float_value( $data, $weight, array( 'weight', 'weight_kg', 'poids' ) );

		$weight_class = $this->sanitize_text_value( $payload['weight_class'] ?? '' );
		$this->map_string_value( $data, $weight_class, array( 'weight_class', 'weight_cat', 'weight_category' ) );

		$category = $this->sanitize_text_value( $payload['category'] ?? $payload['category_name'] ?? '' );
		$this->map_string_value( $data, $category, array( 'category', 'category_name' ) );

		$level = $this->sanitize_text_value( $payload['level'] ?? $payload['class'] ?? $payload['classe'] ?? '' );
		$this->map_string_value( $data, $level, array( 'level', 'class', 'classe' ) );

		$license_number = $this->sanitize_text_value( $payload['license_number'] ?? $payload['licence_number'] ?? $payload['numero_licence'] ?? $payload['numero_licence_asptt'] ?? '' );
		$this->map_string_value( $data, $license_number, array( 'license_number', 'licence_number', 'licensee_number', 'license', 'licence', 'numero_licence', 'numero_licence_asptt' ) );

		$fighter_number = isset( $payload['fighter_number'] ) ? absint( $payload['fighter_number'] ) : ( isset( $payload['competition_number'] ) ? absint( $payload['competition_number'] ) : absint( $payload['dossard'] ?? 0 ) );
		if ( $fighter_number > 0 ) {
			$this->map_int_value( $data, $fighter_number, array( 'fighter_number', 'competition_number', 'dossard' ) );
		}

		$club_name = $this->sanitize_text_value( $payload['club_name'] ?? $payload['club_nom'] ?? $payload['structure_name'] ?? '' );
		$this->map_string_value( $data, $club_name, array( 'club_name', 'club_nom', 'structure_name' ) );

		if ( isset( $payload['notes'] ) && $this->has_column( 'notes' ) ) {
			$data['notes'] = $this->sanitize_text_value( $payload['notes'] );
		}

		if ( isset( $payload['meta'] ) && $this->has_column( 'meta' ) ) {
			$data['meta'] = $this->sanitize_text_value( $payload['meta'] );
		}

		if ( isset( $payload['metadata'] ) && $this->has_column( 'metadata' ) ) {
			$data['metadata'] = $this->sanitize_text_value( $payload['metadata'] );
		}

		// Dates & authors.
		if ( $this->has_column( 'updated_at' ) ) {
			$data['updated_at'] = current_time( 'mysql' );
		}

		if ( $this->has_column( 'updated_by' ) ) {
			$data['updated_by'] = get_current_user_id() ?: null;
		}

		if ( $is_insert ) {
			if ( $this->has_column( 'created_at' ) ) {
				$data['created_at'] = current_time( 'mysql' );
			}
			if ( $this->has_column( 'created_by' ) ) {
				$data['created_by'] = get_current_user_id() ?: null;
			}
		}

		return $data;
	}

	private function debug_payload_log( string $message, array $context = array() ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		$payload = $context ? wp_json_encode( $context ) : '';
		error_log( 'UFSC EntryFrontRepository payload: ' . $message . ( $payload ? ' ' . $payload : '' ) );
	}

	private function map_string_value( array &$data, string $value, array $candidates ): void {
		if ( '' === $value ) {
			return;
		}

		foreach ( $candidates as $column ) {
			if ( $this->has_column( $column ) ) {
				$data[ $column ] = $value;
				return;
			}
		}
	}

	private function map_float_value( array &$data, $value, array $candidates ): void {
		if ( null === $value || '' === $value ) {
			return;
		}

		foreach ( $candidates as $column ) {
			if ( $this->has_column( $column ) ) {
				$data[ $column ] = $value;
				return;
			}
		}
	}

	private function map_int_value( array &$data, int $value, array $candidates ): void {
		if ( $value <= 0 ) {
			return;
		}

		foreach ( $candidates as $column ) {
			if ( $this->has_column( $column ) ) {
				$data[ $column ] = $value;
				return;
			}
		}
	}

	private function sanitize_text_value( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = sanitize_text_field( $value );
		return $value;
	}

	private function split_participant_name( string $participant_name ): array {
		$participant_name = trim( $participant_name );
		if ( '' === $participant_name ) {
			return array( 'first' => '', 'last' => '' );
		}

		$parts = preg_split( '/\s+/', $participant_name );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return array( 'first' => '', 'last' => '' );
		}
		if ( 1 === count( $parts ) ) {
			return array( 'first' => '', 'last' => sanitize_text_field( (string) $parts[0] ) );
		}

		$last  = (string) array_pop( $parts );
		$first = trim( implode( ' ', $parts ) );

		return array(
			'first' => sanitize_text_field( $first ),
			'last'  => sanitize_text_field( $last ),
		);
	}

	private function sanitize_date_value( $value ): string {
		$value = $this->sanitize_text_value( $value );
		if ( '' === $value ) {
			return '';
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $value ) ) {
			return substr( $value, 0, 10 );
		}

		if ( preg_match( '/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches ) ) {
			return $matches[3] . '-' . $matches[2] . '-' . $matches[1];
		}
		if ( preg_match( '/^(\d{2})-(\d{2})-(\d{4})$/', $value, $matches ) ) {
			return $matches[3] . '-' . $matches[2] . '-' . $matches[1];
		}

		return '';
	}

	private function sanitize_float_value( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		return (float) str_replace( ',', '.', $value );
	}

	private function build_formats( array $data ): array {
		$formats = array();

		foreach ( $data as $value ) {
			if ( is_int( $value ) ) {
				$formats[] = '%d';
			} elseif ( is_float( $value ) ) {
				$formats[] = '%f';
			} else {
				$formats[] = '%s';
			}
		}

		return $formats;
	}

	private function get_columns(): array {
		static $cached = null;

		if ( null !== $cached ) {
			return $cached;
		}

		global $wpdb;

		$table = Db::entries_table();
		$cols = $wpdb->get_col( "DESC {$table}", 0 );

		if ( ! is_array( $cols ) ) {
			$cols = array();
		}

		$cached = $cols;

		return $cached;
	}

	private function has_column( string $name ): bool {
		return in_array( $name, $this->columns, true );
	}

	private function extract_status_from_note( string $note ): string {
		if ( '' === $note ) {
			return '';
		}

		if ( preg_match_all( '/status:([a-z0-9_-]+)/', $note, $matches ) && ! empty( $matches[1] ) ) {
			$last = end( $matches[1] );
			return sanitize_key( (string) $last );
		}

		return '';
	}

	private function normalize_status( string $status ): string {
		if ( class_exists( EntriesWorkflow::class ) && method_exists( EntriesWorkflow::class, 'normalize_status' ) ) {
			$normalized = EntriesWorkflow::normalize_status( $status );
		} else {
			$normalized = sanitize_key( $status );
		}

		$allowed = $this->get_allowed_statuses();
		if ( ! in_array( $normalized, $allowed, true ) ) {
			return 'draft';
		}

		return $normalized;
	}

	private function resolve_licensee_column(): string {
		if ( $this->has_column( 'licensee_id' ) ) {
			return 'licensee_id';
		}
		if ( $this->has_column( 'licence_id' ) ) {
			return 'licence_id';
		}

		return '';
	}

	private function update_status( $entry, string $status, array $data, int $user_id = 0 ): array {
		global $wpdb;

		$entry_id = absint( $entry->id ?? 0 );
		if ( ! $entry_id ) {
			return $this->build_result( false, __( 'Inscription introuvable.', 'ufsc-licence-competition' ) );
		}

		$status = $this->normalize_status( $status );
		$status_field = $this->get_status_storage_field();
		if ( '' === $status_field ) {
			return $this->build_result( false, __( 'Statut indisponible.', 'ufsc-licence-competition' ) );
		}

		if ( 'status' === $status_field ) {
			$data['status'] = $status;
		} else {
			$current_value = isset( $entry->{$status_field} ) ? (string) $entry->{$status_field} : '';
			$data[ $status_field ] = $this->append_status_note( $current_value, $status );
		}

		if ( $this->has_column( 'updated_at' ) ) {
			$data['updated_at'] = current_time( 'mysql' );
		}
		if ( $this->has_column( 'updated_by' ) ) {
			$data['updated_by'] = $user_id ? $user_id : ( get_current_user_id() ?: null );
		}

		$table = Db::entries_table();
		// Compare-and-set: a concurrent status transition cannot silently overwrite this one.
		$where = array( 'id' => $entry_id, $status_field => $entry->{$status_field} ?? null );
		$formats = array( '%d', '%s' );
		if ( $this->has_column( 'deleted_at' ) ) {
			$where['deleted_at'] = null;
			$formats[] = '%s';
		}
		$updated = $wpdb->update(
			$table,
			$data,
			$where,
			$this->build_formats( $data ),
			$formats
		);

		$this->maybe_log_db_error( __METHOD__ . ':update_status' );

		if ( false === $updated ) {
			return $this->build_result( false, __( 'Une erreur est survenue.', 'ufsc-licence-competition' ) );
		}

		$refreshed = $this->get( $entry_id );
		if ( 1 !== $updated || ! $refreshed || $this->get_entry_status( $refreshed ) !== $status ) {
			return $this->build_result( false, __( 'Modification concurrente ou statut non confirmé. Actualisez le dossier.', 'ufsc-licence-competition' ), $refreshed );
		}

		return $this->build_result( true, __( 'Statut mis à jour.', 'ufsc-licence-competition' ), $refreshed );
	}

	private function build_result( bool $ok, string $message, $entry = null ): array {
		return array(
			'ok' => $ok,
			'message' => $message,
			'entry' => $entry,
		);
	}
}
