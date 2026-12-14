<?php
defined('ABSPATH') || exit;

/**
 * Payment receipts are private: stored under random names in a folder with web access denied,
 * and opened only through admin-post with the mcerb_manage capability.
 * shortcut: the deny rule is an .htaccess (Apache); on Nginx the random 32-hex names are the only guard, add a deny rule there.
 */
class MCERB_Receipts {
    const MAX_BYTES = 5 * 1024 * 1024;
    const TYPES = ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    public static function dir(): string {
        return trailingslashit(wp_upload_dir(null, false)['basedir']) . 'mcerb-receipts';
    }

    public static function protect_dir() {
        $dir = self::dir();
        wp_mkdir_p($dir);
        if (!file_exists("$dir/.htaccess")) {
            file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
        }
        if (!file_exists("$dir/index.php")) {
            file_put_contents("$dir/index.php", "<?php // Silence.\n");
        }
    }

    /** Validates an uploaded file array and moves it in. Returns the stored name or WP_Error. */
    public static function store(array $file) {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            return new WP_Error('mcerb_receipt', __('Add the receipt so we can match your payment.', 'mcerb'), ['status' => 400]);
        }
        if ((int) $file['size'] > self::MAX_BYTES) {
            return new WP_Error('mcerb_receipt', __('That file is over 5 MB. Send a smaller screenshot.', 'mcerb'), ['status' => 400]);
        }
        $check = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], self::TYPES);
        if (empty($check['ext']) || empty($check['type'])) {
            return new WP_Error('mcerb_receipt', __('Send a JPG, PNG or PDF.', 'mcerb'), ['status' => 400]);
        }
        self::protect_dir();
        $name = bin2hex(random_bytes(16)) . '.' . $check['ext'];
        if (!move_uploaded_file($file['tmp_name'], self::dir() . '/' . $name)) {
            return new WP_Error('mcerb_receipt', __('The upload failed. Try again.', 'mcerb'), ['status' => 500]);
        }
        return $name;
    }

    public static function url(int $booking_id): string {
        return wp_nonce_url(admin_url('admin-post.php?action=mcerb_receipt&id=' . $booking_id), 'mcerb_receipt_' . $booking_id);
    }

    /** admin-post handler: streams a receipt to staff only. */
    public static function serve() {
        $id = absint($_GET['id'] ?? 0);
        if (!current_user_can('mcerb_manage') || !check_admin_referer('mcerb_receipt_' . $id)) {
            wp_die(esc_html__('You can\'t open this receipt.', 'mcerb'), '', ['response' => 403]);
        }
        $row = MCERB_Bookings::get($id);
        $name = $row['receipt_file'] ?? '';
        $path = self::dir() . '/' . $name;
        if (!$name || !preg_match('/^[a-f0-9]{32}\.(jpg|jpeg|png|pdf)$/', $name) || !is_file($path)) {
            wp_die(esc_html__('No receipt for this booking.', 'mcerb'), '', ['response' => 404]);
        }
        $type = wp_check_filetype($name, self::TYPES)['type'];
        nocache_headers();
        header('Content-Type: ' . $type);
        header('Content-Disposition: inline; filename="' . sanitize_file_name($row['ref'] . '-receipt.' . pathinfo($name, PATHINFO_EXTENSION)) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}
