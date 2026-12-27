<?php
// Run: php tests/latin1_text_test.php  (exit code 0 = all passed)
// Covers latin1Text(): what typed text becomes before the latin1 booking tables. Same rule as
// parkineo's lettresLatin1().

require __DIR__ . '/../includes/functions.php';

$failures = $checks = 0;
$check = function (string $label, mixed $got, mixed $expected) use (&$failures, &$checks): void {
	$checks++;
	if ($got !== $expected) {
		$failures++;
		printf("FAIL %s: %s (expected %s)\n", $label, json_encode($got, JSON_UNESCAPED_UNICODE), json_encode($expected, JSON_UNESCAPED_UNICODE));
	}
};

// Every character that MySQL's latin1 holds stays as it is, whatever the text.
$kept = 0;
for ($code = 1; $code <= 0xFFFF; $code++) {
	if ($code >= 0xD800 && $code <= 0xDFFF) {
		continue;
	}
	$character = mb_chr($code, 'UTF-8');
	$byte = @mb_convert_encoding($character, 'Windows-1252', 'UTF-8');
	$fits = in_array($code, [0x81, 0x8D, 0x8F, 0x90, 0x9D], true) || ($byte !== '?' || $code === 0x3F) && mb_convert_encoding($byte, 'UTF-8', 'Windows-1252') === $character;
	$text = latin1Text("a{$character}b");
	if ($fits ? $text !== "a{$character}b" : preg_match('/^a[\x20-\x7E]*b$/', $text) !== 1) {
		$check(sprintf('U+%04X', $code), $text, $fits ? 'unchanged' : 'plain letters');
	}
	$kept += (int)$fits;
}
$check('characters kept', $kept, 255);

foreach (['Dupont' => 'Dupont', 'Zoé Œuvré – l’été €' => 'Zoé Œuvré – l’été €', 'Łukasz Şahin' => 'Lukasz Sahin', 'ŁÓDŹ' => 'LÓDZ', 'Škoda' => 'Škoda', 'Əliyev' => 'Eliyev', "e\u{301}t" => 'et', "a\u{200B}b" => 'ab', '' => ''] as $typed => $saved) {
	$check($typed, latin1Text((string)$typed), $saved);
}
// iconv gives the smiley or a question mark, depending on the system
$check('emoji', in_array(latin1Text('😀'), ['?', ':-D'], true), true);
$check('invalid bytes', latin1Text("a\xE9b"), 'a?b');
$locale = setlocale(LC_CTYPE, 0);
latin1Text('Ṽ');
$check('the locale is put back', setlocale(LC_CTYPE, 0), $locale);
$check('arrays and other values', latin1Text(['a' => 'Ł', 'b' => ['ş', 1], 'c' => null, 'd' => 2.5, 'e' => true]), ['a' => 'L', 'b' => ['s', 1], 'c' => null, 'd' => 2.5, 'e' => true]);

echo $failures === 0 ? "All tests passed ($checks checks)\n" : "$failures of $checks failed\n";
exit($failures === 0 ? 0 : 1);
