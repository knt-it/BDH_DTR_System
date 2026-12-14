<?php
/**
 * Copy this file to config/config.php and edit the values.
 *   cp config/config.sample.php config/config.php
 * config/config.php must NOT be web-readable (only /public is the web root) and should not be committed.
 */
return [
    'app' => [
        'name'     => 'Bais District Hospital DTR Management System',
        'timezone' => 'Asia/Manila',          // MUST match the clock on the biometric devices
        // 32+ random characters. Used to encrypt device Comm Keys stored in the database.
        // Generate with: php -r "echo bin2hex(random_bytes(32)),PHP_EOL;"
        'secret'   => '8e932bbded33fd98907c3658e252f1322ad8478aa0821e51677a835f25fc4b18',
        'session_name' => 'dtr_session',
        'debug'    => false,
    ],

    'db' => [
        'driver'   => 'mysql',
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'dtr_system',
        'user'     => 'dtr_user',
        'password' => 'dtr$ystem2026',
        'charset'  => 'utf8mb4',
    ],

    // Defaults for newly added devices (can be overridden per device in the UI)
    'devices' => [
        'default_port'    => 4370,
        'default_timeout' => 10,
        'allow_public_ip' => false,           // devices must be on the LAN (private IP) unless you set this to true
    ],

    'dtr' => [
        // Header of the printed form (CS Form No. 48)
        'agency_name'   => 'Bais District Hospital',                // optional line printed above the title
        'regular_hours' => '8:00 AM - 5:00 PM',
        'saturday_hours'=> '',
        'in_charge_label' => 'In Charge',

        // Office hours = the built-in default shift for employees without an assigned shift
        // (arrival am_start, break am_end..pm_start, departure pm_end). Undertime is computed on screen for HR review; it is never printed.
        'compute_undertime' => true,
        'am_start' => '08:00', 'am_end' => '12:00',
        'pm_start' => '13:00', 'pm_end' => '17:00',

        // System-level attendance rules (apply to every shift type)
        'grace_minutes' => 10,                // default grace period for arrivals; each shift can set its own
        'duplicate_window_minutes' => 15,     // a repeated punch of the same kind within this many minutes of the first is disregarded

        // Non-permanent employees use a different printed form (see the sample); permanent staff keep CS Form 48.
        'np_verified_by_label' => 'Verified by:',
        'np_approver_name'  => 'MARK ANTHONY M. ARANAS, M.D.',
        'np_approver_title' => 'Chief of Hospital I',

        'time_format'   => 'g:i A',           // PHP date() format used on screen
        'pdf_time_format' => 'g:i',           // format used inside the PDF columns (A.M./P.M. are already column headings)
        'name_format'   => 'last_first',      // last_first | first_last (name printed on the DTR)
        'mark_weekends' => true,              // print SATURDAY / SUNDAY across empty weekend rows
        'default_paper' => 'letter',          // letter | legal
        'default_layout'=> 'double',          // single | double (two copies per sheet, cut in the middle)
    ],

    // Browser clock-in / clock-out (employees open http://<server-ip>/clock on any phone, tablet or PC)
        'web_clock' => [
        'enabled'             => true,
        // Only these networks may use the clock page. Defaults = ordinary office LAN ranges. Add your VPN range if needed.
        'allowed_networks'    => ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '100.64.0.0/10'],
        'min_gap_seconds'     => 60,          // a second punch within this time of the previous one is refused (double taps)
        'max_punches_per_day' => 12,
        'min_pin_length'      => 6,
        'max_failed'          => 5,           // wrong PIN attempts before the employee's web clock locks...
        'lockout_minutes'     => 15,          // ...for this long
        'ip_fail_limit'       => 10,          // failed attempts from one device/address ...
        'ip_window_minutes'   => 10,          // ...within this window blocks that address for the rest of the window
    ],

    'security' => [
        'max_failed_logins' => 5,
        'lockout_minutes'   => 15,
        'session_lifetime'  => 7200,
    ],
];
