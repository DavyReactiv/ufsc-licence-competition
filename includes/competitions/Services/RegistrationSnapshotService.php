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
        return array('captured_at'=>$saved['captured_at'],'saved_count'=>count($saved['entries']),'current_count'=>count($current),'missing_ids'=>$missing,'changed_count'=>$changed);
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
