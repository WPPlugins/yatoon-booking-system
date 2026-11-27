<?php
/** Opt-in local-calendar stages. Saved bookings retain their original occupancy pattern. */
if(!defined('ABSPATH')) { exit; }
final class YATOON_Service_Stages {
    public static function init() {
        add_action('init',array(__CLASS__,'install'),7);
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_post_yatoon_save_stages',array(__CLASS__,'save'));
        add_action('yatoon_booking_created',array(__CLASS__,'capture'),90);
    }
    public static function install() {
        if(get_option('yatoon_stage_schema','')==='4804') return;
        global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table=$wpdb->prefix.'yatoon_booking_stages';
        dbDelta("CREATE TABLE $table (
            booking_id bigint unsigned NOT NULL,
            stages longtext NOT NULL,
            PRIMARY KEY  (booking_id)
        ) ".$wpdb->get_charset_collate().';');
        if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===$table) update_option('yatoon_stage_schema','4804',false);
    }
    public static function config($service_id) {
        if(get_option('yatoon_active_platform','local')!=='local' || get_option('yatoon_stage_schema','')!=='4804') return null;
        $all=(array)get_option('yatoon_service_stages',array());
        return !empty($all[$service_id]['enabled']) ? $all[$service_id] : null;
    }
    public static function saved($booking_id) {
        if(get_option('yatoon_stage_schema','')!=='4804') return null;
        static $cache=array();
        $cache_key = get_current_blog_id() . ':' . absint( $booking_id );
        if ( array_key_exists( $cache_key, $cache ) ) {
            return $cache[ $cache_key ];
        }
        global $wpdb;
        $json=$wpdb->get_var($wpdb->prepare("SELECT stages FROM {$wpdb->prefix}yatoon_booking_stages WHERE booking_id=%d",absint($booking_id)));
        return $cache[ $cache_key ] = $json ? json_decode($json,true) : null;
    }
    /** Half-open intervals; waiting occupies the chair but releases the employee. */
    public static function intervals($start,$end,$config=null,$before=0,$after=0) {
        $a=$start->getTimestamp();$b=$end->getTimestamp();$minutes=(int)round(($b-$a)/60);
        if(!$config || empty($config['enabled']) || $minutes <= (int)$config['waiting']+1) return array(array($a-max(0,$before)*60,$b+max(0,$after)*60));
        $wait=max(1,(int)$config['waiting']);
        $work=$minutes-$wait;
        $ratio=(float)$config['initial']/max(1,(int)$config['initial']+(int)$config['final']);
        $initial=max(1,min($work-1,(int)round($work*$ratio)));
        return array(array($a-max(0,$before)*60,$a+$initial*60),array($a+($initial+$wait)*60,$b+max(0,$after)*60));
    }
    public static function candidate($service_id,$start,$end,$before=0,$after=0,$exclude_id=0) {
        // An old appointment without a snapshot remains continuously occupied when rescheduled.
        $config=$exclude_id ? self::saved(is_array($exclude_id)?reset($exclude_id):$exclude_id) : self::config($service_id);
        if($config && isset($config['service_id']) && (int)$config['service_id']!==(int)$service_id) $config=null;
        return self::intervals($start,$end,$config,$before,$after);
    }
    public static function overlap($left,$right) {
        foreach($left as $a) foreach($right as $b) if($a[0]<$b[1] && $a[1]>$b[0]) return true;
        return false;
    }
    /** Batch-load snapshots, then expose hands-on segments in the existing busy-row format. */
    public static function expand($rows,$fallback_tz) {
        if(get_option('yatoon_stage_schema','')!=='4804' || !$rows) return $rows;
        global $wpdb;$ids=array_values(array_unique(array_filter(array_map(static function($r){return absint($r->id??0);},$rows))));
        $saved=array();
        if($ids) foreach((array)$wpdb->get_results("SELECT booking_id,stages FROM {$wpdb->prefix}yatoon_booking_stages WHERE booking_id IN (".implode(',',$ids).')') as $row) $saved[(int)$row->booking_id]=json_decode($row->stages,true); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $result=array();
        foreach($rows as $row) {
            $config=$saved[(int)($row->id??0)]??null;
            if(!$config || (isset($config['service_id'],$row->service_id) && (int)$config['service_id']!==(int)$row->service_id)) { $result[]=$row;continue; }
            try { $tz=!empty($row->booking_timezone)?new DateTimeZone($row->booking_timezone):$fallback_tz; } catch(Exception $e) { $tz=$fallback_tz; }
            $start=new DateTime($row->start_time,$tz);$end=new DateTime($row->end_time,$tz);
            foreach(self::intervals($start,$end,$config,(int)$config['before'],(int)$config['after']) as $window) {
                $piece=clone $row;$piece->start_time=(new DateTime('@'.$window[0]))->setTimezone($tz)->format('Y-m-d H:i:s');$piece->end_time=(new DateTime('@'.$window[1]))->setTimezone($tz)->format('Y-m-d H:i:s');$piece->pad_before=0;$piece->pad_after=0;$result[]=$piece;
            }
        }
        return $result;
    }
    public static function capture($booking) {
        if(!is_array($booking) || get_option('yatoon_stage_schema','')!=='4804' || get_option('yatoon_active_platform','local')!=='local') return;
        global $wpdb;$id=absint($booking['booking_id']??$booking['id']??0);if(!$id) return;
        $first=$wpdb->get_row($wpdb->prepare("SELECT id,group_booking_id FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",$id));if(!$first) return;
        $rows=!empty($first->group_booking_id) ? $wpdb->get_results($wpdb->prepare("SELECT id,service_id FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id=%s",$first->group_booking_id)) : $wpdb->get_results($wpdb->prepare("SELECT id,service_id FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",$id));
        foreach((array)$rows as $row) {
            $config=self::config($row->service_id);if(!$config || $wpdb->get_var($wpdb->prepare("SELECT booking_id FROM {$wpdb->prefix}yatoon_booking_stages WHERE booking_id=%d",$row->id))) continue;
            $rules=YATOON_Business_Hours::get_service_scheduling_rules($row->service_id);$config['service_id']=(int)$row->service_id;$config['before']=$rules['buffer_before'];$config['after']=$rules['buffer_after'];
            yatoon_db_insert($wpdb->prefix.'yatoon_booking_stages',array('booking_id'=>$row->id,'stages'=>wp_json_encode($config)));
        }
    }
    public static function menu() { add_submenu_page('yatoon-booking-system','Service stages','Service stages',YATOON_Access::OWNER_CAP,'yatoon-service-stages',array(__CLASS__,'render')); }
    public static function save() {
        if(!YATOON_Access::owner()) wp_die('Forbidden');check_admin_referer('yatoon_save_stages');
        $id=absint($_POST['service_id']??0);$initial=absint($_POST['initial']??0);$waiting=absint($_POST['waiting']??0);$final=absint($_POST['final']??0);
        $rules=YATOON_Business_Hours::get_service_scheduling_rules($id);$enabled=!empty($_POST['enabled']);
        if($enabled && (!$initial || !$waiting || !$final || $initial+$waiting+$final!==(int)$rules['duration'])) wp_die('Initial + waiting + final must equal the service duration, and every stage must be at least 1 minute.');
        $all=(array)get_option('yatoon_service_stages',array());$all[$id]=array('enabled'=>$enabled,'initial'=>$initial,'waiting'=>$waiting,'final'=>$final);update_option('yatoon_service_stages',$all,false);
        wp_safe_redirect(admin_url('admin.php?page=yatoon-service-stages'));exit;
    }
    public static function render() {
        if(!YATOON_Access::owner()) return;global $wpdb;$all=(array)get_option('yatoon_service_stages',array());
        $rows=$wpdb->get_results("SELECT id,name,duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE is_active=1 ORDER BY name");
        echo '<div class="wrap"><h1>Service stages</h1><p>Optional for the Local calendar. Initial work + unattended waiting + final work must equal the existing service duration. Employees can take another appointment during waiting; assigned chairs and resources remain occupied for the full visit. Cleaning is added after the visit. External booking platforms retain their own scheduling rules.</p><p>Settings apply to new bookings. Existing bookings keep their saved occupancy pattern. Shorter employee / option durations scale the hands-on stages while keeping waiting fixed; appointments too short for a safe split stay continuously occupied.</p>';
        foreach((array)$rows as $row) { $c=$all[$row->id]??array();echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="padding:16px;margin:12px 0;background:white;border:1px solid #ddd">';wp_nonce_field('yatoon_save_stages');echo '<input type="hidden" name="action" value="yatoon_save_stages"><input type="hidden" name="service_id" value="'.absint($row->id).'"><strong>'.esc_html($row->name).' ('.absint($row->duration_minutes).' min)</strong> <label><input type="checkbox" name="enabled" value="1" '.checked(!empty($c['enabled']),true,false).'>Release employee during waiting</label> ';
        foreach(array('initial'=>'Initial','waiting'=>'Waiting','final'=>'Final') as $key=>$label) echo '<label>'.esc_html($label).' <input type="number" name="'.esc_attr($key).'" min="0" max="1440" value="'.absint($c[$key]??0).'" style="width:80px"> min</label> ';echo '<button class="button">Save</button></form>'; }
        echo '</div>';
    }
}
YATOON_Service_Stages::init();
