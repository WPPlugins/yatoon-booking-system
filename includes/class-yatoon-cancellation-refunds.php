<?php
/**
 * What happens to prepaid value when an appointment is cancelled.
 *
 * 4.10.2:
 *  - Package visits used by a cancelled appointment are always returned, no
 *    matter who cancelled (customer, salon, staff app, Square sync).
 *  - When the customer cancels online, the online payment for that
 *    appointment is refunded automatically if they cancel at least the
 *    configured number of hours ahead (default 24). Later than that, the
 *    deposit is kept; a full prepayment is refunded except the deposit.
 *    The salon can switch this to manual refunds in Settings > Payments.
 *  - Salon-side cancellations never refund automatically; the salon refunds
 *    from the order screen, because only it knows why it cancelled.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class YATOON_Cancellation_Refunds {

    const CANCELLED = array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller', 'canceled_by_customer', 'canceled_by_seller', 'declined' );

    public static function init() {
        add_action( 'yatoon_booking_status_changed', array( __CLASS__, 'status_changed' ), 20, 3 );
        add_action( 'yatoon_booking_cancelled', array( __CLASS__, 'booking_cancelled' ), 20, 1 );
        add_action( 'yatoon_checkout_reconcile', array( __CLASS__, 'sweep_cancelled_package_visits' ), 20 );
        add_action( 'yatoon_checkout_reconcile', array( __CLASS__, 'sweep_pending_bank_cancellations' ), 40 );
        add_action( 'init', static function () {
            if ( '' === (string) get_option( 'yatoon_package_restore_since', '' ) ) {
                update_option( 'yatoon_package_restore_since', current_time( 'mysql' ), true );
            }
        }, 20 );
    }

    public static function mode() {
        return 'manual' === get_option( 'yatoon_cancel_refund_mode', 'auto' ) ? 'manual' : 'auto';
    }

    public static function window_hours() {
        return max( 0, (int) get_option( 'yatoon_cancel_refund_hours', 24 ) );
    }

    /* ------------------------------------------------------------------ */
    /* Package visits                                                      */
    /* ------------------------------------------------------------------ */

    public static function status_changed( $booking_id, $new_status = '', $old_status = '' ) {
        if ( in_array( strtolower( (string) $new_status ), self::CANCELLED, true ) ) {
            self::restore_package_visits( array( absint( $booking_id ) ) );
        }
    }

    public static function booking_cancelled( $booking ) {
        $id = is_object( $booking ) ? ( $booking->id ?? 0 ) : ( is_array( $booking ) ? ( $booking['id'] ?? 0 ) : $booking );
        self::restore_package_visits( array( absint( $id ) ) );
    }

    /**
     * Return each package visit used by these bookings, exactly once.
     *
     * The redemption row is kept for the audit trail; visits_used 1 -> 0 is
     * the atomic "already returned" marker, so repeated events are harmless.
     *
     * @param int[] $booking_ids
     * @return int Visits returned.
     */
    public static function restore_package_visits( array $booking_ids ) {
        global $wpdb;
        $booking_ids = array_values( array_filter( array_map( 'absint', $booking_ids ) ) );
        if ( ! $booking_ids ) {
            return 0;
        }
        $table = $wpdb->prefix . 'yatoon_growth_redemptions';
        if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            return 0;
        }
        $placeholders = implode( ',', array_fill( 0, count( $booking_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed table names and placeholders.
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, customer_package_id FROM {$table} WHERE module_type='package' AND visits_used > 0 AND customer_package_id IS NOT NULL AND booking_id IN ({$placeholders})",
            $booking_ids
        ) );
        $returned = 0;
        foreach ( $rows as $row ) {
            $claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET visits_used = 0 WHERE id = %d AND visits_used > 0", (int) $row->id ) );
            if ( 1 !== (int) $claimed ) {
                continue;
            }
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}yatoon_customer_packages SET remaining_visits = remaining_visits + 1, updated_at = %s WHERE id = %d",
                current_time( 'mysql' ),
                (int) $row->customer_package_id
            ) );
            ++$returned;
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
        return $returned;
    }

    /* ------------------------------------------------------------------ */
    /* Online payments                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Group rows into appointments (one create_booking = one appointment).
     *
     * @param object[] $rows Booking rows.
     * @return array<string, object[]>
     */
    private static function appointments( array $rows ) {
        $groups = array();
        foreach ( $rows as $row ) {
            $key = ! empty( $row->client_reference ) ? 'ref:' . $row->client_reference : 'id:' . (int) $row->id;
            $groups[ $key ][] = $row;
        }
        return $groups;
    }

    /** All rows of the appointment that a row belongs to. */
    private static function appointment_rows( $row ) {
        global $wpdb;
        if ( empty( $row->client_reference ) ) {
            return array( $row );
        }
        return (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE client_reference = %s", (string) $row->client_reference ) );
    }

    private static function is_cancelled( $row ) {
        return in_array( strtolower( (string) ( $row->status ?? '' ) ), self::CANCELLED, true );
    }

    private static function appointment_start( array $rows ) {
        $start = null;
        foreach ( $rows as $row ) {
            try {
                $zone = ! empty( $row->booking_timezone ) ? new DateTimeZone( $row->booking_timezone ) : yatoon_timezone( $row->location_id ?? null );
                $at   = new DateTimeImmutable( (string) $row->start_time, $zone );
            } catch ( Exception $e ) {
                continue;
            }
            if ( ! $start || $at < $start ) {
                $start = $at;
            }
        }
        return $start;
    }

    /** Amount a late cancellation keeps: the deposit rule, never more than was paid. */
    private static function retained_on_late_cancel( $paid, array $rows ) {
        $total = 0.0;
        foreach ( $rows as $row ) {
            $total += (float) $row->total_price;
        }
        $deposit = 'percent' === get_option( 'yatoon_deposit_type', 'fixed' )
            ? $total * ( (float) get_option( 'yatoon_deposit_amount', 20 ) / 100 )
            : (float) get_option( 'yatoon_deposit_amount', 20 );
        // Plus the deposit taken for "price varies" services, as recorded with the payment
        // (a later change to the setting does not change what an existing booking keeps).
        if ( class_exists( 'YATOON_Service_Pricing' ) ) {
            $deposit += YATOON_Service_Pricing::varies_deposit_paid( $rows );
        }
        return min( $paid, max( 0, round( $deposit, 2 ) ) );
    }

    /**
     * What cancelling these rows now would mean for online payments.
     *
     * @param object[]               $rows Rows the customer may cancel.
     * @param DateTimeImmutable|null $now  Override for tests.
     * @return array{paid:float,refund:float,keep:float,deadline:?DateTimeImmutable,mode:string}
     */
    public static function preview( array $rows, $now = null ) {
        $result = array( 'paid' => 0.0, 'refund' => 0.0, 'keep' => 0.0, 'deadline' => null, 'mode' => self::mode() );
        if ( ! class_exists( 'YATOON_Commerce' ) || ! $rows ) {
            return $result;
        }
        $now = $now ?: new DateTimeImmutable( 'now' );
        foreach ( self::appointments( $rows ) as $appointment ) {
            $payments = YATOON_Commerce::online_payments_for_bookings( wp_list_pluck( $appointment, 'id' ) );
            $paid = 0.0;
            foreach ( $payments as $payment ) {
                $paid += YATOON_Commerce::payment_refundable( $payment );
            }
            if ( $paid <= 0 ) {
                continue;
            }
            $start    = self::appointment_start( $appointment );
            $deadline = $start ? $start->modify( '-' . self::window_hours() . ' hours' ) : null;
            $on_time  = $deadline && $now <= $deadline;
            $refund   = 'manual' === $result['mode'] ? 0.0 : ( $on_time ? $paid : $paid - self::retained_on_late_cancel( $paid, $appointment ) );
            $result['paid']   += $paid;
            $result['refund'] += max( 0, $refund );
            $result['keep']   += $paid - max( 0, $refund );
            if ( $deadline && ( ! $result['deadline'] || $deadline < $result['deadline'] ) ) {
                $result['deadline'] = $deadline;
            }
        }
        foreach ( array( 'paid', 'refund', 'keep' ) as $key ) {
            $result[ $key ] = round( $result[ $key ], 2 );
        }
        return $result;
    }

    /**
     * Refund online payments after a customer cancelled online.
     *
     * Only appointments that are now fully cancelled are refunded (a partial
     * cancellation keeps the payment for the services that remain).
     *
     * @param object[] $cancelled_rows Rows the customer just cancelled.
     * @return array{refunded:float,kept:float,failed:float}
     */
    public static function refund_customer_cancellation( array $cancelled_rows ) {
        $summary = array( 'refunded' => 0.0, 'kept' => 0.0, 'failed' => 0.0, 'gift_restored' => 0.0, 'gift_kept' => 0.0 );
        if ( ! $cancelled_rows ) {
            return $summary;
        }
        // Historical gift card credit is reviewed by the salon when eligible for return.
        $gift_seen = array();
        foreach ( $cancelled_rows as $row ) {
            if ( 'manual' === self::mode() || ( empty( $row->gift_card_amount ) && empty( $row->client_reference ) ) ) { continue; }
            $appointment = self::appointment_rows( $row );
            $key = ! empty( $row->client_reference ) ? 'ref:' . $row->client_reference : 'id:' . (int) $row->id;
            if ( isset( $gift_seen[ $key ] ) ) { continue; }
            $gift_seen[ $key ] = true;
            foreach ( $appointment as $part ) {
                if ( ! self::is_cancelled( $part ) ) { continue 2; }
            }
            $ids = array_map( 'intval', wp_list_pluck( $appointment, 'id' ) );
            $credit = YATOON_Booking_Payment_History::credit_for_bookings( $ids );
            if ( $credit <= 0 ) { continue; }
            $start = self::appointment_start( $appointment );
            $deadline = $start ? $start->modify( '-' . self::window_hours() . ' hours' ) : null;
            if ( ! $deadline || new DateTimeImmutable( 'now' ) > $deadline ) {
                $summary['gift_kept'] += $credit;
                continue;
            }
            $summary['failed'] += $credit;
            self::alert_salon( $row, $credit, __( 'This appointment used gift card credit. Review and return that credit in the original gift card system.', 'yatoon-booking-system' ) );
        }
        if ( ! class_exists( 'YATOON_Commerce' ) ) {
            foreach ( $summary as $key => $value ) { $summary[ $key ] = round( $value, 2 ); }
            return $summary;
        }
        $seen = array();
        foreach ( $cancelled_rows as $row ) {
            $appointment = self::appointment_rows( $row );
            $key = ! empty( $row->client_reference ) ? 'ref:' . $row->client_reference : 'id:' . (int) $row->id;
            if ( isset( $seen[ $key ] ) ) {
                continue;
            }
            $seen[ $key ] = true;
            foreach ( $appointment as $part ) {
                if ( ! self::is_cancelled( $part ) ) {
                    continue 2; // Part of the appointment is still booked.
                }
            }
            self::remember_pending_bank_cancellation( $appointment );
            // Evaluate the window against the time the customer cancelled.
            $preview = self::preview( $appointment );
            if ( $preview['paid'] <= 0 ) {
                continue;
            }
            $summary['kept'] += $preview['keep'];
            $to_refund = $preview['refund'];
            if ( $to_refund <= 0 ) {
                continue;
            }
            foreach ( YATOON_Commerce::online_payments_for_bookings( wp_list_pluck( $appointment, 'id' ) ) as $payment ) {
                if ( $to_refund <= 0 ) {
                    break;
                }
                $amount = min( $to_refund, YATOON_Commerce::payment_refundable( $payment ) );
                if ( $amount <= 0 ) {
                    continue;
                }
                $result = YATOON_Commerce::process_provider_refund( (int) $payment->order_id, $amount, (string) $payment->provider, __( 'Customer cancelled online within the refund window.', 'yatoon-booking-system' ), (int) $payment->id );
                if ( is_wp_error( $result ) ) {
                    $summary['failed'] += $amount;
                    self::alert_salon( $row, $amount, $result->get_error_message() );
                } else {
                    $summary['refunded'] += $amount;
                }
                $to_refund = round( $to_refund - $amount, 2 );
            }
        }
        foreach ( $summary as $key => $value ) {
            $summary[ $key ] = round( $value, 2 );
        }
        return $summary;
    }

    /**
     * Everything that follows a successful customer cancellation.
     *
     * Never throws and never blocks the cancellation itself: the appointment
     * is already cancelled when this runs.
     *
     * @param int[] $booking_ids Rows just cancelled by the customer.
     * @return string Sentence to append to the customer's confirmation ('' if none).
     */
    public static function after_customer_cancel( array $booking_ids ) {
        global $wpdb;
        $booking_ids = array_values( array_filter( array_map( 'absint', $booking_ids ) ) );
        if ( ! $booking_ids ) {
            return '';
        }
        try {
            self::restore_package_visits( $booking_ids );
            if ( 'manual' === self::mode() && ! self::preview_paid( $booking_ids ) ) {
                return '';
            }
            $placeholders = implode( ',', array_fill( 0, count( $booking_ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built from a fixed fragment.
            $rows = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$placeholders})", $booking_ids ) );
            $message = self::customer_message( self::refund_customer_cancellation( $rows ) );
            // Settlement can race cancellation; recheck after saving the deferred decision.
            foreach ( $rows as $row ) {
                if ( 0 === strpos( (string) ( $row->deposit_intent_id ?? '' ), 'pi_' ) ) { self::settle_pending_bank_cancellation( (string) $row->deposit_intent_id ); }
            }
            return $message;
        } catch ( Throwable $error ) {
            yatoon_safe_log( 'Yatoon: post-cancellation refund step failed: ' . $error->getMessage() );
            return '';
        }
    }

    /** Save the cancellation terms while a bank debit has not cleared yet. */
    private static function remember_pending_bank_cancellation( array $appointment ) {
        if ( 'auto' !== self::mode() ) { return; }
        $start = self::appointment_start( $appointment );
        $on_time = $start && new DateTimeImmutable( 'now' ) <= $start->modify( '-' . self::window_hours() . ' hours' );
        foreach ( $appointment as $row ) {
            $intent = (string) ( $row->deposit_intent_id ?? '' );
            if ( 'payment_processing' !== (string) ( $row->payment_status ?? '' ) || 0 !== strpos( $intent, 'pi_' ) || (float) $row->deposit_amount <= 0 ) { continue; }
            $key = 'yatoon_bank_cancel_' . hash( 'sha256', $intent );
            $value = array(
                'intent_id' => $intent,
                'booking_ids' => array_map( 'absint', wp_list_pluck( $appointment, 'id' ) ),
                'keep' => $on_time ? 0.0 : self::retained_on_late_cancel( (float) $row->deposit_amount, $appointment ),
                'created_at' => time(),
            );
            // Preserve the original cancellation policy/time on repeated requests.
            if ( ! get_option( $key, false ) && ! add_option( $key, $value, '', false ) && ! get_option( $key, false ) ) {
                self::alert_salon( $row, (float) $row->deposit_amount, 'A bank payment is still processing for this cancelled appointment. Check its outcome and refund terms manually.' );
            }
        }
    }

    /** Called after settlement, and by cron if the notification was interrupted. */
    public static function settle_pending_bank_cancellation( $intent_id ) {
        global $wpdb;
        $key = 'yatoon_bank_cancel_' . hash( 'sha256', (string) $intent_id );
        $pending = get_option( $key, false );
        if ( ! is_array( $pending ) || ( $pending['intent_id'] ?? '' ) !== $intent_id ) { return true; }
        $lock = YATOON_Reliability::lock( 'bank-cancel|' . $intent_id );
        if ( is_wp_error( $lock ) ) { return false; }
        try {
            $pending = get_option( $key, false );
            if ( ! is_array( $pending ) ) { return true; }
            $ids = array_values( array_filter( array_map( 'absint', (array) ( $pending['booking_ids'] ?? array() ) ) ) );
            if ( ! $ids ) { return false; }
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed placeholders and internal table name.
            $rows = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$placeholders})", $ids ) );
            if ( $wpdb->last_error ) { return false; }
            if ( ! $rows ) {
                // The salon deleted the appointment; an hourly retry can never finish it.
                yatoon_safe_log( 'Yatoon: pending bank-payment cancellation dropped; appointment no longer exists (' . $intent_id . ').' );
                delete_option( $key );
                return true;
            }
            foreach ( $rows as $row ) {
                if ( ! self::is_cancelled( $row ) ) {
                    // A reinstated appointment must not inherit an old refund decision.
                    delete_option( $key );
                    return true;
                }
            }
            $payments = YATOON_Commerce::online_payments_for_bookings( $ids );
            $matched = false;
            foreach ( $payments as $payment ) {
                if ( 'stripe' !== $payment->provider || $intent_id !== $payment->provider_reference ) { continue; }
                $matched = true;
                // Prior/pending refunds count, making webhook/cron retries harmless.
                $amount = max( 0, round( YATOON_Commerce::payment_refundable( $payment ) - (float) $pending['keep'], 2 ) );
                if ( $amount <= 0 ) { continue; }
                $result = YATOON_Commerce::process_provider_refund( (int) $payment->order_id, $amount, 'stripe', 'Customer cancelled online while the bank payment was processing.', (int) $payment->id );
                if ( is_wp_error( $result ) ) {
                    if ( empty( $pending['alerted'] ) ) {
                        self::alert_salon( $rows[0], $amount, $result->get_error_message() );
                        $pending['alerted'] = time();
                        update_option( $key, $pending, false );
                    }
                    return false;
                }
            }
            if ( $matched ) { delete_option( $key ); }
            if ( ! $matched ) {
                foreach ( $rows as $row ) {
                    if ( $intent_id === (string) ( $row->deposit_intent_id ?? '' ) && 'payment_failed' === (string) ( $row->payment_status ?? '' ) ) { delete_option( $key ); break; }
                }
            }
            return true;
        } finally { YATOON_Reliability::unlock( $lock ); }
    }

    /** Durable fallback for a cleared debit whose cancellation refund was interrupted. */
    public static function sweep_pending_bank_cancellations() {
        global $wpdb;
        if ( ! class_exists( 'Yatoon_Stripe' ) ) { return; }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT 25", $wpdb->esc_like( 'yatoon_bank_cancel_' ) . '%' ) );
        foreach ( (array) $rows as $row ) {
            $pending = maybe_unserialize( $row->option_value );
            if ( is_array( $pending ) && ! empty( $pending['intent_id'] ) ) { self::settle_pending_bank_cancellation( (string) $pending['intent_id'] ); }
        }
    }


    private static function preview_paid( array $booking_ids ) {
        return class_exists( 'YATOON_Commerce' ) && (bool) YATOON_Commerce::online_payments_for_bookings( $booking_ids );
    }

    /** Hourly safety net: return visits for bookings cancelled by any path. */
    public static function sweep_cancelled_package_visits() {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_growth_redemptions';
        if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            return;
        }
        // Never credit cancellations from before this rule existed: the salon
        // may already have handled those by hand.
        $since = (string) get_option( 'yatoon_package_restore_since', '' );
        if ( '' === $since ) {
            $since = current_time( 'mysql' );
            update_option( 'yatoon_package_restore_since', $since, true );
        }
        $statuses = "'" . implode( "','", self::CANCELLED ) . "'";
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- fixed fragments only; the date is bound.
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT r.booking_id FROM {$table} r INNER JOIN {$wpdb->prefix}yatoon_bookings b ON b.id = r.booking_id WHERE r.module_type='package' AND r.visits_used > 0 AND r.created_at >= %s AND LOWER(COALESCE(b.status,'')) IN ({$statuses}) LIMIT 200", $since ) );
        self::restore_package_visits( (array) $ids );
    }

    private static function alert_salon( $row, $amount, $reason ) {
        if ( class_exists( 'YATOON_Activity_Log' ) ) {
            YATOON_Activity_Log::record( 'refund_failed', $reason, array( 'booking_id' => (int) $row->id ) );
        }
        wp_mail(
            get_option( 'admin_email' ),
            __( 'Yatoon: an automatic refund needs attention', 'yatoon-booking-system' ),
            sprintf(
                /* translators: 1: amount, 2: customer name, 3: booking id, 4: error, 5: orders URL. */
                __( 'A customer cancelled online, but the automatic refund of %1$s could not be completed. Customer: %2$s, booking #%3$d. Reason: %4$s. Refund it from the order screen: %5$s', 'yatoon-booking-system' ),
                function_exists( 'yatoon_money' ) ? yatoon_money( $amount ) : number_format( $amount, 2 ),
                (string) ( $row->customer_name ?? '' ),
                (int) $row->id,
                $reason,
                admin_url( 'admin.php?page=yatoon-orders' )
            )
        );
    }

    /** One customer-facing sentence about the payment, or ''. */
    public static function customer_message( array $summary ) {
        $money = static function ( $amount ) {
            return function_exists( 'yatoon_money' ) ? yatoon_money( $amount ) : number_format( (float) $amount, 2 );
        };
        $parts = array();
        if ( $summary['refunded'] > 0 ) {
            /* translators: %s: refunded amount. */
            $parts[] = sprintf( __( 'A refund of %s has been sent to your original payment method; banks usually show it within 5-10 business days.', 'yatoon-booking-system' ), $money( $summary['refunded'] ) );
        }
        if ( $summary['failed'] > 0 ) {
            /* translators: %s: amount. */
            $parts[] = sprintf( __( 'Your refund of %s could not be sent automatically. The salon has been notified and will process it.', 'yatoon-booking-system' ), $money( $summary['failed'] ) );
        }
        if ( ! empty( $summary['gift_restored'] ) && $summary['gift_restored'] > 0 ) {
            /* translators: %s: amount returned to the gift card. */
            $parts[] = sprintf( __( '%s has been returned to your gift card.', 'yatoon-booking-system' ), $money( $summary['gift_restored'] ) );
        }
        if ( ! empty( $summary['gift_kept'] ) && $summary['gift_kept'] > 0 ) {
            /* translators: %s: gift card amount kept under the policy. */
            $parts[] = sprintf( __( 'Under the cancellation policy, %s paid by gift card is not returned.', 'yatoon-booking-system' ), $money( $summary['gift_kept'] ) );
        }
        if ( $summary['kept'] > 0 ) {
            /* translators: %s: kept amount. */
            $parts[] = 'manual' === self::mode()
                ? sprintf( /* translators: %s: amount the salon handles. */ __( 'Your online payment of %s will be handled by the salon.', 'yatoon-booking-system' ), $money( $summary['kept'] ) )
                : sprintf( /* translators: %s: non-refundable amount. */ __( 'Under the cancellation policy, %s of your online payment is non-refundable.', 'yatoon-booking-system' ), $money( $summary['kept'] ) );
        }
        return implode( ' ', $parts );
    }
}
YATOON_Cancellation_Refunds::init();
