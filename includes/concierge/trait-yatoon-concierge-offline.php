<?php
/**
 * Deterministic answers used when no AI provider is configured or reachable.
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

trait YATOON_Concierge_Offline {

    private function business_hours_data() {
        if ( class_exists( 'YATOON_Business_Hours' ) && method_exists( 'YATOON_Business_Hours', 'get_hours' ) ) {
            $hours = YATOON_Business_Hours::get_hours();
            if ( is_array( $hours ) ) {
                return $hours;
            }
        }

        $hours = get_option( 'yatoon_business_hours', array() );
        if ( is_string( $hours ) ) {
            $decoded = json_decode( $hours, true );
            $hours   = is_array( $decoded ) ? $decoded : array();
        }
        return is_array( $hours ) ? $hours : array();
    }

    private function hours_summary( $hours ) {
        if ( ! is_array( $hours ) || empty( $hours ) ) {
            return '';
        }
        $days  = array(
            'mon' => 'Monday',
            'tue' => 'Tuesday',
            'wed' => 'Wednesday',
            'thu' => 'Thursday',
            'fri' => 'Friday',
            'sat' => 'Saturday',
            'sun' => 'Sunday',
        );
        $lines = array();
        foreach ( $days as $key => $label ) {
            $entry = isset( $hours[ $key ] ) ? $hours[ $key ] : null;
            if ( ! is_array( $entry ) ) {
                continue;
            }
            if ( empty( $entry['open'] ) ) {
                $lines[] = $label . ': closed';
                continue;
            }
            $ranges = $this->day_hour_ranges( $entry );
            $lines[] = $label . ': ' . ( $ranges ? implode( ', ', $ranges ) : 'closed' );
        }
        return implode( '; ', $lines );
    }

    private function day_hour_ranges( $entry ) {
        $ranges = array();
        if ( ! empty( $entry['segments'] ) && is_array( $entry['segments'] ) ) {
            foreach ( $entry['segments'] as $segment ) {
                if ( is_array( $segment ) && ! empty( $segment['start'] ) && ! empty( $segment['end'] ) ) {
                    $ranges[] = sanitize_text_field( $segment['start'] ) . '-' . sanitize_text_field( $segment['end'] );
                }
            }
        }
        if ( empty( $ranges ) && ! empty( $entry['start'] ) && ! empty( $entry['end'] ) ) {
            // A midday closure is stored as a break on the day, not as two
            // segments. Reading only start/end told customers the salon was open
            // straight through a lunch break it actually closes for.
            if ( ! empty( $entry['break_start'] ) && ! empty( $entry['break_end'] ) ) {
                $ranges[] = sanitize_text_field( $entry['start'] ) . '-' . sanitize_text_field( $entry['break_start'] );
                $ranges[] = sanitize_text_field( $entry['break_end'] ) . '-' . sanitize_text_field( $entry['end'] );
            } else {
                $ranges[] = sanitize_text_field( $entry['start'] ) . '-' . sanitize_text_field( $entry['end'] );
            }
        }
        return $ranges;
    }

    /** Return structured, guaranteed answers for facts already stored locally. */
    private function local_fact_turn( $message, $draft, $catalog ) {
        $text   = mb_strtolower( trim( (string) $message ) );
        $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $text );
        $reply  = '';

        if ( $this->contains_any( $text, array(
            'business hours', 'opening hours', 'your hours', 'what time do you open', 'what time are you open',
            'what time do you close', 'when are you open', 'are you open', 'open today', 'open tomorrow',
            '营业时间', '几点开门', '几点关门', '什么时候开门', '什么时候营业', '今天开门', '明天开门',
        ) ) ) {
            // Hours can be edited while the short-lived service catalog cache
            // is warm, so always prefer the schedule repository's fresh value.
            $hours = $this->business_hours_data();
            if ( empty( $hours ) && ! empty( $catalog['hours_data'] ) && is_array( $catalog['hours_data'] ) ) {
                $hours = $catalog['hours_data'];
            }
            if ( ! empty( $hours ) ) {
                $reply = $this->format_hours_answer( $hours, $text, $is_cjk );
            }
        } elseif ( $this->contains_any( $text, array(
            'address', 'where are you located', 'where are you', 'your location', 'directions',
            '地址', '在哪里', '位置', '怎么走',
        ) ) && ! empty( $catalog['business']['address'] ) ) {
            $reply = $is_cjk
                ? '我们的地址是：' . $catalog['business']['address'] . '。'
                : 'We are located at ' . $catalog['business']['address'] . '.';
        } elseif ( $this->contains_any( $text, array(
            'phone number', 'telephone', 'call you', 'contact number',
            '电话号码', '联系电话', '怎么联系', '打电话',
        ) ) && ! empty( $catalog['business']['phone'] ) ) {
            $reply = $is_cjk
                ? '你可以拨打 ' . $catalog['business']['phone'] . ' 联系我们。'
                : 'You can reach us at ' . $catalog['business']['phone'] . '.';
        } elseif ( $this->contains_any( $text, array(
            'what services do you offer', 'what services do you have', 'what do you offer', 'service menu',
            'services available', 'what can i book', '有哪些服务', '什么服务', '服务项目', '可以预约什么',
        ) ) && ! empty( $catalog['services'] ) ) {
            $reply = $this->format_services_answer( $catalog['services'], $is_cjk );
        }

        if ( '' === $reply ) {
            return null;
        }
        return array(
            'reply'         => $this->clean_reply_for_client( $reply ),
            'intent'        => 'faq',
            'draft'         => $draft,
            'need'          => 'none',
            'services'      => array(),
            'quick_replies' => array(),
            'summary'       => $this->summarize( $draft, $catalog ),
            'local_answer'  => true,
        );
    }

    /** Normalise a short social reply without applying fuzzy intent matching. */
    private function normalized_short_message( $message ) {
        $text = mb_strtolower( trim( (string) $message ) );
        $text = preg_replace( '/[\p{P}\p{S}\s]+/u', ' ', $text );
        return trim( (string) $text );
    }

    /** Identify a short, explicit refusal to continue an optional prompt. */
    private function is_decline_message( $message ) {
        $text = $this->normalized_short_message( $message );
        return in_array(
            $text,
            array(
                'not right now',
                'not now',
                'not at the moment',
                'maybe later',
                'maybe another time',
                'no thanks',
                'no thank you',
                'not today',
                'later',
                'never mind',
                'nevermind',
                'forget it',
                'that s all',
                'all set',
                'i m good',
                'im good',
                'nope',
                '现在不用',
                '暂时不用',
                '暂时不要',
                '不用了',
                '以后再说',
                '算了',
                '先这样',
                '不需要了',
            ),
            true
        );
    }

    /** Keep a thank-you from consuming a provider request or starting a flow. */
    private function is_gratitude_message( $message ) {
        return in_array(
            $this->normalized_short_message( $message ),
            array( 'thanks', 'thank you', 'thank you very much', 'thanks a lot', 'thx', '谢谢', '谢谢你', '多谢', '感谢' ),
            true
        );
    }

    /** A greeting should reopen the useful starting choices, not call the AI. */
    private function is_greeting_message( $message ) {
        return in_array(
            $this->normalized_short_message( $message ),
            array( 'hi', 'hello', 'hey', 'hi there', 'hello there', 'good morning', 'good afternoon', 'good evening', '你好', '您好', '嗨' ),
            true
        );
    }

    /** An explicit request for a person should never depend on model wording. */
    private function is_human_request( $message ) {
        return $this->contains_any(
            mb_strtolower( trim( (string) $message ) ),
            array(
                'talk to a person', 'speak to a person', 'talk to someone', 'speak to someone',
                'real person', 'human agent', 'staff member', 'salon team', 'contact the salon',
                '人工客服', '转人工', '真人客服', '联系店里', '联系工作人员', '找店员',
            )
        );
    }

    private function format_services_answer( $services, $is_cjk ) {
        $names = array();
        foreach ( (array) $services as $service ) {
            $name = sanitize_text_field( (string) ( $service['name'] ?? '' ) );
            if ( '' !== $name && ! in_array( $name, $names, true ) ) {
                $names[] = $name;
            }
            if ( count( $names ) >= 10 ) {
                break;
            }
        }
        if ( empty( $names ) ) {
            return '';
        }
        $more = count( $services ) > count( $names );
        if ( $is_cjk ) {
            return '我们目前可预约的服务包括：' . implode( '、', $names ) . ( $more ? '等' : '' ) . '。你想做哪一类？';
        }
        return 'You can currently book ' . implode( ', ', $names ) . ( $more ? ', and more' : '' ) . '. What kind of visit do you have in mind?';
    }

    private function format_hours_answer( $hours, $message, $is_cjk ) {
        $day_key = $this->requested_day_key( $message );
        $labels  = $is_cjk
            ? array( 'mon' => '周一', 'tue' => '周二', 'wed' => '周三', 'thu' => '周四', 'fri' => '周五', 'sat' => '周六', 'sun' => '周日' )
            : array( 'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday' );

        if ( $day_key && isset( $hours[ $day_key ] ) ) {
            $value = $this->formatted_day_hours( $hours[ $day_key ], $is_cjk );
            if ( 'closed' === $value ) {
                return $is_cjk ? $labels[ $day_key ] . '休息。' : 'We are closed on ' . $labels[ $day_key ] . '.';
            }
            return $is_cjk
                ? $labels[ $day_key ] . '的营业时间是 ' . $value . '。'
                : 'On ' . $labels[ $day_key ] . ', we are open ' . $value . '.';
        }

        $groups = array();
        foreach ( array_keys( $labels ) as $key ) {
            if ( ! isset( $hours[ $key ] ) ) {
                continue;
            }
            $value = $this->formatted_day_hours( $hours[ $key ], $is_cjk );
            $last  = count( $groups ) - 1;
            if ( $last >= 0 && $groups[ $last ]['value'] === $value ) {
                $groups[ $last ]['end'] = $key;
            } else {
                $groups[] = array( 'start' => $key, 'end' => $key, 'value' => $value );
            }
        }

        $parts = array();
        foreach ( $groups as $group ) {
            $day_label = $labels[ $group['start'] ];
            if ( $group['end'] !== $group['start'] ) {
                $day_label .= $is_cjk ? '至' . $labels[ $group['end'] ] : '–' . $labels[ $group['end'] ];
            }
            $value   = 'closed' === $group['value'] ? ( $is_cjk ? '休息' : 'closed' ) : $group['value'];
            $parts[] = $day_label . ( $is_cjk ? ' ' : ': ' ) . $value;
        }
        return $is_cjk
            ? '我们的营业时间是：' . implode( '；', $parts ) . '。'
            : 'Our business hours are: ' . implode( '; ', $parts ) . '.';
    }

    private function formatted_day_hours( $entry, $is_cjk ) {
        if ( ! is_array( $entry ) || empty( $entry['open'] ) ) {
            return 'closed';
        }
        $ranges = $this->day_hour_ranges( $entry );
        $out    = array();
        foreach ( $ranges as $range ) {
            $times = explode( '-', $range, 2 );
            if ( 2 === count( $times ) ) {
                $out[] = $this->format_clock( $times[0], $is_cjk ) . '–' . $this->format_clock( $times[1], $is_cjk );
            }
        }
        return $out ? implode( $is_cjk ? '、' : ', ', $out ) : 'closed';
    }

    private function format_clock( $time, $is_cjk ) {
        $time = sanitize_text_field( (string) $time );
        if ( $is_cjk ) {
            return $time;
        }
        $date = DateTime::createFromFormat( '!H:i', $time, wp_timezone() );
        return $date instanceof DateTime ? $date->format( 'g:i A' ) : $time;
    }

    private function requested_day_key( $message ) {
        $now = new DateTime( 'now', wp_timezone() );
        if ( $this->contains_any( $message, array( 'tomorrow', '明天', '明日' ) ) ) {
            $now->modify( '+1 day' );
            return strtolower( $now->format( 'D' ) );
        }
        if ( $this->contains_any( $message, array( 'today', 'open now', '今天', '今日', '现在营业' ) ) ) {
            return strtolower( $now->format( 'D' ) );
        }
        $days = array(
            'mon' => array( 'monday', '周一', '星期一', '礼拜一' ),
            'tue' => array( 'tuesday', '周二', '星期二', '礼拜二' ),
            'wed' => array( 'wednesday', '周三', '星期三', '礼拜三' ),
            'thu' => array( 'thursday', '周四', '星期四', '礼拜四' ),
            'fri' => array( 'friday', '周五', '星期五', '礼拜五' ),
            'sat' => array( 'saturday', '周六', '星期六', '礼拜六' ),
            'sun' => array( 'sunday', '周日', '星期日', '星期天', '礼拜天' ),
        );
        foreach ( $days as $key => $needles ) {
            if ( $this->contains_any( $message, $needles ) ) {
                return $key;
            }
        }
        return '';
    }

    /** Strong intent hints keep an obvious booking request out of FAQ fallback. */
    private function infer_intent( $message, $draft, $catalog ) {
        $text = mb_strtolower( trim( (string) $message ) );
        if ( $this->contains_any( $text, array( 'cancel my', 'cancel the', 'reschedule', 'move my appointment', 'change my appointment', '取消预约', '改预约', '改期', '重新安排' ) ) ) {
            return 'manage';
        }
        if ( $this->contains_any( $text, array( 'waitlist', 'waiting list', '候补', '等位' ) ) ) {
            return 'waitlist';
        }
        if ( $this->contains_any( $text, array(
            'business hours', 'opening hours', 'your hours', 'address', 'phone number', 'where are you located',
            'what services do you offer', 'how much', 'what does it cost', 'price of', 'difference between',
            'what is included', 'how long does', 'parking', 'cancellation policy', 'reschedule policy',
            'deposit policy', 'refund policy', '营业时间', '地址', '电话号码', '有哪些服务', '多少钱',
            '价格', '有什么区别', '包括什么', '需要多久', '停车', '取消政策', '改期政策', '押金', '退款',
        ) ) ) {
            return 'faq';
        }
        if ( ! empty( $draft['service_id'] ) ) {
            return 'book';
        }
        if ( $this->contains_any( $text, array(
            'book', 'appointment', 'schedule', 'new set', 'fill in', 'manicure', 'pedicure', 'nail art',
            'i want', 'i need', "i'd like", 'can i get', '预约', '想做', '我要做', '需要做', '美甲', '美睫', '服务',
        ) ) || ! empty( $this->relevant_service_ids( $text, $catalog ) ) ) {
            return 'book';
        }
        return '';
    }

    private function contains_any( $text, $needles ) {
        $text = mb_strtolower( (string) $text );
        foreach ( (array) $needles as $needle ) {
            if ( '' !== (string) $needle && false !== mb_strpos( $text, mb_strtolower( (string) $needle ) ) ) {
                return true;
            }
        }
        return false;
    }

    /* ---------------------------------------------------------------------
     * Provider outage fallback - keyword match over the same catalog
     * ------------------------------------------------------------------ */

    private function offline_turn( $message, $draft, $catalog, $local_text = '' ) {
        // With no model available, a locally verified fact is the best answer
        // there is. Keep whatever booking step the customer was on so the flow
        // is still there once they have their answer.
        if ( '' !== (string) $local_text ) {
            $need = empty( $draft['service_id'] ) ? 'none' : $this->decide_need( $draft, $catalog );
            return array(
                'reply'         => $this->clean_reply_for_client( $local_text ),
                'intent'        => 'faq',
                'draft'         => $draft,
                'need'          => $need,
                'services'      => array(),
                'quick_replies' => array(),
                'summary'       => $this->summarize( $draft, $catalog ),
                'customer'      => $this->signed_in_context(),
                'local_answer'  => true,
                'resume_booking' => ! empty( $draft['service_id'] ) || ! empty( $draft['cart'] ),
                'degraded'      => true,
            );
        }

        $intent_hint = $this->infer_intent( $message, $draft, $catalog );
        if ( 'manage' === $intent_hint && self::manage_available() ) {
            return array(
                'reply'         => $this->clean_reply_for_client( __( 'I can still help you securely find the appointment you want to reschedule or cancel.', 'yatoon-booking-system' ) ),
                'intent'        => 'manage',
                'draft'         => $draft,
                'need'          => 'none',
                'services'      => array(),
                'quick_replies' => array(),
                'summary'       => $this->summarize( $draft, $catalog ),
                'customer'      => $this->signed_in_context(),
                'degraded'      => true,
            );
        }

        if ( 'waitlist' === $intent_hint && self::waitlist_available() && ! empty( $draft['service_id'] ) ) {
            return array(
                'reply'         => $this->clean_reply_for_client( __( 'I can still help you join the waitlist for that service.', 'yatoon-booking-system' ) ),
                'intent'        => 'waitlist',
                'draft'         => $draft,
                'need'          => 'none',
                'services'      => array(),
                'quick_replies' => array(),
                'summary'       => $this->summarize( $draft, $catalog ),
                'customer'      => $this->signed_in_context(),
                'degraded'      => true,
            );
        }

        // Never paste a raw page excerpt into the chat when the provider is
        // unavailable. A loosely matching Home page is worse than an honest
        // handoff. Structured hours/address/phone were already handled above;
        // every other FAQ now fails closed and keeps any booking draft intact.
        if ( in_array( $intent_hint, array( '', 'faq', 'manage' ), true ) ) {
            $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', (string) $message );
            $reply  = $is_cjk
                ? __( '我现在无法准确确认这个答案。你可以给店里留言，我们会尽快回复。', 'yatoon-booking-system' )
                : __( 'I cannot verify that accurately right now. You can leave the salon a message and the team will follow up.', 'yatoon-booking-system' );
            return array(
                'reply'          => $this->clean_reply_for_client( $reply ),
                'intent'         => 'faq',
                'draft'          => $draft,
                'need'           => empty( $draft['service_id'] ) ? 'none' : $this->decide_need( $draft, $catalog ),
                'services'       => array(),
                'quick_replies'  => array(),
                'summary'        => $this->summarize( $draft, $catalog ),
                'customer'       => $this->signed_in_context(),
                'handoff'        => true,
                'resume_booking' => ! empty( $draft['service_id'] ) || ! empty( $draft['cart'] ),
                'degraded'       => true,
            );
        }

        if ( empty( $draft['service_id'] ) ) {
            $matches = $this->keyword_match( $message, $catalog );
            if ( 1 === count( $matches ) ) {
                $draft['service_id'] = $matches[0];
            }
        }
        $need  = $this->decide_need( $draft, $catalog );
        $fallback_replies = array(
            'service' => __( 'I could not narrow that down confidently. Which of these is closest to what you have in mind?', 'yatoon-booking-system' ),
            'options' => __( 'Choose the option that best fits this visit.', 'yatoon-booking-system' ),
            'staff'   => __( 'Do you have a preferred professional, or is anyone available okay?', 'yatoon-booking-system' ),
            'extras'  => __( 'Would you like to add anything else to this visit, or is that everything?', 'yatoon-booking-system' ),
            'date'    => __( 'What day works best for you?', 'yatoon-booking-system' ),
            'times'   => __( 'I will check the live openings for that day.', 'yatoon-booking-system' ),
            'contact' => __( 'I just need your contact details to prepare the booking.', 'yatoon-booking-system' ),
            'confirm' => __( 'Everything is ready for you to review before booking.', 'yatoon-booking-system' ),
        );
        $reply = isset( $fallback_replies[ $need ] ) ? $fallback_replies[ $need ] : __( 'What would you like to do next?', 'yatoon-booking-system' );

        return array(
            'reply'         => $this->clean_reply_for_client( $reply ),
            'intent'        => 'book',
            'draft'         => $draft,
            'need'          => $need,
            'services'      => 'service' === $need ? $this->shortlist( $draft, array(), $catalog, $message ) : array(),
            'quick_replies' => array(),
            'summary'       => $this->summarize( $draft, $catalog ),
            'degraded'      => true,
        );
    }

    private function fallback_reply( $intent, $need ) {
        if ( 'manage' === $intent ) {
            return __( 'I can help you find the appointment you want to change.', 'yatoon-booking-system' );
        }
        if ( 'waitlist' === $intent ) {
            return __( 'I can help you join the waitlist for an opening.', 'yatoon-booking-system' );
        }
        if ( 'faq' === $intent ) {
            return __( 'I do not have enough confirmed information to answer that accurately. Please message the salon and the team will follow up.', 'yatoon-booking-system' );
        }

        $replies = array(
            'service' => __( 'Which service is closest to what you have in mind?', 'yatoon-booking-system' ),
            'options' => __( 'Choose the option that best fits this visit.', 'yatoon-booking-system' ),
            'staff'   => __( 'Do you have a preferred professional, or is anyone available okay?', 'yatoon-booking-system' ),
            'extras'  => __( 'Would you like to add anything else to this visit, or is that everything?', 'yatoon-booking-system' ),
            'date'    => __( 'What day works best for you?', 'yatoon-booking-system' ),
            'times'   => __( 'I will check the live openings for that day.', 'yatoon-booking-system' ),
            'contact' => __( 'I just need your contact details to prepare the booking.', 'yatoon-booking-system' ),
            'confirm' => __( 'Everything is ready for you to review before booking.', 'yatoon-booking-system' ),
        );
        return isset( $replies[ $need ] ) ? $replies[ $need ] : __( 'What would you like to do next?', 'yatoon-booking-system' );
    }

    private function keyword_match( $message, $catalog ) {
        $needle  = mb_strtolower( $message );
        $matches = array();
        foreach ( $catalog['services'] as $service ) {
            $name = mb_strtolower( $service['name'] );
            if ( '' !== $name && false !== mb_strpos( $needle, $name ) ) {
                $matches[] = $service['id'];
            }
        }
        return $matches;
    }
}
