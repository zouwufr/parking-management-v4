<?php
// Run: php tests/supabase_sync_repair_text_test.php  (exit code 0 = all passed)
// Covers Booking\SupabaseSync::repairText(), same cases as parkineo PR #45.

require __DIR__ . '/../modules/booking/includes/supabase_sync.php';

use Booking\SupabaseSync;

/** What MySQL returns for UTF-8 bytes stored in a latin1 column, read over utf8mb4. */
function garble(string $utf8): string
{
	$out = '';
	foreach (str_split($utf8) as $byte) {
		$char = @mb_convert_encoding($byte, 'UTF-8', 'Windows-1252');
		// MySQL's latin1 maps the 5 bytes Windows-1252 leaves undefined to U+0080-U+009F.
		$out .= (is_string($char) && $char !== '?' || $byte === '?') ? $char : mb_chr(ord($byte), 'UTF-8');
	}
	return $out;
}

$failures = 0;
$check = function (string $label, string $input, string $expected) use (&$failures): void {
	$got = SupabaseSync::repairText($input);
	if ($got !== $expected) {
		$failures++;
		printf("FAIL %s: %s -> %s (expected %s)\n", $label, bin2hex($input), bin2hex($got), bin2hex($expected));
	}
};

$names = ['Sébastien', 'Hélène Lefèvre', 'Zoë', 'François', 'Çağla', 'Jean-Noël', 'ÉRIC', 'O’Brien', 'Ålesund', 'Łukasz', 'Müller'];
foreach ($names as $name) {
	$check("garbled $name", garble($name), $name);
	$check("correct $name", $name, $name);
}
$check('example from Supabase', 'SÃ©bastien', 'Sébastien');
$check('ASCII', 'Dupont', 'Dupont');
$check('ASCII plate', 'AB-123-CD', 'AB-123-CD');
$check('empty', '', '');
$check('raw latin1 E9', "S\xE9bastien", "S\xE9bastien");
if (SupabaseSync::repairText(null) !== '') {
	$failures++;
	echo "FAIL null -> ''\n";
}

$total = count($names) * 2 + 6;
echo $failures === 0 ? "OK $total checks\n" : "$failures of $total checks failed\n";
exit($failures === 0 ? 0 : 1);
