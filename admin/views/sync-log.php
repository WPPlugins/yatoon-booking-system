<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
$yatoon_sync_health = (array) get_option( 'yatoon_square_sync_health', array() );
$yatoon_webhook_health = (array) get_option( 'yatoon_square_webhook_health', array() );
$yatoon_recovery_url = class_exists( 'YATOON_Operations' )
    ? admin_url( 'admin.php?page=yatoon-operations&tab=reliability' )
    : admin_url( 'admin.php?page=yatoon-booking-system&tab=integrations' );
$yatoon_sync_stages = array(
    'locations' => __( 'Locations', 'yatoon-booking-system' ),
    'services'  => __( 'Services', 'yatoon-booking-system' ),
    'staff'     => __( 'Staff', 'yatoon-booking-system' ),
    'bookings'  => __( 'Appointments', 'yatoon-booking-system' ),
);
$yatoon_last_completed_sync = '';
foreach ( (array) $logs as $yatoon_sync_entry ) {
    if ( 'completed' === ( $yatoon_sync_entry['status'] ?? '' ) ) {
        $yatoon_last_completed_sync = (string) ( $yatoon_sync_entry['timestamp'] ?? '' );
        break;
    }
}
?>
<div class="wrap">
    <style>
        .sbs-admin-table-wrap {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .sbs-admin-table-wrap .wp-list-table {
            min-width: 980px;
        }
    </style>
    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
    <div class="sbs-sync-health-summary">
        <div><strong><?php echo esc_html( strtoupper( (string) ( $yatoon_sync_health['status'] ?? __( 'Not recorded', 'yatoon-booking-system' ) ) ) ); ?></strong><span><?php esc_html_e( 'Latest Square sync', 'yatoon-booking-system' ); ?></span><small><?php echo esc_html( $yatoon_sync_health['checked_at'] ?? '-' ); ?></small></div>
        <div><strong><?php echo esc_html( strtoupper( (string) ( $yatoon_webhook_health['status'] ?? __( 'Not recorded', 'yatoon-booking-system' ) ) ) ); ?></strong><span><?php esc_html_e( 'Latest Square webhook', 'yatoon-booking-system' ); ?></span><small><?php echo esc_html( $yatoon_webhook_health['checked_at'] ?? '-' ); ?></small></div>
        <div><strong><?php echo esc_html( sprintf( '%d / %d / %d', absint( $yatoon_sync_health['inserted'] ?? 0 ), absint( $yatoon_sync_health['updated'] ?? 0 ), absint( $yatoon_sync_health['cancelled'] ?? 0 ) ) ); ?></strong><span><?php esc_html_e( 'Inserted / updated / cancelled', 'yatoon-booking-system' ); ?></span><small><?php echo isset( $yatoon_sync_health['duration_ms'] ) ? esc_html( absint( $yatoon_sync_health['duration_ms'] ) . ' ms' ) : '-'; ?></small></div>
    </div>
    <p class="description"><strong><?php esc_html_e( 'Most recent completed sync in this log:', 'yatoon-booking-system' ); ?></strong> <?php echo esc_html( $yatoon_last_completed_sync ?: __( 'None recorded', 'yatoon-booking-system' ) ); ?> <?php esc_html_e( 'Completed runs may include warnings; check their details below.', 'yatoon-booking-system' ); ?></p>
    <p><a class="button button-primary" href="<?php echo esc_url( $yatoon_recovery_url ); ?>"><?php echo esc_html( class_exists( 'YATOON_Operations' ) ? __( 'Open Square recovery center', 'yatoon-booking-system' ) : __( 'Open integration settings', 'yatoon-booking-system' ) ); ?></a></p>
    
    <?php if (empty($logs)) : ?>
        <div class="notice notice-info">
            <p><?php esc_html_e('No sync logs available yet.', 'yatoon-booking-system'); ?></p>
        </div>
    <?php else : ?>
        <div class="sbs-admin-table-wrap">
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th class="manage-column"><?php esc_html_e('Timestamp', 'yatoon-booking-system'); ?></th>
                    <th class="manage-column"><?php esc_html_e('Status', 'yatoon-booking-system'); ?></th>
                    <th class="manage-column"><?php esc_html_e('Details', 'yatoon-booking-system'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $log) : ?>
                    <tr>
                        <td><?php echo esc_html($log['timestamp']); ?></td>
                        <td>
                            <?php if ($log['status'] === 'completed' && ! empty( $log['warnings'] )) : ?>
                                <span class="sbs-status-pending"><?php esc_html_e('Completed with warnings', 'yatoon-booking-system'); ?></span>
                            <?php elseif ($log['status'] === 'completed') : ?>
                                <span class="sbs-status-success"><span aria-hidden="true">&#10003;</span> <?php esc_html_e('Completed', 'yatoon-booking-system'); ?></span>
                            <?php elseif ($log['status'] === 'failed') : ?>
                                <span class="sbs-status-error"><?php esc_html_e('Failed', 'yatoon-booking-system'); ?></span>
                            <?php else : ?>
                                <span class="sbs-status-pending">⟳ <?php esc_html_e('In Progress', 'yatoon-booking-system'); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ( 'failed' === $log['status'] ) : ?>
                                <p><strong><?php esc_html_e( 'Stopped at:', 'yatoon-booking-system' ); ?></strong> <?php echo esc_html( $yatoon_sync_stages[ $log['stage'] ?? '' ] ?? __( 'Stage not recorded', 'yatoon-booking-system' ) ); ?></p>
                                <p><?php esc_html_e( 'Some earlier steps may have completed. Check the Square connection and selected location in the recovery center or integration settings, then run Sync Now again.', 'yatoon-booking-system' ); ?></p>
                                <p><a href="<?php echo esc_url( $yatoon_recovery_url ); ?>"><?php esc_html_e( 'Review connection and recovery options', 'yatoon-booking-system' ); ?></a></p>
                            <?php endif; ?>
                            <?php if (isset($log['details'])) : ?>
                                <details>
                                    <summary style="cursor: pointer; color: #4F46E5;">
                                        <?php esc_html_e('View Details', 'yatoon-booking-system'); ?>
                                    </summary>
                                    <div style="margin-top: 10px; padding: 10px; background: #f9fafb; border-radius: 4px;">
                                        <?php if (isset($log['details']['locations'])) : ?>
                                            <p><strong><?php esc_html_e('Locations:', 'yatoon-booking-system'); ?></strong> 
                                                <?php echo esc_html($log['details']['locations']['synced'] ?? 0); ?> synced
                                            </p>
                                        <?php endif; ?>
                                        
                                        <?php if (isset($log['details']['services'])) : ?>
                                            <p><strong><?php esc_html_e('Services:', 'yatoon-booking-system'); ?></strong> 
                                                <?php echo esc_html($log['details']['services']['services'] ?? 0); ?> services, 
                                                <?php echo esc_html($log['details']['services']['options'] ?? 0); ?> options
                                            </p>
                                        <?php endif; ?>
                                        
                                        <?php if (isset($log['details']['staff'])) : ?>
                                            <p><strong><?php esc_html_e('Staff:', 'yatoon-booking-system'); ?></strong> 
                                                <?php echo esc_html($log['details']['staff']['synced'] ?? 0); ?> synced
                                            </p>
                                        <?php endif; ?>
                                        
                                        <?php if (isset($log['details']['bookings'])) : ?>
                                            <p><strong><?php esc_html_e('Bookings:', 'yatoon-booking-system'); ?></strong> 
                                                <?php echo esc_html($log['details']['bookings']['synced'] ?? 0); ?> synced
                                            </p>
                                        <?php endif; ?>

                                        <?php foreach ( (array) ( $log['warnings'] ?? array() ) as $warning ) : ?>
                                            <p style="color:#92400e;"><strong><?php esc_html_e('Warning:', 'yatoon-booking-system'); ?></strong> <?php echo esc_html( $warning ); ?></p>
                                        <?php endforeach; ?>
                                        
                                    </div>
                                </details>
                            <?php elseif ( 'failed' !== $log['status'] ) : ?>
                                -
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    
    <p class="description">
        <?php esc_html_e('This log shows the history of synchronization activities between WordPress and Square.', 'yatoon-booking-system'); ?>
    </p>
</div>

<style>
.sbs-status-success {
    color: #10B981;
    font-weight: 600;
}
.sbs-status-error {
    color: #EF4444;
    font-weight: 600;
}
.sbs-status-pending {
    color: #F59E0B;
    font-weight: 600;
}
.sbs-sync-health-summary {
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:12px;
    margin:16px 0;
}
.sbs-sync-health-summary > div {
    padding:14px;
    background:#fff;
    border:1px solid #dcdcde;
    border-radius:8px;
}
.sbs-sync-health-summary strong,
.sbs-sync-health-summary span,
.sbs-sync-health-summary small { display:block; }
.sbs-sync-health-summary span { margin-top:4px;color:#50575e; }
.sbs-sync-health-summary small { margin-top:3px;color:#646970; }
@media (max-width:782px) { .sbs-sync-health-summary { grid-template-columns:1fr; } }
</style>
