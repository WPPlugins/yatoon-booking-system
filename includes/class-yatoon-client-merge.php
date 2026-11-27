<?php
/** Explicit, audited consolidation of local customer profiles; never merges remote provider accounts. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class YATOON_Client_Merge {
    const SCHEMA = '480-client-merge-1';
    public static function init() {
        add_action( 'plugins_loaded', array( __CLASS__, 'install' ), 20 );
        foreach ( array( 'preview', 'commit', 'candidates' ) as $step ) {
            add_action( 'wp_ajax_yatoon_staff_merge_' . $step, array( __CLASS__, 'ajax_' . $step ) );
            add_action( 'wp_ajax_nopriv_yatoon_staff_merge_' . $step, array( __CLASS__, 'ajax_' . $step ) );
            add_action( 'wp_ajax_yatoon_admin_merge_' . $step, array( __CLASS__, 'ajax_' . $step ) );
        }
        add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter' ) );
    }
    public static function install() {
        if ( self::ready() ) { return true; }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'yatoon_client_merges'; $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE $table (
            source_id bigint(20) NOT NULL,
            target_id bigint(20) NOT NULL,
            customer_email varchar(255) NOT NULL DEFAULT '',
            customer_phone varchar(50) NOT NULL DEFAULT '',
            snapshot longtext NOT NULL,
            operation_id varchar(36) NOT NULL,
            request_hash varchar(64) NOT NULL,
            actor varchar(40) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY (source_id),
            KEY target_id (target_id),
            KEY customer_email (customer_email),
            KEY operation_id (operation_id)
        ) ENGINE=InnoDB $charset;" );
        if ( $table !== (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) { return false; }
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM $table", 0 );
        if ( $wpdb->last_error || array_diff( array( 'source_id','target_id','customer_email','customer_phone','snapshot','operation_id','request_hash','actor','created_at' ), $columns ) ) { return false; }
        update_option( 'yatoon_client_merge_schema', self::SCHEMA, false ); return true;
    }
    public static function ready() { return self::SCHEMA === get_option( 'yatoon_client_merge_schema', '' ); }
    private static function fail( $message ) { return new WP_Error( 'client_merge', __( $message, 'yatoon-booking-system' ) ); } // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- every caller in this class passes a literal English message.
    private static function authorize() {
        $action = sanitize_key( $_POST['action'] ?? '' );
        if ( 0 === strpos( $action, 'yatoon_admin_merge_' ) ) {
            check_ajax_referer( 'yatoon_client_nonce', 'nonce' );
            if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) { return self::fail( 'You do not have permission to merge customers.' ); }
            if ( class_exists('YATOON_Loyalty') && ! YATOON_Access::can('yatoon_manage_marketing') ) { return self::fail('Merging loyalty profiles also requires backend loyalty management permission.'); }
            return 'admin:' . get_current_user_id();
        }
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        foreach ( array( 'manage_clients', 'merge_clients' ) as $permission ) {
            $staff = YATOON_Staff_Portal::authorize_staff_request( $permission );
            if ( is_wp_error( $staff ) ) { return $staff; }
        }
        if ( class_exists( 'YATOON_Loyalty' ) ) {
            $staff = YATOON_Staff_Portal::authorize_staff_request( 'adjust_loyalty_points' );
            if ( is_wp_error( $staff ) ) { return self::fail( 'Merging loyalty profiles also requires manual points permission.' ); }
        }
        return 'staff:' . $staff;
    }
    private static function respond( $result ) {
        if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ) ); }
        wp_send_json_success( $result );
    }
    public static function phone( $phone ) {
        $digits = preg_replace( '/\D/', '', (string) $phone );
        if ( 0 === strpos( $digits, '00' ) ) { $digits = substr( $digits, 2 ); }
        $country = preg_replace( '/\D/', '', get_option( 'yatoon_loyalty_phone_country', '1' ) );
        if ( '1' === $country && strlen( $digits ) === 10 ) { $digits = '1' . $digits; }
        return strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ? $digits : '';
    }

    /** Prepared SQL prefilter; PHP remains authoritative for strict phone matching. */
    public static function contact_where( array $filter, $alias = '' ) {
        global $wpdb;
        if ( ! in_array( $alias, array( '', 'cm' ), true ) ) { return '0=1'; }
        $prefix = $alias ? $alias . '.' : '';
        $parts = array();
        $country = (string) ( $filter['country'] ?? get_option( 'yatoon_loyalty_phone_country', '1' ) );
        $merge = ! empty( $filter['merge'] );
        $variants = array();
        foreach ( (array) ( $filter['phones'] ?? array() ) as $phone ) {
            $digits = ltrim( (string) $phone, '+' );
            if ( ! preg_match( '/^[0-9]{8,15}$/D', $digits ) ) { continue; }
            $candidates = array( $digits, '00' . $digits );
            if ( '1' === $country && 11 === strlen( $digits ) && '1' === $digits[0] ) {
                $candidates[] = substr( $digits, 1 );
                $candidates[] = '00' . substr( $digits, 1 );
            } elseif ( ! $merge && '' !== $country && 0 === strpos( $digits, $country ) ) {
                $candidates[] = substr( $digits, strlen( $country ) );
            }
            foreach ( $candidates as $candidate ) {
                if ( $merge && self::phone( $candidate ) !== $digits ) { continue; }
                $variants[] = implode( '[^0-9]*', str_split( $candidate ) );
            }
        }
        if ( $variants ) {
            $pattern = '^[^0-9]*(' . implode( '|', array_unique( $variants ) ) . ')[^0-9]*$';
            $parts[] = $wpdb->prepare( $prefix . 'customer_phone REGEXP %s', $pattern ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        }
        $emails = array_values( array_filter( array_unique( array_map( static function ( $email ) { return strtolower( sanitize_email( $email ) ); }, (array) ( $filter['emails'] ?? array() ) ) ) ) );
        if ( $emails ) {
            $parts[] = $wpdb->prepare( 'LOWER(' . $prefix . 'customer_email) IN (' . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . ')', $emails ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        }
        $ids = array_values( array_filter( array_map( 'absint', (array) ( $filter['ids'] ?? array() ) ) ) );
        if ( $ids && '' === $alias ) {
            $parts[] = $wpdb->prepare( 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids );
        }
        return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '0=1';
    }
    /**
     * Find client rows with a PHP-side predicate without loading the whole table.
     *
     * Contact lookups pass a prepared SQL candidate filter so unrelated rows
     * never cross the database boundary. PHP validates exact normalization.
     *
     * @param string[] $columns Whitelisted column names; `id` is always included.
     * @param callable $match   function ( array $row ): bool
     * @param int      $limit   Stop after this many matches (0 = no limit).
     * @param int      $batch   Rows per query.
     * @return array[]|null Matching rows, or null when the database reported an error.
     */
    public static function find_clients( array $columns, callable $match, $limit = 0, $batch = 1000, array $contacts = array() ) {
        global $wpdb;
        $allowed = array( 'customer_name', 'customer_email', 'customer_phone', 'loyalty_points' );
        $select  = array( 'id' );
        foreach ( $columns as $column ) {
            if ( in_array( $column, $allowed, true ) ) { $select[] = $column; }
        }
        $select  = implode( ',', array_unique( $select ) );
        $batch   = max( 100, (int) $batch );
        $last_id = 0;
        $found   = array();
        $where   = $contacts ? self::contact_where( $contacts ) : '1=1';
        do {
            $cursor = $wpdb->prepare( 'id > %d ORDER BY id ASC LIMIT %d', $last_id, $batch );
            $rows = $wpdb->get_results( "SELECT {$select} FROM {$wpdb->prefix}yatoon_clients WHERE {$where} AND {$cursor}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- columns are whitelisted; predicates and cursor are prepared separately to preserve literal percent signs.
            if ( $wpdb->last_error ) { return null; }
            foreach ( (array) $rows as $row ) {
                $last_id = (int) $row['id'];
                if ( $match( $row ) ) {
                    $found[] = $row;
                    if ( $limit > 0 && count( $found ) >= $limit ) { return $found; }
                }
            }
        } while ( is_array( $rows ) && count( $rows ) === $batch );
        return $found;
    }
    public static function canonical( $id ) {
        if ( ! self::ready() ) { return absint( $id ); }
        global $wpdb;
        $target = $wpdb->get_var( $wpdb->prepare( "SELECT target_id FROM {$wpdb->prefix}yatoon_client_merges WHERE source_id=%d", $id ) );
        return $wpdb->last_error ? 0 : absint( $target ?: $id );
    }
    /** All exact identities and aliases must agree on one canonical profile. Email is authoritative. */
    public static function resolve( $email, $phone ) {
        if ( ! self::ready() ) { return null; }
        $email = strtolower( sanitize_email( $email ) );
        if ( $email ) {
            $ids = self::identity_ids( array( 'emails' => array( $email ) ), static function ( $row ) use ( $email ) {
                return strtolower( (string) $row['customer_email'] ) === $email;
            } );
            if ( null === $ids ) { return 0; }
            if ( $ids ) { return count( $ids ) === 1 ? (int) reset( $ids ) : 0; }
        }
        $number = self::phone( $phone ); if ( ! $number ) { return 0; }
        $filter = array( 'phones' => array( $number ), 'merge' => true );
        $ids = self::identity_ids( $filter, static function ( $row ) use ( $number ) { return self::phone( $row['customer_phone'] ) === $number; } );
        return null !== $ids && count( $ids ) === 1 ? (int) reset( $ids ) : 0;
    }

    /** Up to two exact canonical matches; SQL collation must never decide identity. */
    private static function identity_ids( array $filter, callable $match ) {
        global $wpdb;
        $rows = self::find_clients( array( 'customer_email', 'customer_phone' ), $match, 2, 1000, $filter );
        if ( null === $rows ) { return null; }
        $ids = array_fill_keys( array_map( 'intval', array_column( $rows, 'id' ) ), true );
        if ( count( $ids ) > 1 ) { return array_keys( $ids ); }
        $where = self::contact_where( $filter, 'cm' );
        $last = 0;
        do {
            $cursor = $wpdb->prepare( 'cm.source_id > %d ORDER BY cm.source_id ASC LIMIT 1000', $last );
            $aliases = $wpdb->get_results( "SELECT cm.source_id,cm.target_id,cm.customer_email,cm.customer_phone FROM {$wpdb->prefix}yatoon_client_merges cm INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=cm.target_id WHERE {$where} AND {$cursor}", ARRAY_A );
            if ( $wpdb->last_error ) { return null; }
            foreach ( (array) $aliases as $alias ) {
                $last = (int) $alias['source_id'];
                if ( $match( $alias ) ) { $ids[ (int) $alias['target_id'] ] = true; }
                if ( count( $ids ) > 1 ) { return array_keys( $ids ); }
            }
        } while ( count( (array) $aliases ) === 1000 );
        return array_keys( $ids );
    }
    /** Normalised phone digits, matching booking_match_sql(). */
    private static function phone_key_sql( $field ) {
        $digits = $field;
        foreach ( array( '+', '(', ')', ' ', '-', '.' ) as $character ) { $digits = "REPLACE($digits,'$character','')"; }
        $digits = "CASE WHEN SUBSTR($digits,1,2)='00' THEN SUBSTR($digits,3) ELSE $digits END";
        return '1' === get_option( 'yatoon_loyalty_phone_country', '1' ) ? "(CASE WHEN LENGTH($digits)=11 AND SUBSTR($digits,1,1)='1' THEN SUBSTR($digits,2) ELSE $digits END)" : "($digits)";
    }
    /**
     * Bookings with the customer each one belongs to (owner_id), using the
     * same rules as booking_match_sql(): a booking e-mail owned by exactly one
     * customer wins; an e-mail owned by several customers matches nobody; with
     * no owned e-mail, a phone owned by exactly one customer decides.
     *
     * booking_match_sql() compares every booking with every customer, which is
     * fine for one customer but takes tens of seconds for a whole list. This
     * works out each booking's owner once, so a list can join on owner_id.
     * Keys are cut to 191 / 20 characters so MySQL and MariaDB can index the
     * key tables (longer keys made them compare every pair again).
     *
     * @param string[] $columns       Booking columns to carry through (aliased ob.<column>).
     * @param string   $booking_where Fixed SQL filter on bookings alias b.
     */
    public static function owned_bookings_sql( $columns, $booking_where = '1=1' ) {
        global $wpdb;
        $clients  = "{$wpdb->prefix}yatoon_clients";
        $merges   = "{$wpdb->prefix}yatoon_client_merges";
        $bookings = "{$wpdb->prefix}yatoon_bookings";
        $cols     = array();
        foreach ( (array) $columns as $column ) {
            if ( preg_match( '/^[a-z_]+$/', (string) $column ) ) { $cols[] = 'b.' . $column; }
        }
        $cols[] = 'LOWER(b.customer_email) AS yk_email';
        $cols[] = self::phone_key_sql( 'b.customer_phone' ) . ' AS yk_phone';
        $email_keys = "SELECT LOWER(c.customer_email) AS k, c.id AS cid FROM $clients c WHERE c.customer_email<>''";
        $phone_keys = 'SELECT ' . self::phone_key_sql( 'c.customer_phone' ) . " AS k, c.id AS cid FROM $clients c";
        if ( self::ready() ) {
            $email_keys .= " UNION ALL SELECT LOWER(me.customer_email), me.target_id FROM $merges me INNER JOIN $clients t ON t.id=me.target_id WHERE me.customer_email<>''";
            $phone_keys .= ' UNION ALL SELECT ' . self::phone_key_sql( 'mp.customer_phone' ) . ", mp.target_id FROM $merges mp INNER JOIN $clients t ON t.id=mp.target_id";
        }
        return 'SELECT ob.*, CASE WHEN ek.k IS NOT NULL THEN (CASE WHEN ek.n=1 THEN ek.cid ELSE NULL END)'
            . ' WHEN LENGTH(ob.yk_phone) BETWEEN 8 AND 15 AND pk.n=1 THEN pk.cid ELSE NULL END AS owner_id'
            . ' FROM (SELECT ' . implode( ', ', $cols ) . " FROM $bookings b WHERE $booking_where) ob"
            . " LEFT JOIN (SELECT LEFT(ekx.k,191) AS k, MIN(ekx.cid) AS cid, COUNT(DISTINCT ekx.cid) AS n FROM ($email_keys) ekx GROUP BY LEFT(ekx.k,191)) ek ON ob.yk_email<>'' AND ek.k=ob.yk_email"
            . " LEFT JOIN (SELECT LEFT(pkx.k,20) AS k, MIN(pkx.cid) AS cid, COUNT(DISTINCT pkx.cid) AS n FROM ($phone_keys) pkx WHERE LENGTH(pkx.k) BETWEEN 8 AND 15 GROUP BY LEFT(pkx.k,20)) pk ON pk.k=ob.yk_phone";
    }
    /** Preserve original booking contact details and include confirmed old identities in visit history. */
    public static function booking_match_sql( $client = 'c', $booking = 'b' ) {
        global $wpdb;
        if ( ! in_array($client,array('c','c2'),true) || ! in_array($booking,array('b','cb','cb2'),true) ) { return '0=1'; }
        $number = static function($field) {
            $digits = $field;
            foreach (array('+','(',')',' ','-','.') as $character) { $digits="REPLACE($digits,'$character','')"; }
            $digits="CASE WHEN SUBSTR($digits,1,2)='00' THEN SUBSTR($digits,3) ELSE $digits END";
            return '1'===get_option('yatoon_loyalty_phone_country','1') ? "(CASE WHEN LENGTH($digits)=11 AND SUBSTR($digits,1,1)='1' THEN SUBSTR($digits,2) ELSE $digits END)" : "($digits)";
        };
        $pb=$number("$booking.customer_phone");
        $email = static function($alias) use($booking,$wpdb) {
            $base="($alias.customer_email<>'' AND LOWER($alias.customer_email)=LOWER($booking.customer_email))";
            return self::ready() ? "($base OR EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_client_merges me WHERE me.target_id=$alias.id AND me.customer_email<>'' AND LOWER(me.customer_email)=LOWER($booking.customer_email)))" : $base;
        };
        $phone = static function($alias) use($number,$pb,$wpdb) {
            $primary=$number("$alias.customer_phone");$base="$primary=$pb";
            if(!self::ready()){return "($base)";}$old=$number('mp.customer_phone');
            return "($base OR EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_client_merges mp WHERE mp.target_id=$alias.id AND $old=$pb))";
        };
        $email_here=$email($client);$email_other=$email('mx');$phone_here=$phone($client);$phone_other=$phone('mx');
        return "(($booking.customer_email<>'' AND $email_here AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_clients mx WHERE mx.id<>$client.id AND $email_other)) OR (LENGTH($pb) BETWEEN 8 AND 15 AND $phone_here AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_clients mx WHERE $booking.customer_email<>'' AND $email_other) AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_clients mx WHERE mx.id<>$client.id AND $phone_other)))";
    }
    private static function ids( $ids ) { $ids=array_values(array_unique(array_map('absint',(array)$ids)));sort($ids,SORT_NUMERIC);return array_values(array_filter($ids)); }
    private static function rows( $ids, $lock = false ) {
        global $wpdb;
        $list = implode( ',', self::ids($ids) ); if ( ! $list ) { return array(); }
        $rows = (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id IN ($list) ORDER BY id" . ($lock ? ' FOR UPDATE' : ''), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        return $wpdb->last_error ? self::fail('Customer records could not be read.') : $rows;
    }
    public static function candidates( $id, $term = '' ) {
        $base = self::rows(array($id)); if (is_wp_error($base)||!$base){return self::fail('Customer not found. Refresh the client list.');}
        global $wpdb;$client=$base[0];$like='%'.$wpdb->esc_like($term).'%';
        $sql="SELECT id,customer_name,customer_email,customer_phone FROM {$wpdb->prefix}yatoon_clients WHERE id<>%d";
        if ($term) {$sql.=' AND (customer_name LIKE %s OR customer_email LIKE %s OR customer_phone LIKE %s)';$rows=$wpdb->get_results($wpdb->prepare($sql.' ORDER BY id LIMIT 50',$id,$like,$like,$like),ARRAY_A);} // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        else {$rows=$wpdb->get_results($wpdb->prepare($sql.' ORDER BY id',$id),ARRAY_A);} // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        if($wpdb->last_error){return self::fail('Matching customers could not be read.');}
        $result=array();foreach((array)$rows as $row){
            $email=$client['customer_email'] && strtolower($client['customer_email'])===strtolower($row['customer_email']);
            $phone=self::phone($client['customer_phone']) && self::phone($client['customer_phone'])===self::phone($row['customer_phone']);
            if(!$term&&!$email&&!$phone){continue;}
            $row['match']=$email?'Same email':($phone?'Same phone — confirm identity':'No exact contact match');$row['matched']=$email||$phone;$result[]=$row;
        }
        return array('clients'=>array_slice($result,0,50));
    }
    private static function related_tables() {
        global $wpdb;$result=array();
        $names=(array)$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'yatoon_').'%'));
        if($wpdb->last_error){return self::fail('Related customer tables could not be checked.');}
        foreach($names as$table){if(!preg_match('/^'.preg_quote($wpdb->prefix.'yatoon_','/').'[a-z0-9_]+$/D',$table)){continue;}$columns=$wpdb->get_col("SHOW COLUMNS FROM `$table`",0);if($wpdb->last_error){return self::fail('Related customer records could not be checked.');}if(in_array('client_id',(array)$columns,true)){$result[]=$table;}}

        return $result;
    }
    /** Validate one person, card preservation, pending writes, and native loyalty without a remote write. */
    public static function plan( $ids, $target, $locked_rows = null ) {
        $ids=self::ids($ids);$target=absint($target);
        if(count($ids)<2||count($ids)>10||!in_array($target,$ids,true)){return self::fail('Choose two to ten profiles and a profile to keep.');}
        $rows=$locked_rows===null?self::rows($ids):$locked_rows;if(is_wp_error($rows)){return $rows;}if(count($rows)!==count($ids)){return self::fail('A selected customer changed or was already merged. Refresh the preview.');}
        $keep=null;foreach($rows as $row){if((int)$row['id']===$target){$keep=$row;}}
        // An exact contact link must connect every selected profile. Name-only matches are never sufficient.
        $connected=array($target);do{$before=count($connected);foreach($rows as $row){if(in_array((int)$row['id'],$connected,true)){continue;}foreach($rows as $peer){if(!in_array((int)$peer['id'],$connected,true)){continue;}$email=$row['customer_email']&&strtolower($row['customer_email'])===strtolower($peer['customer_email']);$phone=self::phone($row['customer_phone'])&&self::phone($row['customer_phone'])===self::phone($peer['customer_phone']);if($email||$phone){$connected[]=(int)$row['id'];break;}}}}while(count($connected)>$before);
        if(count($connected)!==count($ids)){return self::fail('Selected profiles do not have a connected email or phone match. Correct contact details before merging.');}
        $total=0;foreach($rows as $row){$points=(int)($row['loyalty_points']??0);if($points<0||$points>2147483647){return self::fail('Reconcile the selected points balances before merging.');}$total+=$points;
            if((int)$row['id']!==$target&&(!empty($row['stripe_customer_id'])||!empty($row['card_pm_id']))){return self::fail('Keep the profile with the saved card. Profiles with separate saved-card accounts cannot be merged here.');}
            if(class_exists('YATOON_Loyalty_Outbound')&&YATOON_Loyalty_Outbound::client_pending($row['id'])){return self::fail('Finish pending points adjustments before merging.');}
        }
        if(!class_exists('YATOON_Loyalty')&&$total){return self::fail('Loyalty balances need Pro authorization before these profiles can be merged.');}
        global $wpdb;
        $receipt_names=(array)$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like('yatoon_staff_reward_').'%'));
        if($wpdb->last_error){return self::fail('Reward receipts could not be checked.');}
        foreach($receipt_names as $name){wp_cache_delete($name,'options');$receipt=json_decode(YATOON_Crypto::decrypt(get_option($name,'')),true);if(!is_array($receipt)){return self::fail('A reward receipt needs administrator review.');}if(in_array((int)($receipt['client_id']??0),$ids,true)&&'complete'!==($receipt['state']??'')){return self::fail('Finish pending reward confirmations before merging.');}}
        $native=class_exists('YATOON_Loyalty')&&'square'===YATOON_Loyalty::points_source()&&'native'===get_option('yatoon_loyalty_square_mode','native');$account_id='';$binding_key='';$customer_key='';$balance=$total;
        if($native){
            $api=new YATOON_Square_API();$accounts=array();
            foreach($rows as $row){$phone=self::phone($row['customer_phone']);if(!$phone){if((int)($row['loyalty_points']??0)>0){return self::fail('A points profile has no phone. Reconcile its Square association first.');}continue;}
                $response=$api->loyalty_search_phone('+'.$phone);if(is_wp_error($response)){return $response;}if(!empty($response['cursor'])||count($response['loyalty_accounts']??array())>1){return self::fail('Square loyalty accounts are ambiguous. Merge and reconcile them in Square first.');}
                foreach(($response['loyalty_accounts']??array())as $account){if(empty($account['id'])||empty($account['program_id'])||self::phone($account['mapping']['phone_number']??'')!==$phone){return self::fail('Square returned a different customer account.');}$accounts[$account['id']]=$account;}
            }
            if(count($accounts)>1){return self::fail('These are separate Square loyalty accounts. Merge them in Square first, reconcile the customer links, then preview again.');}
            if($accounts){$account=reset($accounts);$account_id=$account['id'];$balance=(int)$account['balance'];$binding_key=hash('sha256',get_option('yatoon_square_environment','production').'|'.$account['program_id'].'|'.$account_id);$customer_key=hash_hmac('sha256',$account['customer_id']??'',wp_salt('auth'));
                if(isset(((array)get_option('yatoon_loyalty_erased_customers',array()))[$customer_key])){return self::fail('This Square loyalty customer was removed.');}
                if(self::phone($keep['customer_phone'])!==self::phone($account['mapping']['phone_number']??'')){return self::fail('Keep the profile whose phone matches the retained Square loyalty account.');}
                if(!YATOON_Loyalty_Migration::install()){return self::fail('Loyalty storage is unavailable.');}
                $bindings=$wpdb->get_results("SELECT account_key,client_id FROM {$wpdb->prefix}yatoon_loyalty_imports",ARRAY_A);if($wpdb->last_error){return self::fail('Square account links could not be checked.');}
                foreach((array)$bindings as $binding){if($binding['account_key']===$binding_key&&!in_array((int)$binding['client_id'],$ids,true)){return self::fail('Square loyalty belongs to an unselected customer.');}if(in_array((int)$binding['client_id'],$ids,true)&&$binding['account_key']!==$binding_key){return self::fail('Historical Square account links require reconciliation before merging.');}}
                $program=$api->loyalty_read('program');if(is_wp_error($program)){return $program;}if(($program['program']['id']??'')!==$account['program_id']||($program['program']['status']??'')!=='ACTIVE'){return self::fail('Square loyalty program changed. Reconcile before merging.');}
            }elseif($total){return self::fail('No Square loyalty account matches these points. Reconcile before merging.');}else{$balance=0;}
        }
        if($balance<0||$balance>2147483647){return self::fail('The merged points balance exceeds the supported limit.');}
        $tables=self::related_tables();if(is_wp_error($tables)){return $tables;}
        foreach($tables as $table){if(substr($table,-strlen('yatoon_loyalty_square_events'))==='yatoon_loyalty_square_events'||substr($table,-strlen('yatoon_loyalty_square_payments'))==='yatoon_loyalty_square_payments'){if($wpdb->get_var("SELECT COUNT(*) FROM $table WHERE client_id IN (".implode(',',$ids).") AND state IN ('pending','review')")){return self::fail('Resolve pending Square activity before merging.');}if($wpdb->last_error){return self::fail('Pending loyalty activity could not be checked.');}}} // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $fingerprint=hash('sha256',wp_json_encode(array($ids,$target,$rows,$native,$account_id,$balance,$binding_key)));
        return array('ids'=>$ids,'target_id'=>$target,'clients'=>array_map(static function($r){return array_intersect_key($r,array_flip(array('id','customer_name','customer_email','customer_phone','loyalty_points','notes','allergies','preferences','tags')));},$rows),'balance'=>$balance,'points_mode'=>$native?'square':'local','points_note'=>$native?'One live Square balance; duplicated local balances are not added.':'Local balances will be combined.','fingerprint'=>$fingerprint,'binding_key'=>$binding_key,'customer_key'=>$customer_key,'tables'=>$tables);
    }
    public static function commit( $ids, $target, $fingerprint, $operation, $actor ) {
        if(!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D',$operation)||!preg_match('/^[a-f0-9]{64}$/D',$fingerprint)){return self::fail('Invalid merge request. Preview again.');}
        $ids=self::ids($ids);$target=absint($target);$request_hash=hash('sha256',wp_json_encode(array($ids,$target,$fingerprint)));global $wpdb;
        $owned=array();$transaction=false;$changed_options=array();
        // Match the order used by Square polling/outbound writes to avoid deadlocks.
        foreach(array('square-loyalty-poll','backup-privacy','loyalty-balances','client-merges')as$scope){$lock=YATOON_Reliability::lock($scope,0);if(is_wp_error($lock)){foreach(array_reverse($owned)as$name){YATOON_Reliability::unlock($name);}return $lock;}$owned[]=$lock;}
        try{
            $prior=$wpdb->get_row($wpdb->prepare("SELECT target_id,request_hash FROM {$wpdb->prefix}yatoon_client_merges WHERE operation_id=%s LIMIT 1",$operation),ARRAY_A);
            if($wpdb->last_error){return self::fail('Merge receipt could not be checked.');}
            if($prior){return hash_equals($prior['request_hash'],$request_hash)?array('target_id'=>self::canonical($prior['target_id']),'already_recorded'=>true,'message'=>__('This merge was already completed.','yatoon-booking-system')):self::fail('This request belongs to a different merge.');}
            $tables=self::related_tables();if(is_wp_error($tables)){return $tables;}
            $tables=array_merge(array($wpdb->prefix.'yatoon_clients',$wpdb->prefix.'yatoon_client_merges',$wpdb->options),$tables);
            $identity_table=$wpdb->prefix.'yatoon_identity_links';$has_identities=$identity_table===$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$identity_table));if($wpdb->last_error){return self::fail('Customer identity links could not be checked.');}if($has_identities){$tables[]=$identity_table;}
            $safe=YATOON_Reliability::ensure_transactional_tables($tables);if(!is_wp_error($safe)){$safe=YATOON_Reliability::transactional($tables);}if(is_wp_error($safe)){return $safe;}
            if(false===yatoon_db_query('START TRANSACTION')){return self::fail('Merge transaction could not start.');}$transaction=true;
            $rows=self::rows($ids,true);$plan=self::plan($ids,$target,$rows);if(is_wp_error($plan)){return $plan;}
            if(!hash_equals($fingerprint,$plan['fingerprint'])){return self::fail('A profile, balance or Square association changed. Preview again before merging.');}
            $keep=null;foreach($rows as$row){if((int)$row['id']===$target){$keep=$row;}}
            $update=array('updated_at'=>gmdate('Y-m-d H:i:s'));if(array_key_exists('loyalty_points',$keep)){$update['loyalty_points']=$plan['balance'];}
            foreach(array('customer_name','customer_email','customer_phone','preferred_staff')as$field){if(empty($keep[$field])){foreach($rows as$row){if(!empty($row[$field])){$update[$field]=$row[$field];break;}}}}
            foreach(array('notes','allergies','preferences')as$field){$parts=array();if(!empty($keep[$field])){$parts[]=$keep[$field];}foreach($rows as$row){if((int)$row['id']!==$target&&!empty($row[$field])&&!in_array($row[$field],$parts,true)){$parts[]=$row[$field];}}$update[$field]=implode("\n\n",array_unique($parts));}
            $tags=array();foreach($rows as$row){foreach(explode(',',$row['tags']??'')as$tag){$tag=trim($tag);if($tag){$tags[]=$tag;}}}$update['tags']=implode(', ',array_unique($tags));if(strlen($update['tags'])>500){return self::fail('Combined tags exceed the field limit. Shorten them before merging.');}
            foreach($rows as$row){if((int)$row['id']===$target){continue;}$source=(int)$row['id'];
                $snapshot=array('source'=>array_intersect_key($row,array_flip(array('id','customer_name','customer_email','customer_phone','notes','allergies','preferences','tags','loyalty_points','created_at'))),'retained_before'=>array_intersect_key($keep,array_flip(array('id','customer_name','customer_email','customer_phone','notes','allergies','preferences','tags','loyalty_points'))));
                if(!yatoon_db_insert($wpdb->prefix.'yatoon_client_merges',array('source_id'=>$source,'target_id'=>$target,'customer_email'=>$row['customer_email'],'customer_phone'=>$row['customer_phone'],'snapshot'=>wp_json_encode($snapshot),'operation_id'=>$operation,'request_hash'=>$request_hash,'actor'=>$actor,'created_at'=>gmdate('Y-m-d H:i:s')))){throw new RuntimeException('alias');}
                foreach($plan['tables']as$table){if(false===yatoon_db_update($table,array('client_id'=>$target),array('client_id'=>$source))){throw new RuntimeException('related');}}
                if($has_identities&&false===yatoon_db_update($identity_table,array('account_id'=>$target),array('account_id'=>$source,'account_type'=>'customer'))){throw new RuntimeException('identity');}
                if(false===yatoon_db_update($wpdb->prefix.'yatoon_client_merges',array('target_id'=>$target),array('target_id'=>$source))){throw new RuntimeException('chain');}
                if(1!==yatoon_db_delete($wpdb->prefix.'yatoon_clients',array('id'=>$source))){throw new RuntimeException('source');}
            }
            // Update completed native receipts in the same SQL transaction. Pending receipts were blocked above.
            $names=(array)$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like('yatoon_staff_reward_').'%'));if($wpdb->last_error){throw new RuntimeException('receipts');}
            foreach($names as$name){$receipt=json_decode(YATOON_Crypto::decrypt(get_option($name,'')),true);if(in_array((int)($receipt['client_id']??0),$ids,true)&&!empty($receipt['client_id'])&&(int)$receipt['client_id']!==$target){$receipt['client_id']=$target;$cipher=YATOON_Crypto::encrypt(wp_json_encode($receipt));if(!$cipher||false===yatoon_db_update($wpdb->options,array('option_value'=>$cipher),array('option_name'=>$name))){throw new RuntimeException('receipt_update');}$changed_options[]=$name;wp_cache_delete($name,'options');}}
            if($plan['binding_key']){$existing=$wpdb->get_var($wpdb->prepare("SELECT client_id FROM {$wpdb->prefix}yatoon_loyalty_imports WHERE account_key=%s",$plan['binding_key']));if($wpdb->last_error){throw new RuntimeException('binding');}if(!$existing&&!yatoon_db_insert($wpdb->prefix.'yatoon_loyalty_imports',array('account_key'=>$plan['binding_key'],'customer_key'=>$plan['customer_key'],'client_id'=>$target,'points'=>$plan['balance'],'archive_id'=>'merge-'.$operation,'imported_at'=>gmdate('Y-m-d H:i:s')))){throw new RuntimeException('binding_insert');}}
            if(false===yatoon_db_update($wpdb->prefix.'yatoon_clients',$update,array('id'=>$target))){throw new RuntimeException('target');}
            // Moving ledger rows already moves historical earning; do not invent a second earning/redemption event.
            if(false===yatoon_db_query('COMMIT')){throw new RuntimeException('commit');}$transaction=false;
            return array('target_id'=>$target,'balance'=>$plan['balance'],'message'=>__('Customer profiles merged. Original appointment details and loyalty history were retained.','yatoon-booking-system'));
        }catch(Throwable $error){return self::fail('Merge could not be saved. No partial local merge was kept. Refresh the preview.');}
        finally{if($transaction){yatoon_db_query('ROLLBACK');}foreach($changed_options as$name){wp_cache_delete($name,'options');}wp_cache_delete('alloptions','options');foreach(array_reverse($owned)as$name){YATOON_Reliability::unlock($name);}}
    }
    public static function ajax_candidates() {$actor=self::authorize();if(is_wp_error($actor)){self::respond($actor);}if(!self::install()){self::respond(self::fail('Customer merge storage is unavailable.'));}self::respond(self::candidates(absint($_POST['client_id']??0),sanitize_text_field(wp_unslash($_POST['term']??''))));}
    public static function ajax_preview() {$actor=self::authorize();if(is_wp_error($actor)){self::respond($actor);}if(!self::install()){self::respond(self::fail('Customer merge storage is unavailable.'));}$plan=self::plan($_POST['ids']??array(),absint($_POST['target_id']??0));if(!is_wp_error($plan)){unset($plan['tables'],$plan['binding_key'],$plan['customer_key']);}self::respond($plan);}
    public static function ajax_commit() {$actor=self::authorize();if(is_wp_error($actor)){self::respond($actor);}if(empty($_POST['confirmed'])){self::respond(self::fail('Confirm these profiles belong to the same person.'));}if(!self::install()){self::respond(self::fail('Customer merge storage is unavailable.'));}self::respond(self::commit($_POST['ids']??array(),absint($_POST['target_id']??0),sanitize_text_field(wp_unslash($_POST['fingerprint']??'')),sanitize_key(wp_unslash($_POST['operation_id']??'')),$actor));}
    public static function related_emails( $email ) {
        if(!self::ready()){return array($email);}global $wpdb;$id=self::resolve($email,'');if(!$id){return array($email);}
        $rows=$wpdb->get_results($wpdb->prepare("SELECT customer_email FROM {$wpdb->prefix}yatoon_client_merges WHERE target_id=%d UNION SELECT customer_email FROM {$wpdb->prefix}yatoon_clients WHERE id=%d",$id,$id),ARRAY_A);
        return $wpdb->last_error?array($email):array_values(array_unique(array_filter(array_merge(array($email),array_column((array)$rows,'customer_email')))));
    }
    public static function erase_target( $id ) {
        if(!self::ready()){return true;}global $wpdb;return false!==yatoon_db_delete($wpdb->prefix.'yatoon_client_merges',array('target_id'=>absint($id)));
    }
    public static function erase_email( $email ) {
        if(!self::ready()){return true;}global $wpdb;
        // Snapshots contain both source and retained identities; purge the whole connected audit snapshot.
        $ids=$wpdb->get_col($wpdb->prepare("SELECT target_id FROM {$wpdb->prefix}yatoon_client_merges WHERE LOWER(customer_email)=LOWER(%s) UNION SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s)",$email,$email));
        if($wpdb->last_error){return self::fail('Merged customer aliases could not be checked for erasure.');}
        foreach((array)$ids as$id){if(false===yatoon_db_delete($wpdb->prefix.'yatoon_client_merges',array('target_id'=>$id))){return self::fail('Merged customer aliases could not be erased.');}}
        return true;
    }
    public static function exporter( $exporters ) {$exporters['yatoon-client-merges']=array('exporter_friendly_name'=>__('Merged customer profiles','yatoon-booking-system'),'callback'=>array(__CLASS__,'export'));return $exporters;}
    public static function export( $email, $page=1 ) {
        if(!self::ready()){return array('data'=>array(),'done'=>true);}global $wpdb;$id=self::resolve($email,'');
        $rows=$wpdb->get_results($wpdb->prepare("SELECT source_id,snapshot,actor,created_at FROM {$wpdb->prefix}yatoon_client_merges WHERE target_id=%d OR LOWER(customer_email)=LOWER(%s) ORDER BY source_id LIMIT 100 OFFSET %d",$id,$email,(max(1,(int)$page)-1)*100),ARRAY_A);$data=array();
        foreach((array)$rows as$row){$data[]=array('group_id'=>'yatoon-client-merges','group_label'=>__('Merged customer profiles','yatoon-booking-system'),'item_id'=>'merge-'.$row['source_id'],'data'=>array(array('name'=>'Original profile and retained profile before merge','value'=>$row['snapshot']),array('name'=>'Merged by','value'=>$row['actor']),array('name'=>'Merged at','value'=>$row['created_at'])));}
        return array('data'=>$data,'done'=>count((array)$rows)<100);
    }
}
YATOON_Client_Merge::init();
