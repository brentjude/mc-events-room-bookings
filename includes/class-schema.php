<?php
defined('ABSPATH') || exit;

/** Tables, capability and the receipts folder. */
class MCERB_Schema {
    const DB_VERSION = '1';

    public static function bookings_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'mcerb_bookings';
    }

    public static function units_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'mcerb_units';
    }

    public static function activate() {
        self::create_tables();
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap('mcerb_manage');
        }
        MCERB_Receipts::protect_dir();
        MCERB_Rooms::register();
        flush_rewrite_rules();
    }

    public static function maybe_upgrade() {
        if (get_option('mcerb_db_version') !== self::DB_VERSION) {
            self::create_tables();
        }
    }

    /** All times are UTC. One units row per 30 minutes a booking holds; the primary key refuses double bookings. */
    private static function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        $b = self::bookings_table();
        $u = self::units_table();
        dbDelta("CREATE TABLE $b (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ref varchar(32) NOT NULL DEFAULT '',
  token char(32) NOT NULL,
  kind varchar(16) NOT NULL DEFAULT 'room',
  room_id bigint(20) unsigned NOT NULL DEFAULT 0,
  starts_at datetime NOT NULL,
  ends_at datetime NOT NULL,
  hours smallint(5) unsigned NOT NULL DEFAULT 0,
  amount decimal(10,2) NOT NULL DEFAULT 0,
  status varchar(16) NOT NULL DEFAULT 'pending',
  hold_until datetime NOT NULL,
  guest_name varchar(190) NOT NULL DEFAULT '',
  guest_phone varchar(40) NOT NULL DEFAULT '',
  guest_email varchar(190) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned DEFAULT NULL,
  receipt_file varchar(190) NOT NULL DEFAULT '',
  receipt_at datetime DEFAULT NULL,
  note text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY status_hold (status,hold_until),
  KEY room_starts (room_id,starts_at),
  KEY guest_email (guest_email)
) $c;");
        dbDelta("CREATE TABLE $u (
  room_id bigint(20) unsigned NOT NULL,
  unit_start datetime NOT NULL,
  booking_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (room_id,unit_start),
  KEY booking_id (booking_id)
) $c;");
        update_option('mcerb_db_version', self::DB_VERSION);
    }
}
