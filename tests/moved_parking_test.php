<?php
// Run: php tests/moved_parking_test.php  (exit code 0 = all passed)
// Covers a car park that moves to parkingofficiel.fr: no order is written any more, a payment that
// arrives later is passed on, and the other car parks of the website don't change. Same fakes and
// same database as order_pages_test.php.
$cases = 'moved_parking_cases.php';
require __DIR__ . '/order_pages_test.php';
