<?php
/**
 * The booking draft the conversation builds up, and its validation rules.
 *
 * Extracted from class-yatoon-ai-concierge.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * Shared customer-facing AI runtime for Free and Pro.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Concierge_Draft {

    /**
     * Merge a model proposal without letting omitted/null fields erase state.
     * Also invalidate a real slot whenever one of its dependencies changes.
     */
    /**
     * Move the line currently being built into the cart and start a fresh one.
     *
     * The date, the slot and the contact details belong to the visit, not to a
     * line, so they stay. Everything that describes one service is reset,
     * which puts decide_need() back at 'service' for the next one.
     */
    private function commit_current_line( $draft, $next_guest_label = null ) {
        if ( empty( $draft['service_id'] ) ) {
            return $draft;
        }
        $cart = isset( $draft['cart'] ) && is_array( $draft['cart'] ) ? $draft['cart'] : array();
        if ( count( $cart ) < self::CART_MAX_ITEMS ) {
            $cart[] = array(
                'service_id'  => absint( $draft['service_id'] ),
                'option_ids'  => isset( $draft['option_ids'] ) ? (array) $draft['option_ids'] : array(),
                'staff_id'    => $draft['staff_id'] ?? null,
                'guest_label' => $this->clean_guest_label( $draft['guest_label'] ?? '' ),
            );
        }
        $draft['cart']       = $cart;
        $draft['service_id'] = null;
        $draft['option_ids'] = array();
        $draft['staff_id']   = null;
        // A cart whose contents changed can no longer be priced against the
        // slot picked for the shorter version of it.
        $draft['time']     = null;
        $draft['start_at'] = null;
        if ( null !== $next_guest_label ) {
            $draft['guest_label'] = $this->clean_guest_label( $next_guest_label );
        }
        return $draft;
    }

    private function merge_model_draft( $current, $update ) {
        $merged = $current;

        // "Add the pedicure too" versus "make it a pedicure instead". Without
        // this distinction every new service could only overwrite the last one,
        // which is exactly what customers ran into: the assistant would answer
        // "that isn't included yet - would you like to switch?" because
        // switching was the only move it had.
        $cart_action = isset( $update['cart_action'] ) ? sanitize_key( (string) $update['cart_action'] ) : '';
        if ( ! in_array( $cart_action, array( 'add', 'done' ), true ) ) {
            $cart_action = '';
        }

        $new_guest_label = array_key_exists( 'guest_label', $update ) && null !== $update['guest_label']
            ? $update['guest_label']
            : null;

        if ( 'add' === $cart_action ) {
            // Bank the line in hand BEFORE adopting the new guest label. "And a
            // manicure for Anna" carries both the next service and the next
            // guest in one turn; applying the label first stamped Anna onto the
            // line that was already finished, so a two-person visit came out as
            // two services for the same person.
            $merged = $this->commit_current_line( $merged, $new_guest_label );
            $merged['cart_done'] = false;
            // Banking a line to start another one means the next question is
            // "which service", not "which day". decide_need() reads this.
            $merged['awaiting_service'] = true;
        } elseif ( null !== $new_guest_label ) {
            $merged['guest_label'] = $this->clean_guest_label( $new_guest_label );
        }

        $old_service = isset( $merged['service_id'] ) ? absint( $merged['service_id'] ) : 0;
        $new_service = array_key_exists( 'service_id', $update ) && null !== $update['service_id']
            ? absint( $update['service_id'] )
            : $old_service;
        $service_changed = $new_service && $new_service !== $old_service;
        if ( $service_changed ) {
            $merged['service_id'] = $new_service;
            $merged['awaiting_service'] = false;
            $merged['option_ids'] = array();
            $merged['staff_id']   = null;
            $merged['time']       = null;
            $merged['start_at']   = null;
        }

        if ( array_key_exists( 'option_ids', $update )
            && is_array( $update['option_ids'] )
            && ( $service_changed || ! empty( $update['option_ids'] ) ) ) {
            $merged['option_ids'] = $update['option_ids'];
        }

        // Contact details are deliberately collected in a local form after the
        // conversational part of the booking. Do not accept them from a model
        // response, even if a visitor typed them into the chat first.
        foreach ( array( 'staff_id', 'date', 'time', 'time_pref' ) as $key ) {
            if ( ! array_key_exists( $key, $update ) || null === $update[ $key ] ) {
                continue;
            }
            $old_value = $current[ $key ] ?? null;
            $new_value = $update[ $key ];
            if ( in_array( $key, array( 'staff_id', 'date', 'time', 'time_pref' ), true )
                && (string) $new_value !== (string) $old_value ) {
                $merged['start_at'] = null;
                if ( in_array( $key, array( 'date', 'time_pref' ), true ) ) {
                    $merged['time'] = null;
                }
            }
            $merged[ $key ] = $new_value;
        }

        // "That's everything" closes the cart, but only once there is something
        // to close: a model that says done on an empty visit would otherwise
        // skip the customer straight past choosing anything at all.
        if ( 'done' === $cart_action ) {
            $merged = $this->commit_current_line( $merged );
            if ( ! empty( $merged['cart'] ) ) {
                $merged['cart_done'] = true;
            }
            $merged['awaiting_service'] = false;
        }

        // start_at is never accepted from the model. It can only survive from a
        // browser-selected live availability slot whose dependencies did not change.
        $merged['start_at'] = $merged['start_at'] ?? null;
        return $merged;
    }

    /**
     * Clear one step of the draft and everything genuinely downstream of it.
     *
     * Downstream means "invalidated by this change", not "asked later in the
     * flow": changing the professional does not throw away the chosen day, and
     * changing add-ons only invalidates the slot their duration was priced
     * against. This mirrors merge_model_draft(), so a change the customer makes
     * in words leaves the same draft as the same change made by tapping.
     *
     * @param array  $draft Validated draft.
     * @param string $step  service|options|staff|date|times.
     * @return array
     */
    private function reopen_step( $draft, $step ) {
        // A live slot never survives any of these.
        $draft['time']     = null;
        $draft['start_at'] = null;

        switch ( $step ) {
            case 'service':
                $draft['service_id'] = null;
                $draft['option_ids'] = array();
                $draft['staff_id']   = null;
                break;
            case 'extras':
                // "Actually, I do want to add something." Reopening the
                // anything-else question never discards what is already agreed;
                // it only takes the cart out of its finished state so the flow
                // returns to that question instead of racing on to the calendar.
                $draft['cart_done']    = false;
                $draft['extras_asked'] = false;
                break;
            case 'options':
                $draft['option_ids'] = array();
                break;
            case 'staff':
                $draft['staff_id'] = null;
                break;
            case 'date':
                $draft['date'] = null;
                break;
            case 'times':
            default:
                break;
        }
        return $draft;
    }

    /**
     * Validate one finished cart line: a service, its options, its
     * professional, and who it is for.
     *
     * Returns null for anything that does not resolve against the catalog,
     * so a malformed or stale line is dropped rather than carried forward.
     */
    private function validate_cart_item( $item, $catalog ) {
        if ( ! is_array( $item ) ) {
            return null;
        }
        $service_id = isset( $item['service_id'] ) ? absint( $item['service_id'] ) : 0;
        if ( ! $service_id || ! isset( $catalog['services'][ $service_id ] ) ) {
            return null;
        }

        $option_ids = array();
        if ( ! empty( $item['option_ids'] ) && is_array( $item['option_ids'] ) ) {
            foreach ( $item['option_ids'] as $option_id ) {
                $option_id = absint( $option_id );
                if ( $option_id
                    && isset( $catalog['options'][ $option_id ] )
                    && $catalog['options'][ $option_id ]['service_id'] === $service_id ) {
                    $option_ids[] = $option_id;
                }
            }
            $option_ids = array_values( array_unique( $option_ids ) );
        }

        $staff_id = null;
        if ( isset( $item['staff_id'] ) ) {
            $candidate = absint( $item['staff_id'] );
            if ( $candidate && isset( $catalog['staff'][ $candidate ] ) ) {
                $staff_id = $candidate;
            } elseif ( '0' === (string) $item['staff_id'] || 0 === $item['staff_id'] ) {
                $staff_id = 0; // Explicit "any professional".
            }
        }

        // Every agreed line carries its own price and length. The running
        // recap, the length the calendar is asked for and the review total are
        // all drawn between AI turns, when the aggregate summary has just been
        // cleared - reading them off the cart itself is what lets the customer
        // see what they have chosen at every step instead of only at the end.
        $facts = $this->summarize_line( $service_id, $option_ids, $staff_id, $item['guest_label'] ?? '', $catalog );
        $meta  = array();
        if ( ! empty( $facts['options'] ) ) {
            $meta[] = implode( ', ', $facts['options'] );
        }
        if ( '' !== $facts['staff'] ) {
            $meta[] = $facts['staff'];
        }
        if ( $facts['duration'] > 0 ) {
            /* translators: %d: number of minutes. */
            $meta[] = sprintf( __( '%d min', 'yatoon-booking-system' ), (int) $facts['duration'] );
        }

        return array(
            'service_id'  => $service_id,
            // Server-derived display data survives draft validation, unlike a
            // client supplied label. It keeps the visit chip intelligible even
            // before a later AI response has rebuilt the aggregate summary.
            'service_name' => $catalog['services'][ $service_id ]['name'],
            'option_ids'  => $option_ids,
            'staff_id'    => $staff_id,
            'guest_label' => $this->clean_guest_label( $item['guest_label'] ?? '' ),
            'duration'    => (int) $facts['duration'],
            'price'       => (float) $facts['price'],
            'varies'      => (bool) $facts['varies'],
            'options'     => $facts['options'],
            'staff'       => $facts['staff'],
            'meta'        => implode( ' · ', $meta ),
        );
    }

    /**
     * Guest labels are shown back to the customer and travel to the booking
     * endpoint as `guest_label`, so they are plain display text with no markup
     * and a hard length cap. An empty label means the person booking.
     */
    private function clean_guest_label( $label ) {
        $label = sanitize_text_field( (string) $label );
        $label = trim( preg_replace( '/\s+/u', ' ', $label ) );
        if ( '' === $label ) {
            return 'Me';
        }
        return mb_substr( $label, 0, self::GUEST_LABEL_MAX );
    }

    private function validate_draft( $draft, $catalog ) {
        $clean = array(
            'service_id' => null,
            'option_ids' => array(),
            'staff_id'   => null,
            // Everything already agreed on, one line per service. The fields
            // above describe only the line currently being built, which is what
            // the options/professional steps and the model contract still speak
            // in. See decide_need() for how the two meet.
            'cart'       => array(),
            'cart_done'  => false,
            // Asked once, never nagged. See decide_need().
            'extras_asked' => false,
            // A line has just been banked and the customer is choosing the next
            // service. Without this flag the ladder in decide_need() saw an
            // empty hand plus an already-asked extras question and fell through
            // to the calendar, so "add a pedicure" answered with a date picker.
            'awaiting_service' => false,
            'guest_label' => 'Me',
            'date'       => null,
            'time'       => null,
            'start_at'   => null,
            'time_pref'  => null,
            'name'       => null,
            'phone'      => null,
            'email'      => null,
        );

        if ( ! empty( $draft['cart'] ) && is_array( $draft['cart'] ) ) {
            foreach ( $draft['cart'] as $item ) {
                if ( count( $clean['cart'] ) >= self::CART_MAX_ITEMS ) {
                    break;
                }
                $valid = $this->validate_cart_item( $item, $catalog );
                if ( null !== $valid ) {
                    $clean['cart'][] = $valid;
                }
            }
        }

        $clean['guest_label'] = $this->clean_guest_label( $draft['guest_label'] ?? '' );
        $clean['cart_done']   = ! empty( $draft['cart_done'] ) && ! empty( $clean['cart'] );
        $clean['extras_asked'] = ! empty( $draft['extras_asked'] );

        $service_id = isset( $draft['service_id'] ) ? absint( $draft['service_id'] ) : 0;
        if ( $service_id && isset( $catalog['services'][ $service_id ] ) ) {
            $clean['service_id'] = $service_id;
        }

        // Read after service_id is known: the flag only means anything while
        // nothing is in hand and the visit is still open, so it can never
        // strand a customer on the service picker.
        $clean['awaiting_service'] = ! empty( $draft['awaiting_service'] )
            && empty( $clean['service_id'] )
            && ! $clean['cart_done'];

        if ( $clean['service_id'] && ! empty( $draft['option_ids'] ) && is_array( $draft['option_ids'] ) ) {
            foreach ( $draft['option_ids'] as $option_id ) {
                $option_id = absint( $option_id );
                if ( $option_id
                    && isset( $catalog['options'][ $option_id ] )
                    && $catalog['options'][ $option_id ]['service_id'] === $clean['service_id'] ) {
                    $clean['option_ids'][] = $option_id;
                }
            }
            $clean['option_ids'] = array_values( array_unique( $clean['option_ids'] ) );
        }

        $staff_id = isset( $draft['staff_id'] ) ? absint( $draft['staff_id'] ) : 0;
        if ( $staff_id && isset( $catalog['staff'][ $staff_id ] ) ) {
            $clean['staff_id'] = $staff_id;
        } elseif ( isset( $draft['staff_id'] ) && '0' === (string) $draft['staff_id'] ) {
            $clean['staff_id'] = 0; // Explicit "any professional".
        }

        if ( ! empty( $draft['date'] ) && yatoon_is_valid_date( (string) $draft['date'] ) ) {
            $date  = DateTime::createFromFormat( 'Y-m-d', (string) $draft['date'], wp_timezone() );
            $today = new DateTime( 'today', wp_timezone() );
            if ( $date instanceof DateTime ) {
                $limit = ( clone $today )->modify( '+' . self::DATE_HORIZON_DAYS . ' days' );
                $date->setTime( 0, 0 );
                if ( $date >= $today && $date <= $limit ) {
                    $clean['date'] = $date->format( 'Y-m-d' );
                }
            }
        }

        if ( ! empty( $draft['time'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $draft['time'] ) ) {
            $clean['time'] = (string) $draft['time'];
        }

        // start_at is written only by the browser, from a slot the availability
        // endpoint returned. The model is never trusted with it.
        if ( ! empty( $draft['start_at'] ) ) {
            $start = sanitize_text_field( (string) $draft['start_at'] );
            if ( strlen( $start ) <= 40 && false !== strtotime( $start ) ) {
                $clean['start_at'] = $start;
            }
        }

        if ( ! empty( $draft['time_pref'] ) ) {
            $pref = sanitize_key( (string) $draft['time_pref'] );
            if ( in_array( $pref, array( 'morning', 'afternoon', 'evening', 'any' ), true ) ) {
                $clean['time_pref'] = $pref;
            }
        }

        if ( ! empty( $draft['name'] ) ) {
            $name = sanitize_text_field( (string) $draft['name'] );
            $name = mb_substr( $name, 0, 80 );
            if ( mb_strlen( $name ) >= 2 ) {
                $clean['name'] = $name;
            }
        }

        if ( ! empty( $draft['email'] ) ) {
            $email = sanitize_email( (string) $draft['email'] );
            if ( is_email( $email ) ) {
                $clean['email'] = $email;
            }
        }

        if ( ! empty( $draft['phone'] ) ) {
            $phone = sanitize_text_field( (string) $draft['phone'] );
            // Normalising here means the confirmation card shows the customer
            // the same number the booking endpoint will accept.
            if ( class_exists( 'YATOON_Phone' ) ) {
                $mode  = (string) get_option( 'yatoon_phone_mode', 'us_only' );
                $error = YATOON_Phone::error( $phone, $mode, false );
                if ( ! $error ) {
                    $normalized     = YATOON_Phone::normalize( $phone, $mode );
                    $clean['phone'] = $normalized ? $normalized : $phone;
                }
            } elseif ( preg_match( '/\d{7,}/', preg_replace( '/\D/', '', $phone ) ) ) {
                $clean['phone'] = $phone;
            }
        }

        return $clean;
    }

    /**
     * What is still missing, in the order the booking form asks for it.
     */
    private function decide_need( $draft, $catalog ) {
        $cart = isset( $draft['cart'] ) && is_array( $draft['cart'] ) ? $draft['cart'] : array();
        // Offer to add something once per visit, and then get out of the way.
        // Blocking after every single service turned a booking into an
        // interrogation - the customer had to decline an upsell before they
        // were allowed to reach the calendar, every time. Adding stays
        // available afterwards (the review card's "Change something", or just
        // saying so), it simply stops standing in the road.
        $ask_extras = empty( $draft['cart_done'] ) && empty( $draft['extras_asked'] );

        if ( empty( $draft['service_id'] ) ) {
            if ( empty( $cart ) ) {
                // Nothing agreed and nothing in hand: the first ask.
                return 'service';
            }
            // A line was banked so the NEXT one could be chosen. What is on
            // the table is which service, never which day - falling through to
            // the calendar here is what made the chat ask for a date in the
            // middle of adding a service.
            if ( ! empty( $draft['awaiting_service'] ) ) {
                return 'service';
            }
            if ( $ask_extras ) {
                // Between lines: the question on the table is whether anything
                // else joins the visit, and the next service is one tap away.
                return 'extras';
            }
            // Cart closed with nothing being built: everything below belongs to
            // the visit as a whole rather than to any one service.
        } else {
            if ( $this->service_needs_options( $draft, $catalog ) ) {
                return 'options';
            }
            if ( null === $draft['staff_id'] && count( $catalog['staff'] ) > 1 ) {
                return 'staff';
            }
            // The rung this flow never had. A service, its options and its
            // professional are settled, so before pricing a slot against it,
            // ask whether anything else joins the visit - another service, or
            // one for someone coming along. Its absence is why the chat could
            // only ever book one service: the ladder ran straight from
            // "professional" to "date", so a second service could arrive only
            // by replacing the first.
            if ( $ask_extras ) {
                return 'extras';
            }
        }
        if ( empty( $draft['date'] ) ) {
            return 'date';
        }
        if ( empty( $draft['start_at'] ) ) {
            return 'times';
        }
        if ( empty( $draft['name'] ) || empty( $draft['phone'] ) || empty( $draft['email'] ) ) {
            return 'contact';
        }
        return 'confirm';
    }

    private function service_needs_options( $draft, $catalog ) {
        $required_groups = array();
        $chosen_groups   = array();
        foreach ( $catalog['options'] as $option ) {
            if ( $option['service_id'] !== (int) $draft['service_id'] ) {
                continue;
            }
            $group = '' !== $option['group'] ? $option['group'] : '_ungrouped';
            if ( $option['required'] ) {
                $required_groups[ $group ] = true;
            }
            if ( in_array( $option['id'], (array) $draft['option_ids'], true ) ) {
                $chosen_groups[ $group ] = true;
            }
        }
        foreach ( array_keys( $required_groups ) as $group ) {
            if ( empty( $chosen_groups[ $group ] ) ) {
                return true;
            }
        }
        return false;
    }

    private function clean_quick_replies( $parsed ) {
        if ( empty( $parsed['quick_replies'] ) || ! is_array( $parsed['quick_replies'] ) ) {
            return array();
        }
        $out = array();
        foreach ( array_slice( $parsed['quick_replies'], 0, 4 ) as $reply ) {
            $reply = mb_substr( wp_strip_all_tags( (string) $reply ), 0, 40 );
            if ( '' !== trim( $reply ) ) {
                $out[] = $reply;
            }
        }
        return $out;
    }

    /**
     * The card the customer confirms. Every value is read from the catalog, so
     * the price on the card is the price the booking will use.
     */
    /**
     * Describe one cart line the way the chat shows it back.
     *
     * @return array{service:string,options:string[],staff:string,duration:int,price:float,varies:bool,guest:string,service_id:int}
     */
    private function summarize_line( $service_id, $option_ids, $staff_id, $guest_label, $catalog ) {
        $line = array(
            'service_id' => (int) $service_id,
            'service'    => '',
            'options'    => array(),
            'staff'      => '',
            'duration'   => 0,
            'price'      => 0.0,
            'varies'     => false,
            'guest'      => $this->clean_guest_label( $guest_label ),
        );
        if ( ! isset( $catalog['services'][ $service_id ] ) ) {
            return $line;
        }
        $service          = $catalog['services'][ $service_id ];
        $line['service']  = $service['name'];
        $line['duration'] = $service['duration'];
        $line['price']    = $service['price'];
        $line['varies']   = $service['price'] <= 0;

        // Duration and price follow different rules, and having them the same
        // way round is what made the chat quote 140 minutes for a Gel X that the
        // booking page quotes 60 for. A main option is not extra work added to
        // the service - it IS the service in the form the customer picked, and
        // it carries that form's whole duration, so it REPLACES the service's
        // own listed length. Only an add-on adds time on top. Price works the
        // other way round: every modifier modifies the base price. This mirrors
        // _serviceCatalogDuration() and _optionsPrice() in frontend.js, because
        // one basket has to come to one number in both places.
        $main_durations = array();
        $addon_duration = 0;
        foreach ( (array) $option_ids as $option_id ) {
            if ( ! isset( $catalog['options'][ $option_id ] ) ) {
                continue;
            }
            $option            = $catalog['options'][ $option_id ];
            $line['options'][] = $option['name'];
            $line['price']    += $option['price_mod'];
            if ( ! empty( $option['is_addon'] ) ) {
                $addon_duration += (int) $option['duration'];
            } else {
                $main_durations[] = (int) $option['duration'];
            }
        }
        // Two forms picked at once (a shape and an art level, say): the longer
        // is what the appointment has to fit. A form with no duration of its own
        // leaves the service's listed length standing.
        $main_duration = ( $main_durations && max( $main_durations ) > 0 )
            ? max( $main_durations )
            : (int) $service['duration'];
        $line['duration'] = max( 1, $main_duration + $addon_duration );

        if ( null !== $staff_id ) {
            $line['staff'] = 0 === (int) $staff_id || ! isset( $catalog['staff'][ $staff_id ] )
                ? __( 'Any available professional', 'yatoon-booking-system' )
                : $catalog['staff'][ $staff_id ]['name'];
        }

        return $line;
    }

    private function summarize( $draft, $catalog ) {
        $summary = array(
            'service'  => '',
            'options'  => array(),
            'staff'    => '',
            'duration' => 0,
            'price'    => 0.0,
            'varies'   => false,
            // Every agreed line, plus the one in hand. The single-service keys
            // above still describe the line being built, so older callers and
            // the option/professional steps keep reading what they always did.
            'lines'    => array(),
            'guests'   => array(),
            'total_duration' => 0,
            'total_price'    => 0.0,
            'total_varies'   => false,
        );

        $lines = array();
        foreach ( (array) ( $draft['cart'] ?? array() ) as $item ) {
            $lines[] = $this->summarize_line(
                $item['service_id'],
                $item['option_ids'] ?? array(),
                $item['staff_id'] ?? null,
                $item['guest_label'] ?? '',
                $catalog
            );
        }
        if ( ! empty( $draft['service_id'] ) && isset( $catalog['services'][ $draft['service_id'] ] ) ) {
            $lines[] = $this->summarize_line(
                $draft['service_id'],
                $draft['option_ids'] ?? array(),
                $draft['staff_id'] ?? null,
                $draft['guest_label'] ?? '',
                $catalog
            );
        }

        $guests = array();
        foreach ( $lines as $line ) {
            $summary['total_duration'] += $line['duration'];
            $summary['total_price']    += $line['price'];
            if ( $line['varies'] ) {
                $summary['total_varies'] = true;
            }
            if ( '' !== $line['guest'] && ! in_array( $line['guest'], $guests, true ) ) {
                $guests[] = $line['guest'];
            }
        }
        $summary['lines']  = $lines;
        $summary['guests'] = $guests;

        if ( empty( $draft['service_id'] ) ) {
            return $summary;
        }

        $service             = $catalog['services'][ $draft['service_id'] ];
        $summary['service']  = $service['name'];
        $summary['duration'] = $service['duration'];
        $summary['price']    = $service['price'];
        $summary['varies']   = $service['price'] <= 0;

        foreach ( (array) $draft['option_ids'] as $option_id ) {
            if ( ! isset( $catalog['options'][ $option_id ] ) ) {
                continue;
            }
            $option              = $catalog['options'][ $option_id ];
            $summary['options'][] = $option['name'];
            $summary['duration'] += $option['duration'];
            $summary['price']    += $option['price_mod'];
        }

        if ( null !== $draft['staff_id'] ) {
            $summary['staff'] = 0 === $draft['staff_id'] || ! isset( $catalog['staff'][ $draft['staff_id'] ] )
                ? __( 'Any available professional', 'yatoon-booking-system' )
                : $catalog['staff'][ $draft['staff_id'] ]['name'];
        }

        return $summary;
    }

    /**
     * Keep the sentence the customer reads in step with the control they are
     * shown.
     *
     * The model writes `reply`; the server decides `need`. When those disagree
     * the window says one thing and shows another - it asked "would you like to
     * pick a professional?" while the option chips were on screen, and named a
     * service that was never actually selected. The control is the truth here,
     * because it is built from the validated draft, so any part of the reply
     * that runs ahead of it is dropped and the question for the step actually
     * being shown is asked instead.
     */
    private function align_reply_to_need( $reply, $need, $intent, $draft, $catalog ) {
        $reply = trim( (string) $reply );
        if ( 'book' !== $intent || '' === $reply ) {
            return $reply;
        }

        $order = array( 'service', 'options', 'staff', 'extras', 'date', 'times', 'contact', 'confirm' );
        $rank  = array_search( $need, $order, true );
        if ( false === $rank ) {
            return $reply;
        }

        // Words that belong to a later rung of the ladder. Kept deliberately
        // small: these are the steps a reply can plausibly jump ahead to.
        // 'options' is deliberately absent: mentioning that a design is picked
        // as an add-on right after the base service is useful guidance while
        // choosing one, not a step jumped ahead of.
        $ahead = array(
            'staff'   => array( 'professional', 'technician', 'stylist', 'nail artist', 'with anyone', '技师', '美甲师', '员工' ),
            'date'    => array( 'what day', 'which day', 'what date', 'which date', 'day works', 'day suits', '哪天', '日期' ),
            'times'   => array( 'what time', 'which time', 'time slot', 'openings', 'available times', '几点', '时间段' ),
            'contact' => array( 'your name and', 'phone number', 'email address', '联系方式' ),
        );

        $forward = array();
        foreach ( $ahead as $step => $words ) {
            $step_rank = array_search( $step, $order, true );
            if ( false !== $step_rank && $step_rank > $rank ) {
                $forward = array_merge( $forward, $words );
            }
        }

        $sentences = preg_split( '/(?<=[.!?。！？])\s+/u', $reply );
        $sentences = is_array( $sentences ) ? $sentences : array( $reply );
        $kept      = array();
        $dropped   = false;
        foreach ( $sentences as $sentence ) {
            if ( '' === trim( $sentence ) ) {
                continue;
            }
            if ( $forward && $this->contains_any( mb_strtolower( $sentence ), $forward ) ) {
                $dropped = true;
                continue;
            }
            $kept[] = trim( $sentence );
        }

        // A reply that names a service the visit does not actually hold is not
        // a wording problem, it is a false statement about the booking - "you
        // have chosen the Luxe Pedicure" while the draft still held another
        // one. Nothing in it can be trusted, so it is replaced outright.
        // Not while choosing a service or being offered extras - naming a
        // service the visit does not hold yet is the whole point of those two.
        $describes_settled = ! in_array( $need, array( 'service', 'extras' ), true );
        if ( $describes_settled && $this->reply_names_unchosen_service( $reply, $draft, $catalog ) ) {
            return $this->fallback_reply( $intent, $need );
        }

        if ( ! $dropped ) {
            return $reply;
        }
        $kept[] = $this->fallback_reply( $intent, $need );
        return trim( implode( ' ', $kept ) );
    }

    /**
     * True when the reply names a catalog service that is neither the line in
     * hand nor already agreed in the cart.
     */
    private function reply_names_unchosen_service( $reply, $draft, $catalog ) {
        $haystack = mb_strtolower( (string) $reply );
        $chosen   = array();
        if ( ! empty( $draft['service_id'] ) ) {
            $chosen[] = (int) $draft['service_id'];
        }
        foreach ( (array) ( $draft['cart'] ?? array() ) as $line ) {
            if ( ! empty( $line['service_id'] ) ) {
                $chosen[] = (int) $line['service_id'];
            }
        }
        if ( empty( $chosen ) ) {
            return false;
        }

        // A shorter catalog name can sit inside a longer one ("Pedicure" inside
        // "Luxe Pedicure"), so only a name that is not part of a chosen
        // service's name counts as naming something else.
        $chosen_names = array();
        foreach ( $chosen as $id ) {
            if ( isset( $catalog['services'][ $id ] ) ) {
                $chosen_names[] = mb_strtolower( $catalog['services'][ $id ]['name'] );
            }
        }
        foreach ( $catalog['services'] as $id => $service ) {
            if ( in_array( (int) $id, $chosen, true ) ) {
                continue;
            }
            $name = trim( mb_strtolower( (string) $service['name'] ) );
            if ( mb_strlen( $name ) < 6 || false === mb_strpos( $haystack, $name ) ) {
                continue;
            }
            $inside_chosen = false;
            foreach ( $chosen_names as $chosen_name ) {
                if ( false !== mb_strpos( $chosen_name, $name ) ) {
                    $inside_chosen = true;
                    break;
                }
            }
            if ( ! $inside_chosen ) {
                return true;
            }
        }
        return false;
    }
}
