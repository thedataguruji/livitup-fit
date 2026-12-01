<?php
// Copy this file to config.php on the server and fill in the values.
// config.php is never committed to the repository.
return [
    'db_host'        => 'localhost',
    'db_name'        => 'CHANGE_ME',   // full name shown in cPanel, e.g. abc123_bookings
    'db_user'        => 'CHANGE_ME',   // full user shown in cPanel, e.g. abc123_app
    'db_pass'        => 'CHANGE_ME',
    'admin_password' => 'CHANGE_ME',   // password for admin.php, at least 8 characters
    'notify_email'   => '',            // optional: get an email for each new booking
];
