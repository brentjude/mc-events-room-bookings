<?php
defined('ABSPATH') || exit;

/** Tables, capability and the receipts folder. */
class MCERB_Schema {
    const DB_VERSION = '4';

    public static function bookings_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'mcerb_bookings';
    }

    public static function dates_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'mcerb_event_dates';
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

    /**
     * All times are UTC. One units row per 30 minutes of a Room that something holds; the primary key refuses every clash.
     * owner_kind says what holds it: booking (booking_id = bookings.id), event_date (event_dates.id) or block (the Block post id).
     */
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
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  date_id bigint(20) unsigned NOT NULL DEFAULT 0,
  persons smallint(5) unsigned NOT NULL DEFAULT 0,
  items text NULL,
  receipt_file varchar(190) NOT NULL DEFAULT '',
  pay_method varchar(12) NOT NULL DEFAULT '',
  promo_code varchar(40) NOT NULL DEFAULT '',
  discount decimal(10,2) NOT NULL DEFAULT 0,
  terms_at datetime DEFAULT NULL,
  source varchar(12) NOT NULL DEFAULT 'online',
  receipt_at datetime DEFAULT NULL,
  note text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token (token),
  KEY status_hold (status,hold_until),
  KEY room_starts (room_id,starts_at),
  KEY guest_email (guest_email),
  KEY date_status (date_id,status),
  KEY promo_code (promo_code)
) $c;");
        dbDelta("CREATE TABLE $u (
  room_id bigint(20) unsigned NOT NULL,
  unit_start datetime NOT NULL,
  booking_id bigint(20) unsigned NOT NULL,
  owner_kind varchar(12) NOT NULL DEFAULT 'booking',
  PRIMARY KEY  (room_id,unit_start),
  KEY booking_id (booking_id),
  KEY owner (owner_kind,booking_id)
) $c;");
        dbDelta("CREATE TABLE {$wpdb->prefix}mcerb_event_dates (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  starts_at datetime NOT NULL,
  ends_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY event_starts (event_id,starts_at),
  KEY starts (starts_at)
) $c;");
        update_option('mcerb_db_version', self::DB_VERSION);
    }
}
