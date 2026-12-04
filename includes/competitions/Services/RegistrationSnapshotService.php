<?php
namespace UFSC\Competitions\Services;

use UFSC\Competitions\Db;

if (!defined('ABSPATH')) { exit; }

/** Private, bounded, encrypted local snapshots. No destructive restore. */
final class RegistrationSnapshotService {
    const HOOK = 'ufsc_registration_snapshot_hourly';
    const HEALTH = 'ufsc_registration_snapshot_health';
    const MAX_ROWS = 10000;
    const MAX_BYTES = 4000000;

    public static function register(): void {
        add_action(self::HOOK, array(__CLASS__, 'run'));
        add_action('admin_init', array(__CLASS__, 'schedule'));
        add_action('admin_post_ufsc_restore_missing_entry', array(__CLASS__, 'handle_restore'));
    }

    public static function handle_restore(): void {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') wp_die('Méthode non autorisée.', '', array('response'=>405));
        $id=absint($_POST['competition_id']??0);
        $entry=absint($_POST['entry_id']??0);
        $slot=sanitize_key(wp_unslash($_POST['slot']??''));
        $hash=sanitize_text_field(wp_unslash($_POST['snapshot_hash']??''));
        try { self::authorize($id); } catch (\Throwable $e) { wp_die('Accès refusé.', '', array('response'=>403)); }
        check_admin_referer('ufsc_restore_missing_'.$id.'_'.$entry.'_'.$slot.'_'.$hash);
        if (($_POST['confirm_restore']??'')!=='1') wp_die('Confirmation obligatoire.', '', array('response'=>400));
        try {
            $result=self::restore_missing($id,$slot,$entry,$hash);
            $notice=array('ok'=>true,'message'=>'Inscription restaurée : '.$result['reference']);
        } catch (\Throwable $e) {
            $notice=array('ok'=>false,'message'=>'Restauration non confirmée. Vérifiez le contrôle d’intégrité et les journaux avant toute nouvelle tentative.');
        }
        set_transient('ufsc_restore_notice_'.get_current_user_id().'_'.$id,$notice,120);
        wp_safe_redirect(add_query_arg(array('page'=>'ufsc-competitions-quality','competition_id'=>$id),admin_url('admin.php')));
        exit;
    }

    public static function schedule(): void {
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time()+300, 'hourly', self::HOOK);
        }
    }

    private static function key(): string {
        if (!defined('UFSC_REGISTRATION_BACKUP_KEY') || !is_string(UFSC_REGISTRATION_BACKUP_KEY) || strlen(UFSC_REGISTRATION_BACKUP_KEY)<32 || !function_exists('sodium_crypto_secretbox')) {
            throw new \RuntimeException('Backup encryption key or sodium unavailable.');
        }
        return hash('sha256', UFSC_REGISTRATION_BACKUP_KEY, true);
    }

    private static function read_rows(int $id): array {
        global $wpdb;
        $table=Db::entries_table();
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE competition_id=%d ORDER BY id LIMIT %d", $id, self::MAX_ROWS+1), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error || count($rows)>self::MAX_ROWS) {
            throw new \RuntimeException('Entries query failed or snapshot row limit exceeded.');
        }
        return $rows;
    }

    public static function capture(int $id, string $kind='hourly'): array {
        global $wpdb;
        if ($id<=0 || !in_array($kind,array('hourly','closure'),true)) throw new \RuntimeException('Invalid snapshot.');
        $key=self::key();
        $rows=self::read_rows($id);
        $external=Db::external_participants_table();
        $entries=Db::entries_table();
        $related=$wpdb->get_results($wpdb->prepare("SELECT x.* FROM {$external} x INNER JOIN {$entries} e ON e.id=x.entry_id WHERE e.competition_id=%d ORDER BY x.id LIMIT %d",$id,self::MAX_ROWS+1), ARRAY_A);
        if (!is_array($related) || $wpdb->last_error || count($related)>self::MAX_ROWS) throw new \RuntimeException('External participants query failed.');
        // Refuse to publish a snapshot if entries changed during the two reads.
        if ($rows!==self::read_rows($id)) throw new \RuntimeException('Entries changed during capture; retry required.');
        $related_check=$wpdb->get_results($wpdb->prepare("SELECT x.* FROM {$external} x INNER JOIN {$entries} e ON e.id=x.entry_id WHERE e.competition_id=%d ORDER BY x.id LIMIT %d",$id,self::MAX_ROWS+1), ARRAY_A);
        if ($wpdb->last_error || $related!==$related_check) throw new \RuntimeException('External participants changed during capture; retry required.');
        $payload=array('version'=>1,'competition_id'=>$id,'captured_at'=>gmdate('c'),'entries'=>$rows,'external'=>$related);
        $json=wp_json_encode($payload);
        if (!is_string($json) || strlen($json)>self::MAX_BYTES) throw new \RuntimeException('Snapshot encoding or size limit.');
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $record=array('version'=>1,'captured_at'=>$payload['captured_at'],'count'=>count($rows),'cipher'=>base64_encode($nonce.sodium_crypto_secretbox($json,$nonce,$key)));
        // Two rolling hourly slots; closure stored separately and never replaced.
        $slot=$kind==='closure'?'closure':(string)((int)floor(time()/HOUR_IN_SECONDS)%2);
        $option='ufsc_registration_snapshot_'.$id.'_'.$slot;
        if ($kind==='closure') {
            if (!add_option($option,$record,'',false)) {
                $existing=get_option($option,null);
                if (!is_array($existing)) throw new \RuntimeException('Closure snapshot write failed.');
                $record=$existing;
            }
        } else {
            update_option($option,$record,false);
            if (get_option($option,null)!==$record) throw new \RuntimeException('Snapshot write not confirmed.');
        }
        self::decode($record,$id);
        return array('count'=>$record['count'],'captured_at'=>$record['captured_at']);
    }

    private static function decode(array $record,int $id): array {
        $raw=base64_decode((string)($record['cipher']??''),true);
        $n=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!is_string($raw)||strlen($raw)<$n+SODIUM_CRYPTO_SECRETBOX_MACBYTES) throw new \RuntimeException('Invalid snapshot envelope.');
        $json=sodium_crypto_secretbox_open(substr($raw,$n),substr($raw,0,$n),self::key());
        $p=is_string($json)?json_decode($json,true):null;
        if (!is_array($p)||($p['version']??0)!==1||(int)($p['competition_id']??0)!==$id||!is_array($p['entries']??null)||count($p['entries'])!==(int)($record['count']??-1)) throw new \RuntimeException('Snapshot authentication or manifest failed.');
        return $p;
    }

    /** Scoped metadata only; never expose encrypted payloads to the browser. */
    public static function dashboard(int $id): array {
        self::authorize($id);
        $result=array('configured'=>false,'next_run'=>wp_next_scheduled(self::HOOK),'slots'=>array());
        try { self::key(); $result['configured']=true; } catch (\Throwable $e) { return $result; }
        foreach (array('0','1','closure') as $slot) {
            $record=get_option('ufsc_registration_snapshot_'.$id.'_'.$slot,null);
            if (!is_array($record)) continue;
            try {
                $result['slots'][$slot]=self::inspect($id,$slot);
            } catch (\Throwable $e) {
                $result['slots'][$slot]=array('error'=>true);
            }
        }
        return $result;
    }

    private static function authorize(int $id): void {
        if ($id<=0 || !current_user_can('manage_options') || !\UFSC\Competitions\Capabilities::user_can_manage_entries() || !function_exists('ufsc_lc_current_user_can_access_competition') || !ufsc_lc_current_user_can_access_competition($id)) throw new \RuntimeException('Access denied.');
    }

    /** Read-only difference. Actual restore intentionally disabled until dependency/conflict tests pass. */
    public static function inspect(int $id,string $slot): array {
        self::authorize($id);
        if (!in_array($slot,array('0','1','closure'),true)) throw new \RuntimeException('Invalid slot.');
        $record=get_option('ufsc_registration_snapshot_'.$id.'_'.$slot,null);
        if (!is_array($record)) throw new \RuntimeException('No snapshot available.');
        self::key();
        $saved=self::decode($record,$id);
        $current=array_column(self::read_rows($id),null,'id');
        $missing=array(); $changed=0;
        foreach ($saved['entries'] as $entry) {
            if (!isset($current[$entry['id']])) $missing[]=(int)$entry['id'];
            elseif ($entry!==$current[$entry['id']]) $changed++;
        }
        return array('captured_at'=>$saved['captured_at'],'saved_count'=>count($saved['entries']),'current_count'=>count($current),'missing_ids'=>$missing,'changed_count'=>$changed,'snapshot_hash'=>hash('sha256',(string)$record['cipher']));
    }

    /**
     * Restore one missing licensed entry, preserving its original ID.
     * Deliberately opt-in; external participants and ambiguous identities require
     * a separate dependency-aware recovery procedure.
     */
    public static function restore_missing(int $id,string $slot,int $entry_id,string $expected_hash): array {
        self::authorize($id);
        if (!defined('UFSC_ENABLE_REGISTRATION_RESTORE') || UFSC_ENABLE_REGISTRATION_RESTORE!==true) throw new \RuntimeException('Restore disabled pending staging validation.');
        if ($entry_id<=0 || !in_array($slot,array('0','1','closure'),true)) throw new \RuntimeException('Invalid selection.');
        global $wpdb;
        $record=get_option('ufsc_registration_snapshot_'.$id.'_'.$slot,null);
        if (!is_array($record) || !hash_equals(hash('sha256',(string)($record['cipher']??'')),$expected_hash)) throw new \RuntimeException('Snapshot changed; refresh preview.');
        $saved=self::decode($record,$id);
        $row=null;
        foreach ($saved['entries'] as $candidate) {
            if ((int)($candidate['id']??0)===$entry_id) { $row=$candidate; break; }
        }
        if (!$row || (int)($row['competition_id']??0)!==$id || !empty($row['deleted_at']) || in_array((string)($row['status']??''),array('cancelled','withdrawn','rejected'),true)) throw new \RuntimeException('Entry not eligible for automatic recovery.');
        foreach ($saved['external']??array() as $external) {
            if ((int)($external['entry_id']??0)===$entry_id) throw new \RuntimeException('External dependency requires manual recovery.');
        }
        $table=Db::entries_table();
        $competitions=Db::competitions_table();
        $logs=Db::logs_table();
        // Only transactional tables and an existing database uniqueness guard.
        foreach (array($table,$competitions,$logs) as $name) {
            $engine=$wpdb->get_var($wpdb->prepare("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s",$name));
            if ($wpdb->last_error || strtoupper((string)$engine)!=='INNODB') throw new \RuntimeException('Transactional storage required.');
        }
        $columns=Db::get_table_columns($table);
        if (!is_array($columns) || array_diff(array_keys($row),$columns) || array_diff($columns,array_keys($row))) throw new \RuntimeException('Schema differs from backup.');
        $identity=EntryDeduplication::get_business_key_definition();
        $column=$identity['licensee_column']??'';
        if (!in_array($column,array('licensee_id','licence_id'),true) || (int)($row[$column]??0)<=0) throw new \RuntimeException('Licensed identity required.');
        $indexes=$wpdb->get_results("SHOW INDEX FROM {$table}",ARRAY_A);
        if (!is_array($indexes)||$wpdb->last_error) throw new \RuntimeException('Index check failed.');
        $unique=array();
        foreach ($indexes as $index) {
            if ((int)$index['Non_unique']===0) $unique[$index['Key_name']][(int)$index['Seq_in_index']]=$index['Column_name'];
        }
        $guard=false;
        foreach ($unique as $parts) {
            ksort($parts);
            if (array_values($parts)===array('competition_id',$column)) $guard=true;
        }
        if (!$guard) throw new \RuntimeException('Unique registration index required.');
        // Preserve the pre-recovery state in a separate encrypted option.
        $before=self::read_rows($id);
        $json=wp_json_encode(array('version'=>1,'competition_id'=>$id,'captured_at'=>gmdate('c'),'entries'=>$before,'external'=>array()));
        if (!is_string($json)||strlen($json)>self::MAX_BYTES) throw new \RuntimeException('Pre-recovery backup too large.');
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $pre=array('version'=>1,'captured_at'=>gmdate('c'),'count'=>count($before),'cipher'=>base64_encode($nonce.sodium_crypto_secretbox($json,$nonce,self::key())));
        $pre_key='ufsc_registration_recovery_before_'.$id.'_'.wp_generate_uuid4();
        if (!add_option($pre_key,$pre,'',false) || get_option($pre_key,null)!==$pre) throw new \RuntimeException('Pre-recovery backup failed.');
        self::decode($pre,$id);
        if ($wpdb->query('START TRANSACTION')===false) throw new \RuntimeException('Transaction unavailable.');
        try {
            $event=$wpdb->get_row($wpdb->prepare("SELECT id,status,deleted_at FROM {$competitions} WHERE id=%d FOR UPDATE",$id),ARRAY_A);
            if ($wpdb->last_error || !$event || !empty($event['deleted_at']) || !in_array($event['status'],array('draft','open','closed'),true)) throw new \RuntimeException('Competition not eligible.');
            $existing=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id=%d OR (competition_id=%d AND {$column}=%d) LIMIT 1 FOR UPDATE",$entry_id,$id,(int)$row[$column]));
            if ($wpdb->last_error || $existing!==null) throw new \RuntimeException('Existing registration conflict; nothing overwritten.');
            if ($wpdb->insert($table,$row)!==1) throw new \RuntimeException('Recovery insert failed.');
            $check=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND competition_id=%d",$entry_id,$id),ARRAY_A);
            if ($wpdb->last_error || $check!==$row) throw new \RuntimeException('Recovery verification failed.');
            $logged=$wpdb->insert($logs,array('action'=>'entry_recovered','object_type'=>'entry','object_id'=>$entry_id,'message'=>'Registration recovered from authenticated snapshot.','context'=>wp_json_encode(array('competition_id'=>$id,'slot'=>$slot,'before_backup'=>$pre_key)),'user_id'=>get_current_user_id(),'created_at'=>current_time('mysql')));
            if ($logged!==1) throw new \RuntimeException('Recovery audit failed.');
            if ($wpdb->query('COMMIT')===false) throw new \RuntimeException('Commit not confirmed; inspect before retry.');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
        return array('entry_id'=>$entry_id,'reference'=>'UFSC-'.$id.'-'.$entry_id);
    }

    public static function run(): void {
        global $wpdb;
        $health=array('at'=>gmdate('c'),'ok'=>false,'processed'=>0,'failed'=>0);
        try {
            self::key();
            $table=Db::competitions_table();
            $events=$wpdb->get_results("SELECT id,status,event_start_datetime,registration_close_datetime,registration_deadline FROM {$table} WHERE deleted_at IS NULL AND status IN ('draft','open','closed') ORDER BY id",ARRAY_A);
            if (!is_array($events)||$wpdb->last_error) throw new \RuntimeException('Competition query failed.');
            foreach ($events as $event) {
                try {
                    $id=(int)$event['id'];
                    self::capture($id);
                    // Use the existing registration window's site-local time semantics.
                    $meta=CompetitionMeta::get($id);
                    $dates=array_filter(array($event['registration_close_datetime'],$event['registration_deadline'],$meta['registration_deadline']??''));
                    $deadlines=array();
                    foreach ($dates as $date) {
                        if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/D',$date) || substr($date,0,4)==='0000') continue;
                        $deadlines[]=strlen($date)===10?$date.' 23:59:59':$date;
                    }
                    sort($deadlines);
                    if ($deadlines && current_time('mysql') >= $deadlines[0] && !get_option('ufsc_registration_snapshot_'.$id.'_closure',false)) self::capture($id,'closure');
                    $health['processed']++;
                } catch (\Throwable $e) { $health['failed']++; }
            }
            $health['ok']=$health['failed']===0;
        } catch (\Throwable $e) { $health['error']='Snapshot service unavailable; verify key and database.'; }
        update_option(self::HEALTH,$health,false);
    }
}
