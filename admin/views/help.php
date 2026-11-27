<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$yatoon_help_steps = array(
    array( 'title' => __( 'Business details and timezone', 'yatoon-booking-system' ), 'text' => __( 'Use the setup wizard to set your business name, address, contact details and salon timezone.', 'yatoon-booking-system' ), 'page' => 'yatoon-setup-wizard' ),
    array( 'title' => __( 'Services and your team', 'yatoon-booking-system' ), 'text' => __( 'Set prices and durations, then assign each service to an active, bookable team member.', 'yatoon-booking-system' ), 'page' => 'sbs-services' ),
    array( 'title' => __( 'Hours and availability', 'yatoon-booking-system' ), 'text' => __( 'Set business hours and staff schedules. Check breaks, closed dates and service assignments if no time slots appear.', 'yatoon-booking-system' ), 'page' => 'yatoon-setup-wizard', 'step' => 4 ),
    array( 'title' => __( 'Publish your booking page', 'yatoon-booking-system' ), 'text' => __( 'Let the wizard create a page, or add the booking shortcode to a published WordPress page.', 'yatoon-booking-system' ), 'page' => 'yatoon-setup-wizard', 'step' => 5 ),
    array( 'title' => __( 'Check a booking and its emails', 'yatoon-booking-system' ), 'text' => __( 'Open your booking page on a phone, submit a test appointment, and confirm that the appointment and email arrive. Complete the wizard email check before sharing the page.', 'yatoon-booking-system' ), 'page' => 'yatoon-setup-wizard', 'step' => 6 ),
);
$yatoon_help_faq = array(
    array( __( 'Why are services and add-ons grouped?', 'yatoon-booking-system' ), __( 'A stored group ID or Square appointment ID identifies one appointment. Expand its row to manage individual services and add-ons. Unrelated visits are kept separate even when the customer and date match.', 'yatoon-booking-system' ) ),
    array( __( 'Where can I find cancelled appointments?', 'yatoon-booking-system' ), __( 'The appointment list excludes cancelled visits by default. Choose Cancelled or All statuses to see them. Cancelled items within a visit remain in its history and are excluded from the active service total.', 'yatoon-booking-system' ) ),
    array( __( 'How do I send a review email or correct an address?', 'yatoon-booking-system' ), __( 'Open Settings > Notifications, search for the customer or an older booking, select the visit, correct the recipient address if needed, preview the email and press Send review request now. Sending saves the corrected address to that appointment.', 'yatoon-booking-system' ) ),
    array( __( 'Why are no booking times available?', 'yatoon-booking-system' ), __( 'Check the salon timezone, bookable staff, service assignments, staff hours, breaks, closed dates and booking lead time. For an external provider, also check its connection and availability. The setup wizard provides an availability check.', 'yatoon-booking-system' ) ),
    array( __( 'An email did not arrive. What should I check?', 'yatoon-booking-system' ), __( 'Check the recipient address and spam folder, then use the notification test and delivery history. A successful send means the mail system accepted the message; it does not confirm delivery to the inbox. Check your WordPress mail provider if delivery still fails.', 'yatoon-booking-system' ) ),
    array( __( 'How do walk-in customers check themselves in?', 'yatoon-booking-system' ), __( 'Open Walk-ins & turns, turn on "Let customers check themselves in", then print the QR code or open the kiosk view on a tablet (add it to the home screen of the tablet to use it as a full-screen app). Customers enter their name, a phone number that links the visit to their customer profile, an optional email for updates and the services they want, then see their place in line and an estimated wait. They can only check in while someone is clocked in, and a visit that cannot be finished before closing time is not accepted.', 'yatoon-booking-system' ) ),
    array( __( 'How are walk-in customers told it is their turn?', 'yatoon-booking-system' ), __( 'Customers who add an email get a message when they are checked in, when it is almost their turn and when their technician is ready, each sent once. Pro with Twilio can also send texts: switch them on in the Walk-ins & turns settings. The same settings let you require an email or a phone number for self check-in.', 'yatoon-booking-system' ) ),
    array( __( 'How do I install the staff app on an iPhone?', 'yatoon-booking-system' ), __( 'Open the staff app link in Safari, tap the Share icon (or the "..." button first), choose Add to Home Screen and leave Open as Web App on. Booking alerts on iPhone only work from the Home Screen app (iOS 16.4 or newer). In Facebook, Instagram or similar in-app browsers, copy the link and open it in Safari first.', 'yatoon-booking-system' ) ),
    array( __( 'How should I update Free or Pro?', 'yatoon-booking-system' ), __( 'Back up your site first. Update Free through WordPress Plugins, or upload the matching Free package. Update Pro with its Pro package. Use one edition at a time and keep your existing booking data.', 'yatoon-booking-system' ) ),
);
?>
<div class="wrap sbs-admin-page yat-help-page">
    <h1><?php esc_html_e( 'Help & demo', 'yatoon-booking-system' ); ?></h1>
    <p class="description"><?php esc_html_e( 'Get started, try the booking experience and find answers to common questions.', 'yatoon-booking-system' ); ?></p>
    <div class="yat-help-grid">
        <section class="yat-help-card" aria-labelledby="yat-help-start">
            <h2 id="yat-help-start"><?php esc_html_e( 'Start taking appointments', 'yatoon-booking-system' ); ?></h2>
            <ol class="yat-help-steps">
                <?php foreach ( $yatoon_help_steps as $yatoon_help_step ) : ?>
                    <li><h3><?php echo esc_html( $yatoon_help_step['title'] ); ?></h3><p><?php echo esc_html( $yatoon_help_step['text'] ); ?></p>
                        <?php if ( YATOON_Access::can_view_page( $yatoon_help_step['page'] ) ) : ?><a href="<?php echo esc_url( add_query_arg( array( 'page' => $yatoon_help_step['page'], 'wizard_step' => $yatoon_help_step['step'] ?? 1 ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Open this step', 'yatoon-booking-system' ); ?></a><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p><code>[yatoon_booking]</code></p>
        </section>
        <div class="yat-help-side">
            <section class="yat-help-card" aria-labelledby="yat-help-demo">
                <h2 id="yat-help-demo"><?php esc_html_e( 'Try the booking experience', 'yatoon-booking-system' ); ?></h2>
                <p><?php esc_html_e( 'The public demo uses example appointments, which are cleared periodically. It is separate from your business booking page.', 'yatoon-booking-system' ); ?></p>
                <div class="yat-help-actions"><a class="button button-primary" href="https://yatoon.com/bookingdemo/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open live demo', 'yatoon-booking-system' ); ?></a><a class="button" href="https://www.youtube.com/watch?v=JCnQGCjw4o0" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Watch mobile walkthrough', 'yatoon-booking-system' ); ?></a></div>
                <?php if ( $booking_url ) : ?><p><a href="<?php echo esc_url( $booking_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open your published booking page', 'yatoon-booking-system' ); ?></a></p><?php endif; ?>
            </section>
            <section class="yat-help-card" aria-labelledby="yat-help-support">
                <h2 id="yat-help-support"><?php esc_html_e( 'Need more help?', 'yatoon-booking-system' ); ?></h2>
                <p><?php esc_html_e( 'Include your plugin version, WordPress version, booking mode and steps to reproduce the issue. Remove customer details, passwords and API keys from screenshots.', 'yatoon-booking-system' ); ?></p>
                <div class="yat-help-actions"><a class="button" href="https://wordpress.org/support/plugin/yatoon-booking-system/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'WordPress support forum', 'yatoon-booking-system' ); ?></a><a class="button" href="https://wordpress.org/support/plugin/yatoon-booking-system/reviews/#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Leave an honest review', 'yatoon-booking-system' ); ?></a></div>
                <p class="description"><?php esc_html_e( 'The plugin review is about your experience using Yatoon. Customer visit reviews are managed separately in Notifications and Reviews.', 'yatoon-booking-system' ); ?></p>
            </section>
        </div>
    </div>
    <section class="yat-help-card" aria-labelledby="yat-help-faq">
        <h2 id="yat-help-faq"><?php esc_html_e( 'Common questions', 'yatoon-booking-system' ); ?></h2>
        <?php foreach ( $yatoon_help_faq as $yatoon_help_answer ) : ?><details class="yat-help-answer"><summary><?php echo esc_html( $yatoon_help_answer[0] ); ?></summary><p><?php echo esc_html( $yatoon_help_answer[1] ); ?></p></details><?php endforeach; ?>
    </section>
</div>
