<?php
// Run: php tests/same_booking_test.php  (exit code 0 = all passed)
// Covers a booking form that is sent again: twice, from the payment page, changed or not, by the
// same browser or by another. Same fakes and same database as order_pages_test.php.
$cases = 'same_booking_cases.php';
require __DIR__ . '/order_pages_test.php';
