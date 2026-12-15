<?php
/**
 * Route all local WordPress mail to the Compose Mailpit service.
 *
 * This local-only MU plugin is mounted by docker-compose.yml. SMTP is forced
 * rather than using PHP's mail transport, so Mailpit outages cannot fall back
 * to sending mail outside the local environment.
 */

add_action(
    'phpmailer_init',
    static function ( $phpmailer ): void {
        $phpmailer->isSMTP();
        $phpmailer->Host        = 'mailpit';
        $phpmailer->Port        = 1025;
        $phpmailer->SMTPAuth    = false;
        $phpmailer->SMTPSecure  = '';
        $phpmailer->SMTPAutoTLS = false;
    }
);
