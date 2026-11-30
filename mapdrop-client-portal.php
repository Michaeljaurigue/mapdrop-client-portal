<?php
/**
 * Plugin Name:       MapDrop Client Portal
 * Description:       Private client dashboards for MapDrop Digital: monthly summary, analytics, content calendar, directories and requests.
 * Version:           1.7.1
 * Author:            MapDrop Digital
 * Author URI:        https://mapdropdigital.com
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Text Domain:       mapdrop-portal
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MDD_PORTAL_VERSION', '1.7.1' );
define( 'MDD_PORTAL_ROLE', 'mapdrop_client' );

require_once __DIR__ . '/includes/hq-home.php';

/* -------------------------------------------------------------------------
 * Activation: client role + portal page
 * ---------------------------------------------------------------------- */

register_activation_hook( __FILE__, 'mdd_portal_activate' );

function mdd_portal_activate() {
	add_role( MDD_PORTAL_ROLE, 'MapDrop Client', array( 'read' => true ) );
	mdd_portal_register_cpt();

	$page_id = (int) get_option( 'mdd_portal_page_id' );
	if ( ! $page_id || ! get_post( $page_id ) ) {
		$page_id = wp_insert_post(
			array(
				'post_title'   => 'Client Portal',
				'post_name'    => 'client-portal',
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_content' => '<!-- wp:shortcode -->[mapdrop_portal]<!-- /wp:shortcode -->',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_option( 'mdd_portal_page_id', (int) $page_id );
		}
	}
	flush_rewrite_rules();
}

function mdd_portal_url( $args = array() ) {
	$page_id = (int) get_option( 'mdd_portal_page_id' );
	$url     = $page_id ? get_permalink( $page_id ) : home_url( '/client-portal/' );
	return $args ? add_query_arg( $args, $url ) : $url;
}

function mdd_portal_is_client( $user = null ) {
	$user = $user ? $user : wp_get_current_user();
	return $user && ! empty( $user->roles ) && in_array( MDD_PORTAL_ROLE, (array) $user->roles, true );
}

/* -------------------------------------------------------------------------
 * Client sign-in security: emailed 2FA codes, trusted devices, short sessions
 * Clients sign in with their password, then a 6-digit code sent to their email.
 * A device can be remembered for 30 days. Admins use Wordfence 2FA instead.
 * ---------------------------------------------------------------------- */

define( 'MDD_2FA_TTL', 10 * MINUTE_IN_SECONDS );
define( 'MDD_2FA_TRUST_DAYS', 30 );
define( 'MDD_2FA_COOKIE', 'mdd_trusted_device' );

add_filter( 'authenticate', 'mdd_2fa_authenticate', 99, 3 );

function mdd_2fa_authenticate( $user, $username, $password ) {
	if ( ! ( $user instanceof WP_User ) || ! mdd_portal_is_client( $user ) ) {
		return $user;
	}
	if ( ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() ) {
		return new WP_Error( 'mdd_2fa', 'Client accounts can only sign in on the Client Portal page.' );
	}
	if ( mdd_2fa_is_trusted( $user->ID ) ) {
		return $user;
	}
	$token = mdd_2fa_start( $user->ID );
	if ( ! $token ) {
		return new WP_Error( 'mdd_2fa', 'We could not send your sign-in code. Please try again in a minute, or email hello@mapdropdigital.com.' );
	}
	wp_safe_redirect( add_query_arg( 'mdd2fa', $token, mdd_portal_url() ) );
	exit;
}

// One time, when 2FA ships: sign out every client so their next sign-in uses a code.
add_action( 'admin_init', function () {
	if ( get_option( 'mdd_2fa_rollout' ) ) {
		return;
	}
	foreach ( get_users( array( 'role' => MDD_PORTAL_ROLE, 'fields' => 'ID' ) ) as $uid ) {
		WP_Session_Tokens::get_instance( (int) $uid )->destroy_all();
	}
	update_option( 'mdd_2fa_rollout', time(), false );
} );

// Clients can't use application passwords (they would skip the emailed code).
add_filter( 'wp_is_application_passwords_available_for_user', function ( $ok, $user ) {
	return mdd_portal_is_client( $user ) ? false : $ok;
}, 10, 2 );

function mdd_2fa_key( $token ) {
	return 'mdd2fa_' . hash( 'sha256', (string) $token );
}

function mdd_2fa_start( $user_id ) {
	$token = wp_generate_password( 40, false, false );
	$code  = sprintf( '%06d', wp_rand( 0, 999999 ) );
	$p     = array(
		'uid'   => (int) $user_id,
		'hash'  => wp_hash( $code . '|' . $token ),
		'exp'   => time() + MDD_2FA_TTL,
		'tries' => 0,
		'sends' => 1,
		'last'  => time(),
	);
	if ( ! mdd_2fa_send( $user_id, $code ) ) {
		return false;
	}
	set_transient( mdd_2fa_key( $token ), $p, MDD_2FA_TTL + 5 * MINUTE_IN_SECONDS );
	return $token;
}

function mdd_2fa_send( $user_id, $code ) {
	$u = get_userdata( $user_id );
	if ( ! $u || ! is_email( $u->user_email ) ) {
		return false;
	}
	$body  = "Hi " . ( $u->first_name ? $u->first_name : $u->display_name ) . ",\n\n";
	$body .= "Your MapDrop Client Portal sign-in code is:\n\n    " . $code . "\n\n";
	$body .= "It works for 10 minutes. Never share it with anyone, including us.\n\n";
	$body .= "Didn't just try to sign in? Someone may know your password. Reset it here: " . wp_lostpassword_url( mdd_portal_url() ) . "\n\n";
	$body .= "MapDrop Digital\nhttps://mapdropdigital.com";
	return wp_mail( $u->user_email, 'Your MapDrop sign-in code: ' . $code, $body );
}

function mdd_2fa_pending( $token ) {
	if ( ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{40}$/', $token ) ) {
		return false;
	}
	$p = get_transient( mdd_2fa_key( $token ) );
	return ( is_array( $p ) && $p['exp'] > time() ) ? $p : false;
}

add_action( 'template_redirect', 'mdd_2fa_handle', 4 );

function mdd_2fa_handle() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['mdd2fa_token'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$token = sanitize_text_field( wp_unslash( $_POST['mdd2fa_token'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$back  = function ( $err ) use ( $token ) {
		wp_safe_redirect( add_query_arg( array( 'mdd2fa' => $token, 'mdd2fa_err' => $err ), mdd_portal_url() ) );
		exit;
	};
	if ( ! isset( $_POST['_mdd2fa'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_mdd2fa'] ) ), 'mdd2fa' ) ) {
		$back( 'expired' );
	}
	$p = mdd_2fa_pending( $token );
	if ( ! $p ) {
		wp_safe_redirect( add_query_arg( 'mdd2fa_err', 'expired', mdd_portal_url() ) );
		exit;
	}
	$key = mdd_2fa_key( $token );

	if ( isset( $_POST['mdd2fa_resend'] ) ) {
		if ( $p['sends'] >= 5 || time() - $p['last'] < 60 ) {
			$back( 'wait' );
		}
		$code      = sprintf( '%06d', wp_rand( 0, 999999 ) );
		$p['hash'] = wp_hash( $code . '|' . $token );
		$p['exp']  = time() + MDD_2FA_TTL;
		$p['sends']++;
		$p['last'] = time();
		mdd_2fa_send( $p['uid'], $code );
		set_transient( $key, $p, MDD_2FA_TTL + 5 * MINUTE_IN_SECONDS );
		$back( 'sent' );
	}

	$code = preg_replace( '/\D/', '', (string) wp_unslash( $_POST['mdd2fa_code'] ?? '' ) );
	$p['tries']++;
	if ( $p['tries'] > 5 ) {
		delete_transient( $key );
		wp_safe_redirect( add_query_arg( 'mdd2fa_err', 'locked', mdd_portal_url() ) );
		exit;
	}
	if ( 6 !== strlen( $code ) || ! hash_equals( $p['hash'], wp_hash( $code . '|' . $token ) ) ) {
		set_transient( $key, $p, MDD_2FA_TTL + 5 * MINUTE_IN_SECONDS );
		$back( 'wrong' );
	}

	delete_transient( $key );
	$user = get_userdata( $p['uid'] );
	if ( ! $user || ! mdd_portal_is_client( $user ) ) {
		wp_safe_redirect( mdd_portal_url() );
		exit;
	}
	wp_set_current_user( $user->ID );
	wp_set_auth_cookie( $user->ID, false, is_ssl() );
	if ( ! empty( $_POST['mdd2fa_remember'] ) ) {
		mdd_2fa_trust_device( $user->ID );
	}
	update_user_meta( $user->ID, '_mdd_last_signin', time() );
	do_action( 'wp_login', $user->user_login, $user );
	wp_safe_redirect( mdd_portal_url() );
	exit;
}

function mdd_2fa_sig( $uid, $id, $exp ) {
	return hash_hmac( 'sha256', $uid . '|' . $id . '|' . $exp, wp_salt( 'auth' ) );
}

function mdd_2fa_trust_device( $user_id ) {
	$id      = wp_generate_password( 24, false, false );
	$exp     = time() + MDD_2FA_TRUST_DAYS * DAY_IN_SECONDS;
	$devices = array_filter( (array) get_user_meta( $user_id, '_mdd_trusted', true ), function ( $e ) {
		return (int) $e > time();
	} );
	$devices[ $id ] = $exp;
	update_user_meta( $user_id, '_mdd_trusted', array_slice( $devices, -10, null, true ) );
	setcookie( MDD_2FA_COOKIE, $user_id . '.' . $id . '.' . $exp . '.' . mdd_2fa_sig( $user_id, $id, $exp ), array(
		'expires'  => $exp,
		'path'     => COOKIEPATH ? COOKIEPATH : '/',
		'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
		'secure'   => is_ssl(),
		'httponly' => true,
		'samesite' => 'Lax',
	) );
}

function mdd_2fa_is_trusted( $user_id ) {
	if ( empty( $_COOKIE[ MDD_2FA_COOKIE ] ) ) {
		return false;
	}
	$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ MDD_2FA_COOKIE ] ) ) );
	if ( 4 !== count( $parts ) ) {
		return false;
	}
	list( $uid, $id, $exp, $sig ) = $parts;
	if ( (int) $uid !== (int) $user_id || (int) $exp < time() || ! hash_equals( mdd_2fa_sig( $uid, $id, $exp ), $sig ) ) {
		return false;
	}
	$devices = (array) get_user_meta( $user_id, '_mdd_trusted', true );
	return isset( $devices[ $id ] ) && (int) $devices[ $id ] > time();
}

function mdd_2fa_view( $token ) {
	$errs = array(
		'wrong' => 'That code didn\'t match. Check the newest email and try again.',
		'sent'  => 'We sent you a new code.',
		'wait'  => 'Please wait a minute before asking for another code.',
	);
	$err  = isset( $_GET['mdd2fa_err'] ) ? sanitize_key( $_GET['mdd2fa_err'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$html = '<h3>Check your email</h3><p class="mdd-muted">We sent a 6-digit code to the email on your account. It works for 10 minutes.</p>';
	if ( isset( $errs[ $err ] ) ) {
		$html .= '<p class="mdd-notice">' . esc_html( $errs[ $err ] ) . '</p>';
	}
	$html .= '<form method="post" action="' . esc_url( mdd_portal_url() ) . '" autocomplete="off">';
	$html .= wp_nonce_field( 'mdd2fa', '_mdd2fa', false, false );
	$html .= '<input type="hidden" name="mdd2fa_token" value="' . esc_attr( $token ) . '">';
	$html .= '<p><label for="mdd2fa_code">Sign-in code</label><br><input id="mdd2fa_code" name="mdd2fa_code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required style="font-size:22px;letter-spacing:6px;width:12ch"></p>';
	$html .= '<p><label><input type="checkbox" name="mdd2fa_remember" value="1" checked> Remember this device for 30 days</label></p>';
	$html .= '<p><button class="mdd-btn" type="submit">Sign in</button></p>';
	$html .= '</form>';
	$html .= '<form method="post" action="' . esc_url( mdd_portal_url() ) . '">' . wp_nonce_field( 'mdd2fa', '_mdd2fa', false, false ) . '<input type="hidden" name="mdd2fa_token" value="' . esc_attr( $token ) . '"><p class="mdd-muted">No email? Check spam, or <button type="submit" name="mdd2fa_resend" value="1" style="background:none;border:0;padding:0;color:inherit;text-decoration:underline;cursor:pointer">send a new code</button>.</p></form>';
	return $html;
}

// Client sessions last 12 hours at most, even with "remember me".
add_filter( 'auth_cookie_expiration', function ( $length, $user_id ) {
	$u = get_userdata( $user_id );
	return ( $u && mdd_portal_is_client( $u ) ) ? 12 * HOUR_IN_SECONDS : $length;
}, 10, 2 );

// Client passwords: at least 12 characters.
add_action( 'validate_password_reset', function ( $errors, $user ) {
	if ( $user instanceof WP_User && mdd_portal_is_client( $user ) && isset( $_POST['pass1'] ) && strlen( (string) wp_unslash( $_POST['pass1'] ) ) < 12 ) { // phpcs:ignore WordPress.Security.NonceVerification
		$errors->add( 'mdd_short', 'Please use at least 12 characters for your portal password.' );
	}
}, 10, 2 );

// Admin: see and reset a client's remembered devices on their user screen.
add_action( 'edit_user_profile', function ( $user ) {
	if ( ! current_user_can( 'manage_options' ) || ! mdd_portal_is_client( $user ) ) {
		return;
	}
	$devices = array_filter( (array) get_user_meta( $user->ID, '_mdd_trusted', true ), function ( $e ) {
		return (int) $e > time();
	} );
	$last = (int) get_user_meta( $user->ID, '_mdd_last_signin', true );
	echo '<h2>MapDrop portal security</h2><table class="form-table" role="presentation"><tr><th>Sign-in</th><td>Password plus an emailed 6-digit code. ';
	echo 'Last code sign-in: ' . esc_html( $last ? wp_date( 'M j, Y g:i a', $last ) : 'never' ) . '. Remembered devices: ' . esc_html( count( $devices ) ) . '.</td></tr>';
	echo '<tr><th>Lock down</th><td><label><input type="checkbox" name="mdd_forget_devices" value="1"> Sign this client out everywhere and forget their remembered devices</label></td></tr></table>';
} );

add_action( 'edit_user_profile_update', function ( $user_id ) {
	if ( current_user_can( 'manage_options' ) && ! empty( $_POST['mdd_forget_devices'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- core verifies the profile form nonce.
		delete_user_meta( $user_id, '_mdd_trusted' );
		WP_Session_Tokens::get_instance( $user_id )->destroy_all();
	}
} );

/* -------------------------------------------------------------------------
 * Client Portals post type (admin only)
 * ---------------------------------------------------------------------- */

add_action( 'init', 'mdd_portal_register_cpt' );

function mdd_portal_register_cpt() {
	$cap = 'manage_options';
	register_post_type(
		'mdd_client',
		array(
			'labels'       => array(
				'name'          => 'Client Portals',
				'singular_name' => 'Client Portal',
				'add_new'       => 'Add Client',
				'add_new_item'  => 'Add Client Portal',
				'edit_item'     => 'Edit Client Portal',
				'menu_name'     => 'Client Portals',
				'all_items'     => 'All Clients',
			),
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => true,
			'menu_icon'    => 'dashicons-chart-area',
			'supports'     => array( 'title' ),
			'map_meta_cap' => false,
			'capabilities' => array(
				'edit_post'          => $cap,
				'read_post'          => $cap,
				'delete_post'        => $cap,
				'edit_posts'         => $cap,
				'edit_others_posts'  => $cap,
				'publish_posts'      => $cap,
				'read_private_posts' => $cap,
				'delete_posts'       => $cap,
				'create_posts'       => $cap,
			),
		)
	);
}

function mdd_portal_fields() {
	return array(
		'website'         => array(
			'label' => 'Client website',
			'type'  => 'url',
			'help'  => 'Shown in the portal header.',
		),
		'summary_month'   => array(
			'label' => 'Summary month',
			'type'  => 'text',
			'help'  => 'For example: November 2026.',
		),
		'summary'         => array(
			'label' => 'This month in plain English',
			'type'  => 'textarea',
			'help'  => 'Three to five short sentences: what changed, why, and what we are doing next. Basic HTML (bold, links, lists) is allowed.',
		),
		'looker_url'      => array(
			'label' => 'Looker Studio embed URL',
			'type'  => 'url',
			'help'  => 'Looker Studio: File > Embed report > copy the src URL (starts with https://lookerstudio.google.com/embed/).',
		),
		'snapshot_csv'    => array(
			'label' => 'Monthly Snapshot tab (published CSV link)',
			'type'  => 'url',
			'help'  => 'Columns: Month, Metric, Value. Add new months at the bottom.',
		),
		'calendar_csv'    => array(
			'label' => 'Content Calendar tab (published CSV link)',
			'type'  => 'url',
			'help'  => 'Columns: Publish Date, Title, Status, Link (optional: Notes).',
		),
		'directories_csv' => array(
			'label' => 'Directories tab (published CSV link)',
			'type'  => 'url',
			'help'  => 'Columns: Directory, Status, Link (optional: Notes).',
		),
		'form_url'        => array(
			'label' => 'Request form link',
			'type'  => 'url',
			'help'  => 'Google Form prefilled link. Put {client} and {email} where the values go, and they get filled in for each client.',
		),
		'drive_url'       => array(
			'label' => 'Shared files folder (optional)',
			'type'  => 'url',
			'help'  => 'Google Drive folder the client can view.',
		),
	);
}

function mdd_portal_get( $post_id, $key ) {
	return get_post_meta( $post_id, '_mdd_' . $key, true );
}

add_action( 'add_meta_boxes_mdd_client', 'mdd_portal_meta_boxes' );

function mdd_portal_meta_boxes() {
	add_meta_box( 'mdd_portal_details', 'Portal details', 'mdd_portal_details_box', 'mdd_client', 'normal', 'high' );
	add_meta_box( 'mdd_portal_users', 'Client logins', 'mdd_portal_users_box', 'mdd_client', 'side', 'default' );
	add_meta_box( 'mdd_portal_plan', 'Plan and billing', 'mdd_portal_plan_box', 'mdd_client', 'normal', 'default' );
	add_meta_box( 'mdd_portal_onboard', 'Onboarding checklist', 'mdd_portal_onboard_box', 'mdd_client', 'side', 'default' );
	add_meta_box( 'mdd_portal_worklog', 'What we did (work log)', 'mdd_portal_worklog_box', 'mdd_client', 'normal', 'default' );
	add_meta_box( 'mdd_portal_brief', 'Brand brief (from the client\'s Brand Profile)', 'mdd_portal_brief_box', 'mdd_client', 'normal', 'default' );
}

function mdd_portal_details_box( $post ) {
	wp_nonce_field( 'mdd_portal_save', 'mdd_portal_nonce' );
	echo '<table class="form-table" role="presentation"><tbody>';
	foreach ( mdd_portal_fields() as $key => $field ) {
		$value = mdd_portal_get( $post->ID, $key );
		$id    = 'mdd_' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label></th><td>';
		if ( 'textarea' === $field['type'] ) {
			echo '<textarea class="large-text" rows="5" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '">' . esc_textarea( $value ) . '</textarea>';
		} else {
			$type = 'url' === $field['type'] ? 'url' : 'text';
			echo '<input class="large-text" type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '">';
		}
		if ( ! empty( $field['help'] ) ) {
			echo '<p class="description">' . esc_html( $field['help'] ) . '</p>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table>';

	if ( 'publish' === $post->post_status ) {
		echo '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( mdd_portal_url( array( 'client' => $post->ID ) ) ) . '">Preview this portal</a> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( mdd_portal_url( array( 'client' => $post->ID, 'mdd_refresh' => 1 ) ), 'mdd_refresh_' . $post->ID ) ) . '" target="_blank" rel="noopener">Refresh sheet data</a></p>';
	}
}

function mdd_portal_users_box( $post ) {
	$users = get_users(
		array(
			'role'    => MDD_PORTAL_ROLE,
			'orderby' => 'display_name',
		)
	);
	if ( ! $users ) {
		echo '<p>No client logins yet. Add one under Users &gt; Add New with the role <strong>MapDrop Client</strong>, then come back and tick it here.</p>';
		return;
	}
	echo '<p>Tick the people who should see this portal. Each login can belong to one client.</p>';
	foreach ( $users as $user ) {
		$assigned = (int) get_user_meta( $user->ID, 'mdd_client_id', true );
		$note     = ( $assigned && $assigned !== (int) $post->ID ) ? ' <em>(currently: ' . esc_html( get_the_title( $assigned ) ) . ')</em>' : '';
		echo '<label style="display:block;margin:4px 0"><input type="checkbox" name="mdd_users[]" value="' . esc_attr( $user->ID ) . '" ' . checked( $assigned, (int) $post->ID, false ) . '> ' . esc_html( $user->display_name ) . ' <span style="color:#666">' . esc_html( $user->user_email ) . '</span>' . $note . '</label>';
	}
}

add_action( 'save_post_mdd_client', 'mdd_portal_save', 10, 2 );

function mdd_portal_save( $post_id, $post ) {
	if ( ! isset( $_POST['mdd_portal_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mdd_portal_nonce'] ) ), 'mdd_portal_save' ) ) {
		return;
	}
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	foreach ( mdd_portal_fields() as $key => $field ) {
		$name = 'mdd_' . $key;
		$raw  = isset( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 'url' === $field['type'] ) {
			// esc_url_raw() strips braces, so swap {client}/{email} for safe tokens first.
			$raw   = str_ireplace( array( '{client}', '{email}', '%7Bclient%7D', '%7Bemail%7D' ), array( 'MDDCLIENT', 'MDDEMAIL', 'MDDCLIENT', 'MDDEMAIL' ), trim( $raw ) );
			$value = esc_url_raw( $raw );
		} elseif ( 'textarea' === $field['type'] ) {
			$value = wp_kses_post( $raw );
		} else {
			$value = sanitize_text_field( $raw );
		}
		update_post_meta( $post_id, '_mdd_' . $key, $value );
	}

	$selected = isset( $_POST['mdd_users'] ) ? array_map( 'absint', (array) $_POST['mdd_users'] ) : array();
	$clients  = get_users( array( 'role' => MDD_PORTAL_ROLE, 'fields' => 'ID' ) );
	foreach ( $clients as $uid ) {
		$uid      = (int) $uid;
		$assigned = (int) get_user_meta( $uid, 'mdd_client_id', true );
		if ( in_array( $uid, $selected, true ) ) {
			update_user_meta( $uid, 'mdd_client_id', $post_id );
		} elseif ( $assigned === (int) $post_id ) {
			delete_user_meta( $uid, 'mdd_client_id' );
		}
	}

	mdd_portal_clear_cache( $post_id );
}

add_filter( 'post_row_actions', 'mdd_portal_row_actions', 10, 2 );

function mdd_portal_row_actions( $actions, $post ) {
	if ( 'mdd_client' === $post->post_type && 'publish' === $post->post_status ) {
		$actions['mdd_view'] = '<a href="' . esc_url( mdd_portal_url( array( 'client' => $post->ID ) ) ) . '" target="_blank" rel="noopener">View portal</a>';
	}
	return $actions;
}

/* -------------------------------------------------------------------------
 * Branding settings
 * ---------------------------------------------------------------------- */

function mdd_portal_brand() {
	return wp_parse_args(
		(array) get_option( 'mdd_portal_brand', array() ),
		array(
			'logo'   => '',
			'accent' => '#F26522',
			'navy'   => '#1B2A4A',
			'notify' => 'hello@mapdropdigital.com',
		)
	);
}

add_action( 'admin_menu', 'mdd_portal_settings_menu' );

function mdd_portal_settings_menu() {
	add_submenu_page( 'edit.php?post_type=mdd_client', 'Portal Branding', 'Branding', 'manage_options', 'mdd-portal-brand', 'mdd_portal_settings_page' );
}

add_action( 'admin_init', 'mdd_portal_register_settings' );

function mdd_portal_register_settings() {
	register_setting(
		'mdd_portal_brand',
		'mdd_portal_brand',
		array(
			'sanitize_callback' => function ( $in ) {
				$in = (array) $in;
				return array(
					'logo'   => isset( $in['logo'] ) ? esc_url_raw( $in['logo'] ) : '',
					'accent' => isset( $in['accent'] ) && sanitize_hex_color( $in['accent'] ) ? sanitize_hex_color( $in['accent'] ) : '#F26522',
					'navy'   => isset( $in['navy'] ) && sanitize_hex_color( $in['navy'] ) ? sanitize_hex_color( $in['navy'] ) : '#1B2A4A',
					'notify' => isset( $in['notify'] ) && is_email( $in['notify'] ) ? sanitize_email( $in['notify'] ) : 'hello@mapdropdigital.com',
				);
			},
		)
	);
}

function mdd_portal_settings_page() {
	$b = mdd_portal_brand();
	?>
	<div class="wrap">
		<h1>Portal Branding</h1>
		<p>Portal page: <a href="<?php echo esc_url( mdd_portal_url() ); ?>" target="_blank" rel="noopener"><?php echo esc_html( mdd_portal_url() ); ?></a></p>
		<form method="post" action="options.php">
			<?php settings_fields( 'mdd_portal_brand' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="mdd_logo">Logo URL</label></th><td><input class="large-text" type="url" id="mdd_logo" name="mdd_portal_brand[logo]" value="<?php echo esc_attr( $b['logo'] ); ?>"><p class="description">Upload the M-Pin logo to Media, then paste its file URL here.</p></td></tr>
				<tr><th scope="row"><label for="mdd_accent">Accent (orange)</label></th><td><input type="text" id="mdd_accent" name="mdd_portal_brand[accent]" value="<?php echo esc_attr( $b['accent'] ); ?>" placeholder="#F26522"></td></tr>
				<tr><th scope="row"><label for="mdd_navy">Primary (navy)</label></th><td><input type="text" id="mdd_navy" name="mdd_portal_brand[navy]" value="<?php echo esc_attr( $b['navy'] ); ?>" placeholder="#1B2A4A"></td></tr>
				<tr><th scope="row"><label for="mdd_notify">New request alerts go to</label></th><td><input class="regular-text" type="email" id="mdd_notify" name="mdd_portal_brand[notify]" value="<?php echo esc_attr( $b['notify'] ); ?>"></td></tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/* -------------------------------------------------------------------------
 * Client access rules
 * ---------------------------------------------------------------------- */

add_filter( 'login_redirect', 'mdd_portal_login_redirect', 20, 3 );

function mdd_portal_login_redirect( $redirect_to, $requested, $user ) {
	if ( $user instanceof WP_User && mdd_portal_is_client( $user ) ) {
		return mdd_portal_url();
	}
	return $redirect_to;
}

add_action( 'admin_init', 'mdd_portal_block_admin', 1 );

function mdd_portal_block_admin() {
	if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return;
	}
	if ( is_user_logged_in() && mdd_portal_is_client() && ! current_user_can( 'edit_posts' ) ) {
		wp_safe_redirect( mdd_portal_url() );
		exit;
	}
}

add_filter( 'show_admin_bar', 'mdd_portal_admin_bar' );

function mdd_portal_admin_bar( $show ) {
	return mdd_portal_is_client() ? false : $show;
}

// Keep the portal page out of search engines and the Yoast sitemap.
add_filter( 'wp_robots', 'mdd_portal_robots' );

function mdd_portal_robots( $robots ) {
	if ( mdd_portal_is_portal_page() ) {
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
	}
	return $robots;
}

add_filter( 'wpseo_robots', 'mdd_portal_yoast_robots' );

function mdd_portal_yoast_robots( $value ) {
	return mdd_portal_is_portal_page() ? 'noindex, nofollow' : $value;
}

add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', 'mdd_portal_sitemap_exclude' );

function mdd_portal_sitemap_exclude( $ids ) {
	$page_id = (int) get_option( 'mdd_portal_page_id' );
	if ( $page_id ) {
		$ids[] = $page_id;
	}
	return $ids;
}

function mdd_portal_is_portal_page() {
	$page_id = (int) get_option( 'mdd_portal_page_id' );
	return $page_id && is_page( $page_id );
}

add_action( 'template_redirect', 'mdd_portal_nocache' );

function mdd_portal_nocache() {
	if ( mdd_portal_is_portal_page() ) {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Referrer-Policy: same-origin' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=()' );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}
}

/* -------------------------------------------------------------------------
 * Google Sheets (published CSV) helpers
 * ---------------------------------------------------------------------- */

function mdd_portal_host_ok( $url, $hosts ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	return $host && 'https' === $scheme && in_array( strtolower( $host ), $hosts, true );
}

function mdd_portal_cache_key( $url ) {
	return 'mdd_csv_' . md5( $url );
}

function mdd_portal_clear_cache( $post_id ) {
	foreach ( array( 'snapshot_csv', 'calendar_csv', 'directories_csv' ) as $key ) {
		$url = mdd_portal_get( $post_id, $key );
		if ( $url ) {
			delete_transient( mdd_portal_cache_key( $url ) );
		}
	}
}

function mdd_portal_csv( $url ) {
	if ( ! $url || ! mdd_portal_host_ok( $url, array( 'docs.google.com' ) ) ) {
		return null;
	}
	$key    = mdd_portal_cache_key( $url );
	$cached = get_transient( $key );
	if ( false !== $cached ) {
		return $cached;
	}
	$res = wp_remote_get( $url, array( 'timeout' => 12 ) );
	if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		return null;
	}
	$body = (string) wp_remote_retrieve_body( $res );
	if ( false !== stripos( substr( $body, 0, 200 ), '<html' ) ) {
		return null; // Got a sign-in page, not CSV: the tab is not published.
	}
	$rows = mdd_portal_parse_csv( $body );
	set_transient( $key, $rows, 15 * MINUTE_IN_SECONDS );
	return $rows;
}

function mdd_portal_parse_csv( $body ) {
	$body   = preg_replace( '/^\xEF\xBB\xBF/', '', $body );
	$rows   = array();
	$header = null;
	$fh     = fopen( 'php://temp', 'r+' );
	fwrite( $fh, $body );
	rewind( $fh );
	while ( ( $r = fgetcsv( $fh, 0, ',', '"', '\\' ) ) !== false ) {
		if ( null === $header ) {
			$header = array_map( 'trim', $r );
			continue;
		}
		if ( '' === trim( implode( '', $r ) ) ) {
			continue;
		}
		$row = array();
		foreach ( $header as $i => $h ) {
			if ( '' === $h ) {
				continue;
			}
			$row[ $h ] = isset( $r[ $i ] ) ? trim( $r[ $i ] ) : '';
		}
		$rows[] = $row;
	}
	fclose( $fh );
	return $rows;
}

function mdd_portal_num( $value ) {
	$clean = preg_replace( '/[^0-9.\-]/', '', (string) $value );
	return ( '' === $clean || ! is_numeric( $clean ) ) ? null : (float) $clean;
}

function mdd_portal_is_link_col( $col ) {
	return in_array( strtolower( $col ), array( 'link', 'url', 'listing url', 'post url' ), true );
}

/* -------------------------------------------------------------------------
 * Front-end assets
 * ---------------------------------------------------------------------- */

add_action( 'wp_enqueue_scripts', 'mdd_portal_assets' );

function mdd_portal_assets() {
	if ( ! mdd_portal_is_portal_page() ) {
		return;
	}
	$b = mdd_portal_brand();
	wp_register_style( 'mdd-portal', false, array(), MDD_PORTAL_VERSION );
	wp_enqueue_style( 'mdd-portal' );
	wp_add_inline_style( 'mdd-portal', ':root{--mdd-accent:' . $b['accent'] . ';--mdd-navy:' . $b['navy'] . ';}' . mdd_portal_css() );

	wp_register_script( 'mdd-portal', false, array(), MDD_PORTAL_VERSION, true );
	wp_enqueue_script( 'mdd-portal' );
	wp_add_inline_script( 'mdd-portal', mdd_portal_js() );
}

function mdd_portal_css() {
	return '
.mdd{--mdd-bg:#f6f7fb;--mdd-line:#e3e6ee;--mdd-muted:#5d6678;font-family:inherit;color:#1d2433;max-width:1180px;margin:0 auto;}
.mdd *{box-sizing:border-box}
.mdd-head{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;background:var(--mdd-navy);color:#fff;border-radius:16px;padding:22px 26px;margin-bottom:18px}
.mdd-head h2{margin:0;color:#fff;font-size:1.5rem;line-height:1.2}
.mdd-head p{margin:4px 0 0;opacity:.8;font-size:.95rem}
.mdd-head a{color:#fff}
.mdd-brand{display:flex;align-items:center;gap:14px}
.mdd-brand img{height:44px;width:auto}
.mdd-out{color:#fff;border:1px solid rgba(255,255,255,.4);padding:7px 14px;border-radius:999px;text-decoration:none;font-size:.9rem}
.mdd-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 18px;padding:0;list-style:none}
.mdd-tabs button{font:inherit;cursor:pointer;border:1px solid var(--mdd-line);background:#fff;color:#1d2433;padding:9px 16px;border-radius:999px}
.mdd-tabs button[aria-selected=true]{background:var(--mdd-accent);border-color:var(--mdd-accent);color:#fff}
.mdd-panel{display:none}.mdd-panel.is-on{display:block}
.mdd-card{background:#fff;border:1px solid var(--mdd-line);border-radius:14px;padding:22px;margin-bottom:16px}
.mdd-card h3{margin:0 0 10px;font-size:1.1rem}
.mdd-muted{color:var(--mdd-muted);font-size:.92rem}
.mdd-notice{background:#fff2e5;border-left:4px solid var(--mdd-accent,#FF6B2C);padding:10px 12px;border-radius:6px}
.mdd-stats{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;margin-bottom:16px}
.mdd-stat{background:#fff;border:1px solid var(--mdd-line);border-left:4px solid var(--mdd-accent);border-radius:12px;padding:16px}
.mdd-stat .l{font-size:.85rem;color:var(--mdd-muted)}
.mdd-stat .v{font-size:1.7rem;font-weight:700;color:var(--mdd-navy);margin-top:2px}
.mdd-stat .c{font-size:.85rem;margin-top:4px}
.mdd-up{color:#1a7f4b}.mdd-down{color:#b3261e}
.mdd-table{width:100%;border-collapse:collapse;font-size:.95rem}
.mdd-table th{text-align:left;font-weight:600;color:var(--mdd-muted);border-bottom:2px solid var(--mdd-line);padding:10px 8px}
.mdd-table td{border-bottom:1px solid var(--mdd-line);padding:10px 8px;vertical-align:top}
.mdd-scroll{overflow-x:auto}
.mdd-badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.8rem;background:#eef0f5;color:#1d2433;white-space:nowrap}
.mdd-badge.s-published,.mdd-badge.s-live,.mdd-badge.s-listed,.mdd-badge.s-done,.mdd-badge.s-verified{background:#e3f4ea;color:#1a7f4b}
.mdd-badge.s-scheduled,.mdd-badge.s-in-review,.mdd-badge.s-submitted,.mdd-badge.s-pending{background:#fff2e5;color:#9a4a00}
.mdd-badge.s-drafting,.mdd-badge.s-writing,.mdd-badge.s-in-progress{background:#e8eefc;color:#2346a8}
.mdd-badge.s-needs-fix,.mdd-badge.s-blocked{background:#fde8e6;color:#b3261e}
.mdd-frame{width:100%;border:0;border-radius:12px;background:#fff}
.mdd-frame.a{height:1100px}.mdd-frame.f{height:1050px}
.mdd-login{max-width:420px;margin:30px auto}
.mdd-login form p{margin:0 0 12px}
.mdd-login label{display:block;font-weight:600;margin-bottom:4px}
.mdd-login input[type=text],.mdd-login input[type=password]{width:100%;padding:10px 12px;border:1px solid var(--mdd-line);border-radius:10px;font:inherit}
.mdd-login input[type=submit],.mdd-btn{background:var(--mdd-accent);color:#fff;border:0;border-radius:999px;padding:10px 20px;font:inherit;cursor:pointer;text-decoration:none;display:inline-block}
.mdd-list{margin:0;padding-left:18px}.mdd-list li{margin:6px 0}
.mdd-form label{display:block;font-weight:600;margin-bottom:4px}
.mdd-form textarea,.mdd-form input[type=date],.mdd-form select{width:100%;padding:10px 12px;border:1px solid var(--mdd-line);border-radius:10px;font:inherit;background:#fff}
.mdd-form p{margin:0 0 14px}
.mdd-row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.mdd-note{padding:12px 14px;border-radius:10px;margin:0 0 14px}.mdd-note.ok{background:#e3f4ea;color:#1a7f4b}.mdd-note.err{background:#fde8e6;color:#b3261e}
@media (max-width:600px){.mdd-row{grid-template-columns:1fr}}
.mdd-form input[type=text],.mdd-form input[type=url]{width:100%;padding:10px 12px;border:1px solid var(--mdd-line);border-radius:10px;font:inherit;background:#fff}
.mdd-help{font-size:.85rem;color:var(--mdd-muted);margin:4px 0 0}
.mdd-rep-row{display:grid;grid-template-columns:2fr 1fr 1fr 2fr auto;gap:8px;margin-bottom:8px}
.mdd-rep-row button,.mdd-add-row{font:inherit;cursor:pointer;border:1px solid var(--mdd-line);background:#fff;border-radius:999px;padding:6px 12px}
.mdd-progress{height:8px;background:#eef0f5;border-radius:99px;overflow:hidden;margin:6px 0 12px}.mdd-progress span{display:block;height:100%;background:var(--mdd-accent)}
.mdd-check{list-style:none;margin:0;padding:0}.mdd-check li{padding:6px 0;border-bottom:1px solid var(--mdd-line)}.mdd-check li.done{color:var(--mdd-muted);text-decoration:line-through}
.mdd-check li:before{content:"\\25CB";margin-right:8px;color:var(--mdd-accent)}.mdd-check li.done:before{content:"\\2713"}
.mdd-feed{list-style:none;margin:0;padding:0}.mdd-feed li{display:flex;gap:14px;padding:8px 0;border-bottom:1px solid var(--mdd-line)}.mdd-feed .d{min-width:90px;color:var(--mdd-muted);font-size:.9rem}
.mdd-swatches{display:flex;gap:10px;flex-wrap:wrap}.mdd-swatch{width:64px;text-align:center;font-size:.75rem}.mdd-swatch i{display:block;height:48px;border-radius:10px;border:1px solid var(--mdd-line);margin-bottom:4px}
.mdd-save{position:sticky;bottom:12px;background:#fff;border:1px solid var(--mdd-line);border-radius:14px;padding:12px 16px;display:flex;justify-content:space-between;align-items:center;gap:10px;box-shadow:0 4px 18px rgba(0,0,0,.06)}
@media (max-width:700px){.mdd-rep-row{grid-template-columns:1fr}}
.mdd-badge.s-received{background:#eef0f5}.mdd-badge.s-waiting-on-you{background:#fff2e5;color:#9a4a00}
.mdd-reply{margin-top:6px;padding:8px 10px;background:#f6f7fb;border-left:3px solid var(--mdd-accent);border-radius:6px;font-size:.9rem}
@media (max-width:600px){.mdd-frame.a{height:1500px}.mdd-head{padding:18px}}
';
}

function mdd_portal_js() {
	return 'document.addEventListener("click",function(e){var b=e.target.closest(".mdd-add-row");if(b){e.preventDefault();var t=document.getElementById(b.dataset.tpl),w=document.getElementById(b.dataset.into);if(t&&w){var n=w.children.length;w.insertAdjacentHTML("beforeend",t.innerHTML.replace(/__i__/g,n));}}var r=e.target.closest(".mdd-del-row");if(r){e.preventDefault();r.closest(".mdd-rep-row").remove();}});' . '(function(){document.querySelectorAll(".mdd").forEach(function(root){var tabs=root.querySelectorAll(".mdd-tabs button");function show(id){tabs.forEach(function(t){var on=t.dataset.tab===id;t.setAttribute("aria-selected",on?"true":"false");});root.querySelectorAll(".mdd-panel").forEach(function(p){p.classList.toggle("is-on",p.id==="mdd-"+id);});}tabs.forEach(function(t){t.addEventListener("click",function(){show(t.dataset.tab);if(history.replaceState){history.replaceState(null,"","#"+t.dataset.tab);}});});var h=(location.hash||"").replace("#","");if(h&&root.querySelector("#mdd-"+h)){show(h);}});})();';
}

/* -------------------------------------------------------------------------
 * Shortcode: [mapdrop_portal]
 * ---------------------------------------------------------------------- */

add_shortcode( 'mapdrop_portal', 'mdd_portal_shortcode' );

function mdd_portal_shortcode() {
	if ( ! is_user_logged_in() ) {
		return mdd_portal_login_view();
	}

	$client_id = 0;
	if ( current_user_can( 'manage_options' ) ) {
		$client_id = isset( $_GET['client'] ) ? absint( $_GET['client'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $client_id ) {
			return mdd_portal_admin_index();
		}
		if ( isset( $_GET['mdd_refresh'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'mdd_refresh_' . $client_id ) ) {
			mdd_portal_clear_cache( $client_id );
		}
	} else {
		$client_id = (int) get_user_meta( get_current_user_id(), 'mdd_client_id', true );
	}

	$client = $client_id ? get_post( $client_id ) : null;
	if ( ! $client || 'mdd_client' !== $client->post_type || 'publish' !== $client->post_status ) {
		return '<div class="mdd"><div class="mdd-card"><h3>Your portal is almost ready</h3><p>We are still connecting your dashboard. Michael will let you know as soon as it is live.</p><p><a class="mdd-btn" href="' . esc_url( wp_logout_url( mdd_portal_url() ) ) . '">Log out</a></p></div></div>';
	}

	return mdd_portal_render( $client );
}

function mdd_portal_login_view() {
	$b    = mdd_portal_brand();
	$html = '<div class="mdd mdd-login"><div class="mdd-card">';
	if ( $b['logo'] ) {
		$html .= '<p><img src="' . esc_url( $b['logo'] ) . '" alt="MapDrop Digital" style="height:48px;width:auto"></p>';
	}
	$pending_token = isset( $_GET['mdd2fa'] ) ? sanitize_text_field( wp_unslash( $_GET['mdd2fa'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	if ( $pending_token && mdd_2fa_pending( $pending_token ) ) {
		return $html . mdd_2fa_view( $pending_token ) . '</div></div>';
	}
	$html .= '<h3>Client Portal</h3><p class="mdd-muted">Log in to see your results, upcoming content and requests.</p>';
	$why   = array(
		'expired' => 'That sign-in code expired. Please log in again.',
		'locked'  => 'Too many wrong codes. Please log in again to get a new one.',
	);
	$e     = isset( $_GET['mdd2fa_err'] ) ? sanitize_key( $_GET['mdd2fa_err'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	if ( isset( $why[ $e ] ) ) {
		$html .= '<p class="mdd-notice">' . esc_html( $why[ $e ] ) . '</p>';
	}
	$html .= wp_login_form(
		array(
			'echo'           => false,
			'redirect'       => mdd_portal_url(),
			'label_username' => 'Email or username',
			'label_log_in'   => 'Log in',
			'remember'       => true,
		)
	);
	$html .= '<p class="mdd-muted"><a href="' . esc_url( wp_lostpassword_url( mdd_portal_url() ) ) . '">Forgot your password?</a></p>';
	$html .= '</div></div>';
	return $html;
}

function mdd_portal_admin_index() {
	if ( function_exists( 'mdd_hqh_render' ) ) {
		return mdd_hqh_render();
	}
	$clients = get_posts(
		array(
			'post_type'   => 'mdd_client',
			'numberposts' => -1,
			'orderby'     => 'title',
			'order'       => 'ASC',
		)
	);
	$html = '<div class="mdd"><div class="mdd-card"><h3>Client portals (admin view)</h3><p class="mdd-muted">Portal version ' . esc_html( MDD_PORTAL_VERSION ) . '</p>';
	if ( ! $clients ) {
		$html .= '<p>No clients yet. Add one in WordPress under <a href="' . esc_url( admin_url( 'post-new.php?post_type=mdd_client' ) ) . '">Client Portals &gt; Add Client</a>.</p>';
	} else {
		$html .= '<ul class="mdd-list">';
		foreach ( $clients as $c ) {
			$html .= '<li><a href="' . esc_url( mdd_portal_url( array( 'client' => $c->ID ) ) ) . '">' . esc_html( get_the_title( $c ) ) . '</a></li>';
		}
		$html .= '</ul>';
	}
	$html .= '</div></div>';
	return $html;
}

function mdd_portal_render( $client ) {
	$id      = $client->ID;
	$b       = mdd_portal_brand();
	$name    = get_the_title( $client );
	$website = mdd_portal_get( $id, 'website' );
	$user    = wp_get_current_user();

	$tabs = array(
		'overview'    => 'Overview',
		'analytics'   => 'Analytics',
		'content'     => 'Content',
		'directories' => 'Directories',
		'requests'    => 'Requests',
		'profile'     => 'Brand Profile',
		'files'       => 'Files',
		'plan'        => 'Your Plan',
	);

	ob_start();
	?>
	<div class="mdd">
		<div class="mdd-head">
			<div class="mdd-brand">
				<?php if ( $b['logo'] ) : ?><img src="<?php echo esc_url( $b['logo'] ); ?>" alt="MapDrop Digital"><?php endif; ?>
				<div>
					<h2><?php echo esc_html( $name ); ?></h2>
					<p><?php if ( $website ) : ?><a href="<?php echo esc_url( $website ); ?>" target="_blank" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://(www\.)?#', '', untrailingslashit( $website ) ) ); ?></a> · <?php endif; ?>Hi <?php echo esc_html( $user->first_name ? $user->first_name : $user->display_name ); ?></p>
				</div>
			</div>
			<a class="mdd-out" href="<?php echo esc_url( wp_logout_url( mdd_portal_url() ) ); ?>">Log out</a>
		</div>

		<div class="mdd-tabs" role="tablist">
			<?php $first = true; foreach ( $tabs as $key => $label ) : ?>
				<button type="button" role="tab" data-tab="<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></button>
			<?php $first = false; endforeach; ?>
		</div>

		<section class="mdd-panel is-on" id="mdd-overview"><?php echo mdd_portal_overview( $id ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-analytics"><?php echo mdd_portal_analytics( $id ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-content"><?php echo mdd_portal_table_panel( $id, 'calendar_csv', 'Content calendar', 'Every article we have planned, in progress or published for you.' ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-directories"><?php echo mdd_portal_table_panel( $id, 'directories_csv', 'Directory listings', 'Where your business is listed online, and the status of each listing.' ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-requests"><?php echo mdd_portal_requests( $id, $name, $user ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-profile"><?php echo mdd_portal_profile_tab( $id ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-files"><?php echo mdd_portal_files_tab( $id ); // phpcs:ignore ?></section>
		<section class="mdd-panel" id="mdd-plan"><?php echo mdd_portal_plan_tab( $id, $user ); // phpcs:ignore ?></section>
	</div>
	<?php
	return ob_get_clean();
}

function mdd_portal_overview( $id ) {
	$html  = '';
	$month = mdd_portal_get( $id, 'summary_month' );
	$sum   = mdd_portal_get( $id, 'summary' );

	$html .= '<div class="mdd-card"><h3>' . esc_html( $month ? 'Your ' . $month . ' recap' : 'Your monthly recap' ) . '</h3>';
	$html .= $sum ? wpautop( wp_kses_post( $sum ) ) : '<p class="mdd-muted">Your first monthly recap will show up here at the end of your first month.</p>';
	$html .= '</div>';
	$html .= mdd_portal_checklist_card( $id );
	$html .= mdd_portal_feed_card( $id );

	// Monthly snapshot cards: latest month vs the one before.
	$rows = mdd_portal_csv( mdd_portal_get( $id, 'snapshot_csv' ) );
	if ( $rows ) {
		$by_month = array();
		foreach ( $rows as $r ) {
			$m = isset( $r['Month'] ) ? $r['Month'] : '';
			$k = isset( $r['Metric'] ) ? $r['Metric'] : '';
			if ( '' === $m || '' === $k ) {
				continue;
			}
			$by_month[ $m ][ $k ] = isset( $r['Value'] ) ? $r['Value'] : '';
		}
		$months = array_keys( $by_month );
		if ( $months ) {
			$latest = end( $months );
			$prev   = count( $months ) > 1 ? $months[ count( $months ) - 2 ] : null;
			$html  .= '<p class="mdd-muted" style="margin:0 0 8px">' . esc_html( $latest ) . ( $prev ? ' compared with ' . esc_html( $prev ) : '' ) . '</p><div class="mdd-stats">';
			foreach ( $by_month[ $latest ] as $metric => $value ) {
				$change = '';
				if ( $prev && isset( $by_month[ $prev ][ $metric ] ) ) {
					$now = mdd_portal_num( $value );
					$was = mdd_portal_num( $by_month[ $prev ][ $metric ] );
					if ( null !== $now && null !== $was && 0.0 !== $was ) {
						$pct    = round( ( $now - $was ) / abs( $was ) * 100 );
						$cls    = $pct >= 0 ? 'mdd-up' : 'mdd-down';
						$change = '<div class="c ' . $cls . '">' . ( $pct >= 0 ? '▲ ' : '▼ ' ) . esc_html( abs( $pct ) ) . '% vs last month</div>';
					}
				}
				$html .= '<div class="mdd-stat"><div class="l">' . esc_html( $metric ) . '</div><div class="v">' . esc_html( $value ) . '</div>' . $change . '</div>';
			}
			$html .= '</div>';
		}
	}

	// Coming up next: the next three calendar items that are not published yet.
	$cal = mdd_portal_csv( mdd_portal_get( $id, 'calendar_csv' ) );
	if ( $cal ) {
		$next = array();
		foreach ( $cal as $r ) {
			$status = strtolower( isset( $r['Status'] ) ? $r['Status'] : '' );
			if ( 'published' !== $status && 'live' !== $status && ! empty( $r['Title'] ) ) {
				$next[] = $r;
			}
			if ( count( $next ) >= 3 ) {
				break;
			}
		}
		if ( $next ) {
			$html .= '<div class="mdd-card"><h3>Coming up next</h3><ul class="mdd-list">';
			foreach ( $next as $r ) {
				$date  = isset( $r['Publish Date'] ) ? $r['Publish Date'] : '';
				$html .= '<li><strong>' . esc_html( $r['Title'] ) . '</strong>' . ( $date ? ' <span class="mdd-muted">· ' . esc_html( $date ) . '</span>' : '' ) . '</li>';
			}
			$html .= '</ul></div>';
		}
	}

	$open = 0;
	foreach ( mdd_portal_client_requests( $id, 100 ) as $r ) {
		if ( 'Done' !== get_post_meta( $r->ID, '_mdd_status', true ) ) {
			$open++;
		}
	}
	if ( $open ) {
		$html .= '<div class="mdd-card"><h3>Open requests</h3><p>You have <strong>' . esc_html( $open ) . '</strong> request' . ( 1 === $open ? '' : 's' ) . ' in progress. See the Requests tab for updates.</p></div>';
	}

	$drive = mdd_portal_get( $id, 'drive_url' );
	if ( $drive ) {
		$html .= '<div class="mdd-card"><h3>Your files</h3><p>Reports, audits and anything we share with you live in one folder.</p><p><a class="mdd-btn" href="' . esc_url( $drive ) . '" target="_blank" rel="noopener">Open your files</a></p></div>';
	}
	return $html;
}

function mdd_portal_analytics( $id ) {
	$url = mdd_portal_get( $id, 'looker_url' );
	if ( ! $url || ! mdd_portal_host_ok( $url, array( 'lookerstudio.google.com', 'datastudio.google.com' ) ) ) {
		return '<div class="mdd-card"><h3>Analytics</h3><p class="mdd-muted">Your live analytics dashboard is being connected. It will show your website visitors, Google search results and more.</p></div>';
	}
	return '<div class="mdd-card" style="padding:10px"><iframe class="mdd-frame a" src="' . esc_url( $url ) . '" title="Analytics dashboard" loading="lazy" allowfullscreen></iframe></div><p class="mdd-muted">Data updates automatically from Google. Use the date picker in the top corner to change the range.</p>';
}

function mdd_portal_table_panel( $id, $key, $title, $intro ) {
	$url  = mdd_portal_get( $id, $key );
	$rows = mdd_portal_csv( $url );
	$html = '<div class="mdd-card"><h3>' . esc_html( $title ) . '</h3><p class="mdd-muted">' . esc_html( $intro ) . '</p>';

	if ( null === $rows ) {
		$html .= '<p>' . ( $url ? 'We could not load this right now. Please check back shortly.' : 'This section is being set up.' ) . '</p></div>';
		return $html;
	}
	if ( ! $rows ) {
		$html .= '<p>Nothing here yet.</p></div>';
		return $html;
	}

	$cols  = array_keys( $rows[0] );
	$html .= '<div class="mdd-scroll"><table class="mdd-table"><thead><tr>';
	foreach ( $cols as $c ) {
		$html .= '<th>' . esc_html( mdd_portal_is_link_col( $c ) ? '' : $c ) . '</th>';
	}
	$html .= '</tr></thead><tbody>';
	foreach ( $rows as $r ) {
		$html .= '<tr>';
		foreach ( $cols as $c ) {
			$v = isset( $r[ $c ] ) ? $r[ $c ] : '';
			if ( 'status' === strtolower( $c ) && '' !== $v ) {
				$cell = '<span class="mdd-badge s-' . esc_attr( sanitize_title( $v ) ) . '">' . esc_html( $v ) . '</span>';
			} elseif ( mdd_portal_is_link_col( $c ) && preg_match( '#^https?://#i', $v ) ) {
				$cell = '<a href="' . esc_url( $v ) . '" target="_blank" rel="noopener">View</a>';
			} else {
				$cell = esc_html( $v );
			}
			$html .= '<td>' . $cell . '</td>';
		}
		$html .= '</tr>';
	}
	$html .= '</tbody></table></div></div>';
	return $html;
}

function mdd_portal_requests( $id, $name, $user ) {
	$url  = mdd_portal_get( $id, 'form_url' );
	$card = '<div class="mdd-card"><h3>Send us a request</h3><p class="mdd-muted">New page, a fix, a post idea, anything. It goes straight onto our task list, and you can track it below.</p>';

	if ( ! $url || ! mdd_portal_host_ok( $url, array( 'docs.google.com' ) ) ) {
		return $card . '<p>Email <a href="mailto:hello@mapdropdigital.com">hello@mapdropdigital.com</a> and we will get it on the list.</p></div>';
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	if ( isset( $_GET['mdd_sent'] ) ) {
		$card .= '1' === $_GET['mdd_sent']
			? '<p class="mdd-note ok">Thanks! Your request is on our list. You can follow its status below.</p>'
			: '<p class="mdd-note err">Sorry, that did not go through. Please try again, or email <a href="mailto:hello@mapdropdigital.com">hello@mapdropdigital.com</a>.</p>';
	}
	// phpcs:enable

	$map = mdd_portal_form_map( $url );
	if ( ! $map ) {
		// Fallback: open the Google Form in a new tab with client details filled in.
		$link = str_replace( array( 'MDDCLIENT', 'MDDEMAIL' ), array( rawurlencode( $name ), rawurlencode( $user->user_email ) ), $url );
		return $card . '<p><a class="mdd-btn" href="' . esc_url( $link ) . '" target="_blank" rel="noopener">Open the request form</a></p></div>' . mdd_portal_request_history( $id );
	}

	$action = mdd_portal_url( current_user_can( 'manage_options' ) ? array( 'client' => $id ) : array() );
	ob_start();
	?>
	<form class="mdd-form" method="post" action="<?php echo esc_url( $action ); ?>#requests">
		<?php wp_nonce_field( 'mdd_request_' . $id, 'mdd_request_nonce' ); ?>
		<input type="hidden" name="mdd_request_client" value="<?php echo esc_attr( $id ); ?>">
		<p><label for="mdd_need">What do you need? *</label><textarea id="mdd_need" name="mdd_need" rows="5" required maxlength="4000"></textarea></p>
		<div class="mdd-row">
			<p><label for="mdd_priority">Priority</label><select id="mdd_priority" name="mdd_priority"><option>Normal</option><option>Low</option><option>Urgent</option></select></p>
			<p><label for="mdd_due">Needed by</label><input type="date" id="mdd_due" name="mdd_due"></p>
		</div>
		<p><label for="mdd_links">Links or files</label><textarea id="mdd_links" name="mdd_links" rows="2" maxlength="2000" placeholder="Paste links to photos, documents or pages (Google Drive, Dropbox, etc.)"></textarea></p>
		<p class="mdd-muted">Sending as <?php echo esc_html( $user->user_email ); ?> for <?php echo esc_html( $name ); ?>.</p>
		<p><button type="submit" class="mdd-btn">Send request</button></p>
	</form>
	<?php
	return $card . ob_get_clean() . '</div>' . mdd_portal_request_history( $id );
}

/**
 * Reads the Google Form's public page once and maps question titles to entry IDs.
 */
function mdd_portal_form_map( $url ) {
	$view = preg_replace( '#/viewform.*$#', '/viewform', strtok( $url, '?' ) );
	if ( false === strpos( $view, '/viewform' ) ) {
		return null;
	}
	$key = 'mdd_form_' . md5( $view );
	$map = get_transient( $key );
	if ( false !== $map ) {
		return $map ? $map : null;
	}
	$res = wp_remote_get( $view, array( 'timeout' => 12 ) );
	$map = array();
	if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
		$body = wp_remote_retrieve_body( $res );
		if ( preg_match( '/FB_PUBLIC_LOAD_DATA_\s*=\s*(.*?);\s*<\/script>/s', $body, $m ) ) {
			$data = json_decode( $m[1], true );
			if ( isset( $data[1][1] ) && is_array( $data[1][1] ) ) {
				foreach ( $data[1][1] as $item ) {
					if ( isset( $item[1], $item[4][0][0] ) ) {
						$map[ trim( (string) $item[1] ) ] = (string) $item[4][0][0];
					}
				}
			}
		}
	}
	$required = array( 'Client', 'Your email', 'What do you need?' );
	foreach ( $required as $r ) {
		if ( empty( $map[ $r ] ) ) {
			$map = array();
			break;
		}
	}
	$map['_action'] = $map ? str_replace( '/viewform', '/formResponse', $view ) : '';
	set_transient( $key, $map ? $map : 0, $map ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
	return $map ? $map : null;
}

add_action( 'template_redirect', 'mdd_portal_handle_request', 5 );

function mdd_portal_handle_request() {
	if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || ! isset( $_POST['mdd_request_nonce'], $_POST['mdd_request_client'] ) ) { // phpcs:ignore
		return;
	}
	if ( ! is_user_logged_in() || ! mdd_portal_is_portal_page() ) {
		return;
	}
	$client_id = absint( $_POST['mdd_request_client'] );
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mdd_request_nonce'] ) ), 'mdd_request_' . $client_id ) ) {
		wp_die( 'This form expired. Please go back and try again.' );
	}

	// The client is decided on the server: clients can only post for their own portal.
	$user = wp_get_current_user();
	if ( ! current_user_can( 'manage_options' ) && (int) get_user_meta( $user->ID, 'mdd_client_id', true ) !== $client_id ) {
		wp_die( 'Not allowed.' );
	}
	$client = get_post( $client_id );
	if ( ! $client || 'mdd_client' !== $client->post_type ) {
		wp_die( 'Not allowed.' );
	}

	$back = add_query_arg( current_user_can( 'manage_options' ) ? array( 'client' => $client_id ) : array(), mdd_portal_url() );

	// Simple flood guard: one request every 20 seconds per user.
	$flood = 'mdd_req_' . $user->ID;
	if ( get_transient( $flood ) ) {
		wp_safe_redirect( add_query_arg( 'mdd_sent', '0', $back ) . '#requests' );
		exit;
	}

	$map  = mdd_portal_form_map( mdd_portal_get( $client_id, 'form_url' ) );
	$need = isset( $_POST['mdd_need'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mdd_need'] ) ) : '';
	$plan_actions = array(
		'cancel' => 'Plan: I would like to cancel my plan.',
		'change' => 'Plan: I would like to talk about changing my plan.',
	);
	if ( isset( $_POST['mdd_plan_action'] ) && isset( $plan_actions[ sanitize_key( $_POST['mdd_plan_action'] ) ] ) ) {
		$reason = isset( $_POST['mdd_plan_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mdd_plan_reason'] ) ) : '';
		$need   = $plan_actions[ sanitize_key( $_POST['mdd_plan_action'] ) ] . ( $reason ? "\n\nNote: " . $reason : '' );
	}
	if ( '' === trim( $need ) ) {
		wp_safe_redirect( add_query_arg( 'mdd_sent', '0', $back ) . '#requests' );
		exit;
	}

	$priority = isset( $_POST['mdd_priority'] ) ? sanitize_text_field( wp_unslash( $_POST['mdd_priority'] ) ) : 'Normal';
	if ( ! in_array( $priority, array( 'Normal', 'Low', 'Urgent' ), true ) ) {
		$priority = 'Normal';
	}
	$due   = isset( $_POST['mdd_due'] ) ? sanitize_text_field( wp_unslash( $_POST['mdd_due'] ) ) : '';
	$links = isset( $_POST['mdd_links'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mdd_links'] ) ) : '';

	// 1) Save in WordPress so the client can track it.
	$req_id = wp_insert_post(
		array(
			'post_type'    => 'mdd_request',
			'post_status'  => 'publish',
			'post_title'   => wp_trim_words( $need, 12, '...' ),
			'post_content' => $need,
			'post_author'  => $user->ID,
		),
		true
	);
	if ( is_wp_error( $req_id ) ) {
		wp_safe_redirect( add_query_arg( 'mdd_sent', '0', $back ) . '#requests' );
		exit;
	}
	update_post_meta( $req_id, '_mdd_client_id', $client_id );
	update_post_meta( $req_id, '_mdd_priority', $priority );
	update_post_meta( $req_id, '_mdd_due', preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ? $due : '' );
	update_post_meta( $req_id, '_mdd_links', $links );
	update_post_meta( $req_id, '_mdd_status', 'Received' );
	set_transient( $flood, 1, 20 );

	// 2) Alert MapDrop by email.
	$b = mdd_portal_brand();
	wp_mail(
		$b['notify'],
		'[Portal request] ' . get_the_title( $client ) . ( 'Urgent' === $priority ? ' (URGENT)' : '' ),
		"New request from the client portal\n\nClient: " . get_the_title( $client ) . "\nFrom: " . $user->user_email . "\nPriority: " . $priority . "\nNeeded by: " . ( $due ? $due : 'not given' ) . "\n\n" . $need . ( $links ? "\n\nLinks:\n" . $links : '' ) . "\n\nManage it: " . admin_url( 'post.php?post=' . $req_id . '&action=edit' ),
		array( 'Reply-To: ' . $user->user_email )
	);

	// 3) Forward to the Google Form (feeds the Requests sheet and Asana).
	if ( ! $map ) {
		wp_safe_redirect( add_query_arg( 'mdd_sent', '1', $back ) . '#requests' );
		exit;
	}
	$body = array(
		'entry.' . $map['Client']            => get_the_title( $client ),
		'entry.' . $map['Your email']        => $user->user_email,
		'entry.' . $map['What do you need?'] => $need,
	);
	if ( ! empty( $map['Priority'] ) ) {
		$body[ 'entry.' . $map['Priority'] ] = $priority;
	}
	if ( ! empty( $map['Links or files'] ) && '' !== $links ) {
		$body[ 'entry.' . $map['Links or files'] ] = $links;
	}
	if ( ! empty( $map['Needed by'] ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $due, $d ) ) {
		$body[ 'entry.' . $map['Needed by'] . '_year' ]  = $d[1];
		$body[ 'entry.' . $map['Needed by'] . '_month' ] = (string) (int) $d[2];
		$body[ 'entry.' . $map['Needed by'] . '_day' ]   = (string) (int) $d[3];
	}

	$res = wp_remote_post( $map['_action'], array( 'timeout' => 15, 'body' => $body ) );
	$ok  = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
	update_post_meta( $req_id, '_mdd_forwarded', $ok ? 'yes' : 'failed' );
	wp_safe_redirect( add_query_arg( 'mdd_sent', '1', $back ) . '#requests' );
	exit;
}


/* -------------------------------------------------------------------------
 * Requests: stored in WordPress so clients can track them
 * ---------------------------------------------------------------------- */

function mdd_portal_statuses() {
	return array( 'Received', 'In Progress', 'Waiting on You', 'Done' );
}

add_action( 'init', 'mdd_portal_register_requests' );

function mdd_portal_register_requests() {
	$cap = 'manage_options';
	register_post_type(
		'mdd_request',
		array(
			'labels'       => array(
				'name'          => 'Client Requests',
				'singular_name' => 'Client Request',
				'edit_item'     => 'Edit Client Request',
				'all_items'     => 'Requests',
			),
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => 'edit.php?post_type=mdd_client',
			'supports'     => array( 'title', 'editor' ),
			'map_meta_cap' => false,
			'capabilities' => array(
				'edit_post'          => $cap,
				'read_post'          => $cap,
				'delete_post'        => $cap,
				'edit_posts'         => $cap,
				'edit_others_posts'  => $cap,
				'publish_posts'      => $cap,
				'read_private_posts' => $cap,
				'delete_posts'       => $cap,
				'create_posts'       => 'do_not_allow',
			),
		)
	);
}

add_action( 'add_meta_boxes_mdd_request', 'mdd_portal_request_boxes' );

function mdd_portal_request_boxes() {
	add_meta_box( 'mdd_request_status', 'Status and reply to client', 'mdd_portal_request_box', 'mdd_request', 'side', 'high' );
	add_meta_box( 'mdd_request_info', 'Request details', 'mdd_portal_request_info_box', 'mdd_request', 'normal', 'high' );
}

function mdd_portal_request_box( $post ) {
	wp_nonce_field( 'mdd_request_save', 'mdd_request_admin_nonce' );
	$status = get_post_meta( $post->ID, '_mdd_status', true );
	$reply  = get_post_meta( $post->ID, '_mdd_reply', true );
	echo '<p><label for="mdd_status"><strong>Status</strong></label><br><select id="mdd_status" name="mdd_status" style="width:100%">';
	foreach ( mdd_portal_statuses() as $s ) {
		echo '<option ' . selected( $status, $s, false ) . '>' . esc_html( $s ) . '</option>';
	}
	echo '</select></p>';
	echo '<p><label for="mdd_reply"><strong>Note to client</strong></label><br><textarea id="mdd_reply" name="mdd_reply" rows="5" style="width:100%">' . esc_textarea( $reply ) . '</textarea><span class="description">Shown under this request in their portal.</span></p>';
}

function mdd_portal_request_info_box( $post ) {
	$client = (int) get_post_meta( $post->ID, '_mdd_client_id', true );
	$author = get_userdata( $post->post_author );
	$rows   = array(
		'Client'      => $client ? get_the_title( $client ) : '',
		'From'        => $author ? $author->user_email : '',
		'Priority'    => get_post_meta( $post->ID, '_mdd_priority', true ),
		'Needed by'   => get_post_meta( $post->ID, '_mdd_due', true ),
		'Links'       => get_post_meta( $post->ID, '_mdd_links', true ),
		'Sent to Google sheet' => get_post_meta( $post->ID, '_mdd_forwarded', true ),
	);
	echo '<table class="widefat striped"><tbody>';
	foreach ( $rows as $k => $v ) {
		echo '<tr><th style="width:170px">' . esc_html( $k ) . '</th><td>' . nl2br( esc_html( $v ) ) . '</td></tr>';
	}
	echo '</tbody></table><p class="description">The request text itself is in the editor above.</p>';
}

add_action( 'save_post_mdd_request', 'mdd_portal_request_save' );

function mdd_portal_request_save( $post_id ) {
	if ( ! isset( $_POST['mdd_request_admin_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mdd_request_admin_nonce'] ) ), 'mdd_request_save' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$status = isset( $_POST['mdd_status'] ) ? sanitize_text_field( wp_unslash( $_POST['mdd_status'] ) ) : 'Received';
	if ( in_array( $status, mdd_portal_statuses(), true ) ) {
		update_post_meta( $post_id, '_mdd_status', $status );
	}
	update_post_meta( $post_id, '_mdd_reply', isset( $_POST['mdd_reply'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mdd_reply'] ) ) : '' );
}

add_filter( 'manage_mdd_request_posts_columns', 'mdd_portal_request_cols' );

function mdd_portal_request_cols( $cols ) {
	return array(
		'cb'           => isset( $cols['cb'] ) ? $cols['cb'] : '',
		'title'        => 'Request',
		'mdd_client'   => 'Client',
		'mdd_status'   => 'Status',
		'mdd_priority' => 'Priority',
		'mdd_due'      => 'Needed by',
		'date'         => 'Sent',
	);
}

add_action( 'manage_mdd_request_posts_custom_column', 'mdd_portal_request_col', 10, 2 );

function mdd_portal_request_col( $col, $post_id ) {
	if ( 'mdd_client' === $col ) {
		$c = (int) get_post_meta( $post_id, '_mdd_client_id', true );
		echo esc_html( $c ? get_the_title( $c ) : '' );
	} elseif ( 'mdd_status' === $col ) {
		echo esc_html( get_post_meta( $post_id, '_mdd_status', true ) );
	} elseif ( 'mdd_priority' === $col ) {
		echo esc_html( get_post_meta( $post_id, '_mdd_priority', true ) );
	} elseif ( 'mdd_due' === $col ) {
		echo esc_html( get_post_meta( $post_id, '_mdd_due', true ) );
	}
}

function mdd_portal_client_requests( $client_id, $limit = 50 ) {
	return get_posts(
		array(
			'post_type'   => 'mdd_request',
			'post_status' => 'publish',
			'numberposts' => $limit,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'meta_key'    => '_mdd_client_id', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => (string) (int) $client_id, // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
}

function mdd_portal_request_history( $client_id ) {
	$reqs = mdd_portal_client_requests( $client_id );
	$html = '<div class="mdd-card"><h3>Your requests</h3>';
	if ( ! $reqs ) {
		return $html . '<p class="mdd-muted">Nothing yet. Requests you send will show up here with their status.</p></div>';
	}
	$html .= '<div class="mdd-scroll"><table class="mdd-table"><thead><tr><th>Sent</th><th>Request</th><th>Priority</th><th>Needed by</th><th>Status</th></tr></thead><tbody>';
	foreach ( $reqs as $r ) {
		$status = get_post_meta( $r->ID, '_mdd_status', true );
		$reply  = get_post_meta( $r->ID, '_mdd_reply', true );
		$due    = get_post_meta( $r->ID, '_mdd_due', true );
		$html  .= '<tr><td style="white-space:nowrap">' . esc_html( get_the_date( 'M j, Y', $r ) ) . '</td>';
		$html  .= '<td>' . nl2br( esc_html( $r->post_content ) );
		if ( $reply ) {
			$html .= '<div class="mdd-reply"><strong>MapDrop:</strong> ' . nl2br( esc_html( $reply ) ) . '</div>';
		}
		$html .= '</td><td>' . esc_html( get_post_meta( $r->ID, '_mdd_priority', true ) ) . '</td>';
		$html .= '<td style="white-space:nowrap">' . esc_html( $due ? date_i18n( 'M j, Y', strtotime( $due ) ) : '' ) . '</td>';
		$html .= '<td><span class="mdd-badge s-' . esc_attr( sanitize_title( $status ) ) . '">' . esc_html( $status ) . '</span></td></tr>';
	}
	return $html . '</tbody></table></div></div>';
}

/* -------------------------------------------------------------------------
 * Brand Profile (guided brand questions, filled by the client or by MapDrop)
 * ---------------------------------------------------------------------- */

function mdd_portal_profile_schema() {
	return array(
		'basics'    => array(
			'title'  => 'The basics',
			'fields' => array(
				'business_name' => array( 'Business name', 'text', '', true ),
				'website'       => array( 'Website', 'url', '', false ),
				'industry'      => array( 'Industry', 'text', 'For example: pet care, nonprofit, nutrition coaching.', false ),
				'founded'       => array( 'Year founded', 'text', '', false ),
				'founders'      => array( 'Founders or key people', 'text', '', false ),
				'description'   => array( 'What you do, and for whom', 'textarea', 'One or two sentences, like you would say it to a neighbor.', true ),
				'service_area'  => array( 'Where you serve', 'textarea', 'Neighborhoods, cities or online. Include anywhere you do NOT serve.', true ),
			),
		),
		'services'  => array(
			'title'  => 'What you sell',
			'fields' => array(
				'services' => array( 'Services, plans or products', 'services', 'Add one row per service. Prices help articles stay accurate.', true ),
			),
		),
		'audience'  => array(
			'title'  => 'Who you serve',
			'fields' => array(
				'ideal_customer' => array( 'Your ideal customer', 'textarea', 'Who are they, and what do they care about most?', true ),
				'not_fit'        => array( 'Who is not a fit', 'textarea', '', false ),
			),
		),
		'different' => array(
			'title'  => 'What makes you different',
			'fields' => array(
				'reasons'     => array( 'Top reasons people choose you', 'textarea', 'Three is perfect. One per line.', true ),
				'credentials' => array( 'Credentials, licenses, awards, numbers', 'textarea', 'Years in business, customers served, certifications. Only things that are true and current.', false ),
				'competitors' => array( 'Main competitors', 'textarea', 'Names or websites, one per line. We never link to or cite them.', false ),
			),
		),
		'voice'     => array(
			'title'  => 'Your voice',
			'fields' => array(
				'voice_words' => array( 'Three words for how you want to sound', 'text', 'For example: warm, professional, quietly confident.', true ),
				'humor'       => array( 'Humor', array( '', 'Welcome', 'Light only', 'Never' ), '', false ),
				'emoji'       => array( 'Emoji', array( '', 'Yes', 'Sparingly', 'No' ), '', false ),
				'words_use'   => array( 'Words to use (and what they replace)', 'textarea', 'One per line, like: pet parent | instead of owner', false ),
				'words_avoid' => array( 'Words or phrases to never use', 'textarea', 'One per line.', false ),
			),
		),
		'facts'     => array(
			'title'  => 'Facts we must get right',
			'fields' => array(
				'key_facts'   => array( 'Key facts', 'textarea', 'Names, numbers and details that must always be accurate. One per line.', false ),
				'never_claim' => array( 'Claims or topics to avoid', 'textarea', '', false ),
			),
		),
		'look'      => array(
			'title'  => 'Brand look',
			'fields' => array(
				'logo_url' => array( 'Logo link', 'url', 'Upload your logo to your shared folder (Files tab), then paste its link here.', false ),
				'colors'   => array( 'Brand colors', 'text', 'Hex codes if you know them, like #FF6B2C, #12233F.', false ),
				'fonts'    => array( 'Fonts', 'text', '', false ),
			),
		),
		'cta'       => array(
			'title'  => 'What readers should do next',
			'fields' => array(
				'ctas' => array( 'Calls to action', 'textarea', 'One per line, like: Book a meet and greet | https://yoursite.com/book', false ),
			),
		),
	);
}

function mdd_portal_profile( $client_id ) {
	$p = get_post_meta( $client_id, '_mdd_profile', true );
	$p = is_array( $p ) ? $p : array();
	if ( empty( $p['business_name'] ) ) {
		$p['business_name'] = get_the_title( $client_id );
	}
	if ( empty( $p['website'] ) ) {
		$p['website'] = mdd_portal_get( $client_id, 'website' );
	}
	return $p;
}

function mdd_portal_profile_progress( $client_id ) {
	$p     = mdd_portal_profile( $client_id );
	$total = 0;
	$done  = 0;
	foreach ( mdd_portal_profile_schema() as $sec ) {
		foreach ( $sec['fields'] as $key => $f ) {
			if ( empty( $f[3] ) ) {
				continue;
			}
			$total++;
			$v = isset( $p[ $key ] ) ? $p[ $key ] : '';
			if ( ( is_array( $v ) && count( $v ) ) || ( ! is_array( $v ) && '' !== trim( (string) $v ) ) ) {
				$done++;
			}
		}
	}
	return $total ? (int) round( $done / $total * 100 ) : 0;
}

function mdd_portal_profile_tab( $id ) {
	$p      = mdd_portal_profile( $id );
	$pct    = mdd_portal_profile_progress( $id );
	$action = mdd_portal_url( current_user_can( 'manage_options' ) ? array( 'client' => $id ) : array() );
	$saved  = isset( $_GET['mdd_profile'] ) ? sanitize_key( $_GET['mdd_profile'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	$upd    = get_post_meta( $id, '_mdd_profile_updated', true );

	ob_start();
	?>
	<div class="mdd-card">
		<h3>Your Brand Profile</h3>
		<p class="mdd-muted">This is what every article and post we write for you is based on. The more you tell us, the more it sounds like you. Update it anytime.</p>
		<div class="mdd-progress"><span style="width:<?php echo esc_attr( $pct ); ?>%"></span></div>
		<p class="mdd-muted"><?php echo esc_html( $pct ); ?>% of the key questions answered<?php echo $upd ? ' · last updated ' . esc_html( date_i18n( 'M j, Y', (int) $upd ) ) : ''; ?></p>
		<?php if ( 'saved' === $saved ) : ?><p class="mdd-note ok">Saved. Thank you! We'll review your changes.</p><?php endif; ?>
	</div>
	<form class="mdd-form" method="post" action="<?php echo esc_url( $action ); ?>#profile">
		<?php wp_nonce_field( 'mdd_profile_' . $id, 'mdd_profile_nonce' ); ?>
		<input type="hidden" name="mdd_profile_client" value="<?php echo esc_attr( $id ); ?>">
		<?php foreach ( mdd_portal_profile_schema() as $skey => $sec ) : ?>
			<div class="mdd-card">
				<h3><?php echo esc_html( $sec['title'] ); ?></h3>
				<?php foreach ( $sec['fields'] as $key => $f ) :
					list( $label, $type, $help, $req ) = $f;
					$fid = 'mddp_' . $key;
					$val = isset( $p[ $key ] ) ? $p[ $key ] : '';
					?>
					<p>
						<label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $label . ( $req ? ' *' : '' ) ); ?></label>
						<?php if ( 'services' === $type ) : ?>
							<span id="mdd-services">
								<?php
								$rows = is_array( $val ) && $val ? $val : array( array() );
								foreach ( $rows as $i => $r ) {
									echo mdd_portal_service_row( $i, $r ); // phpcs:ignore
								}
								?>
							</span>
							<template id="mdd-service-tpl"><?php echo mdd_portal_service_row( '__i__', array() ); // phpcs:ignore ?></template>
							<button type="button" class="mdd-add-row" data-tpl="mdd-service-tpl" data-into="mdd-services">+ Add a service</button>
						<?php elseif ( is_array( $type ) ) : ?>
							<select id="<?php echo esc_attr( $fid ); ?>" name="mddp[<?php echo esc_attr( $key ); ?>]">
								<?php foreach ( $type as $opt ) : ?><option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $val, $opt ); ?>><?php echo esc_html( '' === $opt ? 'Choose one' : $opt ); ?></option><?php endforeach; ?>
							</select>
						<?php elseif ( 'textarea' === $type ) : ?>
							<textarea id="<?php echo esc_attr( $fid ); ?>" name="mddp[<?php echo esc_attr( $key ); ?>]" rows="3" maxlength="3000"><?php echo esc_textarea( $val ); ?></textarea>
						<?php else : ?>
							<input type="<?php echo 'url' === $type ? 'url' : 'text'; ?>" id="<?php echo esc_attr( $fid ); ?>" name="mddp[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $val ); ?>" maxlength="500">
						<?php endif; ?>
						<?php if ( $help ) : ?><span class="mdd-help"><?php echo esc_html( $help ); ?></span><?php endif; ?>
					</p>
				<?php endforeach; ?>
			</div>
		<?php endforeach; ?>
		<div class="mdd-save"><span class="mdd-muted">Fields marked * matter most.</span><button type="submit" class="mdd-btn">Save Brand Profile</button></div>
	</form>
	<?php
	return ob_get_clean();
}

function mdd_portal_service_row( $i, $r ) {
	$v = function ( $k ) use ( $r ) {
		return isset( $r[ $k ] ) ? $r[ $k ] : '';
	};
	$n = 'mddp[services][' . $i . ']';
	return '<span class="mdd-rep-row">'
		. '<input type="text" name="' . esc_attr( $n . '[name]' ) . '" value="' . esc_attr( $v( 'name' ) ) . '" placeholder="Service name" aria-label="Service name">'
		. '<input type="text" name="' . esc_attr( $n . '[price]' ) . '" value="' . esc_attr( $v( 'price' ) ) . '" placeholder="Price, e.g. $27" aria-label="Price">'
		. '<input type="text" name="' . esc_attr( $n . '[unit]' ) . '" value="' . esc_attr( $v( 'unit' ) ) . '" placeholder="Per visit" aria-label="Unit">'
		. '<input type="url" name="' . esc_attr( $n . '[link]' ) . '" value="' . esc_attr( $v( 'link' ) ) . '" placeholder="Page link" aria-label="Page link">'
		. '<button type="button" class="mdd-del-row" aria-label="Remove row">✕</button></span>';
}

add_action( 'template_redirect', 'mdd_portal_handle_profile', 5 );

function mdd_portal_handle_profile() {
	if ( ! isset( $_POST['mdd_profile_nonce'], $_POST['mdd_profile_client'] ) || ! is_user_logged_in() || ! mdd_portal_is_portal_page() ) {
		return;
	}
	$client_id = absint( $_POST['mdd_profile_client'] );
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mdd_profile_nonce'] ) ), 'mdd_profile_' . $client_id ) ) {
		wp_die( 'This form expired. Please go back and try again.' );
	}
	$user     = wp_get_current_user();
	$is_admin = current_user_can( 'manage_options' );
	if ( ! $is_admin && (int) get_user_meta( $user->ID, 'mdd_client_id', true ) !== $client_id ) {
		wp_die( 'Not allowed.' );
	}
	$client = get_post( $client_id );
	if ( ! $client || 'mdd_client' !== $client->post_type ) {
		wp_die( 'Not allowed.' );
	}

	$in  = isset( $_POST['mddp'] ) && is_array( $_POST['mddp'] ) ? wp_unslash( $_POST['mddp'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$out = array();
	foreach ( mdd_portal_profile_schema() as $sec ) {
		foreach ( $sec['fields'] as $key => $f ) {
			$type = $f[1];
			$raw  = isset( $in[ $key ] ) ? $in[ $key ] : '';
			if ( 'services' === $type ) {
				$rows = array();
				foreach ( array_slice( (array) $raw, 0, 40 ) as $r ) {
					$r   = (array) $r;
					$row = array(
						'name'  => sanitize_text_field( isset( $r['name'] ) ? $r['name'] : '' ),
						'price' => sanitize_text_field( isset( $r['price'] ) ? $r['price'] : '' ),
						'unit'  => sanitize_text_field( isset( $r['unit'] ) ? $r['unit'] : '' ),
						'link'  => esc_url_raw( isset( $r['link'] ) ? $r['link'] : '' ),
					);
					if ( '' !== $row['name'] ) {
						$rows[] = $row;
					}
				}
				$out[ $key ] = $rows;
			} elseif ( is_array( $type ) ) {
				$out[ $key ] = in_array( $raw, $type, true ) ? $raw : '';
			} elseif ( 'textarea' === $type ) {
				$out[ $key ] = mb_substr( sanitize_textarea_field( (string) $raw ), 0, 3000 );
			} elseif ( 'url' === $type ) {
				$out[ $key ] = esc_url_raw( (string) $raw );
			} else {
				$out[ $key ] = mb_substr( sanitize_text_field( (string) $raw ), 0, 500 );
			}
		}
	}
	update_post_meta( $client_id, '_mdd_profile', $out );
	update_post_meta( $client_id, '_mdd_profile_updated', time() );

	if ( ! $is_admin ) {
		update_post_meta( $client_id, '_mdd_brief_status', 'changed' );
		$b = mdd_portal_brand();
		wp_mail(
			$b['notify'],
			'[Portal] Brand Profile updated: ' . get_the_title( $client ),
			get_the_title( $client ) . ' updated their Brand Profile (' . $user->user_email . ").\n\nReview the brief: " . admin_url( 'post.php?post=' . $client_id . '&action=edit' ) . '#mdd_portal_brief'
		);
	}

	$back = add_query_arg( array_merge( $is_admin ? array( 'client' => $client_id ) : array(), array( 'mdd_profile' => 'saved' ) ), mdd_portal_url() );
	wp_safe_redirect( $back . '#profile' );
	exit;
}

/* Brand brief: the profile as one clean, copyable brief (admin only). */

function mdd_portal_brief_markdown( $client_id ) {
	$p    = mdd_portal_profile( $client_id );
	$g    = function ( $k ) use ( $p ) {
		return isset( $p[ $k ] ) && ! is_array( $p[ $k ] ) ? trim( $p[ $k ] ) : '';
	};
	$out  = array( '# Brand brief: ' . $g( 'business_name' ), '' );
	$add  = function ( $title, $lines ) use ( &$out ) {
		$lines = array_values( array_filter( (array) $lines, 'strlen' ) );
		if ( $lines ) {
			$out[] = '## ' . $title;
			$out[] = '';
			foreach ( $lines as $l ) {
				$out[] = $l;
			}
			$out[] = '';
		}
	};
	$list = function ( $text ) {
		$items = array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) $text ) ), 'strlen' );
		return array_map(
			function ( $i ) {
				return '- ' . $i;
			},
			$items
		);
	};

	$add(
		'Business overview',
		array(
			$g( 'description' ),
			$g( 'website' ) ? 'Website: ' . $g( 'website' ) : '',
			$g( 'industry' ) ? 'Industry: ' . $g( 'industry' ) : '',
			$g( 'founded' ) ? 'Founded: ' . $g( 'founded' ) : '',
			$g( 'founders' ) ? 'Founders: ' . $g( 'founders' ) : '',
		)
	);
	$add( 'Service area', array( $g( 'service_area' ) ) );

	$svc = array();
	if ( ! empty( $p['services'] ) && is_array( $p['services'] ) ) {
		$svc[] = '| Service | Price | Unit | Page |';
		$svc[] = '|---|---|---|---|';
		foreach ( $p['services'] as $r ) {
			$svc[] = '| ' . implode( ' | ', array( $r['name'], $r['price'], $r['unit'], $r['link'] ) ) . ' |';
		}
	}
	$add( 'What we sell', $svc );
	$add( 'Target audience', array( $g( 'ideal_customer' ), $g( 'not_fit' ) ? 'Not a fit: ' . $g( 'not_fit' ) : '' ) );
	$add( 'What makes us different', $list( $g( 'reasons' ) ) );
	$add( 'Credentials and proof', $list( $g( 'credentials' ) ) );
	$add(
		'Brand voice',
		array(
			$g( 'voice_words' ) ? 'The vibe: ' . $g( 'voice_words' ) . '.' : '',
			$g( 'humor' ) ? 'Humor: ' . $g( 'humor' ) . '.' : '',
			$g( 'emoji' ) ? 'Emoji: ' . $g( 'emoji' ) . '.' : '',
		)
	);
	$add( 'Vocabulary: use these', $list( $g( 'words_use' ) ) );
	$add( 'Vocabulary: never use these', array_merge( array( '- Em dashes. Use commas, colons or periods instead.' ), $list( $g( 'words_avoid' ) ) ) );
	$add( 'Key facts for content accuracy', $list( $g( 'key_facts' ) ) );
	$add( 'Claims and topics to avoid', $list( $g( 'never_claim' ) ) );
	$add( 'Competitors (never cite or link)', $list( $g( 'competitors' ) ) );
	$add( 'Calls to action', $list( $g( 'ctas' ) ) );
	$add(
		'Brand look',
		array(
			$g( 'colors' ) ? 'Colors: ' . $g( 'colors' ) : '',
			$g( 'fonts' ) ? 'Fonts: ' . $g( 'fonts' ) : '',
			$g( 'logo_url' ) ? 'Logo: ' . $g( 'logo_url' ) : '',
		)
	);
	$add(
		'Content guardrails',
		array(
			'- Only reference the service area above. Never use places from another city as examples.',
			'- Never state a statistic unless it comes from a real, checkable source.',
			'- Never cite or link to competitors.',
			'- Only link to pages on the client\'s site that are confirmed to exist.',
			'- Headings in sentence case.',
		)
	);
	return implode( "\n", $out );
}

function mdd_portal_brief_box( $post ) {
	$status = get_post_meta( $post->ID, '_mdd_brief_status', true );
	$pct    = mdd_portal_profile_progress( $post->ID );
	echo '<p><strong>Profile ' . esc_html( $pct ) . '% complete.</strong> ';
	if ( 'changed' === $status ) {
		echo '<span style="color:#b3261e">The client changed their profile since the brief was last approved.</span>';
	} elseif ( 'approved' === $status ) {
		echo '<span style="color:#1a7f4b">Brief approved.</span>';
	}
	echo ' <a href="' . esc_url( mdd_portal_url( array( 'client' => $post->ID ) ) ) . '#profile" target="_blank" rel="noopener">Fill in or edit the profile</a></p>';
	echo '<textarea readonly id="mdd_brief_text" class="large-text code" rows="14">' . esc_textarea( mdd_portal_brief_markdown( $post->ID ) ) . '</textarea>';
	echo '<p><button type="button" class="button" onclick="var t=document.getElementById(\'mdd_brief_text\');t.select();navigator.clipboard&&navigator.clipboard.writeText(t.value);this.textContent=\'Copied\';">Copy brief</button> ';
	echo '<label style="margin-left:12px"><input type="checkbox" name="mdd_brief_approved" value="1" ' . checked( $status, 'approved', false ) . '> I reviewed this brief (clears the "changed" flag)</label></p>';
}

/* -------------------------------------------------------------------------
 * Onboarding checklist + work log (admin boxes, portal cards)
 * ---------------------------------------------------------------------- */

function mdd_portal_onboard_items() {
	return array(
		'kickoff' => 'Kickoff call done',
		'ga4'     => 'Google Analytics access shared with MapDrop',
		'gsc'     => 'Search Console access shared with MapDrop',
		'gbp'     => 'Google Business Profile access shared (if you have one)',
	);
}

function mdd_portal_onboard_box( $post ) {
	$done = (array) get_post_meta( $post->ID, '_mdd_onboard', true );
	foreach ( mdd_portal_onboard_items() as $k => $label ) {
		echo '<label style="display:block;margin:4px 0"><input type="checkbox" name="mdd_onboard[]" value="' . esc_attr( $k ) . '" ' . checked( in_array( $k, $done, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
	}
	echo '<p class="description">Brand Profile, logo and shared folder are checked automatically.</p>';
}

function mdd_portal_worklog_box( $post ) {
	$log = get_post_meta( $post->ID, '_mdd_worklog', true );
	echo '<p class="description">One line per piece of work, newest anywhere: <code>2026-12-03 | Published "Winter dog walking in Uptown"</code>. The latest 8 show on the client\'s Overview.</p>';
	echo '<textarea name="mdd_worklog" class="large-text" rows="8">' . esc_textarea( $log ) . '</textarea>';
}

add_action( 'save_post_mdd_client', 'mdd_portal_save_extras', 20, 2 );

function mdd_portal_save_extras( $post_id ) {
	if ( ! isset( $_POST['mdd_portal_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mdd_portal_nonce'] ) ), 'mdd_portal_save' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$valid = array_keys( mdd_portal_onboard_items() );
	$sel   = isset( $_POST['mdd_onboard'] ) ? array_map( 'sanitize_key', (array) $_POST['mdd_onboard'] ) : array();
	update_post_meta( $post_id, '_mdd_onboard', array_values( array_intersect( $sel, $valid ) ) );
	update_post_meta( $post_id, '_mdd_worklog', isset( $_POST['mdd_worklog'] ) ? sanitize_textarea_field( wp_unslash( $_POST['mdd_worklog'] ) ) : '' );
	if ( ! empty( $_POST['mdd_brief_approved'] ) ) {
		update_post_meta( $post_id, '_mdd_brief_status', 'approved' );
	}
}

function mdd_portal_checklist_card( $id ) {
	$done    = (array) get_post_meta( $id, '_mdd_onboard', true );
	$profile = mdd_portal_profile( $id );
	$items   = array(
		array( 'Fill in your Brand Profile (Brand Profile tab)', mdd_portal_profile_progress( $id ) >= 100 ),
		array( 'Add your logo (Brand Profile tab)', ! empty( $profile['logo_url'] ) ),
		array( 'Shared folder set up for your files', '' !== (string) mdd_portal_get( $id, 'drive_url' ) ),
	);
	foreach ( mdd_portal_onboard_items() as $k => $label ) {
		$items[] = array( $label, in_array( $k, $done, true ) );
	}
	$count = count( array_filter( wp_list_pluck( $items, 1 ) ) );
	if ( $count === count( $items ) ) {
		return '';
	}
	$html = '<div class="mdd-card"><h3>Getting set up</h3><div class="mdd-progress"><span style="width:' . esc_attr( round( $count / count( $items ) * 100 ) ) . '%"></span></div><p class="mdd-muted">' . esc_html( $count . ' of ' . count( $items ) . ' done' ) . '</p><ul class="mdd-check">';
	foreach ( $items as $it ) {
		$html .= '<li class="' . ( $it[1] ? 'done' : '' ) . '">' . esc_html( $it[0] ) . '</li>';
	}
	return $html . '</ul></div>';
}

function mdd_portal_worklog_entries( $id ) {
	$entries = array();
	foreach ( preg_split( '/\r?\n/', (string) get_post_meta( $id, '_mdd_worklog', true ) ) as $line ) {
		$parts = array_map( 'trim', explode( '|', $line, 2 ) );
		if ( 2 === count( $parts ) && '' !== $parts[1] && strtotime( $parts[0] ) ) {
			$entries[] = array( strtotime( $parts[0] ), $parts[1] );
		}
	}
	usort(
		$entries,
		function ( $a, $b ) {
			return $b[0] - $a[0];
		}
	);
	return $entries;
}

function mdd_portal_feed_card( $id ) {
	$entries = array_slice( mdd_portal_worklog_entries( $id ), 0, 8 );
	if ( ! $entries ) {
		return '';
	}
	$html = '<div class="mdd-card"><h3>What we did</h3><ul class="mdd-feed">';
	foreach ( $entries as $e ) {
		$html .= '<li><span class="d">' . esc_html( date_i18n( 'M j', $e[0] ) ) . '</span><span>' . esc_html( $e[1] ) . '</span></li>';
	}
	return $html . '</ul></div>';
}

/* -------------------------------------------------------------------------
 * Files tab
 * ---------------------------------------------------------------------- */

function mdd_portal_files_tab( $id ) {
	$p     = mdd_portal_profile( $id );
	$drive = mdd_portal_get( $id, 'drive_url' );
	$html  = '<div class="mdd-card"><h3>Your shared folder</h3>';
	if ( $drive && mdd_portal_host_ok( $drive, array( 'drive.google.com', 'docs.google.com' ) ) ) {
		$html .= '<p>Drop your logo, photos, documents and anything else we should use here. Only you and the MapDrop team can see it.</p><p><a class="mdd-btn" href="' . esc_url( $drive ) . '" target="_blank" rel="noopener">Open your shared folder</a></p><p class="mdd-help">Opens in Google Drive. Sign in with the email we shared it with.</p>';
	} else {
		$html .= '<p class="mdd-muted">Your shared folder is being set up. Until then, email files to <a href="mailto:hello@mapdropdigital.com">hello@mapdropdigital.com</a>.</p>';
	}
	$html .= '</div>';

	$html .= '<div class="mdd-card"><h3>Your brand at a glance</h3>';
	if ( ! empty( $p['logo_url'] ) ) {
		$html .= '<p><strong>Logo:</strong> <a href="' . esc_url( $p['logo_url'] ) . '" target="_blank" rel="noopener">View your logo</a></p>';
	}
	preg_match_all( '/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b/', isset( $p['colors'] ) ? $p['colors'] : '', $m );
	if ( ! empty( $m[0] ) ) {
		$html .= '<p><strong>Colors</strong></p><div class="mdd-swatches">';
		foreach ( array_slice( array_unique( $m[0] ), 0, 8 ) as $hex ) {
			$html .= '<span class="mdd-swatch"><i style="background:' . esc_attr( $hex ) . '"></i>' . esc_html( strtoupper( $hex ) ) . '</span>';
		}
		$html .= '</div>';
	}
	if ( ! empty( $p['fonts'] ) ) {
		$html .= '<p><strong>Fonts:</strong> ' . esc_html( $p['fonts'] ) . '</p>';
	}
	if ( empty( $p['logo_url'] ) && empty( $m[0] ) && empty( $p['fonts'] ) ) {
		$html .= '<p class="mdd-muted">Add your logo, colors and fonts in the Brand Profile tab and they will show here.</p>';
	}
	return $html . '</div>';
}


/* -------------------------------------------------------------------------
 * Your Plan: plan details, invoices, billing portal link, change/cancel
 * Billing itself stays with Stripe/Upwork: no card data ever touches WordPress.
 * ---------------------------------------------------------------------- */

function mdd_portal_plan_fields() {
	return array(
		'plan_name'    => array( 'Plan name', 'text', 'For example: The Residency (Local SEO).' ),
		'plan_price'   => array( 'Price', 'text', 'For example: $500 / month.' ),
		'plan_billing' => array( 'Billed through', 'text', 'Stripe, Upwork, invoice...' ),
		'plan_start'   => array( 'Started', 'text', 'For example: Dec 1, 2026.' ),
		'plan_renews'  => array( 'Renews or ends', 'text', 'For example: Renews Jan 1, 2027 or Ends Feb 28, 2027.' ),
		'plan_incl'    => array( 'What\'s included', 'textarea', 'One per line.' ),
		'plan_portal'  => array( 'Billing portal link', 'url', 'Stripe customer portal link (update card, receipts, cancel) or the Upwork contract link.' ),
		'plan_invoices' => array( 'Invoices and receipts', 'textarea', 'One per line: 2026-12-01 | December retainer | $500 | Paid | https://link-to-receipt' ),
	);
}

function mdd_portal_plan_box( $post ) {
	echo '<table class="form-table" role="presentation"><tbody>';
	foreach ( mdd_portal_plan_fields() as $k => $f ) {
		$v = get_post_meta( $post->ID, '_mdd_' . $k, true );
		echo '<tr><th scope="row"><label for="mdd_' . esc_attr( $k ) . '">' . esc_html( $f[0] ) . '</label></th><td>';
		if ( 'textarea' === $f[1] ) {
			echo '<textarea class="large-text" rows="4" id="mdd_' . esc_attr( $k ) . '" name="mdd_' . esc_attr( $k ) . '">' . esc_textarea( $v ) . '</textarea>';
		} else {
			echo '<input class="large-text" type="' . ( 'url' === $f[1] ? 'url' : 'text' ) . '" id="mdd_' . esc_attr( $k ) . '" name="mdd_' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<p class="description">' . esc_html( $f[2] ) . '</p></td></tr>';
	}
	echo '</tbody></table>';
}

add_action( 'save_post_mdd_client', 'mdd_portal_save_plan', 21 );

function mdd_portal_save_plan( $post_id ) {
	if ( ! isset( $_POST['mdd_portal_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mdd_portal_nonce'] ) ), 'mdd_portal_save' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	foreach ( mdd_portal_plan_fields() as $k => $f ) {
		$raw = isset( $_POST[ 'mdd_' . $k ] ) ? wp_unslash( $_POST[ 'mdd_' . $k ] ) : ''; // phpcs:ignore
		$val = 'url' === $f[1] ? esc_url_raw( $raw ) : ( 'textarea' === $f[1] ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw ) );
		update_post_meta( $post_id, '_mdd_' . $k, $val );
	}
}

function mdd_portal_plan_tab( $id, $user ) {
	$g      = function ( $k ) use ( $id ) {
		return trim( (string) get_post_meta( $id, '_mdd_' . $k, true ) );
	};
	$action = mdd_portal_url( current_user_can( 'manage_options' ) ? array( 'client' => $id ) : array() );
	$html   = '<div class="mdd-card"><h3>Your plan</h3>';
	if ( ! $g( 'plan_name' ) ) {
		$html .= '<p class="mdd-muted">Your plan details will show here once your agreement is set up.</p>';
	} else {
		$html .= '<div class="mdd-stats">';
		foreach ( array( 'plan_name' => 'Plan', 'plan_price' => 'Price', 'plan_start' => 'Started', 'plan_renews' => 'Renews or ends' ) as $k => $label ) {
			if ( $g( $k ) ) {
				$html .= '<div class="mdd-stat"><div class="l">' . esc_html( $label ) . '</div><div class="v" style="font-size:1.15rem">' . esc_html( $g( $k ) ) . '</div></div>';
			}
		}
		$html .= '</div>';
		if ( $g( 'plan_incl' ) ) {
			$html .= '<p><strong>What\'s included</strong></p><ul class="mdd-list">';
			foreach ( array_filter( array_map( 'trim', preg_split( '/\r?\n/', $g( 'plan_incl' ) ) ), 'strlen' ) as $line ) {
				$html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul>';
		}
		if ( $g( 'plan_billing' ) ) {
			$html .= '<p class="mdd-muted">Billed through ' . esc_html( $g( 'plan_billing' ) ) . '.</p>';
		}
	}
	$portal = $g( 'plan_portal' );
	if ( $portal ) {
		$html .= '<p><a class="mdd-btn" href="' . esc_url( $portal ) . '" target="_blank" rel="noopener">Manage billing and payment method</a></p><p class="mdd-help">Opens our secure payment provider. MapDrop never sees or stores your card details.</p>';
	}
	$html .= '</div>';

	// Invoices.
	$rows = array();
	foreach ( preg_split( '/\r?\n/', $g( 'plan_invoices' ) ) as $line ) {
		$parts = array_map( 'trim', explode( '|', $line ) );
		if ( count( $parts ) >= 3 && strtotime( $parts[0] ) ) {
			$rows[] = array_pad( $parts, 5, '' );
		}
	}
	usort(
		$rows,
		function ( $a, $b ) {
			return strtotime( $b[0] ) - strtotime( $a[0] );
		}
	);
	$html .= '<div class="mdd-card"><h3>Invoices and receipts</h3>';
	if ( ! $rows ) {
		$html .= '<p class="mdd-muted">' . ( $portal ? 'Your receipts are available in the billing portal above.' : 'No invoices yet.' ) . '</p>';
	} else {
		$html .= '<div class="mdd-scroll"><table class="mdd-table"><thead><tr><th>Date</th><th>Description</th><th>Amount</th><th>Status</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$link  = preg_match( '#^https://#i', $r[4] ) ? '<a href="' . esc_url( $r[4] ) . '" target="_blank" rel="noopener">Receipt</a>' : '';
			$html .= '<tr><td style="white-space:nowrap">' . esc_html( date_i18n( 'M j, Y', strtotime( $r[0] ) ) ) . '</td><td>' . esc_html( $r[1] ) . '</td><td>' . esc_html( $r[2] ) . '</td><td>' . ( $r[3] ? '<span class="mdd-badge s-' . esc_attr( sanitize_title( $r[3] ) ) . '">' . esc_html( $r[3] ) . '</span>' : '' ) . '</td><td>' . $link . '</td></tr>';
		}
		$html .= '</tbody></table></div>';
	}
	$html .= '</div>';

	// Change or cancel: sent as a request, handled by a person.
	if ( $g( 'plan_name' ) ) {
		$nonce = wp_nonce_field( 'mdd_request_' . $id, 'mdd_request_nonce', true, false );
		$html .= '<div class="mdd-card"><h3>Change or cancel your plan</h3><p class="mdd-muted">Tell us here and Michael will confirm within one business day. No phone tag, no hoops.</p>';
		$html .= '<form class="mdd-form" method="post" action="' . esc_url( $action ) . '#requests">' . $nonce . '<input type="hidden" name="mdd_request_client" value="' . esc_attr( $id ) . '"><input type="hidden" name="mdd_need" value="Plan request">';
		$html .= '<p><label for="mdd_plan_reason">Anything you want us to know? (optional)</label><textarea id="mdd_plan_reason" name="mdd_plan_reason" rows="2" maxlength="1000"></textarea></p>';
		$html .= '<p><button type="submit" class="mdd-btn" name="mdd_plan_action" value="change">Talk about changing my plan</button> <button type="submit" class="mdd-btn" style="background:#fff;color:#1d2433;border:1px solid var(--mdd-line)" name="mdd_plan_action" value="cancel">Cancel my plan</button></p></form></div>';
	}
	return $html;
}

/* -------------------------------------------------------------------------
 * One-click updates from the public GitHub repo (Plugin Update Checker, MIT).
 * The repo holds plugin code only. Client data stays in WordPress and Drive.
 * ---------------------------------------------------------------------- */

if ( ! defined( 'MDD_PORTAL_REPO' ) ) {
	define( 'MDD_PORTAL_REPO', 'https://github.com/Michaeljaurigue/mapdrop-client-portal/' );
}

add_action( 'plugins_loaded', 'mdd_portal_updater' );

function mdd_portal_updater() {
	if ( false !== strpos( MDD_PORTAL_REPO, '__OWNER__' ) || ( ! is_admin() && ! wp_doing_cron() ) ) {
		return;
	}
	require_once __DIR__ . '/lib/plugin-update-checker/plugin-update-checker.php';
	$checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker( MDD_PORTAL_REPO, __FILE__, 'mapdrop-client-portal' );
	// No releases: the version in this file's header on the main branch is the source of truth.
	$checker->setBranch( 'main' );
}

/* -------------------------------------------------------------------------
 * MapDrop HQ: Michael's admin home (follow-ups, pipeline, client health, site stats)
 * ---------------------------------------------------------------------- */

add_action( 'admin_menu', 'mdd_hq_menu', 5 );

function mdd_hq_menu() {
	add_menu_page( 'MapDrop HQ', 'MapDrop HQ', 'manage_options', 'mapdrop-hq', 'mdd_hq_page', 'dashicons-location-alt', 2 );
	add_submenu_page( 'mapdrop-hq', 'MapDrop HQ', 'Overview', 'manage_options', 'mapdrop-hq', 'mdd_hq_page' );
	add_submenu_page( 'mapdrop-hq', 'HQ Settings', 'Settings', 'manage_options', 'mapdrop-hq-settings', 'mdd_hq_settings_page' );
}

// Make HQ the first screen after login for admins.
add_filter( 'login_redirect', 'mdd_hq_login_redirect', 30, 3 );

function mdd_hq_login_redirect( $redirect_to, $requested, $user ) {
	if ( $user instanceof WP_User && user_can( $user, 'manage_options' ) && ( '' === $requested || false !== strpos( $requested, 'wp-admin' ) && preg_match( '#wp-admin/?$#', $requested ) ) ) {
		return admin_url( 'admin.php?page=mapdrop-hq' );
	}
	return $redirect_to;
}

// Also send admins who open the plain Dashboard to HQ (Dashboard stays reachable with ?classic=1).
add_action( 'load-index.php', 'mdd_hq_dashboard_redirect' );

function mdd_hq_dashboard_redirect() {
	// Only the bare Dashboard. Any query string (Site Kit's Google sign-in and OAuth callback, other plugins' actions) passes through.
	if ( current_user_can( 'manage_options' ) && empty( $_GET ) && empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		wp_safe_redirect( admin_url( 'admin.php?page=mapdrop-hq' ) );
		exit;
	}
}

add_action( 'admin_init', 'mdd_hq_register_settings' );

function mdd_hq_register_settings() {
	register_setting( 'mdd_hq', 'mdd_hq_url', array( 'sanitize_callback' => function ( $v ) {
		$v = esc_url_raw( trim( (string) $v ) );
		return ( 'script.google.com' === wp_parse_url( $v, PHP_URL_HOST ) ) ? $v : '';
	} ) );
	register_setting( 'mdd_hq', 'mdd_hq_key', array( 'sanitize_callback' => function ( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return (string) get_option( 'mdd_hq_key', '' ); // Blank keeps the saved key.
		}
		return 'clear' === strtolower( $v ) ? '' : mdd_hq_clean_key( $v );
	} ) );
}

/** Sheets sends a bare time as a JS date in 1899; turn "2026-11-29 Sat Dec 30 1899 21:01:00 GMT-0600 (...)" into "2026-11-29, 9:01 pm". */
function mdd_hq_clean_when( $v ) {
	$v = (string) $v;
	if ( preg_match( '/^(.*?)\s*\w{3} \w{3} \d{1,2} 1899 (\d{2}):(\d{2})/', $v, $m ) ) {
		$h = (int) $m[2];
		return trim( $m[1] ) . ', ' . ( ( $h % 12 ) ?: 12 ) . ':' . $m[3] . ( $h >= 12 ? ' pm' : ' am' );
	}
	return preg_replace( '/\s*GMT[+-]\d{4}.*$/', '', $v );
}

/** Pull the bridge key out of whatever was pasted (e.g. the whole Apps Script log line). */
function mdd_hq_clean_key( $v ) {
	$v = preg_replace( '/[^A-Za-z0-9-]/', '', (string) $v );
	if ( preg_match( '/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}[0-9a-f]{8})$/i', $v, $m ) ) {
		return strtolower( $m[1] );
	}
	return $v;
}

function mdd_hq_settings_page() {
	$has = '' !== (string) get_option( 'mdd_hq_key', '' );
	?>
	<div class="wrap">
		<h1>MapDrop HQ Settings</h1>
		<p>Connects HQ to your private <strong>MDD: MapDrop CRM</strong> sheet through its Apps Script bridge. Only summary data comes back, and only admins can see it.</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'mdd_hq' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="mdd_hq_url">CRM bridge URL</label></th><td><input class="large-text" type="url" id="mdd_hq_url" name="mdd_hq_url" value="<?php echo esc_attr( get_option( 'mdd_hq_url', '' ) ); ?>" placeholder="https://script.google.com/macros/s/.../exec"><p class="description">From Apps Script: Deploy &gt; Manage deployments &gt; Web app URL.</p></td></tr>
				<tr><th scope="row"><label for="mdd_hq_key">CRM bridge key</label></th><td><input class="regular-text" type="password" id="mdd_hq_key" name="mdd_hq_key" value="" autocomplete="off" placeholder="<?php echo $has ? 'Saved, ends in ' . substr( mdd_hq_clean_key( get_option( 'mdd_hq_key', '' ) ), -4 ) . ' (leave blank to keep)' : 'Paste the key from the script log'; ?>"><p class="description">Type <code>clear</code> to remove it.</p></td></tr>
				<?php mdd_hqh_settings_rows(); ?>
			</table>
			<?php submit_button( 'Save' ); ?>
		</form>
	</div>
	<?php
}

function mdd_hq_crm( $force = false ) {
	$url = (string) get_option( 'mdd_hq_url', '' );
	$key = mdd_hq_clean_key( (string) get_option( 'mdd_hq_key', '' ) );
	if ( '' === $url || '' === $key ) {
		return array( 'error' => 'not_connected' );
	}
	$cached = $force ? false : get_transient( 'mdd_hq_crm' );
	if ( false !== $cached ) {
		return $cached;
	}
	// Apps Script answers a POST with a 302 to a one-time result URL that must be fetched with GET.
	$res = wp_remote_post( $url, array( 'timeout' => 20, 'redirection' => 0, 'body' => array( 'key' => $key ) ) );
	if ( is_wp_error( $res ) ) {
		return array( 'error' => 'unreachable' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( $code >= 300 && $code < 400 ) {
		$next = wp_remote_retrieve_header( $res, 'location' );
		$host = $next ? wp_parse_url( $next, PHP_URL_HOST ) : '';
		if ( ! $host || ! preg_match( '/(^|\.)(googleusercontent|google)\.com$/', $host ) ) {
			return array( 'error' => 'bad_redirect' );
		}
		$res = wp_remote_get( $next, array( 'timeout' => 20 ) );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => 'unreachable' );
		}
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $data ) ) {
		return array( 'error' => 'bad_response' );
	}
	if ( empty( $data['error'] ) ) {
		set_transient( 'mdd_hq_crm', $data, 30 * MINUTE_IN_SECONDS );
	}
	return $data;
}

/**
 * Website form leads go straight into the MapDrop CRM (WPForms "Free audit" form on /contact/).
 * The WPForms email to hello@ still goes out, so the inbox agent is the backup if this call fails.
 */
add_action( 'wpforms_process_complete', 'mdd_hq_wpforms_lead', 10, 4 );
function mdd_hq_wpforms_lead( $fields, $entry, $form_data, $entry_id ) {
	$url = (string) get_option( 'mdd_hq_url', '' );
	$key = mdd_hq_clean_key( (string) get_option( 'mdd_hq_key', '' ) );
	if ( '' === $url || '' === $key ) {
		return;
	}
	$lead  = array( 'key' => $key, 'action' => 'lead' );
	$extra = array();
	foreach ( (array) $fields as $f ) {
		$label = strtolower( (string) ( $f['name'] ?? '' ) );
		$value = trim( wp_strip_all_tags( (string) ( $f['value'] ?? '' ) ) );
		if ( '' === $value ) {
			continue;
		}
		if ( 'email' === ( $f['type'] ?? '' ) || false !== strpos( $label, 'email' ) ) {
			$lead['email'] = $value;
		} elseif ( preg_match( '/business|organi[sz]ation/', $label ) && empty( $lead['business'] ) ) {
			$lead['business'] = $value;
		} elseif ( false !== strpos( $label, 'name' ) && empty( $lead['name'] ) ) {
			$lead['name'] = $value;
		} elseif ( preg_match( '/website|url/', $label ) ) {
			$lead['website'] = $value;
		} elseif ( preg_match( '/help|service|interest/', $label ) ) {
			$lead['help'] = $value;
		} elseif ( preg_match( '/city|neighbo|location|where/', $label ) ) {
			$lead['city'] = $value;
		} elseif ( preg_match( '/anything|message|know|detail/', $label ) ) {
			$lead['message'] = $value;
		} else {
			$extra[] = ( $f['name'] ?? 'Field' ) . ': ' . $value;
		}
	}
	if ( empty( $lead['email'] ) ) {
		return;
	}
	if ( $extra ) {
		$lead['extra'] = implode( ' | ', $extra );
	}
	// Apps Script runs doPost before it answers with a redirect, so there is no need to follow it.
	$res  = wp_remote_post( $url, array( 'timeout' => 12, 'redirection' => 0, 'body' => $lead ) );
	$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
	if ( $code < 200 || $code >= 400 ) {
		$fails   = (array) get_option( 'mdd_hq_lead_fails', array() );
		$fails[] = array( 'when' => time(), 'who' => $lead['name'] ?? $lead['email'] );
		update_option( 'mdd_hq_lead_fails', array_slice( $fails, -10 ), false );
	} else {
		delete_transient( 'mdd_hq_crm' );
	}
}

function mdd_hq_money( $n ) {
	return '$' . number_format( (float) $n, 0 );
}

function mdd_hq_sitekit( $module, $route, $params ) {
	if ( ! function_exists( 'rest_do_request' ) || ! class_exists( 'Google\\Site_Kit\\Plugin' ) ) {
		return null;
	}
	$key    = 'mdd_hq_sk_' . md5( $module . $route . wp_json_encode( $params ) );
	$cached = get_transient( $key );
	if ( false !== $cached ) {
		return $cached ? $cached : null;
	}
	$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/' . $module . '/data/' . $route );
	foreach ( $params as $k => $v ) {
		$req->set_param( $k, $v );
	}
	$res  = rest_do_request( $req );
	$data = ( $res && ! $res->is_error() ) ? $res->get_data() : null;
	set_transient( $key, $data ? $data : 0, 6 * HOUR_IN_SECONDS );
	return $data;
}

function mdd_hq_search_totals( $start, $end ) {
	$rows = mdd_hq_sitekit( 'search-console', 'searchanalytics', array( 'startDate' => $start, 'endDate' => $end ) );
	if ( ! is_array( $rows ) ) {
		return null;
	}
	$t = array( 'clicks' => 0, 'impressions' => 0 );
	foreach ( $rows as $r ) {
		$r               = (array) $r;
		$t['clicks']      += isset( $r['clicks'] ) ? (float) $r['clicks'] : 0;
		$t['impressions'] += isset( $r['impressions'] ) ? (float) $r['impressions'] : 0;
	}
	return $t;
}

function mdd_hq_clients() {
	$out = array();
	foreach ( get_posts( array( 'post_type' => 'mdd_client', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC' ) ) as $c ) {
		$open = 0;
		$urgent = 0;
		foreach ( mdd_portal_client_requests( $c->ID, 200 ) as $r ) {
			if ( 'Done' !== get_post_meta( $r->ID, '_mdd_status', true ) ) {
				$open++;
				if ( 'Urgent' === get_post_meta( $r->ID, '_mdd_priority', true ) ) {
					$urgent++;
				}
			}
		}
		$log   = mdd_portal_worklog_entries( $c->ID );
		$price = (string) get_post_meta( $c->ID, '_mdd_plan_price', true );
		$num   = (float) preg_replace( '/[^0-9.]/', '', strtok( $price . ' ', '/ ' ) );
		$renew = (string) get_post_meta( $c->ID, '_mdd_plan_renews', true );
		$rts   = $renew ? strtotime( preg_replace( '/^(renews|ends)\s+/i', '', $renew ) ) : false;
		$done  = (array) get_post_meta( $c->ID, '_mdd_onboard', true );
		$out[] = array(
			'id'       => $c->ID,
			'name'     => get_the_title( $c ),
			'open'     => $open,
			'urgent'   => $urgent,
			'profile'  => mdd_portal_profile_progress( $c->ID ),
			'onboard'  => count( array_intersect( $done, array_keys( mdd_portal_onboard_items() ) ) ) . '/' . count( mdd_portal_onboard_items() ),
			'lastwork' => $log ? $log[0][0] : 0,
			'plan'     => (string) get_post_meta( $c->ID, '_mdd_plan_name', true ),
			'mrr'      => ( $num && preg_match( '/month|mo\b/i', $price ) ) ? $num : 0,
			'renew'    => $rts ? $rts : 0,
			'brief'    => get_post_meta( $c->ID, '_mdd_brief_status', true ),
		);
	}
	return $out;
}

function mdd_hq_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$force   = isset( $_GET['refresh'] ) && check_admin_referer( 'mdd_hq_refresh' ); // phpcs:ignore WordPress.Security.NonceVerification
	$crm     = mdd_hq_crm( $force );
	$clients = mdd_hq_clients();
	$mrr     = array_sum( wp_list_pluck( $clients, 'mrr' ) );
	$soon    = array_filter( $clients, function ( $c ) {
		return $c['renew'] && $c['renew'] - time() < 30 * DAY_IN_SECONDS && $c['renew'] > time() - DAY_IN_SECONDS;
	} );

	// Open portal requests, urgent first.
	$reqs = get_posts( array( 'post_type' => 'mdd_request', 'numberposts' => 40, 'orderby' => 'date', 'order' => 'DESC' ) );
	$reqs = array_values( array_filter( $reqs, function ( $r ) {
		return 'Done' !== get_post_meta( $r->ID, '_mdd_status', true );
	} ) );
	usort( $reqs, function ( $a, $b ) {
		return (int) ( 'Urgent' === get_post_meta( $b->ID, '_mdd_priority', true ) ) - (int) ( 'Urgent' === get_post_meta( $a->ID, '_mdd_priority', true ) );
	} );

	$b = mdd_portal_brand();
	?>
	<style>
	.mhq{--a:<?php echo esc_html( $b['accent'] ); ?>;--n:<?php echo esc_html( $b['navy'] ); ?>;max-width:1280px}
	.mhq h1{display:flex;align-items:center;gap:10px}
	.mhq .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px;margin:16px 0}
	.mhq .stat{background:#fff;border:1px solid #e3e6ee;border-left:4px solid var(--a);border-radius:10px;padding:14px}
	.mhq .stat .l{color:#5d6678;font-size:12px;text-transform:uppercase;letter-spacing:.04em}
	.mhq .stat .v{font-size:26px;font-weight:700;color:var(--n);margin-top:4px}
	.mhq .cols{display:grid;grid-template-columns:1fr 1fr;gap:16px}
	.mhq .card{background:#fff;border:1px solid #e3e6ee;border-radius:12px;padding:16px 18px;margin-bottom:16px}
	.mhq .card h2{margin:0 0 10px;font-size:15px}
	.mhq table{width:100%;border-collapse:collapse}.mhq th{text-align:left;color:#5d6678;font-weight:600;border-bottom:2px solid #e3e6ee;padding:7px 6px;font-size:12px}
	.mhq td{border-bottom:1px solid #eef0f5;padding:7px 6px;vertical-align:top}
	.mhq .tag{display:inline-block;padding:2px 8px;border-radius:99px;background:#eef0f5;font-size:11px}
	.mhq .warn{background:#fde8e6;color:#b3261e}.mhq .ok{background:#e3f4ea;color:#1a7f4b}.mhq .hot{background:#fff2e5;color:#9a4a00}
	.mhq .muted{color:#5d6678}
	@media(max-width:1100px){.mhq .cols{grid-template-columns:1fr}}
	</style>
	<div class="wrap mhq">
		<h1><span class="dashicons dashicons-location-alt" style="color:var(--a)"></span> MapDrop HQ</h1>
		<p class="muted"><?php echo esc_html( date_i18n( 'l, F j' ) ); ?> · <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=mapdrop-hq&refresh=1' ), 'mdd_hq_refresh' ) ); ?>">Refresh CRM data</a> · <a href="<?php echo esc_url( admin_url( 'index.php?classic=1' ) ); ?>">Classic WordPress dashboard</a></p>

		<?php
		$followups = isset( $crm['followups'] ) ? (array) $crm['followups'] : array();
		$held      = isset( $crm['inbox']['held'] ) ? (int) $crm['inbox']['held'] : 0;
		?>
		<div class="grid">
			<div class="stat"><div class="l">Follow-ups due</div><div class="v"><?php echo isset( $crm['error'] ) ? '–' : esc_html( count( $followups ) ); ?></div></div>
			<div class="stat"><div class="l">Held in inbox</div><div class="v"><?php echo isset( $crm['error'] ) ? '–' : esc_html( $held ); ?></div></div>
			<div class="stat"><div class="l">Open client requests</div><div class="v"><?php echo esc_html( count( $reqs ) ); ?></div></div>
			<div class="stat"><div class="l">Monthly revenue (plans)</div><div class="v"><?php echo esc_html( mdd_hq_money( $mrr ) ); ?></div></div>
			<div class="stat"><div class="l">Open pipeline / mo</div><div class="v"><?php echo isset( $crm['pipeline_value'] ) ? esc_html( mdd_hq_money( $crm['pipeline_value'] ) ) : '–'; ?></div></div>
			<div class="stat"><div class="l">Renewals in 30 days</div><div class="v"><?php echo esc_html( count( $soon ) ); ?></div></div>
		</div>

		<?php if ( isset( $crm['error'] ) ) : ?>
			<div class="notice notice-warning inline"><p><?php echo 'not_connected' === $crm['error'] ? 'Connect your MapDrop CRM in <a href="' . esc_url( admin_url( 'admin.php?page=mapdrop-hq-settings' ) ) . '">HQ Settings</a> to see follow-ups and pipeline.' : 'Could not reach the CRM bridge right now (' . esc_html( $crm['error'] ) . '). Check the URL and key in HQ Settings.'; ?></p></div>
		<?php endif; ?>

		<?php
		$fails = (array) get_option( 'mdd_hq_lead_fails', array() );
		if ( $fails && isset( $_GET['clearfails'] ) && check_admin_referer( 'mdd_hq_clearfails' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_option( 'mdd_hq_lead_fails' );
			$fails = array();
		}
		if ( $fails ) : ?>
			<div class="notice notice-error inline"><p><strong><?php echo esc_html( count( $fails ) ); ?> website form lead(s) didn't reach the CRM</strong> (latest: <?php echo esc_html( end( $fails )['who'] . ', ' . wp_date( 'M j, g:i a', end( $fails )['when'] ) ); ?>). The WPForms email to hello@ still has them, so the inbox agent will log them on its next run. <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=mapdrop-hq&clearfails=1' ), 'mdd_hq_clearfails' ) ); ?>">Dismiss</a></p></div>
		<?php endif;

		$have = array_map( 'strtolower', wp_list_pluck( $clients, 'name' ) );
		$won  = array_filter( isset( $crm['won'] ) ? (array) $crm['won'] : array(), function ( $w ) use ( $have ) {
			$n = strtolower( $w['business'] ? $w['business'] : $w['name'] );
			return '' !== $n && ! in_array( $n, $have, true );
		} );
		if ( $won ) : ?>
			<div class="card" style="border-left:4px solid #1a7f4b"><h2>Won, needs a client portal</h2>
			<?php foreach ( $won as $w ) :
				$t = $w['business'] ? $w['business'] : $w['name']; ?>
				<p><strong><?php echo esc_html( $t ); ?></strong> <span class="muted"><?php echo esc_html( $w['name'] . ' · ' . $w['email'] ); ?></span> · <a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'post_type' => 'mdd_client', 'post_title' => rawurlencode( $t ) ), admin_url( 'post-new.php' ) ) ); ?>">Create portal</a></p>
			<?php endforeach; ?>
			<p class="muted">Marked "Won" in the CRM with no portal yet. After creating it, fill in the plan so it counts toward monthly revenue.</p>
			</div>
		<?php endif; ?>

		<div class="cols">
			<div>
				<div class="card"><h2>Today: follow-ups and leads</h2>
				<?php if ( $followups ) : ?>
					<table><thead><tr><th>Who</th><th>Status</th><th>Next action</th><th>Due</th><th></th></tr></thead><tbody>
					<?php foreach ( $followups as $f ) :
						$late = $f['due'] && $f['due'] < wp_date( 'Y-m-d' ); ?>
						<tr><td><strong><?php echo esc_html( $f['name'] ); ?></strong><?php echo $f['business'] ? '<br><span class="muted">' . esc_html( $f['business'] ) . '</span>' : ''; ?></td>
						<td><span class="tag"><?php echo esc_html( $f['status'] ); ?></span></td>
						<td><?php echo esc_html( $f['next'] ); ?></td>
						<td><?php echo $f['due'] ? '<span class="tag ' . ( $late ? 'warn' : 'hot' ) . '">' . esc_html( $f['due'] ) . '</span>' : ''; ?></td>
						<td><?php echo preg_match( '#^https://mail\.google\.com/#', $f['link'] ) ? '<a href="' . esc_url( $f['link'] ) . '" target="_blank" rel="noopener">Email</a>' : ''; ?></td></tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php else : ?>
					<p class="muted"><?php echo isset( $crm['error'] ) ? 'Waiting on the CRM connection.' : 'Nothing due. Nice.'; ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $crm['inbox'] ) ) : ?>
					<p class="muted" style="margin-top:12px"><strong>Inbox agent, last run <?php echo esc_html( mdd_hq_clean_when( $crm['inbox']['date'] ) ); ?>:</strong> <?php echo esc_html( $crm['inbox']['notes'] ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $crm['crm_url'] ) && preg_match( '#^https://docs\.google\.com/#', $crm['crm_url'] ) ) : ?>
					<p><a class="button" href="<?php echo esc_url( $crm['crm_url'] ); ?>" target="_blank" rel="noopener">Open MapDrop CRM</a></p>
				<?php endif; ?>
				</div>

				<div class="card"><h2>Client requests</h2>
				<?php if ( $reqs ) : ?>
					<table><thead><tr><th>Request</th><th>Client</th><th>Status</th><th>Sent</th></tr></thead><tbody>
					<?php foreach ( array_slice( $reqs, 0, 10 ) as $r ) :
						$pri = get_post_meta( $r->ID, '_mdd_priority', true ); ?>
						<tr><td><a href="<?php echo esc_url( get_edit_post_link( $r->ID ) ); ?>"><?php echo esc_html( get_the_title( $r ) ); ?></a><?php echo 'Urgent' === $pri ? ' <span class="tag warn">Urgent</span>' : ''; ?></td>
						<td><?php echo esc_html( get_the_title( (int) get_post_meta( $r->ID, '_mdd_client_id', true ) ) ); ?></td>
						<td><span class="tag"><?php echo esc_html( get_post_meta( $r->ID, '_mdd_status', true ) ); ?></span></td>
						<td class="muted"><?php echo esc_html( get_the_date( 'M j', $r ) ); ?></td></tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php else : ?><p class="muted">No open requests.</p><?php endif; ?>
				</div>
			</div>

			<div>
				<div class="card"><h2>Pipeline by status</h2>
				<?php if ( ! empty( $crm['by_status'] ) ) : ?>
					<table><tbody>
					<?php arsort( $crm['by_status'] ); foreach ( $crm['by_status'] as $st => $n ) : ?>
						<tr><td><?php echo esc_html( $st ); ?></td><td style="text-align:right"><strong><?php echo esc_html( $n ); ?></strong></td></tr>
					<?php endforeach; ?>
					</tbody></table>
					<p class="muted"><?php echo esc_html( (int) $crm['people'] ); ?> people in the CRM (platforms and personal emails left out).</p>
					<?php if ( ! empty( $crm['by_source'] ) ) : ?>
						<h2 style="margin-top:16px">Where people come from</h2>
						<table><tbody>
						<?php arsort( $crm['by_source'] ); foreach ( $crm['by_source'] as $src => $n ) : ?>
							<tr><td><?php echo esc_html( $src ); ?></td><td style="text-align:right"><strong><?php echo esc_html( $n ); ?></strong></td></tr>
						<?php endforeach; ?>
						</tbody></table>
					<?php endif; ?>
				<?php else : ?><p class="muted"><?php echo isset( $crm['error'] ) ? 'Waiting on the CRM connection.' : 'No leads yet. Once real people email you, they show up here.'; ?></p><?php endif; ?>
				</div>

				<div class="card"><h2>mapdropdigital.com in Google (last 28 days)</h2>
				<?php
				$end  = wp_date( 'Y-m-d', strtotime( '-2 days' ) );
				$cur  = mdd_hq_search_totals( wp_date( 'Y-m-d', strtotime( '-29 days' ) ), $end );
				$prev = mdd_hq_search_totals( wp_date( 'Y-m-d', strtotime( '-57 days' ) ), wp_date( 'Y-m-d', strtotime( '-30 days' ) ) );
				if ( $cur ) :
					foreach ( array( 'clicks' => 'Clicks', 'impressions' => 'Times shown in search' ) as $k => $label ) :
						$chg = ( $prev && $prev[ $k ] > 0 ) ? round( ( $cur[ $k ] - $prev[ $k ] ) / $prev[ $k ] * 100 ) : null; ?>
						<p><strong style="font-size:20px;color:var(--n)"><?php echo esc_html( number_format( $cur[ $k ] ) ); ?></strong> <?php echo esc_html( $label ); ?><?php echo null !== $chg ? ' <span class="tag ' . ( $chg >= 0 ? 'ok' : 'warn' ) . '">' . esc_html( ( $chg >= 0 ? '+' : '' ) . $chg . '%' ) . '</span>' : ''; ?></p>
					<?php endforeach;
				else : ?>
					<p class="muted">Search data isn't available from Site Kit yet. Connect Site Kit with michael@mapdropdigital.com and it fills in here.</p>
				<?php endif; ?>
				<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=googlesitekit-dashboard' ) ); ?>">Full Site Kit dashboard</a></p>
				</div>
			</div>
		</div>

		<div class="card"><h2>Client health</h2>
			<table><thead><tr><th>Client</th><th>Open requests</th><th>Brand Profile</th><th>Setup</th><th>Last work logged</th><th>Plan</th><th>Renews</th><th></th></tr></thead><tbody>
			<?php foreach ( $clients as $c ) :
				$stale = $c['lastwork'] && time() - $c['lastwork'] > 14 * DAY_IN_SECONDS; ?>
				<tr>
					<td><strong><?php echo esc_html( $c['name'] ); ?></strong><?php echo 'changed' === $c['brief'] ? ' <span class="tag hot">Profile changed</span>' : ''; ?></td>
					<td><?php echo $c['open'] ? '<span class="tag ' . ( $c['urgent'] ? 'warn' : 'hot' ) . '">' . esc_html( $c['open'] ) . '</span>' : '<span class="muted">0</span>'; ?></td>
					<td><?php echo esc_html( $c['profile'] ); ?>%</td>
					<td><?php echo esc_html( $c['onboard'] ); ?></td>
					<td><?php echo $c['lastwork'] ? '<span class="' . ( $stale ? 'tag warn' : '' ) . '">' . esc_html( date_i18n( 'M j', $c['lastwork'] ) ) . '</span>' : '<span class="muted">None yet</span>'; ?></td>
					<td><?php echo esc_html( $c['plan'] ? $c['plan'] : '–' ); ?><?php echo $c['mrr'] ? ' <span class="muted">(' . esc_html( mdd_hq_money( $c['mrr'] ) ) . '/mo)</span>' : ''; ?></td>
					<td><?php echo $c['renew'] ? esc_html( date_i18n( 'M j, Y', $c['renew'] ) ) : '<span class="muted">–</span>'; ?></td>
					<td><a href="<?php echo esc_url( mdd_portal_url( array( 'client' => $c['id'] ) ) ); ?>" target="_blank" rel="noopener">Portal</a> · <a href="<?php echo esc_url( get_edit_post_link( $c['id'] ) ); ?>">Edit</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
			<p class="muted">Red "last work" means nothing logged in 14+ days. Monthly revenue counts plans whose price says "/month".</p>
		</div>
	</div>
	<?php
}
