<?php
// Run: php tests/order_pages_test.php  (exit code 0 = all passed)
// Covers the way of an order through the payment, confirmation and cancellation pages, with the
// plugin's own code from the booking to the return of the customer. The database is SQLite in
// memory, or a MySQL one given by PKMGMT_TEST_DSN; WordPress, mails and providers are fakes.

namespace ParkingManagement {
	class Logger
	{
		public static array $errors = [];

		public static function __callStatic(string $level, array $args): void
		{
			if ($level === 'error') {
				self::$errors[] = $args[0] . (is_array($args[1]) ? ': ' . ($args[1]['message'] ?? '') : ": $args[1]");
			}
		}
	}
	class ParkingManagement
	{
		public string $title = 'Parking';

		public function prop(string $name): array { return $name === 'sites' ? $GLOBALS['sites'] : []; }
	}
	class Html { public static function __callStatic(string $tag, array $args): string { return $tag === '_alert' ? $args[1] : "<$tag>"; } }
	class DatesRange { public static function convertDate(string $date): string { return $date; } }
	class Booked { public static function is(string $day): bool { return in_array($day, $GLOBALS['full'] ?? [], true); } }
	class Price
	{
		public const FIELDS = ['site_id', 'depart', 'retour', 'type_id', 'parking_type', 'nb_pax', 'keep_keys', 'ev_charging', 'cancellation_insurance'];

		public function getPrice(array $data): array { return ($GLOBALS['price'] ?? null) ? $GLOBALS['price']($data) : ['total' => 45, 'total_reel' => 45, 'nb_jour' => 3]; }
		public function usedPassengers(): int { return 1; }
		public function usedLegacyGrid(): array { return []; }
	}
}

namespace ParkingManagement\database {
	class database
	{
		/** `no_connection`: how many times in a row the server refuses. */
		public static function connect(): object
		{
			if (($GLOBALS['no_connection'] ?? 0) === 0)
				return $GLOBALS['wpdb'];
			$GLOBALS['no_connection']--;
			$refused = clone $GLOBALS['wpdb'];
			[$refused->ready, $refused->errno] = [false, 1040];
			return $refused;
		}
		public static function hasColumn(object $conn, string $table, string $column): bool { return !in_array($column, $GLOBALS['missing'] ?? [], true); }
		public static function lockName(string $subject): string { return 'pkmgmt_' . sha1($subject); }
		public static function errno(object $conn): int { return $conn->errno; }
		public static function failure(object $conn): ?int { return $conn->ready && $conn->last_error === '' ? null : $conn->errno; }
		public static function isGone(object $conn): bool { return !$conn->ready || in_array($conn->errno, [2006, 2013, 4031], true); }
	}
}

namespace Booking {
	/** Kept for the test to run, as PHP does at the end of a request. */
	function register_shutdown_function(callable $do): void { $GLOBALS['at_the_end'][] = $do; }
}

namespace PHPMailer\PHPMailer {
	class PHPMailer
	{
		public string $Subject, $Body;

		public function __call(string $name, array $args): void {}
		public function __set(string $name, mixed $value): void {}
		/** `refusal`: what the mail server answers instead of taking the email. */
		public function send(): void
		{
			if ($GLOBALS['refusal'] ?? '')
				throw new \Exception($GLOBALS['refusal']);
			$GLOBALS['sent'][] = $this->Subject;
			$GLOBALS['body'] = $this->Body;
		}
	}
}

namespace Aws\Sns {
	class SnsClient { public function publish(): array { $GLOBALS['sent'][] = 'SMS'; return []; } }
}

namespace Stripe\Exception {
	class ApiErrorException extends \Exception
	{
		public function __construct(private string $stripe_code = '') { parent::__construct('refused by Stripe'); }
		public function getStripeCode(): string { return $this->stripe_code; }
		public function getHttpStatus(): int { return 400; }
		public function getRequestId(): string { return 'req_1'; }
		public function getError(): ?object { return null; }
	}
}

namespace Stripe {
	class Stripe { public static function setApiKey(): void {} }
	class Customer { public string $id = 'cus_1'; }
	class StripeClient
	{
		public object $customers, $checkout, $paymentIntents;

		public function __construct()
		{
			$this->customers = new class { public function all(): object { return (object)['data' => [new Customer()]]; } };
			$this->paymentIntents = new class { public function retrieve(string $id): object { return (object)['created' => $GLOBALS['paid_at'][$id] ?? time()]; } };
			$this->checkout = (object)['sessions' => new class {
				public function create(array $args): object
				{
					if ($GLOBALS['no_page'] ?? false)
						throw new Exception\ApiErrorException('api_error');
					$id = 'cs_live_' . (count($GLOBALS['sessions']) + 1);
					return $GLOBALS['sessions'][$id] = (object)['id' => $id, 'url' => "https://checkout.example/$id", 'metadata' => $args['metadata'],
						'success_url' => $args['success_url'], 'cancel_url' => $args['cancel_url'], 'amount_total' => (int)$args['line_items'][0]['price_data']['unit_amount'],
						'payment_status' => 'unpaid', 'payment_intent' => 'pi_' . (count($GLOBALS['sessions']) + 1), 'status' => 'open', 'created' => time(), 'expires_at' => time() + 86400];
				}
				/** Called just before the answer: what happens at Stripe at that moment. */
				private function answer(string $id): object
				{
					$session = $GLOBALS['sessions'][$id] ?? throw new Exception\ApiErrorException('resource_missing');
					if ($meanwhile = $GLOBALS['at_stripe'] ?? null)
						$meanwhile($session);
					if ($session->payment_status === 'paid')
						$session->status = 'complete';
					return $session;
				}
				public function retrieve(string $id): object { return clone $this->answer($id); }
				public function expire(string $id): object
				{
					$session = $this->answer($id);
					if ($session->status !== 'open')
						throw new Exception\ApiErrorException();
					$session->status = 'expired';
					return clone $session;
				}
			}];
		}
	}
	class Webhook
	{
		public static function constructEvent(string $body): object
		{
			[$id, $created] = json_decode($body);
			return (object)['id' => 'evt_1', 'type' => 'checkout.session.completed', 'created' => $created,
				'data' => (object)['object' => new class ($id) { public function __construct(private string $id) {} public function toArray(): array { return (array)$GLOBALS['sessions'][$this->id]; } }]];
		}
	}
}

namespace Stripe\Checkout {
	class Session { public static function constructFrom(array $values): object { return (object)$values; } }
}

namespace Payplug\Resource {
	class APIResource
	{
		public bool $is_paid = true;
		public array $metadata;
		public object $hosted_payment;
		public function __construct(public string $id, int $order_id, public int $amount, int $paid_at) { $this->metadata = ['id_commande' => $order_id]; $this->hosted_payment = (object)['paid_at' => $paid_at]; }
	}
}

namespace Payplug {
	class Notification { public static object $answer; public static function treat(): object { return self::$answer; } }
	class Payplug { public static function init(): void {} }
	class Payment
	{
		public static function create(array $args): object
		{
			$GLOBALS['payplug'] = $args;
			if ($GLOBALS['no_page'] ?? false)
				throw new \Exception('no answer');
			return (object)['hosted_payment' => (object)['payment_url' => 'https://payplug.example/1']];
		}
	}
}

namespace {
	const DS = '/', ARRAY_A = 'ARRAY_A', PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules', PKMGMT_VERSION = '5.9.0';

	class Redirect extends Error {}
	class WP_REST_Server { const CREATABLE = 'POST'; }
	class WP_REST_Response {}
	class WP_REST_Controller {}
	class WP_Http { const NO_CONTENT = 204, BAD_REQUEST = 400; }
	class WP_Error {}
	class WP_REST_Request
	{
		public function __construct(private string $site_id, private string $body) {}
		public function get_param(): string { return $this->site_id; }
		public function get_body(): string { return $this->body; }
		public function get_header(): string { return ''; }
	}

	class wpdb
	{
		public string $options = 'wp_options', $last_error = '';
		public int $insert_id = 0, $errno = 0;
		public bool $ready = true;
		/** Called once, just before the next update of an order: another request at that moment. */
		public ?Closure $meanwhile = null;

		public function __construct(public PDO $pdo) {}

		public function prepare(string $sql, array $args = []): string
		{
			$sql = str_replace(['%s', '%f'], ['%s', '%F'], $sql);
			$i = 0;
			return preg_replace_callback('/%[sdF]/', function (array $m) use ($args, &$i): string {
				$value = $args[$i++];
				return $m[0] === '%s' ? $this->pdo->quote((string)$value) : sprintf($m[0], $value);
			}, $sql);
		}

		public function query(string $sql): int|false
		{
			if (($meanwhile = $this->meanwhile) && str_starts_with($sql, 'UPDATE `tbl_commande`')) {
				$this->meanwhile = null;
				$meanwhile();
			}
			return $this->answer(fn() => preg_match('/^\s*SELECT/', $sql) ? count($this->pdo->query($this->sql($sql))->fetchAll()) : $this->pdo->exec($this->sql($sql)), false);
		}

		/** What a query gives, or its error with MySQL's number. */
		private function answer(callable $query, mixed $failed): mixed
		{
			if (!$this->ready)
				return $failed;
			[$this->last_error, $this->errno] = ['', 0];
			try {
				return $query();
			} catch (PDOException $e) {
				$this->last_error = str_replace('UNIQUE constraint failed', 'Duplicate entry', $e->getMessage());
				$this->errno = $e->errorInfo[1] ?? $e->getCode();
				if (str_contains($this->last_error, 'no such table'))
					$this->errno = 1146;
				return $failed;
			}
		}

		public function get_row(string $sql, string $output = ''): ?array
		{
			return $this->answer(fn() => $this->pdo->query($this->sql($sql))->fetch(PDO::FETCH_ASSOC) ?: null, null);
		}

		public function get_results(string $sql, string $output = ''): array { return $this->answer(fn() => $this->pdo->query($this->sql($sql))->fetchAll(PDO::FETCH_ASSOC), []); }
		public function get_col(string $sql): array { return $this->pdo->query($this->sql($sql))->fetchAll(PDO::FETCH_COLUMN); }
		public function get_var(string $sql): mixed { return $this->answer(fn() => $this->pdo->query($this->sql($sql))->fetch(PDO::FETCH_NUM)[0] ?? null, null); }

		public function insert(string $table, array $row): int|false
		{
			$sql = "INSERT INTO `$table` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_map(fn($v) => $v === null ? 'NULL' : $this->pdo->quote((string)$v), $row)) . ')';
			foreach ($GLOBALS['filters']['query'] ?? [] as $filter)
				$sql = $filter($sql);
			if ($meanwhile = $GLOBALS['before_insert'][$table] ?? null)
				$meanwhile();
			$n = $this->query($sql);
			$this->insert_id = (int)$this->pdo->lastInsertId();
			return $n;
		}

		public function update(string $table, array $values, array $where): int|false
		{
			$set = fn(array $a, string $glue): string => implode($glue, array_map(fn($k, $v) => "`$k` = " . $this->pdo->quote((string)$v), array_keys($a), $a));
			return $this->query("UPDATE `$table` SET " . $set($values, ', ') . ' WHERE ' . $set($where, ' AND '));
		}

		private function sql(string $sql): string
		{
			foreach ($GLOBALS['refused'] ?? [] as $table => $number) {
				// A list: one answer after the other, null when it works
				if (str_contains($sql, "`$table`") && $number = is_array($number) ? array_shift($GLOBALS['refused'][$table]) : $number)
					throw new PDOException('command denied', $number);
			}
			foreach ($GLOBALS['missing'] ?? [] as $column) {
				if (str_contains($sql, '`tbl_commande`') && str_contains($sql, "`$column`"))
					throw new PDOException("Unknown column '$column'");
			}
			return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? str_replace(['INSERT IGNORE', 'LEFT(`facture_id`, 11)', ' FROM DUAL', 'ON DUPLICATE KEY UPDATE', 'VALUES(`version`)', 'VALUES(`vu`)'],
				['INSERT OR IGNORE', 'SUBSTR(`facture_id`, 1, 11)', '', 'ON CONFLICT DO UPDATE SET', '`excluded`.`version`', '`excluded`.`vu`'], $sql) : $sql;
		}
	}

	function __(string $text, string $domain = ''): string { return $text; }
	function esc_html__(string $text, string $domain = ''): string { return $text; }
	function esc_html(string $text): string { return htmlspecialchars($text); }
	function esc_attr(mixed $text): string { return htmlspecialchars((string)$text); }
	function add_action(): void {}
	function add_filter(string $name, callable $filter): void { $GLOBALS['filters'][$name][] = $filter; }
	function remove_filter(string $name, callable $filter): void { $GLOBALS['filters'][$name] = array_filter($GLOBALS['filters'][$name], fn($one) => $one !== $filter); }
	function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['options'][$name] ?? $default; }
	function update_option(string $name, mixed $value): bool { $GLOBALS['options'][$name] = $value; return true; }
	function wp_enqueue_style(): void {}
	function wp_enqueue_script(): void {}
	function wp_localize_script(): void {}
	function pkmgmt_plugin_url(): string { return ''; }
	function wp_json_encode(mixed $data, int $flags = 0): string { return json_encode($data, $flags); }
	function sanitize_text_field(string $text): string { return trim($text); }
	function sansAccent(string $text): string { return $text; }
	function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
	function latin1Text(mixed $text): mixed { return $text; }
	function generatePassword(): string { return 'x'; }
	function slug(string $text): string { return $text; }
	function home_url(): string { return $GLOBALS['home']; }
	function wp_salt(): string { return 'the key of this site'; }
	function wp_parse_url(string $url, int $part): mixed { return parse_url($url, $part); }
	function wp_get_referer(): string { return home_url(); }
	function wp_redirect(string $url): void { throw new Redirect($url); }
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }
	function replacePlaceholders($string, $replacements): string { foreach ($replacements as $k => $v) $string = str_replace("{" . $k . "}", $v ?? '', $string); return $string; }
	function replacementData(string $context, array $data): array { return array_combine(array_map(fn($k) => "{$context}_$k", array_keys($data)), $data); }

	eval('namespace ParkingManagement\API; class API extends \WP_REST_Controller { protected $namespace = "pkmgmt/v1"; }');
	foreach (['../includes/interfaces', 'price/includes/option_lines', 'booking/booking', 'payment/payment', 'notification/notification'] as $file) {
		require_once PKMGMT_PLUGIN_MODULES_DIR . "/$file.php";
	}
	date_default_timezone_set('Europe/Paris');

	$wpdb = new wpdb(new PDO(getenv('PKMGMT_TEST_DSN') ?: 'sqlite::memory:', getenv('PKMGMT_TEST_USER') ?: null, getenv('PKMGMT_TEST_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
	if (!getenv('PKMGMT_TEST_DSN')) {
		$last = 0;
		$wpdb->pdo->sqliteCreateFunction('LAST_INSERT_ID', function (int ...$n) use (&$last): int { return $last = $n[0] ?? $last; });
		$wpdb->pdo->sqliteCreateFunction('UTC_TIMESTAMP', fn(): string => gmdate('Y-m-d H:i:s'));
		$wpdb->pdo->sqliteCreateFunction('REGEXP', fn(string $pattern, string $text): int => preg_match("/$pattern/", $text));
		$wpdb->pdo->sqliteCreateFunction('GET_LOCK', function (string $name) { $GLOBALS['locks'][] = $name; ($GLOBALS['while_waiting'] ?? fn() => null)(); if ($GLOBALS['lock_error'] ?? 0) throw new PDOException('no lock', $GLOBALS['lock_error']); return $GLOBALS['lock'] ?? 1; });
		$wpdb->pdo->sqliteCreateFunction('RELEASE_LOCK', function (string $name) { $GLOBALS['unlocked'][] = $name; return 1; });
		$wpdb->pdo->sqliteCreateFunction('CONCAT', fn(...$parts): string => implode('', $parts));
		$order = "resauuid,site_id INTEGER,parking_id,date,membre_id INTEGER,telephone,facturation,depart,depart_heure,arrivee,arrivee_heure,nb_jour,nb_jour_offert,nb_personne,destination_id,terminal,remarque,total REAL,grille_tarifaire,tva,tva_transport,coupon_id,recherche,nb_retard,ip,host,referer,detail_prix,source,options,assurance_annulation INTEGER DEFAULT 0,
			facture_id DEFAULT 'NUL000000000',paye REAL DEFAULT 0,date_paiement DEFAULT '1970-01-01 00:00:00',paiement_id INTEGER DEFAULT 0,status INTEGER DEFAULT 0,annulation INTEGER DEFAULT 0";
		foreach ([
			"tbl_commande(id_commande INTEGER PRIMARY KEY,$order)",
			'tbl_membre(id_membre INTEGER PRIMARY KEY,status,date,email,nom,prenom,code_postal,ville,pays,tel_fixe,tel_port,password,tva,url,afficher)',
			'tbl_vehicule(id_vehicule INTEGER PRIMARY KEY,commande_id INTEGER,type_id,parking_type,options,marque,modele,immatriculation,nb_personne,tarif,commentaire,status)',
			'tbl_compteur_facture(prefixe PRIMARY KEY,dernier INTEGER)',
			'wp_options(option_name UNIQUE,option_value,autoload)',
		] as $table) {
			$wpdb->pdo->exec("CREATE TABLE $table");
		}
		$wpdb->pdo->exec('CREATE UNIQUE INDEX command_uniq ON tbl_commande (membre_id,depart,depart_heure,arrivee,arrivee_heure)');
		$wpdb->pdo->exec("INSERT INTO tbl_membre (id_membre,email,nom,prenom,code_postal) VALUES (3,'client@example.com','Client','Test','75001')");
	}

	require __DIR__ . '/' . ($cases ?? 'order_pages_cases.php');
}
