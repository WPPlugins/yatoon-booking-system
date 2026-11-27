<?php
/** Private, non-reconnecting database session for one fallback row lock. */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Lock_Connection extends wpdb {
    /** A missing extra connection must fail closed, without a database error page. */
    public function db_connect( $allow_bail = true ) {
        return parent::db_connect( false );
    }

    /** Reconnecting would silently discard the transaction that owns the lock. */
    public function check_connection( $allow_bail = true ) {
        return false;
    }
}
