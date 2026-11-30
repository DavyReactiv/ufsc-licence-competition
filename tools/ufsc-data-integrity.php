<?php
/**
 * Read-only inventory for WP-CLI: wp eval-file /private/ufsc-data-integrity.php
 * Redirect stdout to a private JSON file outside the web root.
 * Run on the old installation BEFORE replacing any plugin files.
 */
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit; }

global $wpdb;
$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ufsc_' ) . '%' ) );
if ( $wpdb->last_error || ! is_array( $tables ) ) { WP_CLI::error( 'Inventaire des tables impossible.' ); }
$required = array( 'ufsc_competitions', 'ufsc_competition_entries', 'ufsc_fights', 'ufsc_clubs', 'ufsc_licences' );
foreach ( $required as $suffix ) {
    if ( ! in_array( $wpdb->prefix . $suffix, $tables, true ) ) { WP_CLI::error( 'Table indispensable absente : ' . $suffix ); }
}
$tables = array_unique( array_merge( $tables, array( $wpdb->options, $wpdb->users, $wpdb->usermeta, $wpdb->posts, $wpdb->postmeta ) ) );
sort( $tables, SORT_STRING );
$report = array( 'format' => 1, 'generated_utc' => gmdate( 'c' ), 'prefix' => $wpdb->prefix, 'tables' => array() );
foreach ( $tables as $table ) {
    if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $table ) ) { WP_CLI::error( 'Nom de table non pris en charge.' ); }
    $columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
    if ( ! $columns || $wpdb->last_error ) { WP_CLI::error( 'Colonnes illisibles : ' . $table ); }
    $keys = $wpdb->get_results( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
    if ( $wpdb->last_error ) { WP_CLI::error( 'Clé primaire illisible : ' . $table ); }
    usort( $keys, static function( $a, $b ) { return (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']; } );
    $pk = array_column( $keys, 'Column_name' );
    foreach ( array_merge( $columns, $pk ) as $column ) {
        if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $column ) ) { WP_CLI::error( 'Colonne non prise en charge : ' . $table ); }
    }
    $count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
    if ( null === $count || $wpdb->last_error ) { WP_CLI::error( 'Comptage impossible : ' . $table ); }
    $entry = array( 'count' => (int) $count, 'columns' => $columns, 'primary_key' => $pk, 'id_sha256' => null, 'content_sha256' => null );
    if ( $pk ) {
        $order = implode( ',', array_map( static function( $v ) { return '`' . $v . '`'; }, $pk ) );
        $ids = hash_init( 'sha256' ); $data = hash_init( 'sha256' ); $seen = 0;
        for ( $offset = 0; $offset < (int) $count; $offset += 250 ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY {$order} LIMIT %d OFFSET %d", 250, $offset ), ARRAY_A );
            if ( ! is_array( $rows ) || $wpdb->last_error ) { WP_CLI::error( 'Lecture interrompue : ' . $table ); }
            foreach ( $rows as $row ) {
                $identity = array(); foreach ( $pk as $key ) { $identity[] = $row[$key]; }
                hash_update( $ids, serialize( $identity ) );
                ksort( $row, SORT_STRING );
                hash_update( $data, serialize( $row ) ); ++$seen;
            }
        }
        if ( $seen !== (int) $count ) { WP_CLI::error( 'Nombre de lignes instable : ' . $table ); }
        $entry['id_sha256'] = hash_final( $ids ); $entry['content_sha256'] = hash_final( $data );
    }
    $after = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
    if ( $wpdb->last_error || (string) $after !== (string) $count ) { WP_CLI::error( 'Table modifiée pendant la lecture : ' . $table ); }
    $report['tables'][$table] = $entry;
}
$json = wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
if ( ! is_string( $json ) ) { WP_CLI::error( 'Encodage du rapport impossible.' ); }
WP_CLI::line( $json );
