<?php
/**
 * Shared presentation for customer booking confirmations.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Email_Layout {
    /**
     * Render an existing plain-text template in the selected email style.
     * Keeping the template text intact preserves merchants' custom wording.
     *
     * @param string $body_text     Resolved confirmation template.
     * @param string $style         plain, modern, minimal, or branded.
     * @param string $primary_color Saved brand color.
     * @param string $business_name Business display name.
     * @return string
     */
    public static function confirmation( $body_text, $style, $primary_color, $business_name ) {
        if ( 'plain' === $style ) {
            return (string) $body_text;
        }

        $style = in_array( $style, array( 'modern', 'minimal', 'branded' ), true ) ? $style : 'modern';
        $accent = sanitize_hex_color( $primary_color ) ?: '#ec4899';
        $business_name = (string) $business_name;
        $logo_url = esc_url( (string) get_option( 'yatoon_business_logo', '' ) );
        $logo = $logo_url
            ? '<img src="' . $logo_url . '" alt="' . esc_attr( $business_name ) . '" width="160" style="display:block;max-width:160px;max-height:56px;width:auto;height:auto;margin:0 0 12px;" />'
            : '';
        // Escape merchant text first. make_clickable() then adds safe anchors for
        // the calendar and appointment-management URLs in older saved templates.
        $body_html = nl2br( make_clickable( esc_html( (string) $body_text ) ) );
        $is_dark = 'branded' === $style;
        $is_minimal = 'minimal' === $style;
        $outer = $is_dark ? '#101827' : ( $is_minimal ? '#ffffff' : '#f4f5f8' );
        $surface = $is_dark ? '#172033' : '#ffffff';
        $heading = $is_dark ? '#ffffff' : '#172033';
        $body_color = $is_dark ? '#e5e7eb' : '#344054';
        $muted = $is_dark ? '#b6c0d0' : '#667085';
        $line = $is_dark ? '#354052' : '#e4e7ec';
        $font = $is_minimal ? 'Georgia,serif' : 'Arial,Helvetica,sans-serif';
        $powered_by = class_exists( 'YATOON_License' ) && YATOON_License::is_pro()
            ? ''
            : '<p style="margin:16px 0 0;color:' . $muted . ';font-size:11px;">' . esc_html__( 'Powered by Yatoon Booking', 'yatoon-booking-system' ) . '</p>';

        return '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:0;background:' . $outer . ';font-family:' . $font . ';">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:' . $outer . ';"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;border:1px solid ' . $line . ';border-radius:16px;background:' . $surface . ';">'
            . '<tr><td style="padding:24px 24px 18px;border-bottom:3px solid ' . esc_attr( $accent ) . ';">'
            . $logo
            . '<p style="margin:0;color:' . $muted . ';font-size:12px;font-weight:700;letter-spacing:.04em;">' . esc_html( $business_name ) . '</p>'
            . '<h1 style="margin:8px 0 0;color:' . $heading . ';font-size:24px;line-height:1.25;">' . esc_html__( 'Booking confirmed', 'yatoon-booking-system' ) . '</h1>'
            . '</td></tr><tr><td style="padding:22px 24px 28px;color:' . $body_color . ';font-size:15px;line-height:1.7;overflow-wrap:anywhere;">'
            . $body_html . $powered_by
            . '</td></tr></table></td></tr></table></body></html>';
    }
}
