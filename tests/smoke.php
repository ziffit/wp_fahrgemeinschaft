<?php
/**
 * Functional smoke tests for the Fahrgemeinschaften plugin.
 *
 * Runs inside the WordPress container:
 *   php /tmp/fgtests/smoke.php
 *
 * Steps that end in exit()/die (standalone token pages) run in a child
 * process and hand their output back through a file.
 */

define( 'WP_USE_THEMES', false );
require '/var/www/html/wp-load.php';

$_SERVER['HTTPS']       = 'on';
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/arbeitsdienste/';

const AD_STATE_FILE = '/tmp/fgtests/state.json';
const AD_HTML_FILE  = '/tmp/fgtests/page.html';

$GLOBALS['ad_pass']  = 0;
$GLOBALS['ad_fail']  = array();
$GLOBALS['ad_mail']  = array();
$GLOBALS['ad_state'] = array();

add_filter(
	'pre_wp_mail',
	function ( $short_circuit, $atts ) {
		$GLOBALS['ad_mail'][] = $atts;
		return true;
	},
	10,
	2
);

class AD_Redirect extends Exception {
	public $location;
	public $status;

	public function __construct( $location, $status ) {
		parent::__construct( 'redirect' );
		$this->location = $location;
		$this->status   = $status;
	}
}

class AD_Died extends Exception {
	public $args;

	public function __construct( $args ) {
		parent::__construct( 'died' );
		$this->args = $args;
	}
}

/**
 * Run a handler while answering a wp_die() call with an exception.
 */
function ad_expect_die( callable $callback, $method = 'GET', array $post = array() ) {
	$previous = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null;
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST                     = $post;

	$handler = function ( $message = '', $title = '', $args = array() ) {
		throw new AD_Died( is_array( $args ) ? $args : array( 'message' => (string) $message ) );
	};
	$chooser = function () use ( $handler ) {
		return $handler;
	};
	add_filter( 'wp_die_handler', $chooser );

	$result = null;
	try {
		call_user_func( $callback );
	} catch ( AD_Died $died ) {
		$result = $died->args;
	} finally {
		remove_filter( 'wp_die_handler', $chooser );
		$_SERVER['REQUEST_METHOD'] = $previous;
		$_POST                     = array();
	}

	return $result;
}

function ad_ok( $condition, $label, $detail = '' ) {
	if ( $condition ) {
		++$GLOBALS['ad_pass'];
		echo "  ok   {$label}\n";
		return true;
	}

	$GLOBALS['ad_fail'][] = $label . ( '' !== $detail ? ' :: ' . $detail : '' );
	echo "  FAIL {$label}" . ( '' !== $detail ? " :: {$detail}" : '' ) . "\n";
	return false;
}

function ad_contains( $needle, $haystack, $label ) {
	return ad_ok( false !== strpos( (string) $haystack, $needle ), $label, 'missing: ' . $needle );
}

function ad_not_contains( $needle, $haystack, $label ) {
	return ad_ok( false === strpos( (string) $haystack, $needle ), $label, 'found: ' . $needle );
}

function ad_mail_reset() {
	$GLOBALS['ad_mail'] = array();
}

function ad_last_mail( $index = 0 ) {
	return isset( $GLOBALS['ad_mail'][ $index ] ) ? $GLOBALS['ad_mail'][ $index ] : array();
}

function ad_mail_bodies() {
	$out = array();
	foreach ( $GLOBALS['ad_mail'] as $mail ) {
		$out[] = (string) ( isset( $mail['message'] ) ? $mail['message'] : '' );
	}
	return implode( "\n-----\n", $out );
}

function ad_mail_recipients() {
	$out = array();
	foreach ( $GLOBALS['ad_mail'] as $mail ) {
		$out[] = (string) $mail['to'];
	}
	return $out;
}

/**
 * Collect all token action links of a mail body, keyed by intent.
 */
function ad_extract_links( $body ) {
	$links = array();
	// Since 1.21.0 the mail body is the layout, so the links stand in href
	// attributes and their & is written as &#038;. Without decoding, the #
	// inside the entity reads as the start of a fragment and cuts the query.
	if ( preg_match_all( '#https?://[^\s"\'<>]+#', html_entity_decode( (string) $body, ENT_QUOTES ), $matches ) ) {
		foreach ( $matches[0] as $url ) {
			$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
			$args  = array();
			parse_str( $query, $args );
			if ( isset( $args['ad_ride_action'], $args['intent'] ) ) {
				$links[ $args['intent'] ] = $url;
			}
		}
	}
	return $links;
}

function ad_state_load() {
	if ( file_exists( AD_STATE_FILE ) ) {
		$GLOBALS['ad_state'] = (array) json_decode( (string) file_get_contents( AD_STATE_FILE ), true );
	}
}

function ad_state_save() {
	file_put_contents( AD_STATE_FILE, json_encode( $GLOBALS['ad_state'] ) );
}

/**
 * Call a plugin handler with a simulated request and capture the redirect.
 */
function ad_call( callable $callback, array $post, array $get = array() ) {
	$_POST                       = $post;
	$_GET                        = $get;
	$_REQUEST                    = array_merge( $get, $post );
	$_SERVER['REQUEST_METHOD']   = 'POST';

	$catcher = function ( $location, $status ) {
		throw new AD_Redirect( (string) $location, (int) $status );
	};
	add_filter( 'wp_redirect', $catcher, 10, 2 );

	$location = null;
	$status   = null;
	try {
		call_user_func( $callback );
	} catch ( AD_Redirect $redirect ) {
		$location = $redirect->location;
		$status   = $redirect->status;
	} catch ( Throwable $error ) {
		remove_filter( 'wp_redirect', $catcher, 10 );
		$_POST = $_GET = $_REQUEST = array();
		throw $error;
	}

	remove_filter( 'wp_redirect', $catcher, 10 );
	$_POST   = array();
	$_GET    = array();
	$_REQUEST = array();

	return array( $location, $status );
}

function ad_notice_of( $location ) {
	if ( ! is_string( $location ) ) {
		return '';
	}
	$query = wp_parse_url( $location, PHP_URL_QUERY );
	if ( ! is_string( $query ) ) {
		return '';
	}
	$args = array();
	parse_str( $query, $args );
	return isset( $args['ad_notice'] ) ? (string) $args['ad_notice'] : '';
}

/**
 * Render a standalone token page in a child process and return its HTML.
 */
function ad_render_action_page( array $get ) {
	return ad_render_standalone( 'render', $get );
}

/**
 * Render the unregistration page of a duty registration in a child process.
 */
function ad_render_duty_action_page( array $get ) {
	return ad_render_standalone( 'render-duty', $get );
}

/**
 * Run one rendering step of this file in a child process and read its output.
 *
 * A standalone page ends the request, which is what exit() does in the handler.
 * The document is caught by an output buffer callback and written to a file,
 * because the buffer is flushed after that callback has run.
 *
 * @param string $step Child step to run.
 * @param array  $get  Query arguments for the page.
 * @return array{0: string, 1: string, 2: int, 3: string} HTML, error text, exit code, output.
 */
function ad_render_standalone( $step, array $get ) {
	@unlink( AD_HTML_FILE );

	$query = http_build_query( $get );
	$cmd   = 'php ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $step ) . ' ' . escapeshellarg( $query ) . ' 2>/tmp/fgtests/render.err';
	exec( $cmd, $out, $code );
	$html = file_exists( AD_HTML_FILE ) ? (string) file_get_contents( AD_HTML_FILE ) : '';
	$err  = file_exists( '/tmp/fgtests/render.err' ) ? (string) file_get_contents( '/tmp/fgtests/render.err' ) : '';

	return array( $html, $err, $code, implode( "\n", $out ) );
}

function ad_make_event( $title, $date, $time = '', $active = true, array $details = array() ) {
	global $ad_repo;

	$event_id = $ad_repo->insert_event(
		array_merge(
			array(
				'title'      => $title,
				'event_date' => $date,
				'event_time' => $time,
				'is_active'  => $active,
			),
			$details
		)
	);
	if ( ! $event_id ) {
		throw new Exception( 'event insert failed' );
	}

	return (int) $event_id;
}

/**
 * Create a member, or return the one that is already there.
 *
 * The fixtures are created twice by a run of the whole file, and a member
 * number is unique, so a second insert of the same fixture is a refusal and not
 * a new member. Returning the existing one keeps the helper usable from every
 * section without every section having to know which one ran first.
 *
 * @param string $number Member number.
 * @param string $email  E-mail address.
 * @param string $first  First name.
 * @param string $last   Last name.
 * @return AD_Member
 */
function ad_make_member( $number, $email, $first = 'Test', $last = 'Mitglied' ) {
	global $ad_repo;

	$found = $ad_repo->get_member_by_number( $number );
	if ( $found ) {
		return $found;
	}

	$id = $ad_repo->insert_member(
		array(
			'member_no'  => $number,
			'email'      => $email,
			'first_name' => $first,
			'last_name'  => $last,
		)
	);
	if ( ! $id ) {
		throw new Exception( 'member insert failed: ' . $number );
	}

	$member = $ad_repo->get_member( $id );
	if ( ! $member ) {
		throw new Exception( 'member read back failed: ' . $number );
	}

	return $member;
}

/**
 * Register a member for a work service and return the raw token.
 *
 * The public form is the way a member really gets in, but most of the checks
 * below are about what is in the table and not about the form that filled it.
 * This helper goes through the repository and hands back the token, which the
 * form would have put into the confirmation mail.
 *
 * @param int $event_id  Work service ID.
 * @param int $member_id Member ID.
 * @return array{id: int, public_ref: string, unregister_token: string}
 */
function ad_register( $event_id, $member_id ) {
	global $ad_repo;

	$created = $ad_repo->create_registration( $event_id, $member_id );
	if ( ! $created['id'] ) {
		throw new Exception( 'registration failed: ' . $event_id . '/' . $member_id );
	}

	return $created;
}

/**
 * Register the three fixture members for a work service.
 *
 * @param int $event_id Work service ID.
 * @return void
 */
function ad_register_fixture_trio( $event_id ) {
	foreach ( array( ad_member_id( 'teilnehmer' ), ad_member_id( 'anbieter' ), ad_member_id( 'sucher' ) ) as $member_id ) {
		ad_register( $event_id, $member_id );
	}
}

/**
 * The ID of one of the three fixture members.
 *
 * @param string $which One of teilnehmer, anbieter, sucher.
 * @return int
 */
function ad_member_id( $which ) {
	$members = array(
		'teilnehmer' => '00100',
		'anbieter'   => '00200',
		'sucher'     => '00300',
	);

	if ( ! isset( $members[ $which ] ) ) {
		throw new Exception( 'unknown fixture member: ' . $which );
	}

	$member = ad_make_member(
		$members[ $which ],
		$which . '@example.org',
		ucfirst( $which ),
		'Probe'
	);

	return (int) $member->id;
}

/**
 * Offer one set of fields to the store and undo it right away.
 *
 * The refusal is the thing under test in [2a], so the record that a mistake
 * would create is removed again. Otherwise one failed check would leave a work
 * duty behind that the counts of the later sections would trip over.
 *
 * @param array $fields Fields for the insert.
 * @return bool Whether the store accepted the fields.
 */
function ad_event_accepted( array $fields ) {
	global $ad_repo;

	$id = $ad_repo->insert_event( $fields );
	if ( ! $id ) {
		return false;
	}

	$ad_repo->delete_event( $id );
	return true;
}

/**
 * Reduce rendered HTML to one line of plain text.
 *
 * The cards are written across several lines on purpose, so the wording of a
 * row cannot be looked for in the markup directly. Stripping the tags and
 * folding the whitespace leaves "Datum Montag, den 5. Oktober 2026", which can
 * be compared with a sentence.
 *
 * @param string $html Rendered page.
 * @return string
 */
function ad_text_of( $html ) {
	return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $html ) ) );
}

/**
 * Cut out the card of one work duty from the rendered list.
 *
 * The checks are about one duty and not about the whole list. The list holds
 * the work duties of whoever is using the installation, so a row belonging to
 * another duty could make a check pass that has nothing to do with the one
 * under test.
 *
 * @param string $html  Rendered list.
 * @param string $title Title of the duty.
 * @return string The card, or an empty string when there is none.
 */
function ad_card_of( $html, $title ) {
	$start = strpos( (string) $html, '<h3 class="ad-event-title">' . esc_html( $title ) . '</h3>' );
	if ( false === $start ) {
		return '';
	}

	$end = strpos( (string) $html, '</article>', $start );
	return substr( (string) $html, $start, false === $end ? strlen( (string) $html ) : $end - $start );
}

function ad_newest_ride() {
	global $ad_repo;

	$rides = $ad_repo->get_rides_page( array(), 0, 1 );

	return $rides ? $rides[0] : null;
}

function ad_count_rides( $status = '' ) {
	global $ad_repo;

	$args = array();
	if ( '' !== $status ) {
		$args['status'] = $status;
	}

	return $ad_repo->count_rides( $args );
}

function ad_purge_events() {
	global $ad_repo;

	foreach ( $ad_repo->get_all_events() as $event ) {
		$ad_repo->delete_event( $event->id );
	}
}

/**
 * Find the rides whose work service is gone, and remove them.
 *
 * Deleting a work service takes its rides with it, so a ride without one means
 * a hole in that cascade — or a row a run of before left behind when the
 * service was removed by other means. Either way such a row poisons checks that
 * have nothing to do with it: the suite counts the rides in the whole table,
 * so one leftover turns "no rides left" and "no row of the deleted ride is left
 * behind" into two failures whose cause is nowhere near their own output. They
 * are therefore named here, before the rest of the run measures anything, and
 * removed so the run can still measure what it came to measure.
 *
 * @return array List of the orphaned rows, as id and the service they point at.
 */
function ad_purge_orphan_rides() {
	global $wpdb;

	$table  = AD_Schema::rides_table();
	$events = AD_Schema::events_table();
	$rows   = $wpdb->get_results( "SELECT r.id, r.event_id FROM {$table} r LEFT JOIN {$events} e ON e.id = r.event_id WHERE e.id IS NULL", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- a fixture, once per run, names built from the schema.

	foreach ( $rows as $row ) {
		$wpdb->delete( $table, array( 'id' => (int) $row['id'] ), array( '%d' ) );
	}

	return $rows;
}

/**
 * Remove every member, and with them every registration.
 *
 * A member that is deleted takes its registrations with it, so this leaves the
 * registration table empty as well. Doing it the other way round would leave
 * rows pointing at a member that is not there.
 */
function ad_purge_members() {
	global $ad_repo;

	foreach ( $ad_repo->get_members_page() as $member ) {
		$ad_repo->delete_member( $member->id );
	}
}

function ad_submission_post( array $overrides = array() ) {
	global $ad_repo;

	$event_ref = $GLOBALS['ad_state']['event_ref'];
	$base      = array(
		'action'          => 'ad_submit_ride',
		'ad_event_ref'    => $event_ref,
		'ad_mode'         => 'offer',
		'ad_member_no'    => '00100',
		'ad_origin'       => 'Innenstadt',
		'ad_member_email' => 'teilnehmer@example.org',
		'ad_consent'      => '1',
		'ad_website'      => '',
		'form_started_at' => (string) ( time() - 30 ),
		'source_url'      => home_url( '/arbeitsdienste/' ),
		'ad_submit_nonce' => wp_create_nonce( 'ad_submit_ride' ),
	);

	return array_merge( $base, $overrides );
}

$ad_repo    = new AD_Repository();
$ad_actions = new AD_Actions( $ad_repo );
$ad_public  = new AD_Public( $ad_repo );

$step = isset( $argv[1] ) ? $argv[1] : 'run';

if ( 'render' === $step || 'render-duty' === $step ) {
	// Child process: render one standalone token page and exit.
	$query = array();
	parse_str( (string) $argv[2], $query );

	$_GET  = $query;
	// The output buffer callback runs before the buffer is flushed on exit,
	// so the fully rendered document can be handed back to the parent.
	ob_start(
		function ( $buffer ) {
			file_put_contents( AD_HTML_FILE, (string) $buffer );
			return '';
		}
	);

	try {
		$ad_actions_child = new AD_Actions( new AD_Repository() );
		if ( 'render-duty' === $step ) {
			$ad_actions_child->maybe_render_duty_action_page();
		} else {
			$ad_actions_child->maybe_render_action_page();
		}
		echo "NO-EXIT";
	} catch ( Throwable $error ) {
		echo 'EXCEPTION: ' . $error->getMessage();
	}

	exit( 0 );
}

if ( 'all' !== $step ) {
	// Single-step mode is not used; keep the guard explicit.
	ad_ok( false, 'unknown step' );
	exit( 1 );
}

@unlink( AD_STATE_FILE );
ad_state_load();
echo "== Fahrgemeinschaften smoke tests ==\n";

/* ------------------------------------------------------------------ 0 */
echo "[0] Clean slate\n";
ad_purge_events();
ad_purge_members();
$waisen = ad_purge_orphan_rides();
ad_ok( empty( $waisen ), 'no ride is left without its work service', wp_json_encode( $waisen ) );
delete_option( AD_STATS_OPTION );
delete_option( AD_CLEANUP_OPTION );

$admin_user = get_user_by( 'login', 'ad_admin' );
if ( ! $admin_user ) {
	$admin_id = wp_insert_user(
		array(
			'user_login' => 'ad_admin',
			'user_pass'  => 'Test1234!',
			'user_email' => 'admin@example.org',
			'role'       => 'administrator',
		)
	);
	$admin_user = get_user_by( 'id', $admin_id );
}
wp_set_current_user( (int) $admin_user->ID );
ad_ok( current_user_can( 'edit_posts' ), 'administrator session available' );
ad_purge_events();
ad_purge_members();
ad_ok( 0 === $ad_repo->count_events(), 'plugin data removed' );
ad_ok( 0 === ad_count_rides(), 'no rides left' );
ad_ok( 0 === $ad_repo->count_members(), 'no members left' );

/* ------------------------------------------------------------------ 1 */
echo "[1] Bootstrap and database schema\n";
ad_ok( AD_Schema::tables_exist(), 'all four tables exist' );
// The stored schema version has to be the one the code carries, so a pending
// migration cannot pass unnoticed. It used to be compared against AD_VERSION,
// the version of the plugin: the two numbers mean different things and have
// never been equal since the plugin left 1.0.0, so the check could only ever
// have passed by accident.
ad_ok( AD_Schema::VERSION === (string) get_option( AD_Schema::OPTION ), 'the stored schema version is the one the code carries', (string) get_option( AD_Schema::OPTION ) );
// The version stands twice in the plugin file, and WordPress reads both. The
// "Version:" line is what the plugin list shows and what an update check
// compares; AD_VERSION is what goes into the address of the stylesheet, so the
// browser can tell the files apart. A header that is three releases behind
// therefore tells the club a new version exists that does not, and hands the
// old optik to the new text on the next update. Read the file instead of
// guessing: get_plugin_data() would read the same header and take the first
// match, which is the line this check is about.
$kopfzeile = (string) file_get_contents( WP_PLUGIN_DIR . '/my-plugin/arbeitsdienste.php' );
preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $kopfzeile, $treffer );
$im_kopf = isset( $treffer[1] ) ? trim( $treffer[1] ) : '';
ad_ok( '' !== $im_kopf, 'the plugin file names a version in its header', $im_kopf );
ad_ok( AD_VERSION === $im_kopf, 'the version in the header is the one the code carries', 'Kopf: ' . $im_kopf . ', Code: ' . AD_VERSION );
ad_ok( ! post_type_exists( 'ad_arbeitsdienst' ) && ! post_type_exists( 'ad_arbeitsdienst' ), 'no custom post types' );
ad_ok( ! defined( 'AD_EVENT_POST_TYPE' ) && ! defined( 'AD_RIDE_POST_TYPE' ), 'no post type constants' );
$granted_before = array();
foreach ( wp_roles()->get_names() as $role_name => $label ) {
	$granted_before[ $role_name ] = (array) get_role( $role_name )->capabilities;
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
deactivate_plugins( 'my-plugin/arbeitsdienste.php', true );
$activation = activate_plugin( 'my-plugin/arbeitsdienste.php' );
$granted_after = array();
foreach ( wp_roles()->get_names() as $role_name => $label ) {
	$granted_after[ $role_name ] = (array) get_role( $role_name )->capabilities;
}
ad_ok( ! is_wp_error( $activation ), 'the plugin can be switched off and on again', is_wp_error( $activation ) ? $activation->get_error_message() : '' );
ad_ok(
	$granted_before === $granted_after,
	'activation changes no role',
	implode( ',', array_keys( array_diff_assoc( $granted_before, $granted_after ) ) )
);
$granted = (array) get_role( 'administrator' )->capabilities;
ad_ok(
	! array_intersect(
		array_keys( $granted ),
		array( 'manage_arbeitsdienste', 'edit_arbeitsdienste', 'delete_arbeitsdienste', 'publish_arbeitsdienste' )
	),
	'no plugin capabilities on the administrator role'
);
$scheduled = wp_next_scheduled( 'ad_daily_cleanup' );
ad_ok( ! empty( $scheduled ), 'daily cleanup scheduled', var_export( $scheduled, true ) );

/* ----------------------------------------------------------------- 1b */
/* The migration of schema 1.4.0, on rows the current code cannot write.
 *
 * Until 1.4.0 a ride carried the address of its creator and nothing else that
 * named a person. A ride that got that far had an address that belonged to a
 * member, and the migration attaches it to that member by a join. A ride whose
 * address belongs to nobody has no member behind it and is deleted.
 *
 * Both rows are written straight into the table, because the store has no
 * writer for a ride without a member any more — that is the whole point of the
 * change, so a check that goes through the API could not build the state it is
 * about. The two rows are planted in one statement, the migration is run, and
 * every outcome is read back from the table rather than from a return value:
 * the return value is a number, and what has to be checked is which row is
 * still there.
 */
echo "[1b] The migration that attaches rides to members\n";
global $wpdb;
$ride_table = AD_Schema::rides_table();
$jetzt      = current_time( 'mysql' );

// Write one row straight into the table and hand back its ID. wpdb::insert()
// returns the number of affected rows, not the new ID, so the ID has to be
// read out of the property behind it — which is what AD_Store does for every
// row this plugin writes.
$ad_rohe_fahrt = static function ( array $felder ) use ( $ride_table ) {
	global $wpdb;

	$erg = $wpdb->insert( $ride_table, $felder );

	return $erg ? (int) $wpdb->insert_id : 0;
};

$mit_glied  = $ad_rohe_fahrt(
	array(
		'event_id'      => 999001,
		'status'        => AD_RIDE_STATUS_PUBLISHED,
		'mode'          => AD_RIDE_MODE_OFFER,
		'alias'         => 'Fahrt eines Mitglieds',
		'origin'        => 'Innenstadt',
		'contact_email' => 'migriert@angeln.example.org',
		'public_ref'    => 'mig0000000000000000000000000000a',
		'confirmed_at'  => $jetzt,
		'created_at'    => $jetzt,
		'member_id'     => 0,
	)
);
$ohne_glied = $ad_rohe_fahrt(
	array(
		'event_id'      => 999001,
		'status'        => AD_RIDE_STATUS_PUBLISHED,
		'mode'          => AD_RIDE_MODE_OFFER,
		'alias'         => 'Fahrt einer Fremdadresse',
		'origin'        => 'Suedstadt',
		'contact_email' => 'niemand@wohnen.example.org',
		'public_ref'    => 'mig0000000000000000000000000000b',
		'confirmed_at'  => $jetzt,
		'created_at'    => $jetzt,
		'member_id'     => 0,
	)
);
$mig_mitglied = ad_make_member( '00410', 'migriert@angeln.example.org', 'Migriert', 'Probe' );
ad_ok(
	$mit_glied > 0 && $ohne_glied > 0 && $mit_glied !== $ohne_glied,
	'two rides in the shape of 1.3.0 written',
	wp_json_encode( array( $mit_glied, $ohne_glied ) )
);

delete_option( AD_Schema::DROPPED_RIDES_OPTION );
AD_Schema::install();

$danach = $wpdb->get_results( "SELECT id, member_id, alias, contact_email FROM $ride_table WHERE id IN (" . (int) $mit_glied . ',' . (int) $ohne_glied . ') ORDER BY id ASC', ARRAY_A );
ad_ok( 1 === count( $danach ), 'the ride of the unknown address is gone', wp_json_encode( $danach ) );
ad_ok(
	is_array( $danach[0] )
	&& (int) $danach[0]['member_id'] === (int) $mig_mitglied->id,
	'the ride of a known address now points at that member',
	wp_json_encode( $danach[0] ?? null )
);
ad_ok(
	is_array( $danach[0] ) && '' === $danach[0]['alias'] && '' === $danach[0]['contact_email'],
	'the two dead columns are empty afterwards',
	wp_json_encode( $danach[0] ?? null )
);
// The notice is read once and then gone, so the number is taken into a
// variable first. Calling the reader a second time for the failure message
// would report 0 and hide the number the check is about.
$gemeldet = AD_Schema::take_dropped_rides_notice();
ad_ok( 1 === $gemeldet, 'the club is told how many rides went', (string) $gemeldet );
ad_ok( 0 === AD_Schema::take_dropped_rides_notice(), 'and the notice appears only once' );

// A ride with no member and no address is not a row of the old version, and
// this version has no writer for it. The migration leaves it alone and the
// public list leaves it out: an entry nobody can be named for stays a row on a
// table that only the club sees, and is deleted by the daily cleanup like any
// other row nobody is waiting for.
$verwaist = $ad_rohe_fahrt(
	array(
		'event_id'   => 999001,
		'status'     => AD_RIDE_STATUS_PUBLISHED,
		'mode'       => AD_RIDE_MODE_OFFER,
		'alias'      => '',
		'origin'     => 'Oststadt',
		'public_ref' => 'mig0000000000000000000000000000c',
		'created_at' => $jetzt,
		'member_id'  => 0,
	)
);
delete_option( AD_Schema::DROPPED_RIDES_OPTION );
AD_Schema::install();
ad_ok( null !== $ad_repo->get_ride( $verwaist ), 'a row the old version never wrote is not deleted', (string) $verwaist );
ad_ok( ! $ad_repo->is_valid_public_ride( $ad_repo->get_ride( $verwaist ) ), 'but it is not valid in public either' );
ad_ok( 0 === AD_Schema::take_dropped_rides_notice(), 'and it is not counted as a removed ride' );
// A row in the state that is gone is a third case again. The migration of 1.4.0
// wrote every row, so a pending row can only have been written after that — by
// the version right before this one. It cannot be published: the person who
// offered it was asked to confirm and never did, and a club has no way of
// reading that silence as a consent to a public entry. So the row goes, and its
// number goes into the same notice as the entries without a member.
$wartend = $ad_rohe_fahrt(
	array(
		'event_id'      => 999001,
		'status'        => 'pending',
		'mode'          => AD_RIDE_MODE_OFFER,
		'alias'         => '',
		'origin'        => 'Nordstadt',
		'contact_email' => '',
		'public_ref'    => 'mig0000000000000000000000000000d',
		'confirmed_at'  => '',
		'created_at'    => $jetzt,
		'member_id'     => (int) $mig_mitglied->id,
	)
);
ad_ok( null !== $ad_repo->get_ride( $wartend ), 'a row in the old pending state was written', (string) $wartend );
delete_option( AD_Schema::DROPPED_RIDES_OPTION );
AD_Schema::install();
ad_ok( null === $ad_repo->get_ride( $wartend ), 'and it does not survive the migration', (string) $wartend );
// The notice is read once, so the number goes into a variable before the check
// reports it — a second call would answer 0 and hide the number.
$gemeldet_wartend = AD_Schema::take_dropped_rides_notice();
ad_ok( 1 === $gemeldet_wartend, 'the club is told about it in the same notice', (string) $gemeldet_wartend );
ad_ok( 0 === $ad_repo->count_rides( array( 'status' => 'pending' ) ), 'no row is left in the state that is gone', (string) $ad_repo->count_rides( array( 'status' => 'pending' ) ) );

// The index on the address, which is the whole point of schema 1.6.0. It is
// asked of the database and not of the code: the claim is about the key the
// table carries, and a check that only read the DDL statement would be green
// with a table that still refused the second member. The table name comes from
// the schema class, the index name is a literal of this test.
$index_email = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM ' . AD_Schema::members_table() . ' WHERE Key_name = %s', 'email' ), ARRAY_A );
ad_ok( 1 === count( $index_email ), 'the address still has an index', (string) count( $index_email ) );
ad_ok( ! empty( $index_email ) && 1 === (int) $index_email[0]['Non_unique'], 'and it is an ordinary one since schema 1.6.0', ! empty( $index_email ) ? (string) $index_email[0]['Non_unique'] : 'kein Index' );
$index_nummer = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM ' . AD_Schema::members_table() . ' WHERE Key_name = %s', 'member_no' ), ARRAY_A );
ad_ok( ! empty( $index_nummer ) && 0 === (int) $index_nummer[0]['Non_unique'], 'while the member number stays the unique key', ! empty( $index_nummer ) ? (string) $index_nummer[0]['Non_unique'] : 'kein Index' );

$ad_repo->delete_ride( $verwaist );
$ad_repo->delete_ride( $mit_glied );

/* ------------------------------------------------------------------ 2 */
echo "[2] Event creation, identity metadata and activity\n";
$soon      = current_datetime()->modify( '+10 days' )->format( 'Y-m-d' );
$today     = current_datetime()->format( 'Y-m-d' );
$past      = current_datetime()->modify( '-3 days' )->format( 'Y-m-d' );

// The three addresses the other sections use. They are members now, so they
// have a number and a name, and being a member is what lets them sign in for a
// work service and offer a ride for it.
$teilnehmer = ad_make_member( '00100', 'teilnehmer@example.org', 'Teilnehmer', 'Probe' );
$anbieter   = ad_make_member( '00200', 'anbieter@example.org', 'Anbieter', 'Probe' );
$sucher     = ad_make_member( '00300', 'sucher@example.org', 'Sucher', 'Probe' );
ad_ok( 'teilnehmer@example.org' === $teilnehmer->email, 'the address of a member is stored lower-cased', $teilnehmer->email );

$event_id    = ad_make_event( 'Testarbeit', $soon );
$event_record = $ad_repo->get_event( $event_id );
ad_ok( 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $event_record->event_uuid ), 'UUID generated on insert', $event_record->event_uuid );
$event_ref = $event_record->public_ref;
ad_ok( is_string( $event_ref ) && '' !== $event_ref, 'public reference generated', var_export( $event_ref, true ) );
ad_ok( $ad_repo->is_event_active( $event_id ), 'future event is active' );
ad_ok( 0 === $ad_repo->count_event_registrations( $event_id ), 'a new duty has nobody signed in for it' );

// Who may offer a ride for this duty is decided by the registration and by
// nothing else, so the three fixture members are signed in for it here.
ad_register_fixture_trio( $event_id );
ad_ok( 3 === $ad_repo->count_event_registrations( $event_id ), 'three members signed in', (string) $ad_repo->count_event_registrations( $event_id ) );

$registrierte = array();
foreach ( $ad_repo->get_event_registrations( $event_id ) as $row ) {
	$registrierte[] = $row['member']->email;
}
sort( $registrierte );
ad_ok(
	array( 'anbieter@example.org', 'sucher@example.org', 'teilnehmer@example.org' ) === $registrierte,
	'the registrations of a duty are read back with the member behind them',
	wp_json_encode( $registrierte )
);

$today_event = ad_make_event( 'Heutiger Dienst', $today );
ad_ok( $ad_repo->is_event_active( $today_event ), 'date-only event stays active for the whole day' );
$past_event = ad_make_event( 'Vergangener Dienst', $past );
ad_ok( ! $ad_repo->is_event_active( $past_event ), 'past event is not active' );
$inactive_event = ad_make_event( 'Nicht sichtbar', $soon, '', false );
ad_ok( ! $ad_repo->is_event_active( $inactive_event ), 'event without visibility is not active' );
$timed_event = ad_make_event( 'Geplant', $soon, '08:00' );
ad_ok( $ad_repo->is_event_active( $timed_event ), 'future event with a cut-off time counts as active' );
$overdue_event = ad_make_event( 'Heute vorbei', $today, '00:01' );
ad_ok( ! $ad_repo->is_event_active( $overdue_event ), 'a cut-off time in the past ends the visibility' );

$GLOBALS['ad_state']['event_id']      = $event_id;
$GLOBALS['ad_state']['event_ref']     = $event_ref;
$GLOBALS['ad_state']['today_event']   = $today_event;
$GLOBALS['ad_state']['past_event']    = $past_event;
$GLOBALS['ad_state']['draft_event']   = $inactive_event;

/* ----------------------------------------------------------------- 2a */
/* The four optional details of a work duty.
 *
 * Two things are proved here that a rendered page could never show: that the
 * columns of the details really came into a table that already existed, and that
 * a value the server does not accept is refused instead of stored in a
 * corrected form. A page can only show what was stored; it cannot show what was
 * thrown away.
 */
echo "[2a] The four optional details of a work duty\n";

global $wpdb;
$event_columns_seen = array();
foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . AD_Schema::events_table(), ARRAY_A ) as $column ) {
	$event_columns_seen[] = $column['Field'];
}
ad_ok(
	array( 'group_name', 'demand', 'duration_hours', 'description', 'meeting_point', 'meeting_point_url' ) === array_slice( $event_columns_seen, -6 ),
	'the columns added later stand at the end of a table that already existed',
	implode( ',', $event_columns_seen )
);

$detail_event = ad_make_event(
	'Dienst mit Angaben',
	$soon,
	'08:00',
	true,
	array(
		'group_name'     => 'Gartenpflege Nord',
		'demand'         => 8,
		'duration_hours' => 4,
		'description'    => "Bitte festes Schuhwerk mitbringen.\nHandschuhe sind vorhanden.",
	)
);
$details      = $ad_repo->get_event( $detail_event );
ad_ok( 'Gartenpflege Nord' === $details->group_name, 'group stored and read back', $details->group_name );
ad_ok( 8 === $details->demand, 'head count stored as a number', var_export( $details->demand, true ) );
ad_ok( 4 === $details->duration_hours, 'duration stored as a number', var_export( $details->duration_hours, true ) );
ad_ok( false !== strpos( $details->description, "\n" ), 'line break kept inside the description' );

// A duty without the four fields keeps the column defaults, which is what makes
// the rows on the public list disappear rather than show a zero.
$plain_event = ad_make_event( 'Dienst ohne Angaben', $soon );
$plain       = $ad_repo->get_event( $plain_event );
ad_ok(
	'' === $plain->group_name && '' === $plain->description && 0 === $plain->demand && 0 === $plain->duration_hours,
	'a duty without the fields has them empty, not zero-filled text',
	wp_json_encode( array( $plain->group_name, $plain->description, $plain->demand, $plain->duration_hours ) )
);

ad_ok( $ad_repo->update_event( $detail_event, array( 'demand' => 3 ) ), 'an update of one field is accepted' );
$updated = $ad_repo->get_event( $detail_event );
ad_ok( 3 === $updated->demand, 'the head count changed', var_export( $updated->demand, true ) );
ad_ok(
	'Gartenpflege Nord' === $updated->group_name && 4 === $updated->duration_hours,
	'the fields that were not submitted keep their value',
	wp_json_encode( array( $updated->group_name, $updated->duration_hours ) )
);

$events_before = $ad_repo->count_events();

// The limits are counted in characters, not in bytes. 100 umlauts are 200 bytes
// and still exactly the 100 characters the column holds.
//
// The description is the one that carries the weight: it lives in a text column
// that would take far more than 500 characters without a word, so only the
// check of the plugin holds it to the limit. The group is refused by the column
// as well, so that check pins the behaviour down and not the place it comes
// from.
ad_ok(
	ad_event_accepted( array( 'title' => 'Grenzfall', 'event_date' => $soon, 'is_active' => true, 'group_name' => str_repeat( 'ä', AD_Schema::GROUP_MAX ) ) ),
	'a group of exactly the allowed number of characters is stored'
);
ad_ok(
	! ad_event_accepted( array( 'title' => 'Grenzfall', 'event_date' => $soon, 'is_active' => true, 'group_name' => str_repeat( 'ä', AD_Schema::GROUP_MAX + 1 ) ) ),
	'a group of one character too much is refused'
);
ad_ok(
	ad_event_accepted( array( 'title' => 'Grenzfall', 'event_date' => $soon, 'is_active' => true, 'description' => str_repeat( 'ö', AD_Schema::DESCRIPTION_MAX ) ) ),
	'a description of exactly the allowed number of characters is stored'
);
ad_ok(
	! ad_event_accepted( array( 'title' => 'Grenzfall', 'event_date' => $soon, 'is_active' => true, 'description' => str_repeat( 'ö', AD_Schema::DESCRIPTION_MAX + 1 ) ) ),
	'a description of one character too much is refused'
);

// A description that the column would take without complaint, refused all the
// same. Without this the check above would also pass on a column that happens
// to be narrow enough, and the limit would live in the wrong place.
global $wpdb;
$wpdb->suppress_errors( true );
$wpdb->last_error     = '';
$langer_text         = str_repeat( 'ö', AD_Schema::DESCRIPTION_MAX + 1 );
$wpdb->insert(
	AD_Schema::events_table(),
	array(
		'title'          => 'Spaltenprobe',
		'event_date'     => $soon,
		'event_time'     => null,
		'participants'   => '',
		'event_uuid'     => '00000000-0000-4000-8000-0000000000ff',
		'public_ref'     => 'spaltenprobe' . substr( md5( (string) microtime( true ) ), 0, 19 ),
		'is_active'      => 1,
		'created_at'     => current_time( 'mysql' ),
		'group_name'     => '',
		'demand'         => 0,
		'duration_hours' => 0,
		'description'    => $langer_text,
	),
	array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s' )
);
$spaltenprobe = (int) $wpdb->insert_id;
$wpdb->suppress_errors( false );
ad_ok(
	$spaltenprobe > 0 && AD_Schema::DESCRIPTION_MAX + 1 === mb_strlen( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT description FROM ' . AD_Schema::events_table() . ' WHERE id = %d', $spaltenprobe ) ), 'UTF-8' ),
	'the column would have taken the long description, so the refusal is the plugin\'s',
	$spaltenprobe > 0 ? 'column accepted it' : 'column refused it: ' . $wpdb->last_error
);
if ( $spaltenprobe > 0 ) {
	$ad_repo->delete_event( $spaltenprobe );
}

// A number that is not a plain count is refused. `absint()` would have stored 3
// for "-3" and 0 for a digit string that overflows the column, and both would
// have stood on the public page as a claim the club never made.
$bad_numbers = array( '-3', '3.5', 'eight', '1e3', '+4', '0x10', str_repeat( '9', 30 ), AD_Schema::COUNT_MAX + 1 );
$accepted_bad = array();
foreach ( $bad_numbers as $bad ) {
	if ( ad_event_accepted( array( 'title' => 'Zahlprobe', 'event_date' => $soon, 'is_active' => true, 'demand' => $bad ) ) ) {
		$accepted_bad[] = $bad;
	}
}
ad_ok( empty( $accepted_bad ), 'a head count that is not a plain count is never stored', implode( ' | ', $accepted_bad ) );
ad_ok(
	$events_before === $ad_repo->count_events(),
	'nothing was left behind by the refused values',
	$events_before . ' -> ' . $ad_repo->count_events()
);

// An empty field and a field holding nothing but spaces both mean "not stated".
// They are not errors, because a browser sends an empty string for a field the
// visitor never touched.
foreach ( array( '', '   ' ) as $leer ) {
	$probe = ad_event_accepted(
		array( 'title' => 'Zahlprobe', 'event_date' => $soon, 'is_active' => true, 'demand' => $leer, 'duration_hours' => $leer )
	);
	ad_ok( $probe, 'an empty head count is stored as no statement', var_export( $leer, true ) );
}

// A refused update changes nothing. The record that carried a good value keeps
// it, instead of losing it to a mistyped one.
$before_refused = $ad_repo->get_event( $detail_event );
ad_ok( ! $ad_repo->update_event( $detail_event, array( 'group_name' => str_repeat( 'a', AD_Schema::GROUP_MAX + 1 ) ) ), 'an over-long group is refused on update' );
ad_ok( ! $ad_repo->update_event( $detail_event, array( 'demand' => 'viele' ) ), 'a head count that is not a number is refused on update' );
$after_refused = $ad_repo->get_event( $detail_event );
ad_ok(
	$before_refused->group_name === $after_refused->group_name && $before_refused->demand === $after_refused->demand,
	'the refused update left the stored values alone',
	wp_json_encode( array( $after_refused->group_name, $after_refused->demand ) )
);

/* ------------------------------------------------------------------ 3 */
echo "[3] Public page markup\n";
$page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Fahrgemeinschaften',
		'post_content' => '[fahrgemeinschaften]',
	)
);
$GLOBALS['post'] = get_post( $page_id );
setup_postdata( $GLOBALS['post'] );

$html = $ad_public->render_shortcode();
ad_contains( 'Fahrgemeinschaft anbieten', $html, 'submission form rendered' );
ad_contains( 'Aktuelle Fahrgemeinschaften', $html, 'ride list rendered' );
ad_contains( $event_ref, $html, 'event public reference used in form' );
// The form asks for a member number and the address that belongs to it. The
// name in the public list is the first name of that member, so the field that
// used to carry a name is gone and nothing can be typed into the list.
ad_contains( 'name="ad_member_no"', $html, 'the form asks for the member number' );
ad_contains( 'name="ad_member_email"', $html, 'the form asks for the address' );
ad_not_contains( 'name="ad_alias"', $html, 'the form no longer asks for a name' );
ad_not_contains( 'Vorname oder Spitzname', $html, 'the wording about a nickname is gone' );
ad_contains( 'mein Vorname aus der Mitgliederverwaltung', $html, 'the consent names where the public name comes from' );
ad_contains( 'Mitgliedsnummer werden dabei nicht öffentlich', $html, 'the consent names the member number as private' );
ad_not_contains( 'Teilnehmer@example.org', $html, 'no participant address in public markup' );
ad_not_contains( $event_record->event_uuid, $html, 'no event UUID in public markup' );
ad_not_contains( 'Vergangener Dienst', $html, 'past event not listed' );
ad_not_contains( 'Nicht sichtbar', $html, 'invisible event not listed' );
ad_contains( 'Geplant', $html, 'event with a cut-off time is selectable' );
$without_source = preg_replace( '/name="source_url" value="[^"]*"/', 'name="source_url" value=""', $html );
ad_not_contains( 'page_id=', $without_source, 'no page id outside the source url field' );
ad_not_contains( '_ad_', $html, 'no internal meta keys in markup' );
ad_not_contains( 'token', $html, 'no token in markup' );

/* ---------------------------------------------------------------- 3b */
/* Both empty states of the public page, without touching the data.
 *
 * A message that only appears when a table is empty cannot be reached by
 * writing to the tables: the run would have to take the work duties of
 * whoever is using the installation offline and put them back, and a run that
 * dies half way through leaves the data broken. So the one SELECT that fills a
 * state is answered with no rows instead. Nothing is written, and the filter is
 * removed again right away, which the control at the end proves.
 */
echo "[3b] Both empty states of the public page\n";

/**
 * Returns a query filter that makes one table of the plugin look empty.
 *
 * The condition goes in front of the WHERE clause rather than at the end,
 * because a query may end in a LIMIT, where an appended AND would not parse.
 *
 * @param string $table Table name without prefix.
 * @return callable Filter for the `query` action.
 */
function ad_leeren_filter( $table ) {
	return function ( $sql ) use ( $table ) {
		if ( false !== strpos( $sql, $table ) && preg_match( '/\bWHERE\b/i', $sql ) ) {
			return preg_replace( '/\bWHERE\b/i', 'WHERE 1=0 AND', $sql, 1 );
		}
		return $sql;
	};
}

/**
 * Renders a shortcode while one table of the plugin looks empty.
 *
 * @param string        $table  Table name without prefix.
 * @param callable|null $render Renderer to call; the ride page by default.
 * @return string Rendered page.
 */
function ad_render_with_empty( $table, $render = null ) {
	$filter = ad_leeren_filter( $table );
	add_filter( 'query', $filter );
	$html = $render
		? call_user_func( $render )
		: ( new AD_Public( new AD_Repository() ) )->render_shortcode();
	remove_filter( 'query', $filter );
	return $html;
}

$ohne_dienste = ad_render_with_empty( AD_Schema::events_table() );
ad_contains( 'steht kein Arbeitsdienst an', $ohne_dienste, 'without a work duty the page says so' );
ad_not_contains( 'ad-list-heading', $ohne_dienste, 'without a work duty there is no empty list' );
ad_not_contains( 'ad_submit_ride', $ohne_dienste, 'without a work duty there is no form' );
ad_contains( 'Eintrag anlegen', $ohne_dienste, 'the link to the form stays in place' );
// Counted and not read out: a check that looks for a wording only proves that
// this wording is absent. The old state carried a second message in the list
// that named work duties which did not exist, and the number of messages is
// what actually has to be one.
ad_ok( 1 === substr_count( $ohne_dienste, 'class="ad-empty"' ), 'exactly one message without a work duty', substr_count( $ohne_dienste, 'class="ad-empty"' ) . ' messages' );

$ohne_fahrten = ad_render_with_empty( AD_Schema::rides_table() );
ad_contains( 'hat sich für die anstehenden', $ohne_fahrten, 'with a work duty but no entry the page says so' );
ad_contains( 'ad-list-heading', $ohne_fahrten, 'with a work duty the list is still there' );
ad_not_contains( 'steht kein Arbeitsdienst an', $ohne_fahrten, 'the message about missing work duties stays away' );
ad_contains( 'ad_submit_ride', $ohne_fahrten, 'with a work duty the form is still there' );
ad_contains( $event_ref, $ohne_fahrten, 'the work duty is still selectable' );
ad_ok( 1 === substr_count( $ohne_fahrten, 'class="ad-empty"' ), 'exactly one message without an entry', substr_count( $ohne_fahrten, 'class="ad-empty"' ) . ' messages' );

$wieder = $ad_public->render_shortcode();
ad_contains( $event_record->title, $wieder, 'the work duties are back once the filter is gone' );
// The pages cannot be compared as a whole: the form carries a nonce and the
// second it was started, so two renders a second apart differ by design. The
// number of entries is the part that must not move.
ad_ok(
	substr_count( $html, '<article class="ad-ride">' ) === substr_count( $wieder, '<article class="ad-ride">' ),
	'every entry is still there after both renders',
	substr_count( $html, '<article class="ad-ride">' ) . ' -> ' . substr_count( $wieder, '<article class="ad-ride">' )
);

/* ----------------------------------------------------------------- 3c */
/* The list of work duties behind [arbeitsdienste].
 *
 * Read-only in the same sense as [3b]: the empty state is reached with the
 * `query` filter rather than by taking the work duties offline. The duties that
 * the ordering and the wording are shown with are the run's own, and are
 * removed again before the counts are taken, so the counts describe the duties
 * of the installation and nothing else.
 */
echo "[3c] The list of work duties\n";

ad_ok( shortcode_exists( 'arbeitsdienste' ), 'the shortcode is registered' );

// A duty of this section carries every value the list is asked to show, so the
// wording below does not depend on what an earlier section left in the database.
$voll_event = ad_make_event(
	'Dienst mit Angaben',
	$soon,
	'08:00',
	true,
	array(
		'group_name'     => 'Gartenpflege Nord',
		'demand'         => 8,
		'duration_hours' => 4,
		'description'    => "Bitte festes Schuhwerk mitbringen.\nHandschuhe sind vorhanden.",
	)
);
$voll = $ad_repo->get_event( $voll_event );

$dienste      = new AD_Public_Events( new AD_Repository() );
$dienste_html = $dienste->render_shortcode();

ad_contains( 'id="ad-dienste"', $dienste_html, 'the list has a heading with an anchor' );
ad_contains( 'Kommende Arbeitsdienste', $dienste_html, 'the list says what it lists' );
ad_ok(
	substr_count( $dienste_html, '<table class="ad-event-data">' ) === substr_count( $dienste_html, '<article class="ad-event-card"' )
		&& substr_count( $dienste_html, '<table class="ad-event-data">' ) > 0,
	'every card holds exactly one table of details',
	substr_count( $dienste_html, '<article class="ad-event-card"' ) . ' cards, ' . substr_count( $dienste_html, '<table class="ad-event-data">' ) . ' tables'
);
ad_contains( '<th scope="row">Datum</th>', $dienste_html, 'the fields stand as row headers' );

// The date is built from the translation files of the site, not from the date
// format of PHP, so the weekday reads the same on every server.
global $wp_locale;
$datum     = DateTimeImmutable::createFromFormat( '!Y-m-d', $voll->event_date, wp_timezone() );
$wochentag  = $wp_locale->get_weekday( (int) $datum->format( 'w' ) );
$erwartet   = $wochentag . ', den ' . wp_date( get_option( 'date_format' ), $datum->getTimestamp(), wp_timezone() );
ad_contains( 'Datum ' . $erwartet, ad_text_of( $dienste_html ), 'the date reads weekday, den, then the date format of the site' );

// The weekday must come from the translation files and not from the locale of
// the server. The container happens to run a German locale, so the difference
// only shows when the process is switched to the C locale a plain server has.
$locale_vorher = setlocale( LC_TIME, '0' );
setlocale( LC_TIME, 'C' );
$c_text = ad_text_of( $dienste->render_shortcode() );
setlocale( LC_TIME, $locale_vorher );
ad_contains( $wochentag, $c_text, 'the weekday stays German on a server with the C locale' );
ad_not_contains( 'Monday', $c_text, 'no weekday of the server locale leaks in' );

// Without the stylesheet the cards are unframed blocks of text.
ad_ok( wp_style_is( 'arbeitsdienste-public', 'enqueued' ), 'the list brings the stylesheet with it' );

// The wording of a number is checked with a letter behind it that must not
// follow. Without it the check for the singular would also pass on "Personen".
$dienste_text = ad_text_of( $dienste_html );
ad_ok( 1 === preg_match( '/Bedarf 8 Personen(?![a-zäöüß])/u', $dienste_text ), 'the head count reads as eight persons' );
ad_ok( 1 === preg_match( '/Dauer 4 Stunden(?![a-zäöüß])/u', $dienste_text ), 'the duration reads as four hours' );
ad_contains( 'Gruppe Gartenpflege Nord', $dienste_text, 'the group stands in its own row' );

$einzel_event = ad_make_event( 'Einzelwerte', $soon, '', true, array( 'demand' => 1, 'duration_hours' => 1 ) );
$einzel_text  = ad_text_of( $dienste->render_shortcode() );
ad_ok( 1 === preg_match( '/Bedarf 1 Person(?![a-zäöüß])/u', $einzel_text ), 'one person is one person, not persons' );
ad_ok( 1 === preg_match( '/Dauer 1 Stunde(?![a-zäöüß])/u', $einzel_text ), 'one hour is one hour, not hours' );

// A field the club left empty has no row at all. "0 Personen" would be read as a
// claim about the duty, so the row is left out rather than filled with a zero.
$leer_karte = ad_card_of( $dienste->render_shortcode(), 'Dienst ohne Angaben' );
ad_ok( '' !== $leer_karte, 'the duty without details has a card of its own' );
ad_not_contains( '<th scope="row">Bedarf</th>', $leer_karte, 'no head count row without a number' );
ad_not_contains( 'Dauer', $leer_karte, 'no duration row without a number' );
ad_not_contains( 'Gruppe', $leer_karte, 'no group row without a text' );
ad_not_contains( 'Beschreibung', $leer_karte, 'no description row without a text' );
ad_not_contains( 'Beginn', $leer_karte, 'no start row without a time' );
ad_contains( 'Datum', $leer_karte, 'the date is there even when nothing else is' );

$null_event = ad_make_event(
	'Ausdruecklich ohne Zahl',
	$soon,
	'',
	true,
	array( 'group_name' => '', 'description' => '', 'demand' => 0, 'duration_hours' => 0 )
);
$null_karte = ad_card_of( $dienste->render_shortcode(), 'Ausdruecklich ohne Zahl' );
ad_ok( '' !== $null_karte, 'the duty with zeroes has a card of its own' );
ad_not_contains( '<th scope="row">Bedarf</th>', $null_karte, 'a head count of zero states nothing' );
ad_not_contains( 'Dauer', $null_karte, 'a duration of zero states nothing' );
ad_not_contains( '0 ', $null_karte, 'no zero is shown in the card' );

$beginn_karte = ad_card_of( $dienste->render_shortcode(), 'Dienst mit Angaben' );
ad_contains( 'Beginn', $beginn_karte, 'a duty with a time has a start row' );
ad_contains( '<br />', $beginn_karte, 'the line break in the description stays a line break' );

// Markup typed into the description reaches the page as the text that was typed.
// The store is not the place that strips it, the renderer is.
$markup_event = ad_make_event( 'Mit Markup', $soon, '', true, array( 'description' => '<b>fett</b> & mehr' ) );
$markup_html  = $dienste->render_shortcode();
$markup_karte = ad_card_of( $markup_html, 'Mit Markup' );
ad_ok( '' !== $markup_karte, 'the duty with markup has a card of its own' );
ad_not_contains( '<b>', $markup_karte, 'no markup from the description reaches the page' );
ad_contains( '&lt;b&gt;fett&lt;/b&gt;', $markup_karte, 'the markup is shown as the text that was typed' );

// Within one day the start time decides, and a duty without a time has no place
// in the order of the day, so it stands last.
$order_tag    = 'Sortierprobe';
$sort_tag     = current_datetime()->modify( '+20 days' )->format( 'Y-m-d' );
$spaeter_tag  = current_datetime()->modify( '+21 days' )->format( 'Y-m-d' );
$sort_ids     = array(
	ad_make_event( $order_tag . ' spaet', $sort_tag, '16:00' ),
	ad_make_event( $order_tag . ' frueh', $sort_tag, '07:00' ),
	ad_make_event( $order_tag . ' ganztags', $sort_tag ),
	ad_make_event( $order_tag . ' naechster tag', $spaeter_tag, '07:00' ),
);
$sort_html      = $dienste->render_shortcode();
$sort_positionen = array();
$sort_fehlt     = false;
foreach ( $sort_ids as $sort_id ) {
	$sort_titel  = $ad_repo->get_event( $sort_id )->title;
	$sort_pos    = strpos( $sort_html, '<h3 class="ad-event-title">' . esc_html( $sort_titel ) . '</h3>' );
	$sort_fehlt  = $sort_fehlt || false === $sort_pos;
	$sort_positionen[ false === $sort_pos ? PHP_INT_MAX : $sort_pos ] = $sort_titel;
}
ksort( $sort_positionen );
ad_ok( ! $sort_fehlt, 'every duty of the ordering probe is on the list' );
$sort_titel = array_map(
	function ( $titel ) use ( $order_tag ) {
		return substr( $titel, strlen( $order_tag ) + 1 );
	},
	array_values( $sort_positionen )
);
ad_ok(
	array( 'frueh', 'spaet', 'ganztags', 'naechster tag' ) === $sort_titel,
	'the duties come by day, and within the day by start time with the day-long one last',
	implode( ',', $sort_titel )
);
foreach ( $sort_ids as $sort_id ) {
	$ad_repo->delete_event( $sort_id );
}

// Past and unpublished duties are not part of what is coming up. The two duties
// from [2] serve, so no duty has to be taken offline for this.
$dienste_html = $dienste->render_shortcode();
ad_not_contains( 'Vergangener Dienst', $dienste_html, 'a past duty is not listed' );
ad_not_contains( 'Nicht sichtbar', $dienste_html, 'a duty that is not public is not listed' );
ad_not_contains( '<script', $dienste_html, 'the list needs no script' );

$erwartete_karten = count( $ad_repo->get_active_events() );
ad_ok(
	$erwartete_karten === substr_count( $dienste_html, '<article class="ad-event-card"' ),
	'one card for every upcoming public duty',
	$erwartete_karten . ' expected, ' . substr_count( $dienste_html, '<article class="ad-event-card"' ) . ' shown'
);

$ohne_dienste_liste = ad_render_with_empty( AD_Schema::events_table(), array( $dienste, 'render_shortcode' ) );
ad_ok( 1 === substr_count( $ohne_dienste_liste, 'class="ad-empty"' ), 'exactly one message when no duty is coming up', substr_count( $ohne_dienste_liste, 'class="ad-empty"' ) . ' messages' );
ad_not_contains( '<article', $ohne_dienste_liste, 'no card when no duty is coming up' );
ad_contains( 'Kommende Arbeitsdienste', $ohne_dienste_liste, 'the heading stays, so the page is not blank' );

$wieder_dienste = $dienste->render_shortcode();
ad_contains( 'Dienst mit Angaben', $wieder_dienste, 'the duties are back once the filter is gone' );
ad_ok(
	substr_count( $dienste_html, '<article class="ad-event-card"' ) === substr_count( $wieder_dienste, '<article class="ad-event-card"' ),
	'every card is still there after the empty render',
	substr_count( $dienste_html, '<article class="ad-event-card"' ) . ' -> ' . substr_count( $wieder_dienste, '<article class="ad-event-card"' )
);

/* ----------------------------------------------------------------- 3d */
/* The registration form under a work duty.
 *
 * The button is the whole of what a member sees first, and the form behind it
 * asks for two values. What the page must not do is ask for a name: it is in the
 * member administration, and a name typed a second time is a name that can be
 * typed differently.
 */
echo "[3d] The registration form under a work duty\n";

$offen_event = ad_make_event( 'Anmeldung offen', $soon, '08:00', true, array( 'demand' => 4 ) );
ad_register( $offen_event, ad_member_id( 'sucher' ) );
$offen_ref     = $ad_repo->get_event( $offen_event )->public_ref;
$offen_karte   = ad_card_of( $dienste->render_shortcode(), 'Anmeldung offen' );
$offen_ohne    = ad_card_of( $dienste->render_shortcode(), 'Ausdruecklich ohne Zahl' );

ad_contains( '<details class="ad-signup">', $offen_karte, 'a duty with free places carries a form behind a details element' );
ad_contains( '>Eintragen<', $offen_karte, 'the control that opens the form says Eintragen' );
ad_contains( 'verbindlich anmelden', $offen_karte, 'the button that sends the form says what it does' );
ad_contains( 'name="action" value="ad_register_member"', $offen_karte, 'the form posts to the registration endpoint' );
ad_contains( 'name="ad_event_ref" value="' . esc_attr( $offen_ref ) . '"', $offen_karte, 'the duty travels by its public reference' );
ad_contains( 'name="ad_register_nonce"', $offen_karte, 'the form carries a nonce' );
ad_contains( 'name="ad_website"', $offen_karte, 'the form carries a honeypot' );
ad_contains( 'name="form_started_at"', $offen_karte, 'the form carries its own start time' );
ad_contains( 'Mitgliedsnummer', $offen_karte, 'the first field is the member number' );
ad_contains( 'name="ad_member_no"', $offen_karte, 'the member number has a name of its own' );
ad_contains( 'name="ad_member_email"', $offen_karte, 'the address has a name of its own' );
ad_not_contains( 'name="ad_first_name"', $offen_karte, 'the first name must not be asked for' );
ad_not_contains( 'name="ad_last_name"', $offen_karte, 'the last name must not be asked for' );
ad_ok( '' !== get_privacy_policy_url() ? false !== strpos( $offen_karte, esc_url( get_privacy_policy_url() ) ) : true, 'the form links to the privacy policy if the site has one' );

// The free places are the one row that is always there, because a page that
// could not say a duty is full would also not be able to say it is not.
ad_contains( '<th scope="row">Verfügbare freie Plätze</th>', $offen_karte, 'every duty states its free places' );
ad_contains( '<th scope="row">Verfügbare freie Plätze</th>', $offen_ohne, 'a duty without a demand states them too' );
ad_contains( 'Verfügbare freie Plätze 3', ad_text_of( $offen_karte ), 'four places minus one registration is three' );
ad_contains( 'Verfügbare freie Plätze 0', ad_text_of( $offen_ohne ), 'a duty without a demand has none free' );

// A full duty and a duty without a demand are two different facts and get two
// different sentences. "Ausgebucht" would be a claim about the second that is
// not true.
$voll2_event = ad_make_event( 'Anmeldung voll', $soon, '', true, array( 'demand' => 1 ) );
ad_register( $voll2_event, ad_member_id( 'anbieter' ) );
$voll2_karte = ad_card_of( $dienste->render_shortcode(), 'Anmeldung voll' );
ad_contains( 'Dieser Arbeitsdienst ist vollständig belegt.', ad_text_of( $voll2_karte ), 'a full duty says it is full' );
ad_not_contains( '<details class="ad-signup">', $voll2_karte, 'a full duty has no form at all' );
ad_contains( 'kein Bedarf eingetragen', ad_text_of( $offen_ohne ), 'a duty without a demand says so in its own words' );
ad_not_contains( 'vollständig belegt', ad_text_of( $offen_ohne ), 'a duty without a demand is not called full' );
ad_not_contains( '<details class="ad-signup">', $offen_ohne, 'a duty without a demand has no form at all' );

// A member who is already signed in sees the same form as everybody else. There
// is no state in which the page tells one visitor that they are already in,
// because the page cannot know who is reading it. Only the free places change.
$bereits = ad_make_event( 'Anmeldung bereits drin', $soon, '', true, array( 'demand' => 3 ) );
ad_register( $bereits, ad_member_id( 'teilnehmer' ) );
$bereits_karte = ad_card_of( $dienste->render_shortcode(), 'Anmeldung bereits drin' );
ad_ok(
	1 === substr_count( $bereits_karte, '<details class="ad-signup">' ) && 1 === substr_count( $bereits_karte, 'name="ad_member_no"' ),
	'a duty somebody is already signed in for still offers exactly one form',
	substr_count( $bereits_karte, '<details class="ad-signup">' ) . ' forms'
);
ad_contains( 'Verfügbare freie Plätze 2', ad_text_of( $bereits_karte ), 'and its free places are one lower' );
ad_not_contains( 'Teilnehmer', $bereits_karte, 'and it does not say who is in' );

// An address that belongs to a member must not appear anywhere in the markup.
$mitglieder_namen = array( 'Teilnehmer', 'Anbieter', 'Sucher', 'teilnehmer@example.org', 'sucher@example.org' );
$gefunden         = array();
foreach ( $mitglieder_namen as $name ) {
	if ( false !== strpos( $dienste_html, $name ) ) {
		$gefunden[] = $name;
	}
}
ad_ok( empty( $gefunden ), 'no name and no address of a member reaches the public page', implode( ', ', $gefunden ) );

// The notice of a refused registration is printed once, at the top, and the
// page it lands on is the page the form was sent from.
$_GET = array( 'ad_notice' => 'duty_full' );
ad_contains( 'keine freien Plätze', $dienste->render_shortcode(), 'a refusal is explained on the list' );
$_GET = array( 'ad_notice' => 'registered' );
ad_contains( 'Abmeldelink', $dienste->render_shortcode(), 'a success names the e-mail that is on its way' );
$_GET = array( 'ad_notice' => 'gibtesnicht' );
ad_not_contains( 'ad-notice', $dienste->render_shortcode(), 'an unknown notice prints nothing' );
$_GET = array();

$ad_repo->delete_event( $voll2_event );
$ad_repo->delete_event( $bereits );
$ad_repo->delete_event( $offen_event );

/* ------------------------------------------------------------------ 4 */
echo "[4] Submission with a valid member pair\n";
ad_mail_reset();
list( $location ) = ad_call( array( $ad_actions, 'submit_ride' ), ad_submission_post() );
ad_ok( 'published' === ad_notice_of( $location ), 'submission redirects with published notice', (string) $location );

$ride    = ad_newest_ride();
$ride_id = $ride ? $ride->id : 0;
ad_ok( $ride_id > 0, 'ride created' );
ad_ok( AD_RIDE_STATUS_PUBLISHED === $ride->status, 'ride is published at once', (string) $ride->status );
ad_ok( (int) $ride->member_id === (int) $teilnehmer->id, 'the ride points at the member the form named', $ride->member_id . ' vs ' . $teilnehmer->id );
ad_ok( AD_CONSENT_VERSION === $ride->consent_version, 'consent recorded' );
ad_ok( '' !== $ride->public_ref, 'ride reference created' );
$ride_ref = $ride->public_ref;
ad_ok( '' !== $ride->confirmed_at, 'the entry carries the time it was entered' );
ad_ok( '' !== $ride->delete_hash, 'the deletion token is stored as hash' );
ad_ok( 1 === count( $ad_repo->get_published_rides( $event_id ) ), 'the new entry is public right away' );

ad_ok( 1 === count( $GLOBALS['ad_mail'] ), 'exactly one mail sent', wp_json_encode( ad_mail_recipients() ) );
$entry_mail = ad_last_mail();
ad_ok( 'teilnehmer@example.org' === $entry_mail['to'], 'mail sent to the member the form named', $entry_mail['to'] );
ad_ok( false !== strpos( (string) $entry_mail['subject'], 'Deine Fahrgemeinschaft ist eingetragen' ), 'subject names the entry', (string) $entry_mail['subject'] );
$body = ad_mail_bodies();
ad_contains( 'steht in der Liste', $body, 'the mail says the entry is in the list' );
// The greeting names the member with both names. The member row cannot be
// written without a first name and without a last name, so the greeting is not a
// case that may come out half-empty: it is built from the two names and it goes
// out whole or not at all.
ad_contains( 'Hallo Teilnehmer Probe,', $body, 'the mail greets the member with both names' );
ad_contains( 'es ist nichts mehr zu bestätigen', $body, 'the mail says that nothing is left to confirm' );
// One link, and it is the way out. A mail that carried a link into a private
// state would have to be counted here twice: once for the link and once for the
// state it leads to, and the state is gone.
$links = ad_extract_links( $body );
ad_ok( 1 === count( $links ), 'the mail carries exactly one link', wp_json_encode( array_keys( $links ) ) );
ad_ok( isset( $links['delete'] ), 'and it is the deletion link', wp_json_encode( array_keys( $links ) ) );
$delete_url = isset( $links['delete'] ) ? $links['delete'] : '';

$GLOBALS['ad_state']['ride_id']   = $ride_id;
$GLOBALS['ad_state']['ride_ref']  = $ride_ref;
$GLOBALS['ad_state']['delete_url'] = $delete_url;
$GLOBALS['ad_state']['page_id']   = $page_id;

/* ------------------------------------------------------------------ 5 */
echo "[5] Token landing page (GET must not delete)\n";
$parts = array();
parse_str( (string) wp_parse_url( $delete_url, PHP_URL_QUERY ), $parts );
ad_ok( 'view' === $parts['ad_ride_action'] && 'delete' === $parts['intent'], 'the link uses the view intent for a deletion' );

list( $html, $err ) = ad_render_action_page( $parts );
ad_ok( '' !== $html, 'standalone page rendered', $err );
ad_not_contains( 'Fatal error', $html, 'no fatal error on token page' );
ad_not_contains( 'Warning:', $html, 'no PHP warning on token page' );
ad_contains( 'Fahrgemeinschaft löschen', $html, 'delete page heading' );
ad_contains( 'Teilnehmer', $html, 'delete page shows the first name of the member' );
ad_contains( '00100', $html, 'delete page shows the member number' );
ad_not_contains( 'teilnehmer@example.org', $html, 'token page hides the address' );
ad_contains( 'name="token_nonce"', $html, 'token form carries its verifier' );
ad_contains( 'name="intent" value="delete"', $html, 'token form carries the intent' );
ad_ok( AD_RIDE_STATUS_PUBLISHED === $ad_repo->get_ride( $ride_id )->status, 'GET did not change the status' );
ad_ok( null !== $ad_repo->get_ride( $ride_id ), 'and it did not delete the entry' );

list( $bad_html ) = ad_render_action_page(
	array(
		'ad_ride_action' => 'view',
		'ride_ref'       => $ride_ref,
		'intent'         => 'delete',
		'token'          => 'not-a-real-token',
	)
);
ad_contains( 'Link nicht gültig', $bad_html, 'invalid token page' );

// The two intents of the state that is gone, sent with the token of this very
// entry, so the refusal cannot come from the token: only the intent is refused,
// and that is what is checked.
foreach ( array( 'confirm', 'discard' ) as $entfernter_intent ) {
	list( $entfernte_html ) = ad_render_action_page(
		array(
			'ad_ride_action' => 'view',
			'ride_ref'       => $ride_ref,
			'intent'         => $entfernter_intent,
			'token'          => $parts['token'],
		)
	);
	ad_contains( 'Link nicht gültig', $entfernte_html, "the intent {$entfernter_intent} no longer exists" );
}

/* ------------------------------------------------------------------ 6 */
echo "[6] The one mail of an entry that is public\n";
$body = ad_mail_bodies();
ad_contains( 'Art: Ich biete', $body, 'the mail names the kind of entry' );
ad_contains( 'Vorname: Teilnehmer', $body, 'the mail names the first name among the public entries' );
ad_contains( 'Abfahrtsbereich: ', $body, 'the mail names the pickup area the member gave' );
ad_contains( 'Du kannst deine Eintragung löschen, wenn du diesen Link aufrufst:', $body, 'the deletion link is announced' );
ad_contains( 'Achtung: Beim endgültigen Löschen erfolgt keine weitere Rückfrage.', $body, 'the mail says the deletion is final' );
ad_contains( 'Ist der Arbeitsdienst vorbei, wird dein Eintrag automatisch aus der öffentlichen Anzeige entfernt.', $body, 'exact required sentence present' );
ad_not_contains( 'vorgemerkt', $body, 'the mail never calls the entry a pre-registration' );
ad_not_contains( 'Bestätigung', $body, 'the mail asks for no confirmation any more' );

$html = $ad_public->render_shortcode();
ad_contains( 'Teilnehmer', $html, 'published ride is listed under the first name of the member' );
ad_not_contains( 'teilnehmer@example.org', $html, 'published list hides the address' );
ad_not_contains( $event_record->event_uuid, $html, 'no event UUID in the published list' );
ad_not_contains( 'ad_arbeitsdienst=', $html, 'no ride permalink in the published list' );
ad_not_contains( 'ad_arbeitsdienst=', $html, 'no event permalink in the published list' );

echo "[6b] The removed intents are refused on the POST path too\n";
// The landing page refuses an unknown intent. This walks the other way round: a
// request that names one of the two removed intents together with the token of
// the entry and a verifier that fits that intent exactly. Every value is right
// except the one under test, so a refusal can only come from the intent.
foreach ( array( 'confirm', 'discard' ) as $entfernter_intent ) {
	$entfernte_nonce = hash_hmac( 'sha256', $entfernter_intent . '|' . $parts['token'], wp_salt( 'nonce' ) );
	list( $location ) = ad_call(
		array( $ad_actions, 'process_ride_token' ),
		array(
			'action'      => 'ad_process_ride_token',
			'ride_ref'    => $ride_ref,
			'intent'      => $entfernter_intent,
			'token'       => $parts['token'],
			'token_nonce' => $entfernte_nonce,
			'source_url'  => home_url( '/arbeitsdienste/' ),
		)
	);
	ad_ok( 'invalid_token' === ad_notice_of( $location ), "posting intent {$entfernter_intent} is refused", (string) $location );
}
ad_ok( null !== $ad_repo->get_ride( $ride_id ), 'and the entry is still there after both' );
ad_ok( AD_RIDE_STATUS_PUBLISHED === $ad_repo->get_ride( $ride_id )->status, 'and still published' );
/* ------------------------------------------------------------------ 7 */
echo "[7] Contact requests\n";
ad_mail_reset();
list( $location ) = ad_call(
	array( $ad_actions, 'contact_ride' ),
	array(
		'action'                 => 'ad_contact_ride',
		'ride_ref'               => $ride_ref,
		'ad_contact_member_no'   => '00300',
		'ad_contact_email'       => 'fremd@example.com',
		'ad_website'             => '',
		'form_started_at'        => (string) ( time() - 30 ),
		'source_url'             => home_url( '/arbeitsdienste/' ),
		'ad_contact_nonce'       => wp_create_nonce( 'ad_contact_ride' ),
	)
);
ad_ok( 'contact_received' === ad_notice_of( $location ), 'neutral answer for a right number with a foreign address', (string) $location );
ad_ok( 0 === count( $GLOBALS['ad_mail'] ), 'no mail for an address of no member', wp_json_encode( ad_mail_recipients() ) );

// Two real values that do not belong together. Every one of the cases around it
// would end the same way if only the address were looked at, so this is the
// case that shows the form asks a pair and not an address.
list( $location ) = ad_call(
	array( $ad_actions, 'contact_ride' ),
	array(
		'action'                 => 'ad_contact_ride',
		'ride_ref'               => $ride_ref,
		'ad_contact_member_no'   => '00300',
		'ad_contact_email'       => 'anbieter@example.org',
		'ad_website'             => '',
		'form_started_at'        => (string) ( time() - 30 ),
		'source_url'             => home_url( '/arbeitsdienste/' ),
		'ad_contact_nonce'       => wp_create_nonce( 'ad_contact_ride' ),
	)
);
ad_ok( 'contact_received' === ad_notice_of( $location ), 'a pair of two real members of different people is refused', (string) $location );
ad_ok( 0 === count( $GLOBALS['ad_mail'] ), 'and sends nothing', wp_json_encode( ad_mail_recipients() ) );

list( $location ) = ad_call(
	array( $ad_actions, 'contact_ride' ),
	array(
		'action'                 => 'ad_contact_ride',
		'ride_ref'               => $ride_ref,
		'ad_contact_member_no'   => '00300',
		'ad_contact_email'       => 'sucher@example.org',
		'ad_website'             => '',
		'form_started_at'        => (string) ( time() - 30 ),
		'source_url'             => home_url( '/arbeitsdienste/' ),
		'ad_contact_nonce'       => wp_create_nonce( 'ad_contact_ride' ),
	)
);
ad_ok( 'contact_received' === ad_notice_of( $location ), 'participant request accepted' );
ad_ok( 2 === count( $GLOBALS['ad_mail'] ), 'creator and requester notified', wp_json_encode( ad_mail_recipients() ) );
$body = ad_mail_bodies();
ad_contains( 'Wir haben das Mitglied benachrichtigt, das die Fahrgemeinschaft angeboten hat.', $body, 'exact required sentence present' );
ad_contains( 'Reply-To: sucher@example.org', implode( "\n", array_map( function ( $m ) { return implode( "\n", (array) $m['headers'] ); }, $GLOBALS['ad_mail'] ) ), 'reply-to set' );
// Both sides are greeted by both names. The one asking is named in the member
// list as well, and until version 1.15.0 the two greetings carried the first
// name alone.
ad_contains( 'Hallo Sucher Probe,', $body, 'the asking member is greeted with both names' );
ad_contains( 'Hallo Teilnehmer Probe,', $body, 'the member who offered the ride is greeted with both names' );

echo "[7b] Creator as requester and honeypot stay neutral\n";
ad_mail_reset();
list( $location ) = ad_call(
	array( $ad_actions, 'contact_ride' ),
	array(
		'action'                 => 'ad_contact_ride',
		'ride_ref'               => $ride_ref,
		'ad_contact_member_no'   => '00200',
		'ad_contact_email'       => 'anbieter@example.org',
		'ad_website'             => 'https://spam.example',
		'form_started_at'        => (string) ( time() - 30 ),
		'source_url'             => home_url( '/arbeitsdienste/' ),
		'ad_contact_nonce'       => wp_create_nonce( 'ad_contact_ride' ),
	)
);
ad_ok( 'contact_received' === ad_notice_of( $location ), 'honeypot answer is identical' );
ad_ok( 0 === count( $GLOBALS['ad_mail'] ), 'honeypot sends nothing' );

/* ------------------------------------------------------------------ 8 */
echo "[8] Self-service deletion\n";
$parts = array();
parse_str( (string) wp_parse_url( $GLOBALS['ad_state']['delete_url'], PHP_URL_QUERY ), $parts );
list( $html ) = ad_render_action_page( $parts );
ad_contains( 'löschen', $html, 'delete page rendered' );
ad_ok( AD_RIDE_STATUS_PUBLISHED === $ad_repo->get_ride( $ride_id )->status, 'GET does not delete' );

list( $location ) = ad_call(
	array( $ad_actions, 'process_ride_token' ),
	array(
		'action'      => 'ad_process_ride_token',
		'ride_ref'    => $ride_ref,
		'intent'      => 'delete',
		'token'       => $parts['token'],
		'token_nonce' => hash_hmac( 'sha256', 'delete|' . $parts['token'], wp_salt( 'nonce' ) ),
		'source_url'  => home_url( '/arbeitsdienste/' ),
	)
);
ad_ok( 'deleted' === ad_notice_of( $location ), 'delete succeeds', (string) $location );
ad_ok( null === $ad_repo->get_ride( $ride_id ), 'ride permanently removed' );
ad_ok( 0 === ad_count_rides(), 'no row of the deleted ride is left behind' );

echo "[8b] The same deletion link a second time\n";
// The link of a deleted entry is spent, and a spent link stays spent: a member
// who finds the mail again in a search of two years must not be able to take a
// new entry down with it.
list( $location ) = ad_call(
	array( $ad_actions, 'process_ride_token' ),
	array(
		'action'      => 'ad_process_ride_token',
		'ride_ref'    => $ride_ref,
		'intent'      => 'delete',
		'token'       => $parts['token'],
		'token_nonce' => hash_hmac( 'sha256', 'delete|' . $parts['token'], wp_salt( 'nonce' ) ),
		'source_url'  => home_url( '/arbeitsdienste/' ),
	)
);
ad_ok( 'invalid_token' === ad_notice_of( $location ), 'replay rejected', (string) $location );
ad_ok( null === $ad_repo->get_ride( $ride_id ), 'and it brings nothing back' );

/* ------------------------------------------------------------------ 9 */
echo "[9] A second entry, and the one link of its mail\n";
// The state before publication is gone, so the mail has one link and the entry
// is public without anybody answering anything. What replaces the check that
// the discard link worked is the check that there is no discard link at all: a
// club reading the mail must find one way out and no way in.
ad_mail_reset();
ad_call( array( $ad_actions, 'submit_ride' ), ad_submission_post( array( 'ad_origin' => 'Wegwerf-Bereich' ) ) );
$discard_ride = ad_newest_ride();
$discard_id   = $discard_ride ? $discard_ride->id : 0;
ad_ok( $discard_id > 0, 'the second entry was created' );
ad_ok( AD_RIDE_STATUS_PUBLISHED === $discard_ride->status, 'and it is published at once', (string) $discard_ride->status );
$body  = ad_mail_bodies();
$links = ad_extract_links( $body );
ad_ok( 1 === count( $links ) && isset( $links['delete'] ), 'its mail carries the deletion link and nothing else', wp_json_encode( array_keys( $links ) ) );
ad_not_contains( 'Verwerfungslink', $body, 'no discard link is named' );
ad_not_contains( 'Bestaetigungslink', $body, 'no confirmation link is named' );
ad_contains( 'Wegwerf-Bereich', $ad_public->render_shortcode(), 'the second entry is in the list without anybody answering' );
$ad_repo->delete_ride( $discard_id );
ad_ok( null === $ad_repo->get_ride( $discard_id ), 'the second entry is removed again' );

/* ------------------------------------------------------------------ 10 */
echo "[10] Rejected submissions\n";
// The form asks for a member number and the address that belongs to it, and
// the pickup area is the only free text left. Every refusal below is one of
// those three values, and a refusal for a value that no longer exists would
// test nothing at all.
$cases = array(
	'unknown number'     => array( 'ad_member_no' => '09000' ),
	'address of nobody'  => array( 'ad_member_email' => 'nicht-teilnehmer@example.com' ),
	'invalid address'    => array( 'ad_member_email' => 'keine-mail' ),
	// The number of one member with the address of another: both values are
	// real, and together they name nobody. A form that took the address alone
	// could not refuse this, and a form that took the number alone would publish
	// to the address of the wrong person.
	'mixed pair'         => array( 'ad_member_email' => 'sucher@example.org' ),
	'missing consent'    => array( 'ad_consent' => '0' ),
	'empty number'       => array( 'ad_member_no' => '' ),
	'unknown event'      => array( 'ad_event_ref' => 'gibtesnicht' ),
	'bad mode'           => array( 'ad_mode' => 'egal' ),
	'mail in origin'     => array( 'ad_origin' => 'Max Mustermann (max@example.org)' ),
	'phone in origin'    => array( 'ad_origin' => '0176 12345678' ),
	'address in origin'  => array( 'ad_origin' => 'Hauptstraße 12' ),
	'honeypot'           => array( 'ad_website' => 'x' ),
	'oversized number'   => array( 'ad_member_no' => str_repeat( 'a', 41 ) ),
	'oversized origin'   => array( 'ad_origin' => str_repeat( 'a', 101 ) ),
);

foreach ( $cases as $label => $overrides ) {
	ad_mail_reset();
	$before = ad_count_rides( AD_RIDE_STATUS_PUBLISHED );
	list( $location ) = ad_call( array( $ad_actions, 'submit_ride' ), ad_submission_post( $overrides ) );
	$after = ad_count_rides( AD_RIDE_STATUS_PUBLISHED );
	ad_ok(
		'not_created' === ad_notice_of( $location ) && $before === $after,
		"rejected: {$label}",
		(string) $location
	);
}

list( $location ) = ad_call(
	array( $ad_actions, 'submit_ride' ),
	ad_submission_post( array( 'ad_submit_nonce' => 'invalid' ) )
);
ad_ok( 'form_expired' === ad_notice_of( $location ), 'expired form gets a reload hint', (string) $location );

$stats = ( new AD_Stats() )->get_recent( 1 );
ad_ok( $stats['publish_personal_data'] >= 3, 'personal data rejections counted', (string) $stats['publish_personal_data'] );

echo "[10b] Only form submissions are accepted\n";
$published_before = ad_count_rides( AD_RIDE_STATUS_PUBLISHED );
$die_args       = ad_expect_die( array( $ad_actions, 'submit_ride' ), 'GET' );
ad_ok( is_array( $die_args ) && 405 === (int) $die_args['response'], 'GET on the submit endpoint is refused', wp_json_encode( $die_args ) );

$die_args = ad_expect_die( array( $ad_actions, 'contact_ride' ), 'GET' );
ad_ok( is_array( $die_args ) && 405 === (int) $die_args['response'], 'GET on the contact endpoint is refused', wp_json_encode( $die_args ) );

$die_args = ad_expect_die(
	array( $ad_actions, 'process_ride_token' ),
	'HEAD',
	array(
		'ride_ref' => $ride_ref,
		'intent'   => 'delete',
		'token'    => 'irrelevant',
	)
);
ad_ok( is_array( $die_args ) && 405 === (int) $die_args['response'], 'HEAD on the token endpoint is refused', wp_json_encode( $die_args ) );
ad_ok( $published_before === ad_count_rides( AD_RIDE_STATUS_PUBLISHED ), 'refused requests change nothing' );

/* ------------------------------------------------------------------ 11 */
echo "[11] Rides are read-only for administrators\n";
$admin_event = ad_make_event( 'Admin-Dienst', $soon );
$admin_member = ad_make_member( '00400', 'admin@example.org', 'Admina', 'Probe' );
$admin_ride   = $ad_repo->create_ride(
	array(
		'event_id'  => $admin_event,
		'mode'      => AD_RIDE_MODE_SEARCH,
		'origin'    => 'Warteschlange',
		'member_id' => $admin_member->id,
	)
);
$admin_row = $ad_repo->get_ride( $admin_ride['id'] );
ad_ok( '' !== $admin_row->public_ref, 'every ride gets a reference' );
// One write, three values: status, time and deletion token. A ride that is not
// written as published in the same statement would either be invisible for a
// moment or have no way out.
ad_ok( AD_RIDE_STATUS_PUBLISHED === $admin_row->status, 'a new ride is published at once', (string) $admin_row->status );
ad_ok( '' !== $admin_row->confirmed_at, 'and it carries the time it was entered', (string) $admin_row->confirmed_at );
ad_ok( '' !== $admin_row->delete_hash, 'and it has a deletion token', wp_json_encode( $admin_row->delete_hash ) );
ad_ok( $ad_repo->is_valid_public_ride( $admin_row ), 'a complete new ride is valid in public' );
ad_ok( false === has_action( 'admin_post_ad_save_ride' ), 'no endpoint can change a ride' );
ad_ok( null !== $ad_repo->get_ride_by_reference( $admin_row->public_ref ), 'a ride can be addressed by its reference' );
ad_ok( null === $ad_repo->get_ride_by_reference( 'gibtesnicht' ), 'an unknown reference resolves to nothing' );

// A published ride that loses the member behind it must disappear from the
// public list instead of going out with half a record. A ride with no member is
// not a ride with a missing first name: there would be nothing to write the
// mail to and nobody to name.
$ad_repo->update_ride( $admin_ride['id'], array( 'member_id' => 0 ) );
ad_ok( ! $ad_repo->is_valid_public_ride( $ad_repo->get_ride( $admin_ride['id'] ) ), 'a ride without a member is not public' );
$public_html = $ad_public->render_shortcode();
ad_not_contains( 'Warteschlange', $public_html, 'a ride without a member stays out of the public list' );

// A member that is not there any more is a different case from a ride without a
// member: the ride row is complete and points at a row that is gone. The list
// leaves it out, and the notifier has nothing to send to.
$leer_ride = $ad_repo->create_ride(
	array(
		'event_id'  => $admin_event,
		'mode'      => AD_RIDE_MODE_OFFER,
		'origin'    => 'Geisternummer',
		'member_id' => $admin_member->id,
	)
);
ad_ok( $ad_repo->is_valid_public_ride( $ad_repo->get_ride( $leer_ride['id'] ) ), 'a complete published ride is public even before the member is looked at' );
ad_ok( ! $ad_repo->is_displayable_member( null ), 'no member at all is not displayable' );
$weg = $ad_repo->delete_member( $admin_member->id );
ad_ok( $weg['deleted'], 'the member behind a published ride can be removed', wp_json_encode( $weg ) );
$leer_row = $ad_repo->get_ride( $leer_ride['id'] );
ad_ok( null !== $leer_row, 'the ride itself survives the loss of its member' );
ad_ok( $ad_repo->is_valid_public_ride( $leer_row ), 'the row is still complete' );
ad_ok( ! $ad_repo->is_displayable_member( $ad_repo->get_member( $leer_row ? $leer_row->member_id : 0 ) ), 'but the member behind it is not displayable' );
ad_not_contains( 'Geisternummer', $ad_public->render_shortcode(), 'a ride whose member is gone stays out of the public list' );
ad_ok( ! ( new AD_Mailer( $ad_repo ) )->send_contact_notifications( $leer_ride['id'], ad_member_id( 'sucher' ) )['creator'], 'no creator mail without a member behind the ride' );
$ad_repo->delete_ride( $leer_ride['id'] );

/* ------------------------------------------------------------------ 12 */
echo "[12] Event validation and cascade delete\n";
ad_ok(
	0 === $ad_repo->insert_event(
		array(
			'title'      => 'Kaputter Dienst',
			'event_date' => '2026-13-45',
			'is_active'  => true,
		)
	),
	'an event with an invalid date is never stored'
);
ad_ok(
	0 === $ad_repo->insert_event(
		array(
			'title'      => 'Kaputte Zeit',
			'event_date' => $soon,
			'event_time' => '99:99',
			'is_active'  => true,
		)
	),
	'an event with an invalid time is never stored'
);

$bad_event = ad_make_event( 'Kaputter Dienst', $soon );
ad_ok( 0 === $ad_repo->count_event_registrations( $bad_event ), 'a duty holds no list of addresses of its own any more', (string) $ad_repo->count_event_registrations( $bad_event ) );
ad_ok( ! $ad_repo->update_event( $bad_event, array( 'event_date' => '2026-13-45' ) ), 'an invalid date is not written over a valid one' );
ad_ok( $soon === $ad_repo->get_event( $bad_event )->event_date, 'valid date of a previous save is kept', (string) $ad_repo->get_event( $bad_event )->event_date );
ad_ok( ! $ad_repo->update_event( $bad_event, array( 'is_active' => true, 'event_date' => '' ) ), 'an event cannot be published without a date' );
ad_ok( $ad_repo->update_event( $bad_event, array( 'is_active' => false ) ), 'an event can be withdrawn' );
ad_ok( ! $ad_repo->is_event_active( $bad_event ), 'withdrawn event is no longer offered' );

$cascade_event = ad_make_event( 'Kaskade', $soon );
ad_register( $cascade_event, ad_member_id( 'sucher' ) );
$ad_repo->create_ride(
	array(
		'event_id'  => $cascade_event,
		'mode'      => AD_RIDE_MODE_OFFER,
		'origin'    => 'Innenstadt',
		'member_id' => ad_member_id( 'sucher' ),
	)
);
$cascade_rides = $ad_repo->get_event_ride_ids( $cascade_event );
$cascade_signups = $ad_repo->get_event_registrations( $cascade_event );
ad_ok( 1 === count( $cascade_rides ), 'cascade source found' );
$cascade_result = $ad_repo->delete_event( $cascade_event );
ad_ok( $cascade_result['deleted'] && 1 === $cascade_result['rides'], 'cascade reports what it removed', wp_json_encode( $cascade_result ) );
ad_ok( 1 === (int) $cascade_result['registrations'], 'cascade reports the registrations it removed too', wp_json_encode( $cascade_result ) );
$remaining = 0;
foreach ( $cascade_rides as $cascade_ride ) {
	if ( $ad_repo->get_ride( $cascade_ride ) ) {
		++$remaining;
	}
}
ad_ok( 0 === $remaining, 'deleting an event deletes its rides' );
$left_signups = 0;
foreach ( $cascade_signups as $row ) {
	if ( $ad_repo->get_registration( $row['registration']->id ) ) {
		++$left_signups;
	}
}
ad_ok( 0 === $left_signups, 'deleting an event deletes its registrations' );
ad_ok( null === $ad_repo->get_event( $cascade_event ), 'work duty removed' );
ad_ok( null !== $ad_repo->get_member_by_number( '00300' ), 'the member itself survives the loss of the duty' );

/* ------------------------------------------------------------------ 13 */
echo "[13] Daily cleanup and statistics retention\n";
$abgelaufen = ad_make_member( '00401', 'abgelaufen@example.org', 'Abgelaufen', 'Probe' );
// Two entries, both published and both public: one whose deletion link has run
// out, one whose link is still good. Since the state before publication is gone
// there is no third kind of row the cleanup could delete, which is the point of
// the counter below — it reads how many rows there are and holds the number, so
// a cleanup that took a row with it would be caught here and not by the two
// single-row checks that follow.
$abgelaufen_ride = $ad_repo->create_ride(
	array(
		'event_id'  => $event_id,
		'mode'      => AD_RIDE_MODE_OFFER,
		'origin'    => 'Innenstadt',
		'member_id' => $abgelaufen->id,
	)
);
$expired_ride = $abgelaufen_ride['id'];
$ad_repo->update_ride(
	$expired_ride,
	array(
		'delete_hash'    => hash( 'sha256', 'x' ),
		'delete_expires' => time() - 10,
	)
);
$expired_published = $ad_repo->create_ride(
	array(
		'event_id'  => $event_id,
		'mode'      => AD_RIDE_MODE_OFFER,
		'origin'    => 'Sued',
		'member_id' => $abgelaufen->id,
	)
);
$frische_ride = $expired_published['id'];

$stats_option = (array) get_option( AD_STATS_OPTION, array() );
$old_date     = gmdate( 'Y-m-d', time() - ( AD_STATISTICS_RETENTION_DAYS + 5 ) * DAY_IN_SECONDS );
$stats_option[ $old_date ] = array( 'publish_form_total' => 7 );
$stats_option[ gmdate( 'Y-m-d' ) ] = array( 'publish_form_total' => 1 );
update_option( AD_STATS_OPTION, $stats_option, false );

$fahrten_vorher = ad_count_rides();
$ad_actions->daily_cleanup();
$fahrten_nachher = ad_count_rides();
ad_ok( $fahrten_vorher === $fahrten_nachher, 'the cleanup removes no entry at all', $fahrten_vorher . ' -> ' . $fahrten_nachher );
ad_ok( null !== $ad_repo->get_ride( $expired_ride ), 'the entry whose deletion link ran out is kept' );
$kept_ride = $ad_repo->get_ride( $expired_ride );
ad_ok( '' === $kept_ride->delete_hash && 0 === $kept_ride->delete_expires, 'expired deletion token cleared', wp_json_encode( array( $kept_ride->delete_hash, $kept_ride->delete_expires ) ) );
$frische_row = $ad_repo->get_ride( $frische_ride );
ad_ok( null !== $frische_row && '' !== $frische_row->delete_hash && $frische_row->delete_expires > time(), 'the deletion link that is still good survives', wp_json_encode( $frische_row ? array( $frische_row->delete_hash, $frische_row->delete_expires ) : null ) );
$stats_option = (array) get_option( AD_STATS_OPTION, array() );
ad_ok( ! isset( $stats_option[ $old_date ] ), 'statistics older than the retention period pruned' );
ad_ok( ! empty( get_option( AD_CLEANUP_OPTION ) ), 'cleanup marker written' );

echo "[13b] Cleanup fallback without WP-Cron\n";
delete_option( AD_CLEANUP_OPTION );
do_action( 'admin_init' );
ad_ok( ! empty( get_option( AD_CLEANUP_OPTION ) ), 'admin fallback runs the cleanup' );

/* ------------------------------------------------------------------ 14 */
echo "[14] Privacy export and erasure\n";
$privacy = new AD_Privacy( $ad_repo );
$bulk_event = ad_make_event( 'Datenschutz', $soon, '', true, array( 'demand' => 10 ) );

// The data subject has to be a member, because a registration belongs to a
// member. An address that is not in the member list has no registrations and
// nothing for the exporter to find beyond the rides.
$opfer = ad_make_member( '00900', 'opfer@example.org', 'Opfer', 'Probe' );
$ander = ad_make_member( '00901', 'ander@example.org', 'Ander', 'Probe' );
ad_register( $bulk_event, $opfer->id );
ad_register( $bulk_event, $ander->id );

for ( $i = 0; $i < 25; $i++ ) {
	$bulk = $ad_repo->create_ride(
		array(
			'event_id'  => $bulk_event,
			'mode'      => AD_RIDE_MODE_OFFER,
			'origin'    => 'Innenstadt',
			'member_id' => $opfer->id,
		)
	);
}
ad_ok( 25 === count( $ad_repo->get_event_ride_ids( $bulk_event ) ), 'bulk rides created' );

$export = $privacy->export( 'opfer@example.org', 1 );
ad_ok( ! empty( $export['data'] ), 'export returns data' );
ad_ok( 11 === count( $export['data'] ), 'export page is limited to ten rides plus the registration', (string) count( $export['data'] ) );
$export_all = 0;
$page       = 1;
do {
	$result    = $privacy->export( 'opfer@example.org', $page );
	$export_all += count( $result['data'] );
	++$page;
} while ( ! $result['done'] && $page < 10 );
ad_ok( 26 === $export_all, 'all records exported', (string) $export_all );

$foreign_export = $privacy->export( 'gibtesnicht@example.org', 1 );
ad_ok( empty( $foreign_export['data'] ), 'an address without a member has nothing to export', wp_json_encode( $foreign_export['data'] ) );

// Mirror the WordPress core loop over the eraser.
$page = 1;
do {
	$result = $privacy->erase( 'opfer@example.org', $page );
	++$page;
} while ( ! $result['done'] && $page < 20 );

$left = $ad_repo->get_event_ride_ids( $bulk_event );
ad_ok( 0 === count( $left ), 'all rides of the data subject removed', (string) count( $left ) );
ad_ok( ! $ad_repo->has_registration( $bulk_event, $opfer->id ), 'the registration of the data subject is gone' );
ad_ok( $ad_repo->has_registration( $bulk_event, $ander->id ), 'other registrations untouched' );
ad_ok( null !== $ad_repo->get_member_by_number( '00900' ), 'the member record of the club itself is left alone' );
ad_ok( ! $ad_repo->is_event_participant( $bulk_event, 'opfer@example.org' ), 'an erased member can no longer offer a ride' );

// One address, two members. WordPress hands the exporter and the eraser an
// address and nothing else — the callback signature is fixed by WordPress, and
// the member number cannot be asked for there — so the plugin has to say what it
// does when two people stand behind one mailbox: both of them, and the report
// names the number. Each of these checks would still pass if only the first of
// the two were covered, which is why the count is read out of the report and the
// two first names out of the data, instead of counting rows.
$geteilt_ma  = 'ehepaar@example.org';
$erst_ehe    = ad_make_member( '00910', $geteilt_ma, 'Erst', 'Ehe' );
$zweit_ehe   = ad_make_member( '00911', $geteilt_ma, 'Zweit', 'Ehe' );
$ehe_dienst  = ad_make_event( 'Ehepaar aus dem CLI-Test', $soon, '', true, array( 'demand' => 10 ) );
ad_register( $ehe_dienst, $erst_ehe->id );
ad_register( $ehe_dienst, $zweit_ehe->id );
foreach ( array( $erst_ehe, $zweit_ehe ) as $wer ) {
	$ad_repo->create_ride(
		array(
			'event_id'  => $ehe_dienst,
			'mode'      => AD_RIDE_MODE_OFFER,
			'origin'    => 'Innenstadt',
			'member_id' => $wer->id,
		)
	);
}

$paar_export = $privacy->export( $geteilt_ma, 1 );
$umfang      = '';
$vornamen    = array();
foreach ( $paar_export['data'] as $zeile ) {
	if ( isset( $zeile['item_id'] ) && 'ad-geteilte-adresse' === $zeile['item_id'] ) {
		$umfang = $zeile['data'][0]['value'];
	}
	foreach ( $zeile['data'] as $feld ) {
		if ( __( 'Vorname', 'arbeitsdienste' ) === $feld['name'] ) {
			$vornamen[] = $feld['value'];
		}
	}
}
ad_ok( in_array( 'Erst', $vornamen, true ) && in_array( 'Zweit', $vornamen, true ), 'the export of a shared address holds the rides of both members', implode( ',', $vornamen ) );
ad_ok( false !== strpos( $umfang, '2 Mitgliedern' ), 'and it says how many members the report covers', $umfang );

$paar_erase = $privacy->erase( $geteilt_ma, 1 );
ad_ok( (bool) $paar_erase['items_removed'], 'the erasure of a shared address removes something', wp_json_encode( $paar_erase['messages'] ) );
ad_ok( 0 === count( $ad_repo->get_event_ride_ids( $ehe_dienst ) ), 'and it takes the rides of both members', (string) count( $ad_repo->get_event_ride_ids( $ehe_dienst ) ) );
ad_ok( ! $ad_repo->has_registration( $ehe_dienst, $erst_ehe->id ) && ! $ad_repo->has_registration( $ehe_dienst, $zweit_ehe->id ), 'and the registrations of both', '' );
ad_ok( null !== $ad_repo->get_member_by_number( '00910' ) && null !== $ad_repo->get_member_by_number( '00911' ), 'while the member records of the club are left alone', '' );
ad_ok( false !== strpos( implode( ' ', $paar_erase['messages'] ), '2 Mitgliedern' ), 'and the report names the number of members as well', implode( ' / ', $paar_erase['messages'] ) );

/* ------------------------------------------------------------------ 15 */
echo "[15] HTTPS enforcement\n";
$_SERVER['HTTPS'] = '';
$_GET             = array();
$GLOBALS['post']  = get_post( $page_id );
setup_postdata( $GLOBALS['post'] );
$location = null;
$catcher  = function ( $url, $status ) {
	throw new AD_Redirect( (string) $url, (int) $status );
};
add_filter( 'wp_redirect', $catcher, 10, 2 );
try {
	$ad_actions->maybe_require_https();
} catch ( AD_Redirect $redirect ) {
	$location = $redirect->location;
}
remove_filter( 'wp_redirect', $catcher, 10 );
ad_ok( is_string( $location ) && 0 === strpos( $location, 'https://' ), 'public page redirects to HTTPS', (string) $location );

// A site that is not configured for HTTPS has no secure variant to redirect
// to. Upgrading the request there would break the page, so nothing happens and
// the administrator is warned instead.
$https_home = get_option( 'home' );
update_option( 'home', 'http://localhost:8443' );
$_SERVER['HTTPS'] = '';
$location          = null;
add_filter( 'wp_redirect', $catcher, 10, 2 );
try {
	$ad_actions->maybe_require_https();
} catch ( AD_Redirect $redirect ) {
	$location = $redirect->location;
}
remove_filter( 'wp_redirect', $catcher, 10 );
ad_ok( null === $location, 'no HTTPS redirect on a plain HTTP installation', (string) $location );
ad_ok( false === AD_Security::site_uses_https(), 'plain HTTP site is detected as such' );
update_option( 'home', $https_home );
ad_ok( AD_Security::site_uses_https(), 'HTTPS site is detected as such' );

// A submission is not redirected to a nonexistent HTTPS either, it is processed.
$https_home = get_option( 'home' );
update_option( 'home', 'http://localhost:8443' );
$http_event = ad_make_event( 'Testdienst ohne TLS', gmdate( 'Y-m-d', time() + 6 * DAY_IN_SECONDS ), '', true, array( 'demand' => 3 ) );
ad_register( $http_event, ad_member_id( 'teilnehmer' ) );
$http_ref   = $ad_repo->get_event( $http_event )->public_ref;
ad_mail_reset();
$_SERVER['HTTPS'] = '';
list( $location )   = ad_call(
	array( $ad_actions, 'submit_ride' ),
	ad_submission_post(
		array(
			'ad_event_ref' => $http_ref,
			'source_url'   => 'http://localhost:8443/arbeitsdienste/',
		)
	)
);
ad_ok( 'published' === ad_notice_of( $location ), 'submission is processed instead of redirected', (string) $location );
ad_ok( count( ad_mail_recipients() ) > 0, 'the mail about the entry is sent on a plain HTTP site' );
$ad_repo->delete_event( $http_event );

$shortcode_html = $ad_public->render_shortcode();
ad_ok( false !== strpos( $shortcode_html, 'ad-arbeitsdienste' ), 'form is not blocked without TLS' );
ad_ok( false === strpos( $shortcode_html, 'ad-wrapper' ), 'output avoids the class ad blockers hide' );
update_option( 'home', $https_home );
$shortcode_html = $ad_public->render_shortcode();
ad_ok( false === strpos( $shortcode_html, 'ad-arbeitsdienste' ), 'form is refused over plain HTTP on an HTTPS site' );

$_SERVER['HTTPS'] = 'on';

list( $location ) = ad_call(
	array( $ad_actions, 'submit_ride' ),
	ad_submission_post( array( 'source_url' => 'https://evil.example.net/steal' ) )
);
ad_ok( false !== strpos( (string) $location, (string) home_url( '/' ) ), 'source url cannot point elsewhere', (string) $location );

/* ------------------------------------------------------------------ 16 */
echo "[16] Public markup hygiene of the delivered plugin\n";
$plugin_dir = WP_PLUGIN_DIR . '/my-plugin';

/*
 * The one file that is not scanned for unprepared SQL is the schema. dbDelta
 * takes a CREATE TABLE statement and hands it to the database as it is, so
 * there is nothing there to prepare; and the single statement that empties the
 * retired participant column has no value from outside in it, only the table
 * name the class built itself. That is the same pattern the store uses for its
 * table names, and the file is four CREATE statements long enough to be read.
 * The name is repeated in the check below, so a reader sees that the file was
 * left out and why.
 */
$sql_ausgenommen = array( 'class-ad-schema.php' );

$leaks     = array();
$gesehen   = array();
$scanned  = 0;
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin_dir ) ) as $file ) {
	if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
		++$scanned;
		$source = (string) file_get_contents( $file->getPathname() );
		if ( preg_match( '/\b(wp_remote_get|wp_remote_post|curl_exec|file_get_contents\(\s*[\'"]https?:)/i', $source ) ) {
			$leaks[] = 'remote request in ' . $file->getFilename();
		}
		if ( in_array( $file->getFilename(), $sql_ausgenommen, true ) ) {
			continue;
		}
		if ( preg_match( '/\$wpdb\s*->\s*(query|get_results|get_row|get_var|get_col)\s*\(\s*["\']/', $source ) ) {
			$leaks[] = 'unprepared SQL in ' . $file->getFilename();
		}
	}
}
/*
 * The floor is the number of PHP files the delivery has as of schema 1.2.0. It
 * is a floor and not an equality, so a file added later does not fail here; its
 * job is to catch a scan that found no or too little because the directory was
 * not what it should be. It is therefore a number that has to be raised when a
 * file is added, and not a number that breaks when one is.
 */
ad_ok( $scanned >= 20, 'every delivered PHP file is scanned', (string) $scanned );
ad_ok( empty( $leaks ), 'no remote requests and no unprepared SQL outside ' . implode( ' and ', $sql_ausgenommen ), implode( ', ', $leaks ) );
$uninstall     = (string) file_get_contents( $plugin_dir . '/uninstall.php' );
$schema_source = (string) file_get_contents( $plugin_dir . '/includes/class-ad-schema.php' );
ad_ok( false !== strpos( $uninstall, 'DROP TABLE' ), 'uninstall removes the tables' );
$drop_start = strpos( $schema_source, 'function drop()' );
$drop_end   = strpos( $schema_source, 'delete_option( self::OPTION )', $drop_start );
$drop_code  = substr( $schema_source, $drop_start, $drop_end - $drop_start );
ad_ok( false !== strpos( $drop_code, 'event_member_tokens_table()' ), 'schema drop removes the token table' );
ad_ok( false !== strpos( $uninstall, 'ad_event_member_tokens' ), 'uninstall fallback removes the token table' );

/* ------------------------------------------------------------------ 17 */
/* The member administration behind the registration.
 *
 * A member is four fields and the number is the key. Everything the public form
 * does is decided by what this table holds, so the refusals are proved here and
 * not on the page: a page can only show what was stored.
 */
echo "[17] The member administration\n";

$neu = $ad_repo->insert_member(
	array(
		'member_no'  => '  00042  ',
		'email'      => 'Neu.Probe@Example.ORG',
		'first_name' => 'Neu',
		'last_name'  => 'Probe',
	)
);
ad_ok( (bool) $neu, 'a member is created', var_export( $neu, true ) );
$neu_row = $ad_repo->get_member( $neu );
ad_ok( '00042' === $neu_row->member_no, 'spaces around the number are not part of it', var_export( $neu_row->member_no, true ) );
ad_ok( 'neu.probe@example.org' === $neu_row->email, 'the address is stored lower-cased', $neu_row->email );
ad_ok( null !== $ad_repo->get_member_by_number( '00042' ), 'the member is found by the number it is given with' );
ad_ok( null !== $ad_repo->get_member_by_number( ' 00042 ' ), 'the number is found whatever spaces are typed around it' );
ad_ok( array() !== $ad_repo->get_members_by_email( 'Neu.Probe@Example.ORG' ), 'the address is found whatever case it is typed with' );

// A leading zero is a part of the number and not a digit that was lost. This is
// the reason the column is text and not a number.
$nullprobe = ad_make_member( '00007', 'nullprobe@example.org', 'Null', 'Probe' );
ad_ok( '00007' === $nullprobe->member_no, 'a leading zero survives the round trip', var_export( $nullprobe->member_no, true ) );
ad_ok( null === $ad_repo->get_member_by_number( '7' ), 'and the number without it is a different member' );

// The number is the key and it is the database that says so, not PHP counting
// rows: this refusal holds under two requests at the same moment too.
ad_ok( ! $ad_repo->insert_member( array( 'member_no' => '00042', 'email' => 'anders@example.org', 'first_name' => 'A', 'last_name' => 'B' ) ), 'a number belongs to one member only' );

// The address is not a key since schema 1.6.0, because a married pair with one
// mailbox is a normal case in a club and the number tells the two apart. Four
// checks, and the order matters: the pair has to find each of them on its own,
// or "two members with one address" would be one member found twice.
$geteilt = 'geteilt@example.org';
$erst    = $ad_repo->insert_member( array( 'member_no' => '00060', 'email' => $geteilt, 'first_name' => 'Erst', 'last_name' => 'Paar' ) );
$zweit   = $ad_repo->insert_member( array( 'member_no' => '00061', 'email' => $geteilt, 'first_name' => 'Zweit', 'last_name' => 'Paar' ) );
ad_ok( $erst > 0 && $zweit > 0, 'two members may share one address', $erst . ' / ' . $zweit );
$hinter  = $ad_repo->get_members_by_email( $geteilt );
ad_ok( 2 === count( $hinter ), 'and the address reads back as two members', (string) count( $hinter ) );
ad_ok( $erst === $hinter[0]->id && $zweit === $hinter[1]->id, 'in the order the rows were written', $hinter[0]->member_no . ' / ' . $hinter[1]->member_no );
$paar_e = $ad_repo->find_member_for_registration( '00060', $geteilt );
$paar_z = $ad_repo->find_member_for_registration( '00061', $geteilt );
ad_ok( $paar_e && 'Erst' === $paar_e->first_name, 'and the pair of number and address finds the first of them', $paar_e ? $paar_e->first_name : 'null' );
ad_ok( $paar_z && 'Zweit' === $paar_z->first_name, 'and the same address with the other number finds the second', $paar_z ? $paar_z->first_name : 'null' );
ad_ok( null === $ad_repo->find_member_for_registration( '00062', $geteilt ), 'while a number of nobody is still refused on that address' );

// All four fields are required on an update too. A partial set would have to be
// completed from the stored row, and then a mistyped field name in the form
// would keep the old value without anybody noticing.
ad_ok( ! $ad_repo->update_member( $neu, array( 'email' => 'anders@example.org' ) ), 'an update with only one of the four fields is refused' );
ad_ok( 'neu.probe@example.org' === $ad_repo->get_member( $neu )->email, 'and it left the stored address alone', $ad_repo->get_member( $neu )->email );

$neu_felder = array(
	'member_no'  => '00042',
	'email'      => 'anders@example.org',
	'first_name' => 'Neu',
	'last_name'  => 'Probe',
);
ad_ok( $ad_repo->update_member( $neu, $neu_felder ), 'a member may hand its address on' );
ad_ok( array() !== $ad_repo->get_members_by_email( 'anders@example.org' ), 'and the new address finds the same member' );
ad_ok( $ad_repo->update_member( $neu, array_merge( $neu_felder, array( 'email' => 'neu.probe@example.org' ) ) ), 'and take it back' );

// The member number may be changed too, but not onto one that is spoken for.
ad_ok( ! $ad_repo->update_member( $neu, array_merge( $neu_felder, array( 'member_no' => '00100' ) ) ), 'a member number cannot be moved onto one that is taken' );
ad_ok( '00042' === $ad_repo->get_member( $neu )->member_no, 'and the stored number is unchanged', $ad_repo->get_member( $neu )->member_no );
ad_ok( $ad_repo->update_member( $neu, array_merge( $neu_felder, array( 'member_no' => '00043' ) ) ), 'a member number may be changed' );
ad_ok( null === $ad_repo->get_member_by_number( '00042' ), 'and the old number finds nobody any more' );
ad_ok( $ad_repo->update_member( $neu, array_merge( $neu_felder, array( 'member_no' => '00042' ) ) ), 'and changed back' );

// A change to the same values is not a change, and is not written.
$updated_at_vorher = $ad_repo->get_member( $neu )->updated_at;
usleep( 1100000 );
ad_ok( $ad_repo->update_member( $neu, $neu_felder ), 'writing the same values again is accepted' );
ad_ok( $updated_at_vorher === $ad_repo->get_member( $neu )->updated_at, 'but nothing was written', $ad_repo->get_member( $neu )->updated_at );
ad_ok( ! $ad_repo->update_member( 999999, $neu_felder ), 'an update of a member that is not there is refused' );

// Four fields, and each of them is required. An empty one is a row that cannot
// be found again on the public page, so it is not stored. Every case gets its
// own number and its own address, so a refusal is never a second member
// colliding with the first one.
$vollstaendig = array(
	'member_no'  => '00600',
	'email'      => 'voll@example.org',
	'first_name' => 'Voll',
	'last_name'  => 'Probe',
);
foreach ( array( 'member_no', 'email', 'first_name', 'last_name' ) as $leer ) {
	$fall             = $vollstaendig;
	$fall['member_no'] = '06' . ( false !== strpos( $leer, 'name' ) ? '0' : '1' ) . substr( md5( $leer ), 0, 1 );
	$fall[ $leer ]    = '';
	ad_ok( ! $ad_repo->insert_member( $fall ), 'a member without ' . $leer . ' is refused' );
}
ad_ok( (bool) $ad_repo->insert_member( $vollstaendig ), 'a complete member is accepted after the refusals' );
$voll_id = (int) $ad_repo->get_member_by_number( '00600' )->id;
$vor_der_leeren_zeile = $voll_id;

// A field that is nothing but spaces is the same as an empty one, because that
// is what a browser sends for a field nobody touched.
$mit_leerem_feld = $vollstaendig;
$mit_leerem_feld['member_no'] = '00602';
$mit_leerem_feld['email']     = 'nurLeer@example.org';
$mit_leerem_feld['first_name'] = '   ';
ad_ok( ! $ad_repo->insert_member( $mit_leerem_feld ), 'a name of nothing but spaces is refused' );

// A value that would not fit is refused rather than cut off, because a cut-off
// member number is a different member to everyone who reads it back.
$lang_fall = array(
	'member_no'  => '00700',
	'email'      => 'lang@example.org',
	'first_name' => 'Lang',
	'last_name'  => 'Probe',
);
$lang_fall['member_no'] = str_repeat( '9', AD_Schema::MEMBER_NO_MAX + 1 );
ad_ok( ! $ad_repo->insert_member( $lang_fall ), 'an over-long number is refused' );

$lang_fall['member_no']  = '00700';
$lang_fall['first_name'] = str_repeat( 'a', AD_Schema::MEMBER_NAME_MAX + 1 );
ad_ok( ! $ad_repo->insert_member( $lang_fall ), 'an over-long first name is refused' );

$lang_fall['first_name'] = 'Lang';
$lang_fall['last_name']  = str_repeat( 'a', AD_Schema::MEMBER_NAME_MAX + 1 );
ad_ok( ! $ad_repo->insert_member( $lang_fall ), 'an over-long last name is refused' );

$lang_fall['last_name'] = 'Probe';
$lang_fall['email']     = str_repeat( 'a', AD_Schema::MEMBER_EMAIL_MAX + 1 ) . '@example.org';
ad_ok( ! $ad_repo->insert_member( $lang_fall ), 'an over-long address is refused' );

// The name limits are the sizes the columns really have. The member number is
// the exception since 1.25.12: the club's numbers are five digits, the limit is
// those five, and the column is wider. A limit below the column can only refuse a
// value, never cut one off — the direction that keeps data intact.
$rand_number = str_repeat( '7', AD_Schema::MEMBER_NO_MAX );
$rand        = $ad_repo->insert_member( array( 'member_no' => $rand_number, 'email' => 'rand@example.org', 'first_name' => str_repeat( 'r', AD_Schema::MEMBER_NAME_MAX ), 'last_name' => str_repeat( 's', AD_Schema::MEMBER_NAME_MAX ) ) );
ad_ok( (bool) $rand, 'a member with the longest number and the longest names is stored', var_export( $rand, true ) );
$rand_row = $rand ? $ad_repo->get_member( $rand ) : null;
ad_ok(
	$rand_row && AD_Schema::MEMBER_NO_MAX === strlen( $rand_row->member_no ),
	'the number came back with every character',
	$rand_row ? (string) strlen( $rand_row->member_no ) : 'no row'
);
ad_ok( ! $ad_repo->insert_member( array( 'member_no' => $rand_number . '7', 'email' => 'rand2@example.org', 'first_name' => 'Rand', 'last_name' => 'Probe' ) ), 'one character more is refused' );
if ( $rand ) {
	$ad_repo->delete_member( $rand );
}

// The same limits hold on an update, so a long value cannot get in through the
// back door of the form.
$zu_lang_update = $vollstaendig;
$zu_lang_update['last_name'] = str_repeat( 'a', AD_Schema::MEMBER_NAME_MAX + 1 );
ad_ok( ! $ad_repo->update_member( $vor_der_leeren_zeile, $zu_lang_update ), 'an over-long name is refused on update too' );
ad_ok( 'Probe' === $ad_repo->get_member( $vor_der_leeren_zeile )->last_name, 'and the stored name is unchanged', $ad_repo->get_member( $vor_der_leeren_zeile )->last_name );

// A member may be in any number of duties, and removing a member takes its
// registrations with it.
$viel_event_a = ad_make_event( 'Mitglied viel A', $soon, '', true, array( 'demand' => 5 ) );
$viel_event_b = ad_make_event( 'Mitglied viel B', $soon, '', true, array( 'demand' => 5 ) );
$viel         = ad_make_member( '01234', 'viel@example.org', 'Viel', 'Probe' );
ad_register( $viel_event_a, $viel->id );
ad_register( $viel_event_b, $viel->id );
ad_ok( 2 === $ad_repo->count_member_registrations( $viel->id ), 'a member can be signed in for two duties', (string) $ad_repo->count_member_registrations( $viel->id ) );
$mitglied_zaehler = $ad_repo->get_registration_counts_for_members( array( $viel, $teilnehmer ) );
ad_ok(
	2 === count( $mitglied_zaehler )
	&& 2 === (int) $mitglied_zaehler[ $viel->id ]
	&& 1 === (int) $mitglied_zaehler[ $teilnehmer->id ],
	'the counts of a page of members come in one query',
	wp_json_encode( $mitglied_zaehler )
);

$viel_ride = $ad_repo->create_ride(
	array(
		'event_id'  => $viel_event_a,
		'mode'      => AD_RIDE_MODE_OFFER,
		'origin'    => 'Innenstadt',
		'member_id' => $viel->id,
	)
);
$weg = $ad_repo->delete_member( $viel->id );
ad_ok( $weg['deleted'] && 2 === (int) $weg['registrations'], 'removing a member reports what it removed', wp_json_encode( $weg ) );
ad_ok( 0 === $ad_repo->count_event_registrations( $viel_event_a ) && 0 === $ad_repo->count_event_registrations( $viel_event_b ), 'the registrations of a removed member go with it' );
ad_ok( null !== $ad_repo->get_ride( $viel_ride['id'] ), 'the ride the member offered is its own entry and survives' );
ad_ok( null === $ad_repo->get_member( $viel->id ), 'the member is gone' );
$nochmal = $ad_repo->delete_member( $viel->id );
ad_ok( ! $nochmal['deleted'] && 0 === (int) $nochmal['registrations'], 'removing a member twice reports nothing to remove', wp_json_encode( $nochmal ) );

$ad_repo->delete_event( $viel_event_a );
$ad_repo->delete_event( $viel_event_b );

/* ------------------------------------------------------------------ 18 */
/* The CSV import.
 *
 * The report has to answer three questions at once: what is new, what has
 * changed, and who is in the club but not in the file. The import never deletes,
 * so the third list is the one a club needs to look at by hand.
 */
echo "[18] The CSV import\n";

$import = new AD_Member_Import( $ad_repo );

$kopf = "Mitgliedsnummer;E-Mail-Adresse;Vorname;Nachname\n";
$gut  = $import->parse( $kopf . "07000;import1@example.org;Import;Eins\n07001;import2@example.org;Import;Zwei\n" );
ad_ok( $gut['ok'], 'a clean file is read', wp_json_encode( $gut['error'] ) );
ad_ok( 2 === count( $gut['rows'] ), 'both rows are read', (string) count( $gut['rows'] ) );
ad_ok( '07000' === $gut['rows'][0]['member_no'], 'the number is taken from the column it is named in', wp_json_encode( $gut['rows'][0] ) );
ad_ok( 2 === $gut['rows'][0]['zeile'], 'the first data row is line 2 of the file', (string) $gut['rows'][0]['zeile'] );

$erster = $import->apply( $gut['rows'] );
ad_ok( $erster['ok'] && 2 === $erster['created'] && 0 === $erster['updated'] && 0 === $erster['unchanged'], 'two new members are reported as new', wp_json_encode( $erster ) );
ad_ok( count( $erster['missing'] ) > 0, 'everything already in the club is reported as missing from the file', (string) count( $erster['missing'] ) );
$fehlende_nummern = array();
foreach ( $erster['missing'] as $fehlend ) {
	$fehlende_nummern[] = $fehlend->member_no;
}
ad_ok( in_array( '00042', $fehlende_nummern, true ) && in_array( '00100', $fehlende_nummern, true ), 'the list names the members that are in the file nowhere', implode( ',', $fehlende_nummern ) );

// A second run of the same file changes nothing and says so, instead of
// reporting every member as updated.
$zweiter = $import->apply( $gut['rows'] );
ad_ok( $zweiter['ok'] && 0 === $zweiter['created'] && 0 === $zweiter['updated'] && 2 === $zweiter['unchanged'], 'the same file a second time changes nothing', wp_json_encode( $zweiter ) );

// One changed name in an otherwise identical file: one change, one new, and the
// rest untouched.
$dritter = $import->apply(
	$import->parse(
		$kopf
		. "07000;import1@example.org;Import;EinsGeaendert\n"
		. "07001;import2@example.org;Import;Zwei\n"
		. "07002;import3@example.org;Import;Drei\n"
	)['rows']
);
ad_ok( $dritter['ok'] && 1 === $dritter['created'] && 1 === $dritter['updated'] && 1 === $dritter['unchanged'], 'one change is told apart from one new member and one untouched', wp_json_encode( $dritter ) );
ad_ok( 'EinsGeaendert' === $ad_repo->get_member_by_number( '07000' )->last_name, 'the changed name is the one that is stored', $ad_repo->get_member_by_number( '07000' )->last_name );
ad_ok( null !== $ad_repo->get_member_by_number( '07002' ), 'the new member is in the club' );

// An import never removes anybody. A file of one member is the smallest file
// there is and still must not empty the list.
$ohne_neue = $import->apply( $import->parse( $kopf . "07000;import1@example.org;Import;EinsGeaendert\n" )['rows'] );
ad_ok( $ohne_neue['ok'] && 0 === $ohne_neue['created'] && 0 === $ohne_neue['updated'], 'a file with one member deletes nobody', wp_json_encode( $ohne_neue ) );
ad_ok( null !== $ad_repo->get_member_by_number( '07001' ) && null !== $ad_repo->get_member_by_number( '07002' ), 'the members missing from the file are still there' );
$fehlend_nach_einem = count( $ohne_neue['missing'] );
ad_ok( $fehlend_nach_einem > 0, 'and they are named in the report', (string) $fehlend_nach_einem );

/* The refusals. Each one names the line, and each one leaves the club exactly
 * as it was: the file is read and checked completely before the first row is
 * written.
 */
$stand_vorher = $ad_repo->count_members();

$ablehnungen = array(
	'a missing column'            => array( "Mitgliedsnummer;E-Mail-Adresse;Vorname\n00800;a@example.org;Ohne\n", 'fehlt: Nachname' ),
	'a header that is not one'    => array( "00800;a@example.org;Ohne;Nachname\n", 'fehlt' ),
	'an empty file'               => array( '', 'konnte nicht gelesen werden' ),
	'a file of nothing but spaces' => array( "   \n  \n", 'konnte nicht gelesen werden' ),
	'a header and nothing else'   => array( $kopf, 'keine Datenzeile' ),
	'no number'                   => array( $kopf . ";leer@example.org;Leer;Probe\n", 'Zeile 2' ),
	'a blank line in the middle'  => array( $kopf . "00800;eins@example.org;Eins;Probe\n\n00801;zwei@example.org;Zwei;Probe\n", 'Zeile 3' ),
	'an address that is not one'  => array( $kopf . "00800;keine-mail;Ungueltig;Probe\n", 'Zeile 2' ),
	'an address without a name'   => array( $kopf . "00800;anonym@example.org;;Probe\n", 'Zeile 2' ),
	'a last name missing'         => array( $kopf . "00800;ohneNachname@example.org;Ohne;\n", 'Zeile 2' ),
	'one number twice'            => array( $kopf . "00800;eins@example.org;Eins;Probe\n00800;zwei@example.org;Zwei;Probe\n", 'Zeile 3' ),
	'one number twice, once padded with a space' => array( $kopf . "00800;eins@example.org;Eins;Probe\n 00800 ;zwei@example.org;Zwei;Probe\n", 'Zeile 3' ),
	'one number twice in a different case' => array( $kopf . "abc;eins@example.org;Eins;Probe\nABC;zwei@example.org;Zwei;Probe\n", 'Zeile 3' ),
	'a row with too few fields'   => array( $kopf . "00800;eins@example.org;Eins\n", 'Zeile 2' ),
	'too many rows'               => array( $kopf . str_repeat( "1;eins@example.org;Eins;Probe\n", AD_Schema::MEMBER_IMPORT_MAX + 1 ), 'höchstens' ),
	'an over-long number'         => array( $kopf . str_repeat( '8', AD_Schema::MEMBER_NO_MAX + 1 ) . ";lang@example.org;Lang;Probe\n", 'zu lang' ),
);

// A row may carry more columns than the plugin reads: an export of the club's
// member administration very likely does. That is no reason for a complaint.
$mit_zusatz = $import->parse( $kopf . "00810;zusatz@example.org;Zusatz;Probe;Strasse 3;Ort\n" );
ad_ok( $mit_zusatz['ok'] && 1 === count( $mit_zusatz['rows'] ), 'a row with more columns than needed is read', wp_json_encode( $mit_zusatz ) );

// A leading zero is part of the number, so 0800 and 00800 are two members and a
// file holding both is no reason for a complaint.
$mit_null = $import->parse( $kopf . "00800;acht@example.org;Acht;Probe\n0800;achtNull@example.org;Acht;ProbeNull\n" );
ad_ok( $mit_null['ok'] && 2 === count( $mit_null['rows'] ), '0800 and 00800 are two members, not one', wp_json_encode( $mit_null ) );

foreach ( $ablehnungen as $bezeichnung => $fall ) {
	$ergebnis = $import->parse( $fall[0] );
	ad_ok( ! $ergebnis['ok'], 'the file is refused: ' . $bezeichnung );
	ad_ok( false !== strpos( AD_Member_Import::error_message( $ergebnis['error'] ), $fall[1] ), 'the refusal names what is wrong: ' . $bezeichnung, AD_Member_Import::error_message( $ergebnis['error'] ) );
	ad_ok( false !== strpos( AD_Member_Import::error_message( $ergebnis['error'] ), 'nichts importiert' ), 'the refusal says that nothing was written: ' . $bezeichnung );
}

ad_ok( $stand_vorher === $ad_repo->count_members(), 'a refused file leaves the member list untouched', $stand_vorher . ' -> ' . $ad_repo->count_members() );

/* The address is not a key since schema 1.6.0, and that holds for the import
 * too: a row may take the address of a member that is already stored, and two
 * rows may carry the same one. The number tells the members apart, and only it.
 */
$vor_der_anwendung = $ad_repo->count_members();
$geteilt_import    = $import->apply(
	$import->parse(
		$kopf
		. "00810;import1@example.org;Kollision;Probe\n"
		. "00811;import1@example.org;Zweite;Probe\n"
	)['rows']
);
ad_ok( $geteilt_import['ok'] && 2 === $geteilt_import['created'], 'a file may take and repeat the address of a member', wp_json_encode( $geteilt_import ) );
ad_ok( null !== $ad_repo->get_member_by_number( '00810' ) && null !== $ad_repo->get_member_by_number( '00811' ), 'both members of the file are in the club' );
ad_ok( 3 === count( $ad_repo->get_members_by_email( 'import1@example.org' ) ), 'and the address reads back as three members', (string) count( $ad_repo->get_members_by_email( 'import1@example.org' ) ) );
ad_ok( $vor_der_anwendung + 2 === $ad_repo->count_members(), 'and the file added two members, not one row for the same address', $vor_der_anwendung . ' -> ' . $ad_repo->count_members() );

/* The shapes of a real export: a comma instead of a semicolon, a declaration
 * line, an upper-case header, a byte order mark, more columns than needed and
 * a name with an umlaut.
 */
$komma = $import->parse( "\xEF\xBB\xBFMitgliedsnummer,E-Mail,First Name,Last Name,Strasse\r\n00960,komma@example.org,Komma,Probe,Hauptstr. 3\r\n" );
ad_ok( $komma['ok'], 'a comma file with a mark and a declaration-free header is read', wp_json_encode( $komma['error'] ) );
ad_ok( 1 === count( $komma['rows'] ) && 'Komma' === $komma['rows'][0]['first_name'], 'and the names land in the right columns', wp_json_encode( $komma['rows'] ) );

$mit_sep = $import->parse( "sep=;\n" . $kopf . "00970;umlaut@example.org;Müller;Ötzi\n" );
ad_ok( $mit_sep['ok'], 'a declaration line is understood', wp_json_encode( $mit_sep['error'] ) );
ad_ok( 1 === count( $mit_sep['rows'] ) && 'Müller' === $mit_sep['rows'][0]['first_name'], 'and the umlauts survive', wp_json_encode( $mit_sep['rows'] ) );
ad_ok( 3 === (int) $mit_sep['rows'][0]['zeile'], 'and the line it is on counts the declaration line', wp_json_encode( $mit_sep['rows'][0] ) );

$latein = $import->parse( "sep=;\n" . $kopf . "00971;iso@example.org;M\xfcller;Probe\n" );
ad_ok( $latein['ok'], 'a file in the old German encoding is read', wp_json_encode( $latein['error'] ) );
ad_ok( 1 === count( $latein['rows'] ) && 'Müller' === $latein['rows'][0]['first_name'], 'and converted rather than guessed at', wp_json_encode( $latein['rows'] ) );

// A complaint about a line has to name the line of the file, and a declaration
// line in front pushes everything one down.
$mit_sep_fehler = $import->parse( "sep=;\n" . $kopf . "00972;ok@example.org;Ok;Probe\n;keine-nummer@example.org;Leer;Probe\n" );
ad_ok( ! $mit_sep_fehler['ok'], 'a file with a declaration line is refused all the same', wp_json_encode( $mit_sep_fehler ) );
ad_ok( 4 === (int) $mit_sep_fehler['error']['zeile'], 'and the line it names is the line of the file', wp_json_encode( $mit_sep_fehler['error'] ) );

$gross = $import->parse( "MITGLIEDSNUMMER;E-MAIL-ADRESSE;VORNAME;NACHNAME\n00950;gross@example.org;Gross;Schreibung\n" );
ad_ok( $gross['ok'], 'a header in capitals is understood', wp_json_encode( $gross['error'] ) );

$mit_leerzeile = $import->parse( $kopf . "00980;mitLeer@example.org;Mit;Leerzeile\n\n00981;nachLeer@example.org;Nach;Leerzeile\n" );
ad_ok( ! $mit_leerzeile['ok'] && AD_Member_Import::ERROR_EMPTY_NUMBER === $mit_leerzeile['error']['code'], 'a blank line in the middle of the file is a row without a number, not a short row', wp_json_encode( $mit_leerzeile['error'] ) );
ad_ok( 3 === (int) $mit_leerzeile['error']['zeile'], 'and the line it is on is the real one', wp_json_encode( $mit_leerzeile['error'] ) );

$abschluss = $import->apply( $komma['rows'] );
ad_ok( $abschluss['ok'] && 1 === $abschluss['created'], 'a file read with all of that can still be applied', wp_json_encode( $abschluss ) );

/* ------------------------------------------------------------------ 19 */
/* The registration itself, from the POST to the e-mail and back.
 *
 * The page decides whether a button is there. This section decides whether the
 * server lets the registration through anyway, because that is the only question
 * that matters for a duty that is full.
 */
echo "[19] Registering for a work duty\n";

function ad_signup_post( array $overrides = array() ) {
	global $ad_repo;

	$base = array(
		'action'           => 'ad_register_member',
		'ad_event_ref'     => $ad_repo->get_event( (int) $GLOBALS['ad_state']['event_id'] )->public_ref,
		'ad_member_no'     => '00100',
		'ad_member_email'  => 'teilnehmer@example.org',
		'ad_website'       => '',
		'form_started_at'  => (string) ( time() - 30 ),
		'source_url'       => home_url( '/arbeitsdienste/' ),
		'ad_register_nonce' => wp_create_nonce( 'ad_register_member' ),
	);

	return array_merge( $base, $overrides );
}

$anmelde_event = ad_make_event( 'Anmeldung Server', $soon, '', true, array( 'demand' => 2 ) );
$anmelde_ref   = $ad_repo->get_event( $anmelde_event )->public_ref;
$ander         = ad_make_member( '00500', 'ander500@example.org', 'Ander', 'Probe' );

ad_mail_reset();
list( $ort ) = ad_call(
	array( $ad_actions, 'register_member' ),
	ad_signup_post( array( 'ad_event_ref' => $anmelde_ref ) )
);
ad_ok( 'registered' === ad_notice_of( $ort ), 'a correct pair is registered', (string) $ort );
ad_ok( 1 === $ad_repo->count_event_registrations( $anmelde_event ), 'and the row is there', (string) $ad_repo->count_event_registrations( $anmelde_event ) );
ad_ok( 1 === count( ad_mail_recipients() ), 'exactly one mail is sent', implode( ',', ad_mail_recipients() ) );
ad_ok( 'teilnehmer@example.org' === ad_mail_recipients()[0], 'and it goes to the address of the member', implode( ',', ad_mail_recipients() ) );

$anmeldung = $ad_repo->get_registration( $ad_repo->get_event_registrations( $anmelde_event )[0]['registration']->id );
ad_contains( $anmeldung->public_ref, ad_mail_bodies(), 'the mail carries the way back out' );
ad_contains( 'ad_duty_action=view', ad_mail_bodies(), 'and it is the two-step link, not a bare token in the mail' );
ad_contains( 'Anmeldung Server', ad_mail_bodies(), 'the mail names the duty' );
// The name stands in the greeting and nowhere else. The rest of the text is the
// same for every recipient, and a name that stands in a sentence a second time is
// one piece of personal data too often. Since version 1.16.0 the greeting carries
// both names, so the check is now the other way round than it was while the
// greeting carried the first name alone: not "the name is not in the mail", but
// "the name is in the greeting, and in no other sentence".
$anmeldung_body = ad_mail_bodies();
ad_contains( 'Hallo Teilnehmer Probe,', $anmeldung_body, 'the greeting names the member with both names' );
if ( 1 === substr_count( $anmeldung_body, 'Probe' ) ) {
	ad_ok( true, 'and the surname stands nowhere else in the mail' );
} else {
	ad_ok( false, 'and the surname stands nowhere else in the mail', substr_count( $anmeldung_body, 'Probe' ) . ' times' );
}

// A second press of the button writes nothing and sends no second mail. Two
// mails would mean two links in one inbox, and only the newer one would work.
ad_mail_reset();
list( $ort ) = ad_call(
	array( $ad_actions, 'register_member' ),
	ad_signup_post( array( 'ad_event_ref' => $anmelde_ref ) )
);
ad_ok( 'already_registered' === ad_notice_of( $ort ), 'a member who is already in is told so', (string) $ort );
ad_ok( 1 === $ad_repo->count_event_registrations( $anmelde_event ), 'and no second row appears', (string) $ad_repo->count_event_registrations( $anmelde_event ) );
ad_ok( 0 === count( ad_mail_recipients() ), 'a second mail is not sent', implode( ',', ad_mail_recipients() ) );

/* A pair that does not belong together. The page must not say which half was
 * wrong, because that would tell a passer-by whether a guessed number exists.
 */
$paare = array(
	'unknown number'        => array( 'ad_member_no' => '09999', 'ad_member_email' => 'teilnehmer@example.org' ),
	'number of another'     => array( 'ad_member_no' => '00500', 'ad_member_email' => 'teilnehmer@example.org' ),
	'address of another'    => array( 'ad_member_no' => '00100', 'ad_member_email' => 'ander500@example.org' ),
	'unknown address'       => array( 'ad_member_no' => '00100', 'ad_member_email' => 'gibtesnicht@example.org' ),
	'no number at all'      => array( 'ad_member_no' => '' ),
	'no address'            => array( 'ad_member_email' => '' ),
	'address that is not one' => array( 'ad_member_email' => 'keine-mail' ),
	'unknown duty'          => array( 'ad_event_ref' => 'gibtesnicht' ),
	'no duty'               => array( 'ad_event_ref' => '' ),
);

foreach ( $paare as $bezeichnung => $paar ) {
	ad_mail_reset();
	list( $ort ) = ad_call( array( $ad_actions, 'register_member' ), ad_signup_post( $paar ) );
	$hinweis = ad_notice_of( $ort );
	ad_ok( 'not_registered' === $hinweis, 'the registration is refused: ' . $bezeichnung, (string) $ort );
	ad_ok( 0 === count( ad_mail_recipients() ), 'and no mail goes out: ' . $bezeichnung );
}
ad_ok( 1 === $ad_repo->count_event_registrations( $anmelde_event ), 'no refused pair left a row behind', (string) $ad_repo->count_event_registrations( $anmelde_event ) );

// A withdrawn duty cannot be signed in for either.
$zurueck = ad_make_event( 'Anmeldung zu Ende', $soon, '', false, array( 'demand' => 5 ) );
list( $ort ) = ad_call(
	array( $ad_actions, 'register_member' ),
	ad_signup_post( array( 'ad_event_ref' => $ad_repo->get_event( $zurueck )->public_ref ) )
);
ad_ok( 'not_registered' === ad_notice_of( $ort ), 'a duty that is not offered cannot be signed in for', (string) $ort );
ad_ok( 0 === $ad_repo->count_event_registrations( $zurueck ), 'and nothing is written for it' );
$ad_repo->delete_event( $zurueck );

/* The last place. The button on the page is already gone, so this is the check
 * that the server says no on its own. A check that only looked at the button
 * would pass on a page that has no button for a reason nobody knows.
 */
ad_call( array( $ad_actions, 'register_member' ), ad_signup_post( array( 'ad_event_ref' => $anmelde_ref, 'ad_member_no' => '00500', 'ad_member_email' => 'ander500@example.org' ) ) );
ad_ok( 2 === $ad_repo->count_event_registrations( $anmelde_event ), 'the second place is taken', (string) $ad_repo->count_event_registrations( $anmelde_event ) );
ad_ok( ! $ad_repo->can_register( $ad_repo->get_event( $anmelde_event ), 2 ), 'the duty reports itself as full' );

ad_mail_reset();
list( $ort ) = ad_call(
	array( $ad_actions, 'register_member' ),
	ad_signup_post( array( 'ad_event_ref' => $anmelde_ref, 'ad_member_no' => '00300', 'ad_member_email' => 'sucher@example.org' ) )
);
ad_ok( 'duty_full' === ad_notice_of( $ort ), 'a full duty refuses the registration on the server', (string) $ort );
ad_ok( 2 === $ad_repo->count_event_registrations( $anmelde_event ), 'and the refusal wrote nothing', (string) $ad_repo->count_event_registrations( $anmelde_event ) );
ad_ok( 0 === count( ad_mail_recipients() ), 'and sent no mail', implode( ',', ad_mail_recipients() ) );
ad_ok( 0 === $ad_repo->free_places( $ad_repo->get_event( $anmelde_event ), 2 ), 'a full duty has no free place' );
ad_ok( 0 === $ad_repo->free_places( $ad_repo->get_event( $anmelde_event ), 9 ), 'and never a negative one either' );

// A honeypot and a missing nonce are both refused before anything is looked up.
$honig_event = ad_make_event( 'Anmeldung Honig', $soon, '', true, array( 'demand' => 5 ) );
ad_mail_reset();
list( $ort ) = ad_call(
	array( $ad_actions, 'register_member' ),
	ad_signup_post( array( 'ad_event_ref' => $ad_repo->get_event( $honig_event )->public_ref, 'ad_member_no' => '00500', 'ad_member_email' => 'ander500@example.org', 'ad_website' => 'http://spam.example' ) )
);
ad_ok( 'not_registered' === ad_notice_of( $ort ), 'a filled honeypot is refused', (string) $ort );
ad_ok( 0 === $ad_repo->count_event_registrations( $honig_event ), 'and writes nothing' );
ad_ok( 0 === count( ad_mail_recipients() ), 'and sends no mail' );

$stats = (array) get_option( AD_STATS_OPTION, array() );
ad_ok( ! empty( $stats[ gmdate( 'Y-m-d' ) ]['bot_honeypot'] ), 'the honeypot is counted', wp_json_encode( $stats[ gmdate( 'Y-m-d' ) ] ) );

/* ------------------------------------------------------------------ 20 */
/* The way back out.
 *
 * The link in the mail opens a page and asks. A mail program that follows every
 * link it reads would otherwise sign members out of duties nobody asked them to
 * leave, so the POST is a second, deliberate step with its own nonce.
 */
echo "[20] The unregistration link\n";

$abmelde_event = ad_make_event( 'Anmeldung Abmeldung', $soon, '', true, array( 'demand' => 2 ) );
$abmelde       = ad_register( $abmelde_event, $ander->id );
$abmelde_row   = $ad_repo->get_registration( $abmelde['id'] );

ad_ok( $ad_repo->valid_unregister_token( $abmelde_row, $abmelde['unregister_token'] ), 'the token of a fresh registration is valid' );
ad_ok( ! $ad_repo->valid_unregister_token( $abmelde_row, $abmelde['unregister_token'] . 'x' ), 'a token that is one character off is not' );
ad_ok( ! $ad_repo->valid_unregister_token( $abmelde_row, '' ), 'an empty token is not' );
ad_ok( '' !== $abmelde['public_ref'], 'the registration has a reference of its own' );
ad_ok( null !== $ad_repo->get_registration_by_reference( $abmelde['public_ref'] ), 'and is found by it' );

/* The landing page runs in a child process, because it ends the request. It
 * must remove nothing: a GET is what a mail program does.
 */
list( $html, $err, $code, $out ) = ad_render_duty_action_page(
	array(
		'ad_duty_action' => 'view',
		'signup_ref'     => $abmelde['public_ref'],
		'intent'         => 'unregister',
		'token'          => $abmelde['unregister_token'],
	)
);
ad_ok( false !== strpos( $html, 'Anmeldung löschen' ), 'the link opens a page that asks before it deletes', trim( $err . ' ' . $out ) );
ad_contains( 'Anmeldung Abmeldung', $html, 'the page names the duty' );
ad_contains( '00500', $html, 'the page names the member number' );
ad_contains( 'name="token_nonce"', $html, 'the page carries a nonce of its own' );
ad_contains( 'name="token"', $html, 'the page carries the token' );
ad_contains( 'name="action" value="ad_process_duty_token"', $html, 'the page posts to the handler of the registration' );
ad_ok( 1 === $ad_repo->count_event_registrations( $abmelde_event ), 'opening the link removes nothing', (string) $ad_repo->count_event_registrations( $abmelde_event ) );

// A link with a token that does not fit is not a page that asks, it is a page
// that says the link is no good. It must not name the duty on the way out.
list( $falsch_html ) = ad_render_duty_action_page(
	array(
		'ad_duty_action' => 'view',
		'signup_ref'     => $abmelde['public_ref'],
		'intent'         => 'unregister',
		'token'          => 'nichtdasrichtigetoken',
	)
);
ad_contains( 'Link nicht gültig', $falsch_html, 'a wrong token leads to the refusal' );
ad_not_contains( 'Anmeldung Abmeldung', $falsch_html, 'and the refusal names no duty' );

list( $ref_html ) = ad_render_duty_action_page(
	array(
		'ad_duty_action' => 'view',
		'signup_ref'     => 'gibtesnicht',
		'intent'         => 'unregister',
		'token'          => $abmelde['unregister_token'],
	)
);
ad_contains( 'Link nicht gültig', $ref_html, 'an unknown reference leads to the refusal' );

// The nonce of the page is what the POST has to carry, and it is read out of
// the page rather than computed, so the check cannot pass on a nonce the
// handler does not ask for.
preg_match( '/name="token_nonce" value="([^"]+)"/', $html, $nonce_treffer );
$abmelde_nonce = isset( $nonce_treffer[1] ) ? $nonce_treffer[1] : '';
ad_ok( '' !== $abmelde_nonce, 'the page hands out a nonce' );

$abmelde_post = array(
	'action'      => 'ad_process_duty_token',
	'signup_ref'  => $abmelde['public_ref'],
	'intent'      => 'unregister',
	'token'       => $abmelde['unregister_token'],
	'token_nonce' => $abmelde_nonce,
	'source_url'  => home_url( '/arbeitsdienste/' ),
);

// Without the nonce of the page nothing is removed, whatever else is right. The
// answer is form_expired and not invalid_token: the token in this POST is the
// right one, and what is wrong is the age of the page. Telling somebody their
// link is dead when it is only their tab that is old would send them to the
// club instead of back to the link they were already on.
list( $ort ) = ad_call(
	array( $ad_actions, 'process_duty_token' ),
	array_merge( $abmelde_post, array( 'token_nonce' => 'irgendetwasanderes' ) )
);
ad_ok( 'form_expired' === ad_notice_of( $ort ), 'a POST with the wrong nonce removes nothing and says the form is old', (string) $ort );
ad_ok( 1 === $ad_repo->count_event_registrations( $abmelde_event ), 'and the registration is still there', (string) $ad_repo->count_event_registrations( $abmelde_event ) );

// The nonce belongs to this one token, so it is no good on another one. Both
// tokens are live, so this is a case of the form and not of the link.
$zweite = ad_register( $abmelde_event, $sucher->id );
list( $ort ) = ad_call(
	array( $ad_actions, 'process_duty_token' ),
	array_merge( $abmelde_post, array( 'signup_ref' => $zweite['public_ref'], 'token' => $zweite['unregister_token'] ) )
);
ad_ok( 'form_expired' === ad_notice_of( $ort ), 'the nonce of one link does not open another one', (string) $ort );
ad_ok( 2 === $ad_repo->count_event_registrations( $abmelde_event ), 'and both registrations are still there', (string) $ad_repo->count_event_registrations( $abmelde_event ) );

// A POST is a POST. A GET on the handler is not allowed at all.
$get_die = ad_expect_die( array( $ad_actions, 'process_duty_token' ), 'GET', array() );
ad_ok( is_array( $get_die ) && 405 === (int) $get_die['response'], 'GET on the unregistration endpoint is refused', wp_json_encode( $get_die ) );
ad_ok( 2 === $ad_repo->count_event_registrations( $abmelde_event ), 'and the refused request changed nothing' );

/* The deliberate POST. */
list( $ort ) = ad_call( array( $ad_actions, 'process_duty_token' ), $abmelde_post );
ad_ok( 'unregistered' === ad_notice_of( $ort ), 'the deliberate POST removes the registration', (string) $ort );
ad_ok( 1 === $ad_repo->count_event_registrations( $abmelde_event ), 'the row is gone', (string) $ad_repo->count_event_registrations( $abmelde_event ) );
ad_ok( ! $ad_repo->has_registration( $abmelde_event, $ander->id ), 'and the pair no longer exists' );
ad_ok( null !== $ad_repo->get_member_by_number( '00500' ), 'the member stays in the club' );
ad_ok( 1 === $ad_repo->free_places( $ad_repo->get_event( $abmelde_event ), 1 ), 'and the place it held is free again' );

/* A link that is used twice removes nothing the second time. The removal is one
 * statement that matches the row and the hash together, so a replay matches
 * nothing and the page says the truth: the entry is gone.
 */
list( $ort ) = ad_call( array( $ad_actions, 'process_duty_token' ), $abmelde_post );
ad_ok( 'invalid_token' === ad_notice_of( $ort ), 'the same link a second time removes nothing', (string) $ort );
ad_ok( 1 === $ad_repo->count_event_registrations( $abmelde_event ), 'and the other registration is untouched', (string) $ad_repo->count_event_registrations( $abmelde_event ) );

list( $erneut_html ) = ad_render_duty_action_page(
	array(
		'ad_duty_action' => 'view',
		'signup_ref'     => $abmelde['public_ref'],
		'intent'         => 'unregister',
		'token'          => $abmelde['unregister_token'],
	)
);
ad_contains( 'Link nicht gültig', $erneut_html, 'the link is dead once it has been used' );

/* The last member of a full duty, unregistering by mail, gives the place back
 * and the page offers it again. That is the whole point of the link.
 */
list( $ort ) = ad_call( array( $ad_actions, 'process_duty_token' ), array_merge( $abmelde_post, array( 'signup_ref' => $zweite['public_ref'], 'token' => $zweite['unregister_token'], 'token_nonce' => '' ) ) );
ad_ok( 'form_expired' === ad_notice_of( $ort ), 'a link without its own nonce is refused even for a live entry', (string) $ort );
ad_ok( 1 === $ad_repo->count_event_registrations( $abmelde_event ), 'and the entry is still there', (string) $ad_repo->count_event_registrations( $abmelde_event ) );

$ad_repo->delete_event( $abmelde_event );

/* The expired token is not a token any more, and the entry stays: a duty that
 * is over is a fact about the past, and who did it is part of that fact.
 * Since schema 1.7.0 the tokens stand in their own table, so the expiry is put
 * there and not in a column of the registration.
 */
$verfallen_event = ad_make_event( 'Anmeldung verfallen', $soon, '', true, array( 'demand' => 3 ) );
$verfallen       = ad_register( $verfallen_event, $ander->id );

// The expiry is a column of the token row, and a test has to be able to put a
// date in the past. That is a store operation, so it goes to the store and not
// through the domain layer, which has no reason to offer "make this link older".
$ad_store = new AD_Store();
$ad_store->update_event_member_token( $verfallen['id'], AD_Security::hash_token( $verfallen['unregister_token'] ), time() - 10 );
$verfallen_row = $ad_repo->get_registration( $verfallen['id'] );
ad_ok( ! $ad_repo->valid_unregister_token( $verfallen_row, $verfallen['unregister_token'] ), 'an expired token is refused' );
ad_ok( 1 === $ad_store->count_event_member_tokens( $verfallen['id'] ), 'and the token is still there, only past its date', (string) $ad_store->count_event_member_tokens( $verfallen['id'] ) );

$stats_option = (array) get_option( AD_STATS_OPTION, array() );
$stats_option[ gmdate( 'Y-m-d' ) ]['publish_form_total'] = 1;
update_option( AD_STATS_OPTION, $stats_option, false );
$ad_actions->daily_cleanup();
ad_ok( null !== $ad_repo->get_registration( $verfallen['id'] ), 'the registration itself is kept after the cleanup' );
ad_ok( 0 === $ad_store->count_event_member_tokens( $verfallen['id'] ), 'only the token is dropped', (string) $ad_store->count_event_member_tokens( $verfallen['id'] ) );

$stats = (array) get_option( AD_STATS_OPTION, array() );
$heute = isset( $stats[ gmdate( 'Y-m-d' ) ] ) ? (array) $stats[ gmdate( 'Y-m-d' ) ] : array();
ad_ok( ! empty( $heute['signup_created'] ), 'a registration is counted', wp_json_encode( $heute ) );
ad_ok( ! empty( $heute['signup_unregistered'] ), 'an unregistration is counted', wp_json_encode( $heute ) );
ad_ok( ! empty( $heute['signup_refused_full'] ), 'a refusal of a full duty is counted', wp_json_encode( $heute ) );
ad_ok( ! empty( $heute['signup_invalid'] ), 'a refused pair is counted', wp_json_encode( $heute ) );

$ad_repo->delete_event( $verfallen_event );
$ad_repo->delete_event( $honig_event );
$ad_repo->delete_event( $anmelde_event );

/* ------------------------------------------------------------------ done */
ad_state_save();
$failed = count( $GLOBALS['ad_fail'] );
echo "\n== {$GLOBALS['ad_pass']} passed, {$failed} failed ==\n";
foreach ( $GLOBALS['ad_fail'] as $failure ) {
	echo " - {$failure}\n";
}
exit( $failed > 0 ? 1 : 0 );
