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
	class Html { public static function __callStatic(string $tag, array $args): string { return "<$tag>"; } }
	class DatesRange { public static function convertDate(string $date): string { return $date; } }
	class Booked { public static function is(): bool { return false; } }
	class Price
	{
		public function getPrice(): array { return ['total' => 45, 'nb_jour' => 3]; }
		public function usedPassengers(): int { return 1; }
		public function usedLegacyGrid(): array { return []; }
	}
}

namespace ParkingManagement\database {
	class database
	{
		public static function connect(): object { return $GLOBALS['wpdb']; }
		public static function hasColumn(): bool { return true; }
	}
}

namespace PHPMailer\PHPMailer {
	class PHPMailer
	{
		public string $Subject, $Body;

		public function __call(string $name, array $args): void {}
		public function __set(string $name, mixed $value): void {}
		public function send(): void { $GLOBALS['sent'][] = $this->Subject; $GLOBALS['body'] = $this->Body; }
	}
}

namespace Aws\Sns {
	class SnsClient { public function publish(): array { $GLOBALS['sent'][] = 'SMS'; return []; } }
}

namespace Stripe {
	class Stripe { public static function setApiKey(): void {} }
	class Customer { public string $id = 'cus_1'; }
	class StripeClient
	{
		public object $customers, $checkout;

		public function __construct()
		{
			$this->customers = new class { public function all(): object { return (object)['data' => [new Customer()]]; } };
			$this->checkout = (object)['sessions' => new class {
				public function create(array $args): object
				{
					$id = 'cs_live_' . (count($GLOBALS['sessions']) + 1);
					return $GLOBALS['sessions'][$id] = (object)['id' => $id, 'url' => "https://checkout.example/$id", 'metadata' => $args['metadata'],
						'success_url' => $args['success_url'], 'cancel_url' => $args['cancel_url'], 'amount_total' => $args['line_items'][0]['price_data']['unit_amount'],
						'payment_status' => 'unpaid', 'created' => time(), 'expires_at' => time() + 86400];
				}
				public function retrieve(string $id): object { return $GLOBALS['sessions'][$id] ?? throw new \Exception("no such session"); }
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

namespace Payplug {
	class Payplug { public static function init(): void {} }
	class Payment
	{
		public static function create(array $args): object
		{
			$GLOBALS['payplug'] = $args;
			return (object)['hosted_payment' => (object)['payment_url' => 'https://payplug.example/1']];
		}
	}
}

namespace {
	const DS = '/', ARRAY_A = 'ARRAY_A', PKMGMT_PLUGIN_MODULES_DIR = __DIR__ . '/../modules';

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
		public int $insert_id = 0;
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
			try {
				return $this->pdo->exec($this->sql($sql));
			} catch (PDOException $e) {
				$this->last_error = $e->getMessage();
				return false;
			}
		}

		public function get_row(string $sql, string $output = ''): ?array
		{
			return $this->pdo->query($this->sql($sql))->fetch(PDO::FETCH_ASSOC) ?: null;
		}

		public function get_var(string $sql): mixed { return $this->pdo->query($this->sql($sql))->fetchColumn(); }

		public function insert(string $table, array $row): int|false
		{
			$n = $this->query("INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $this->pdo->quote((string)$v), $row)) . ')');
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
			return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? str_replace(['INSERT IGNORE', 'LEFT(`facture_id`, 11)'], ['INSERT OR IGNORE', 'SUBSTR(`facture_id`, 1, 11)'], $sql) : $sql;
		}
	}

	function __(string $text, string $domain = ''): string { return $text; }
	function esc_html__(string $text, string $domain = ''): string { return $text; }
	function add_action(): void {}
	function wp_enqueue_style(): void {}
	function wp_enqueue_script(): void {}
	function wp_localize_script(): void {}
	function pkmgmt_plugin_url(): string { return ''; }
	function wp_json_encode(mixed $data, int $flags = 0): string { return json_encode($data, $flags); }
	function sanitize_text_field(string $text): string { return trim($text); }
	function sansAccent(string $text): string { return $text; }
	function latin1Text(mixed $text): mixed { return $text; }
	function home_url(): string { return $GLOBALS['home']; }
	function wp_salt(): string { return 'the key of this site'; }
	function wp_parse_url(string $url, int $part): mixed { return parse_url($url, $part); }
	function wp_get_referer(): string { return home_url(); }
	function wp_redirect(string $url): void { throw new Redirect($url); }
	function getParkingManagementInstance(): object { return new ParkingManagement\ParkingManagement(); }
	function replacePlaceholders($string, $replacements): string { foreach ($replacements as $k => $v) $string = str_replace("{" . $k . "}", $v ?? '', $string); return $string; }
	function replacementData(string $context, array $data): array { return array_combine(array_map(fn($k) => "{$context}_$k", array_keys($data)), $data); }

	eval('namespace ParkingManagement\API; class API extends \WP_REST_Controller { protected $namespace = "pkmgmt/v1"; }');
	foreach (['../includes/interfaces', 'booking/booking', 'payment/payment', 'notification/notification'] as $file) {
		require_once PKMGMT_PLUGIN_MODULES_DIR . "/$file.php";
	}
	date_default_timezone_set('Europe/Paris');

	$wpdb = new wpdb(new PDO(getenv('PKMGMT_TEST_DSN') ?: 'sqlite::memory:', getenv('PKMGMT_TEST_USER') ?: null, getenv('PKMGMT_TEST_PASSWORD') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
	if (!getenv('PKMGMT_TEST_DSN')) {
		$last = 0;
		$wpdb->pdo->sqliteCreateFunction('LAST_INSERT_ID', function (int ...$n) use (&$last): int { return $last = $n[0] ?? $last; });
		$wpdb->pdo->sqliteCreateFunction('REGEXP', fn(string $pattern, string $text): int => preg_match("/$pattern/", $text));
		$wpdb->pdo->sqliteCreateFunction('CONCAT', fn(...$parts): string => implode('', $parts));
		$order = "resauuid,site_id,parking_id,date,membre_id,telephone,facturation,depart,depart_heure,arrivee,arrivee_heure,nb_jour,nb_jour_offert,nb_personne,destination_id,terminal,remarque,total REAL,grille_tarifaire,tva,tva_transport,coupon_id,recherche,nb_retard,ip,host,referer,detail_prix,source,
			facture_id DEFAULT 'NUL000000000',paye REAL DEFAULT 0,date_paiement DEFAULT '1970-01-01 00:00:00',paiement_id INTEGER DEFAULT 0,status INTEGER DEFAULT 0,annulation INTEGER DEFAULT 0";
		foreach ([
			"tbl_commande(id_commande INTEGER PRIMARY KEY,$order)",
			'tbl_membre(id_membre INTEGER PRIMARY KEY,status,date,email,nom,prenom,code_postal,ville,pays,tel_fixe,tel_port)',
			'tbl_vehicule(id_vehicule INTEGER PRIMARY KEY,commande_id INTEGER,type_id,parking_type,options,marque,modele,immatriculation,nb_personne,tarif,commentaire,status)',
			'tbl_compteur_facture(prefixe PRIMARY KEY,dernier INTEGER)',
			'wp_options(option_name UNIQUE,option_value,autoload)',
		] as $table) {
			$wpdb->pdo->exec("CREATE TABLE $table");
		}
		$wpdb->pdo->exec("INSERT INTO tbl_membre (id_membre,email,nom,prenom,code_postal) VALUES (3,'client@example.com','Client','Test','75001')");
	}

	require __DIR__ . '/order_pages_cases.php';
}
