<?php
/**
 * MapDrop HQ home: the admin-only view of /client-portal/ when Michael is logged in.
 * Greeting, daily quote, brand graphic, GA4 stats (via Site Kit), Asana overview,
 * rule-based next steps, and the client list.
 *
 * Secrets (Asana token) live only in the WordPress database, never in this repo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------- Settings (rendered inside HQ Settings) ---------- */

add_action( 'admin_init', 'mdd_hqh_register_settings' );

function mdd_hqh_register_settings() {
	register_setting( 'mdd_hq', 'mdd_hq_asana_token', array( 'sanitize_callback' => function ( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return (string) get_option( 'mdd_hq_asana_token', '' ); // Blank keeps the saved token.
		}
		delete_transient( 'mdd_hqh_asana' );
		return 'clear' === strtolower( $v ) ? '' : preg_replace( '/[^A-Za-z0-9\/:_-]/', '', $v );
	} ) );
	register_setting( 'mdd_hq', 'mdd_hq_asana_ws', array( 'sanitize_callback' => function ( $v ) {
		delete_transient( 'mdd_hqh_asana' );
		return sanitize_text_field( (string) $v );
	} ) );
	register_setting( 'mdd_hq', 'mdd_hq_asana_team', array( 'sanitize_callback' => function ( $v ) {
		delete_transient( 'mdd_hqh_asana' );
		return sanitize_text_field( (string) $v );
	} ) );
	register_setting( 'mdd_hq', 'mdd_hq_launch', array( 'sanitize_callback' => function ( $v ) {
		$v = sanitize_text_field( (string) $v );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
	} ) );
	register_setting( 'mdd_hq', 'mdd_hq_quotes', array( 'sanitize_callback' => function ( $v ) {
		return sanitize_textarea_field( (string) $v );
	} ) );
}

function mdd_hqh_settings_rows() {
	$has = '' !== (string) get_option( 'mdd_hq_asana_token', '' );
	?>
	<tr><th scope="row" colspan="2"><h2 style="margin:12px 0 0">Portal home (front end)</h2></th></tr>
	<tr><th scope="row"><label for="mdd_hq_asana_token">Asana personal access token</label></th><td><input class="regular-text" type="password" id="mdd_hq_asana_token" name="mdd_hq_asana_token" value="" autocomplete="off" placeholder="<?php echo $has ? 'Saved (leave blank to keep)' : 'From Asana: Settings > Apps > Developer apps'; ?>"><p class="description">Read only use: HQ lists open tasks from your MapDrop team only. Type <code>clear</code> to remove it. Never stored in GitHub.</p></td></tr>
	<tr><th scope="row"><label for="mdd_hq_asana_ws">Asana workspace name</label></th><td><input class="regular-text" type="text" id="mdd_hq_asana_ws" name="mdd_hq_asana_ws" value="<?php echo esc_attr( get_option( 'mdd_hq_asana_ws', 'Map Drop Digital' ) ); ?>"><p class="description">Falls back to your first workspace if no name matches.</p></td></tr>
	<tr><th scope="row"><label for="mdd_hq_asana_team">Asana team</label></th><td><input class="regular-text" type="text" id="mdd_hq_asana_team" name="mdd_hq_asana_team" value="<?php echo esc_attr( get_option( 'mdd_hq_asana_team', 'Map Drop Digital' ) ); ?>"><p class="description">Only open tasks from this team's projects show on the portal home (any assignee).</p></td></tr>
	<tr><th scope="row"><label for="mdd_hq_launch">Launch date</label></th><td><input type="date" id="mdd_hq_launch" name="mdd_hq_launch" value="<?php echo esc_attr( get_option( 'mdd_hq_launch', '2027-01-01' ) ); ?>"><p class="description">Shows a countdown. Leave blank to hide it.</p></td></tr>
	<tr><th scope="row"><label for="mdd_hq_quotes">Your own quotes</label></th><td><textarea class="large-text" rows="4" id="mdd_hq_quotes" name="mdd_hq_quotes" placeholder="Put people on the map. | MJ"><?php echo esc_textarea( get_option( 'mdd_hq_quotes', '' ) ); ?></textarea><p class="description">One per line, as <code>quote | author</code>. Mixed in with the built-in set.</p></td></tr>
	<?php
}

/* ---------- Quotes ---------- */

function mdd_hqh_quotes() {
	$q = array(
		array( 'Well begun is half done.', 'Aristotle' ),
		array( 'Waste no more time arguing what a good man should be. Be one.', 'Marcus Aurelius' ),
		array( 'It is not that we have a short time to live, but that we waste a lot of it.', 'Seneca' ),
		array( 'Begin at once to live.', 'Seneca' ),
		array( 'First say to yourself what you would be; and then do what you have to do.', 'Epictetus' ),
		array( 'No man is free who is not master of himself.', 'Epictetus' ),
		array( 'Well done is better than well said.', 'Benjamin Franklin' ),
		array( 'If there is no struggle, there is no progress.', 'Frederick Douglass' ),
		array( 'Do what you can, with what you have, where you are.', 'Theodore Roosevelt' ),
		array( 'Trust thyself: every heart vibrates to that iron string.', 'Ralph Waldo Emerson' ),
		array( 'A journey of a thousand miles begins beneath one\'s feet.', 'Lao Tzu' ),
		array( 'He who has a why to live can bear almost any how.', 'Friedrich Nietzsche' ),
		array( 'Knowing is not enough; we must apply. Willing is not enough; we must do.', 'Johann Wolfgang von Goethe' ),
		array( 'The best way out is always through.', 'Robert Frost' ),
	);
	foreach ( preg_split( '/\r\n|\r|\n/', (string) get_option( 'mdd_hq_quotes', '' ) ) as $line ) {
		$parts = array_map( 'trim', explode( '|', $line, 2 ) );
		if ( '' !== $parts[0] ) {
			$q[] = array( $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
		}
	}
	return $q;
}

function mdd_hqh_quote_of_day() {
	$q = mdd_hqh_quotes();
	return $q[ (int) wp_date( 'z' ) % count( $q ) ];
}

/* ---------- Google Analytics 4 via Site Kit ---------- */

function mdd_hqh_ga( $params ) {
	if ( ! function_exists( 'rest_do_request' ) || ! class_exists( 'Google\\Site_Kit\\Plugin' ) ) {
		return null;
	}
	$key    = 'mdd_hqh_ga_' . md5( wp_json_encode( $params ) );
	$cached = get_transient( $key );
	if ( false !== $cached ) {
		return $cached ? $cached : null;
	}
	$req = new WP_REST_Request( 'GET', '/google-site-kit/v1/modules/analytics-4/data/report' );
	foreach ( $params as $k => $v ) {
		$req->set_param( $k, $v );
	}
	$res  = rest_do_request( $req );
	$data = ( $res && ! $res->is_error() ) ? json_decode( wp_json_encode( $res->get_data() ), true ) : null;
	$rows = array();
	if ( is_array( $data ) && ! empty( $data['rows'] ) ) {
		foreach ( $data['rows'] as $r ) {
			$rows[] = array(
				'd' => array_map( function ( $x ) { return (string) ( $x['value'] ?? '' ); }, (array) ( $r['dimensionValues'] ?? array() ) ),
				'm' => array_map( function ( $x ) { return (float) ( $x['value'] ?? 0 ); }, (array) ( $r['metricValues'] ?? array() ) ),
			);
		}
	}
	$ok = is_array( $data );
	set_transient( $key, $ok ? $rows : 0, $ok ? 3 * HOUR_IN_SECONDS : 30 * MINUTE_IN_SECONDS );
	return $ok ? $rows : null;
}

function mdd_hqh_metrics( $names ) {
	return array_map( function ( $n ) { return array( 'name' => $n ); }, $names );
}

function mdd_hqh_analytics() {
	$names = array( 'totalUsers', 'sessions', 'screenPageViews', 'engagementRate' );
	$end   = wp_date( 'Y-m-d', strtotime( '-1 day' ) );
	$start = wp_date( 'Y-m-d', strtotime( '-28 days' ) );
	$pend  = wp_date( 'Y-m-d', strtotime( '-29 days' ) );
	$pstart = wp_date( 'Y-m-d', strtotime( '-56 days' ) );

	$cur = mdd_hqh_ga( array( 'startDate' => $start, 'endDate' => $end, 'metrics' => mdd_hqh_metrics( $names ) ) );
	if ( null === $cur ) {
		return null;
	}
	$prev  = mdd_hqh_ga( array( 'startDate' => $pstart, 'endDate' => $pend, 'metrics' => mdd_hqh_metrics( $names ) ) );
	$daily = mdd_hqh_ga( array( 'startDate' => $start, 'endDate' => $end, 'metrics' => mdd_hqh_metrics( array( 'sessions' ) ), 'dimensions' => array( array( 'name' => 'date' ) ) ) );
	$pages = mdd_hqh_ga( array( 'startDate' => $start, 'endDate' => $end, 'metrics' => mdd_hqh_metrics( array( 'screenPageViews' ) ), 'dimensions' => array( array( 'name' => 'pageTitle' ) ), 'limit' => 25 ) );
	$chan  = mdd_hqh_ga( array( 'startDate' => $start, 'endDate' => $end, 'metrics' => mdd_hqh_metrics( array( 'sessions' ) ), 'dimensions' => array( array( 'name' => 'sessionDefaultChannelGroup' ) ) ) );

	$tot = function ( $rows ) use ( $names ) {
		$m = $rows ? $rows[0]['m'] : array();
		$o = array();
		foreach ( $names as $i => $n ) {
			$o[ $n ] = isset( $m[ $i ] ) ? $m[ $i ] : 0;
		}
		return $o;
	};

	// Fill every day so the sparkline has no gaps.
	$series = array();
	for ( $i = 28; $i >= 1; $i-- ) {
		$series[ wp_date( 'Ymd', strtotime( "-$i days" ) ) ] = 0;
	}
	foreach ( (array) $daily as $r ) {
		if ( isset( $series[ $r['d'][0] ] ) ) {
			$series[ $r['d'][0] ] = $r['m'][0];
		}
	}

	$rank = function ( $rows, $n ) {
		$rows = (array) $rows;
		usort( $rows, function ( $a, $b ) { return $b['m'][0] <=> $a['m'][0]; } );
		return array_slice( $rows, 0, $n );
	};

	return array(
		'cur'    => $tot( $cur ),
		'prev'   => $prev ? $tot( $prev ) : null,
		'series' => array_values( $series ),
		'pages'  => $rank( $pages, 5 ),
		'chan'   => $rank( $chan, 5 ),
	);
}

/* ---------- Asana ---------- */

function mdd_hqh_asana_get( $path, $token ) {
	$res = wp_remote_get( 'https://app.asana.com/api/1.0' . $path, array(
		'timeout' => 15,
		'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
	) );
	if ( is_wp_error( $res ) ) {
		return array( 'error' => 'unreachable' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 401 === $code || 403 === $code ) {
		return array( 'error' => 'bad_token' );
	}
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	return ( $code >= 200 && $code < 300 && is_array( $data ) ) ? $data : array( 'error' => 'http_' . $code );
}

function mdd_hqh_asana( $force = false ) {
	$token = (string) get_option( 'mdd_hq_asana_token', '' );
	if ( '' === $token ) {
		return array( 'error' => 'not_connected' );
	}
	$cached = $force ? false : get_transient( 'mdd_hqh_asana' );
	if ( false !== $cached ) {
		return $cached;
	}
	$me = mdd_hqh_asana_get( '/users/me?opt_fields=name,workspaces.name', $token );
	if ( isset( $me['error'] ) ) {
		return $me;
	}
	$wss  = (array) ( $me['data']['workspaces'] ?? array() );
	$want = strtolower( trim( (string) get_option( 'mdd_hq_asana_ws', 'Map Drop Digital' ) ) );
	$ws   = $wss ? $wss[0] : null;
	foreach ( $wss as $w ) {
		if ( strtolower( $w['name'] ) === $want ) {
			$ws = $w;
		}
	}
	if ( ! $ws ) {
		return array( 'error' => 'no_workspace' );
	}

	// Only tasks from the MapDrop team's projects (any assignee), never the rest of the workspace.
	$team_want = strtolower( trim( (string) get_option( 'mdd_hq_asana_team', 'Map Drop Digital' ) ) );
	$teams     = mdd_hqh_asana_get( '/workspaces/' . rawurlencode( $ws['gid'] ) . '/teams?limit=100&opt_fields=name', $token );
	if ( isset( $teams['error'] ) ) {
		return $teams;
	}
	$team = null;
	foreach ( (array) $teams['data'] as $t ) {
		if ( strtolower( $t['name'] ) === $team_want ) {
			$team = $t;
		}
	}
	if ( ! $team ) {
		return array( 'error' => 'no_team' );
	}
	$projects = mdd_hqh_asana_get( '/teams/' . rawurlencode( $team['gid'] ) . '/projects?archived=false&limit=100&opt_fields=name', $token );
	if ( isset( $projects['error'] ) ) {
		return $projects;
	}

	$tasks  = array();
	$offset = '';
	foreach ( array_slice( (array) $projects['data'], 0, 20 ) as $proj ) {
		$offset = '';
		for ( $page = 0; $page < 5; $page++ ) {
			$q = array(
				'completed_since' => 'now',
				'limit'           => 100,
				'opt_fields'      => 'name,due_on,permalink_url,completed',
			);
			if ( $offset ) {
				$q['offset'] = $offset;
			}
			$r = mdd_hqh_asana_get( '/projects/' . rawurlencode( $proj['gid'] ) . '/tasks?' . http_build_query( $q ), $token );
			if ( isset( $r['error'] ) ) {
				return $r;
			}
			foreach ( (array) $r['data'] as $t ) {
				if ( ! empty( $t['completed'] ) || isset( $tasks[ $t['gid'] ] ) ) {
					continue; // Skip done tasks and tasks that live in two MapDrop projects.
				}
				$tasks[ $t['gid'] ] = array(
					'name' => (string) $t['name'],
					'due'  => (string) ( $t['due_on'] ?? '' ),
					'url'  => (string) ( $t['permalink_url'] ?? '' ),
					'proj' => (string) $proj['name'],
				);
			}
			$offset = $r['next_page']['offset'] ?? '';
			if ( ! $offset ) {
				break;
			}
		}
	}
	$tasks = array_values( $tasks );

	$today = wp_date( 'Y-m-d' );
	$week  = wp_date( 'Y-m-d', strtotime( '+7 days' ) );
	$out   = array( 'workspace' => $team['name'], 'total' => count( $tasks ), 'overdue' => array(), 'today' => array(), 'week' => array(), 'later' => 0, 'nodate' => 0, 'by_proj' => array(), 'capped' => (bool) $offset );
	foreach ( $tasks as $t ) {
		if ( '' === $t['due'] ) {
			$out['nodate']++;
		} elseif ( $t['due'] < $today ) {
			$out['overdue'][] = $t;
		} elseif ( $t['due'] === $today ) {
			$out['today'][] = $t;
		} elseif ( $t['due'] <= $week ) {
			$out['week'][] = $t;
		} else {
			$out['later']++;
		}
		if ( '' !== $t['due'] && $t['due'] <= $week ) {
			$out['by_proj'][ $t['proj'] ] = ( $out['by_proj'][ $t['proj'] ] ?? 0 ) + 1;
		}
	}
	usort( $out['overdue'], function ( $a, $b ) { return strcmp( $a['due'], $b['due'] ); } );
	usort( $out['week'], function ( $a, $b ) { return strcmp( $a['due'], $b['due'] ); } );
	arsort( $out['by_proj'] );
	set_transient( 'mdd_hqh_asana', $out, 15 * MINUTE_IN_SECONDS );
	return $out;
}

/* ---------- Next steps (rules) ---------- */

function mdd_hqh_pct( $cur, $prev ) {
	return ( $prev > 0 ) ? (int) round( ( $cur - $prev ) / $prev * 100 ) : null;
}

function mdd_hqh_next_steps( $ga, $asana, $clients, $days_to_launch ) {
	$s = array(); // Each: [ priority (lower = first), icon, text ].

	if ( isset( $asana['error'] ) ) {
		if ( 'not_connected' === $asana['error'] ) {
			$s[] = array( 50, '🔌', 'Connect Asana in HQ Settings so your task overview shows up here.' );
		}
	} else {
		$od = count( $asana['overdue'] );
		if ( $od >= 15 ) {
			$s[] = array( 5, '🧹', "You have $od overdue MapDrop tasks. That's too many to be a real list. Spend 20 minutes rescheduling, delegating or closing them so the overdue pile only holds what truly matters." );
		} elseif ( $od > 0 ) {
			$s[] = array( 10, '⏰', "Clear $od overdue task" . ( 1 === $od ? '' : 's' ) . ', starting with "' . $asana['overdue'][0]['name'] . '".' );
		}
		if ( $asana['today'] ) {
			$s[] = array( 15, '🎯', count( $asana['today'] ) . ' task' . ( 1 === count( $asana['today'] ) ? '' : 's' ) . ' due today. First up: "' . $asana['today'][0]['name'] . '".' );
		}
		if ( $asana['by_proj'] ) {
			$top = array_key_first( $asana['by_proj'] );
			if ( $asana['by_proj'][ $top ] >= 8 ) {
				$s[] = array( 40, '📦', "$top has " . $asana['by_proj'][ $top ] . ' tasks due this week or overdue. Block a focused session for it, or hand some to your VA.' );
			}
		}
	}

	if ( null === $ga ) {
		$s[] = array( 45, '📊', 'Connect Google Analytics in Site Kit (as michael@mapdropdigital.com) to see site stats here.' );
	} else {
		$chg = $ga['prev'] ? mdd_hqh_pct( $ga['cur']['sessions'], $ga['prev']['sessions'] ) : null;
		if ( $ga['cur']['sessions'] < 50 ) {
			$s[] = array( 25, '🌱', 'Traffic is still small (' . (int) $ga['cur']['sessions'] . ' visits in 28 days). That\'s normal pre-launch. Every weekly post and Feature article adds a new door into the site.' );
		} elseif ( null !== $chg && $chg <= -15 ) {
			$s[] = array( 20, '📉', "Visits are down {$chg}% vs the previous 28 days. Check whether a post was missed and share your latest article." );
		} elseif ( null !== $chg && $chg >= 15 ) {
			$s[] = array( 60, '🚀', "Visits are up {$chg}% vs the previous 28 days. Find what drove it in the top pages below and do more of that." );
		}
		if ( $ga['cur']['sessions'] >= 30 && $ga['cur']['engagementRate'] > 0 && $ga['cur']['engagementRate'] < 0.4 ) {
			$s[] = array( 35, '👀', 'Only ' . round( $ga['cur']['engagementRate'] * 100 ) . '% of visits are engaged. Tighten your top page\'s opening and make the free audit button easier to find.' );
		}
	}

	$last = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1 ) );
	$age  = $last ? (int) floor( ( time() - get_post_time( 'U', true, $last[0] ) ) / DAY_IN_SECONDS ) : null;
	if ( null === $age ) {
		$s[] = array( 22, '✍️', 'No blog posts published yet. Your plan is one a week, so the first one sets the rhythm.' );
	} elseif ( $age >= 7 ) {
		$s[] = array( 22, '✍️', "Your weekly blog post is due. The last one went out $age days ago." );
	}

	$urgent = array_sum( wp_list_pluck( $clients, 'urgent' ) );
	if ( $urgent ) {
		$s[] = array( 1, '🔥', "$urgent urgent client request" . ( 1 === $urgent ? '' : 's' ) . ' waiting. Handle these first.' );
	}
	foreach ( $clients as $c ) {
		if ( $c['lastwork'] && time() - $c['lastwork'] > 14 * DAY_IN_SECONDS ) {
			$s[] = array( 30, '🤝', $c['name'] . ': no work logged in 2+ weeks. Log a quick update so the client sees progress.' );
		}
	}

	$paying = count( array_filter( wp_list_pluck( $clients, 'mrr' ) ) );
	if ( null !== $days_to_launch && $days_to_launch > 0 && $days_to_launch <= 45 && ! $paying ) {
		$s[] = array( 12, '📍', "$days_to_launch days to launch and no paying plan yet. Book two free audits this week so you start January with real conversations." );
	}

	usort( $s, function ( $a, $b ) { return $a[0] <=> $b[0]; } );
	return array_slice( $s, 0, 5 );
}

/* ---------- Graphic ---------- */

function mdd_hqh_graphic( $accent, $navy ) {
	$a = esc_attr( $accent );
	$n = esc_attr( $navy );
	return '<svg class="mhx-art" viewBox="0 0 320 220" role="img" aria-label="A MapDrop pin dropping onto the Chicago skyline" xmlns="http://www.w3.org/2000/svg">
	<defs><linearGradient id="mhxsky" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff" stop-opacity=".16"/><stop offset="1" stop-color="#ffffff" stop-opacity="0"/></linearGradient></defs>
	<circle cx="250" cy="52" r="26" fill="' . $a . '" opacity=".25"/>
	<g fill="none" stroke="#fff" stroke-opacity=".12" stroke-width="1"><path d="M0 200 L320 160"/><path d="M0 175 L320 205"/><path d="M60 220 L120 140"/><path d="M200 220 L250 140"/></g>
	<g fill="#fff" fill-opacity=".9">
		<rect x="18" y="150" width="22" height="50"/><rect x="44" y="128" width="18" height="72"/><rect x="66" y="96" width="24" height="104"/><rect x="75" y="70" width="6" height="26"/>
		<rect x="94" y="140" width="20" height="60"/><rect x="118" y="112" width="18" height="88"/><rect x="140" y="58" width="30" height="142"/><rect x="146" y="38" width="3" height="20"/><rect x="161" y="38" width="3" height="20"/>
		<rect x="174" y="120" width="22" height="80"/><rect x="200" y="88" width="20" height="112"/><rect x="224" y="136" width="26" height="64"/><rect x="254" y="110" width="20" height="90"/><rect x="278" y="146" width="24" height="54"/>
	</g>
	<rect x="0" y="198" width="320" height="22" fill="url(#mhxsky)"/>
	<g class="mhx-pin" transform="translate(206 18)">
		<ellipse cx="30" cy="92" rx="16" ry="4" fill="#000" opacity=".25"/>
		<path d="M30 0 C13 0 0 13 0 30 C0 52 30 82 30 82 C30 82 60 52 60 30 C60 13 47 0 30 0 Z" fill="' . $a . '"/>
		<circle cx="30" cy="29" r="17" fill="#fff"/>
		<path d="M20 38 V21 L30 31 L40 21 V38" fill="none" stroke="' . $n . '" stroke-width="4.5" stroke-linejoin="round" stroke-linecap="round"/>
	</g>
	</svg>';
}

function mdd_hqh_sparkline( $vals, $color ) {
	$max = max( 1, max( $vals ) );
	$n   = count( $vals );
	$pts = array();
	foreach ( $vals as $i => $v ) {
		$pts[] = round( $i / max( 1, $n - 1 ) * 300, 1 ) . ',' . round( 58 - $v / $max * 52, 1 );
	}
	$line = implode( ' ', $pts );
	return '<svg class="mhx-spark" viewBox="0 0 300 60" preserveAspectRatio="none" aria-hidden="true"><polygon points="0,60 ' . $line . ' 300,60" fill="' . esc_attr( $color ) . '" opacity=".12"/><polyline points="' . $line . '" fill="none" stroke="' . esc_attr( $color ) . '" stroke-width="2.5" vector-effect="non-scaling-stroke" stroke-linejoin="round"/></svg>';
}

/* ---------- Render ---------- */

function mdd_hqh_render() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return '';
	}
	$force = isset( $_GET['mdd_hq_refresh'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'mdd_hqh_refresh' );
	if ( $force ) {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_mdd\_hqh\_%' OR option_name LIKE '\_transient\_timeout\_mdd\_hqh\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();
	}

	$b       = mdd_portal_brand();
	$user    = wp_get_current_user();
	$first   = $user->first_name ? $user->first_name : $user->display_name;
	$hour    = (int) wp_date( 'G' );
	$hello   = $hour < 12 ? 'Good morning' : ( $hour < 17 ? 'Good afternoon' : 'Good evening' );
	$quote   = mdd_hqh_quote_of_day();
	$clients = mdd_hq_clients();
	$ga      = mdd_hqh_analytics();
	$asana   = mdd_hqh_asana( $force );

	$launch = (string) get_option( 'mdd_hq_launch', '2027-01-01' );
	$dtl    = null;
	if ( $launch ) {
		$dtl = (int) ceil( ( strtotime( $launch . ' 00:00:00 ' . wp_timezone_string() ) - time() ) / DAY_IN_SECONDS );
	}
	$steps = mdd_hqh_next_steps( $ga, $asana, $clients, $dtl );

	ob_start();
	?>
	<style>
	.mhx{--a:<?php echo esc_html( $b['accent'] ); ?>;--n:<?php echo esc_html( $b['navy'] ); ?>;--line:#e3e6ee;--muted:#5d6678;max-width:1180px;margin:0 auto;color:#1d2433;font-family:inherit}
	.mhx *{box-sizing:border-box}
	.mhx-hero{position:relative;overflow:hidden;display:grid;grid-template-columns:1.4fr 1fr;gap:20px;align-items:center;background:linear-gradient(135deg,var(--n) 0%,#24396a 100%);color:#fff;border-radius:22px;padding:30px 32px;margin-bottom:20px}
	.mhx-hero:after{content:"";position:absolute;right:-60px;top:-60px;width:240px;height:240px;border-radius:50%;background:var(--a);opacity:.18}
	.mhx-hello{margin:0;font-size:clamp(1.6rem,3vw,2.3rem);line-height:1.15;color:#fff}
	.mhx-date{margin:6px 0 18px;opacity:.75;font-size:.95rem}
	.mhx-quote{margin:0;border-left:4px solid var(--a);padding:4px 0 4px 16px;font-size:1.15rem;line-height:1.45;font-style:italic}
	.mhx-quote cite{display:block;margin-top:6px;font-style:normal;font-size:.85rem;opacity:.75}
	.mhx-chips{display:flex;gap:8px;flex-wrap:wrap;margin-top:20px}
	.mhx-chip{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.22);border-radius:999px;padding:6px 12px;font-size:.85rem;color:#fff;text-decoration:none}
	.mhx-chip strong{color:#fff}
	.mhx-chip.hot{background:var(--a);border-color:var(--a)}
	.mhx-art{width:100%;max-width:340px;justify-self:end;position:relative;z-index:1}
	.mhx-pin{animation:mhxdrop 1.1s cubic-bezier(.3,1.4,.6,1) both}
	@keyframes mhxdrop{from{transform:translate(206px,-90px);opacity:0}to{transform:translate(206px,18px);opacity:1}}
	@media (prefers-reduced-motion:reduce){.mhx-pin{animation:none}}
	.mhx-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:20px}
	.mhx-stat{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px 18px}
	.mhx-stat .l{color:var(--muted);font-size:.75rem;text-transform:uppercase;letter-spacing:.05em}
	.mhx-stat .v{font-size:1.9rem;font-weight:700;color:var(--n);line-height:1.1;margin-top:6px}
	.mhx-delta{display:inline-block;margin-top:6px;font-size:.78rem;padding:2px 8px;border-radius:999px;background:#eef0f5;color:var(--muted)}
	.mhx-delta.up{background:#e3f4ea;color:#1a7f4b}.mhx-delta.down{background:#fde8e6;color:#b3261e}
	.mhx-cols{display:grid;grid-template-columns:1.25fr 1fr;gap:18px;margin-bottom:18px}
	.mhx-card{background:#fff;border:1px solid var(--line);border-radius:18px;padding:20px 22px;margin-bottom:18px}
	.mhx-card h3{margin:0 0 4px;font-size:1.05rem;color:var(--n)}
	.mhx-card .sub{margin:0 0 14px;color:var(--muted);font-size:.85rem}
	.mhx-steps{list-style:none;margin:0;padding:0}
	.mhx-steps li{display:flex;gap:12px;padding:11px 0;border-bottom:1px solid #eef0f5;line-height:1.45}
	.mhx-steps li:last-child{border-bottom:0}
	.mhx-steps .i{flex:0 0 32px;height:32px;border-radius:10px;background:#fff2e5;display:flex;align-items:center;justify-content:center}
	.mhx-spark{width:100%;height:70px;display:block;margin:4px 0 12px}
	.mhx-bars{list-style:none;margin:0;padding:0}
	.mhx-bars li{margin:0 0 9px;font-size:.88rem}
	.mhx-bars .row{display:flex;justify-content:space-between;gap:8px}
	.mhx-bars .row span:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
	.mhx-bars .bar{height:6px;border-radius:99px;background:#eef0f5;margin-top:4px;overflow:hidden}
	.mhx-bars .bar i{display:block;height:100%;background:var(--a);border-radius:99px}
	.mhx-buckets{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:14px}
	.mhx-bucket{border-radius:12px;padding:10px;text-align:center;background:#f6f7fb}
	.mhx-bucket b{display:block;font-size:1.4rem;color:var(--n)}
	.mhx-bucket span{font-size:.72rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
	.mhx-bucket.red{background:#fde8e6}.mhx-bucket.red b{color:#b3261e}
	.mhx-bucket.orange{background:#fff2e5}.mhx-bucket.orange b{color:#9a4a00}
	.mhx-tasks{list-style:none;margin:0;padding:0}
	.mhx-tasks li{display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-bottom:1px solid #eef0f5;font-size:.9rem}
	.mhx-tasks a{color:#1d2433;text-decoration:none}.mhx-tasks a:hover{color:var(--a)}
	.mhx-tasks .p{display:block;color:var(--muted);font-size:.75rem}
	.mhx-tag{flex:0 0 auto;align-self:center;font-size:.72rem;padding:2px 8px;border-radius:99px;background:#eef0f5;white-space:nowrap}
	.mhx-tag.red{background:#fde8e6;color:#b3261e}.mhx-tag.orange{background:#fff2e5;color:#9a4a00}
	.mhx-clients{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px}
	.mhx-client{display:block;border:1px solid var(--line);border-radius:14px;padding:14px;text-decoration:none;color:#1d2433;transition:border-color .15s,transform .15s}
	.mhx-client:hover{border-color:var(--a);transform:translateY(-2px)}
	.mhx-client b{display:block;color:var(--n);margin-bottom:6px}
	.mhx-client small{color:var(--muted);display:block;line-height:1.5}
	.mhx-muted{color:var(--muted)}
	.mhx-foot{display:flex;gap:14px;flex-wrap:wrap;justify-content:center;font-size:.85rem;color:var(--muted);margin:6px 0 20px}
	.mhx-foot a{color:var(--muted)}
	@media(max-width:900px){.mhx-hero,.mhx-cols{grid-template-columns:1fr}.mhx-art{justify-self:center;max-width:260px}.mhx-grid{grid-template-columns:repeat(2,1fr)}}
	</style>

	<div class="mhx">
		<section class="mhx-hero">
			<div style="position:relative;z-index:1">
				<h2 class="mhx-hello"><?php echo esc_html( $hello . ', ' . $first ); ?>.</h2>
				<p class="mhx-date"><?php echo esc_html( wp_date( 'l, F j, Y' ) ); ?></p>
				<blockquote class="mhx-quote">&ldquo;<?php echo esc_html( $quote[0] ); ?>&rdquo;<?php echo $quote[1] ? '<cite>' . esc_html( $quote[1] ) . '</cite>' : ''; ?></blockquote>
				<div class="mhx-chips">
					<?php if ( null !== $dtl && $dtl > 0 ) : ?>
						<span class="mhx-chip hot"><strong><?php echo esc_html( $dtl ); ?></strong> days to launch</span>
					<?php elseif ( null !== $dtl && $dtl <= 0 ) : ?>
						<span class="mhx-chip hot">MapDrop is live 🎉</span>
					<?php endif; ?>
					<?php if ( ! isset( $asana['error'] ) ) : ?>
						<span class="mhx-chip"><strong><?php echo esc_html( count( $asana['today'] ) ); ?></strong> due today</span>
						<span class="mhx-chip"><strong><?php echo esc_html( count( $asana['overdue'] ) ); ?></strong> overdue</span>
					<?php endif; ?>
					<span class="mhx-chip"><strong><?php echo esc_html( count( $clients ) ); ?></strong> client portals</span>
				</div>
			</div>
			<?php echo mdd_hqh_graphic( $b['accent'], $b['navy'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped attributes. ?>
		</section>

		<?php
		$cards = array(
			'totalUsers'      => 'Visitors',
			'sessions'        => 'Visits',
			'screenPageViews' => 'Page views',
			'engagementRate'  => 'Engaged visits',
		);
		?>
		<div class="mhx-grid">
			<?php foreach ( $cards as $k => $label ) :
				$v   = $ga ? $ga['cur'][ $k ] : null;
				$chg = ( $ga && $ga['prev'] ) ? mdd_hqh_pct( $v, $ga['prev'][ $k ] ) : null;
				$out = null === $v ? '–' : ( 'engagementRate' === $k ? round( $v * 100 ) . '%' : number_format( $v ) ); ?>
				<div class="mhx-stat">
					<div class="l"><?php echo esc_html( $label ); ?> · 28 days</div>
					<div class="v"><?php echo esc_html( $out ); ?></div>
					<?php if ( null !== $chg ) : ?>
						<span class="mhx-delta <?php echo $chg > 0 ? 'up' : ( $chg < 0 ? 'down' : '' ); ?>"><?php echo esc_html( ( $chg > 0 ? '+' : '' ) . $chg . '% vs prior 28' ); ?></span>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>

		<div class="mhx-cols">
			<div>
				<div class="mhx-card">
					<h3>What to do next</h3>
					<p class="sub">Picked from your tasks, traffic, blog rhythm and clients.</p>
					<?php if ( $steps ) : ?>
						<ul class="mhx-steps">
							<?php foreach ( $steps as $st ) : ?>
								<li><span class="i" aria-hidden="true"><?php echo esc_html( $st[1] ); ?></span><span><?php echo esc_html( $st[2] ); ?></span></li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="mhx-muted">Nothing pressing. Go make something good.</p>
					<?php endif; ?>
				</div>

				<div class="mhx-card">
					<h3>Asana overview</h3>
					<?php if ( isset( $asana['error'] ) ) : ?>
						<p class="mhx-muted"><?php
						$why = array(
							'not_connected' => 'Add your Asana personal access token in HQ Settings to see your tasks here.',
							'bad_token'     => 'Asana rejected the saved token. Paste a fresh one in HQ Settings.',
							'no_workspace'  => 'No Asana workspace found for that token.',
							'no_team'       => 'No Asana team with the name set in HQ Settings. Check the team name there.',
						);
						echo esc_html( $why[ $asana['error'] ] ?? 'Could not reach Asana right now (' . $asana['error'] . '). Try refreshing in a minute.' );
						?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=mapdrop-hq-settings' ) ); ?>">HQ Settings</a></p>
					<?php else : ?>
						<p class="sub"><?php echo esc_html( $asana['total'] . ( $asana['capped'] ? '+' : '' ) . ' open tasks in the ' . $asana['workspace'] . ' team' ); ?></p>
						<div class="mhx-buckets">
							<div class="mhx-bucket <?php echo $asana['overdue'] ? 'red' : ''; ?>"><b><?php echo esc_html( count( $asana['overdue'] ) ); ?></b><span>Overdue</span></div>
							<div class="mhx-bucket <?php echo $asana['today'] ? 'orange' : ''; ?>"><b><?php echo esc_html( count( $asana['today'] ) ); ?></b><span>Today</span></div>
							<div class="mhx-bucket"><b><?php echo esc_html( count( $asana['week'] ) ); ?></b><span>Next 7 days</span></div>
							<div class="mhx-bucket"><b><?php echo esc_html( $asana['later'] + $asana['nodate'] ); ?></b><span>Later / no date</span></div>
						</div>
						<?php
						$list = array_slice( array_merge( $asana['today'], $asana['overdue'], $asana['week'] ), 0, 8 );
						if ( $list ) : ?>
							<ul class="mhx-tasks">
								<?php foreach ( $list as $t ) :
									$today = wp_date( 'Y-m-d' );
									$cls   = $t['due'] < $today ? 'red' : ( $t['due'] === $today ? 'orange' : '' );
									$lbl   = $t['due'] === $today ? 'Today' : wp_date( 'M j', strtotime( $t['due'] ) ); ?>
									<li><span><?php echo preg_match( '#^https://app\.asana\.com/#', $t['url'] ) ? '<a href="' . esc_url( $t['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $t['name'] ) . '</a>' : esc_html( $t['name'] ); ?><span class="p"><?php echo esc_html( $t['proj'] ); ?></span></span><span class="mhx-tag <?php echo esc_attr( $cls ); ?>"><?php echo esc_html( $lbl ); ?></span></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( $asana['by_proj'] ) :
							$maxp = max( $asana['by_proj'] ); ?>
							<h3 style="margin-top:18px;font-size:.95rem">Heaviest projects (overdue + this week)</h3>
							<ul class="mhx-bars" style="margin-top:10px">
								<?php foreach ( array_slice( $asana['by_proj'], 0, 5, true ) as $p => $cnt ) : ?>
									<li><div class="row"><span><?php echo esc_html( $p ); ?></span><strong><?php echo esc_html( $cnt ); ?></strong></div><div class="bar"><i style="width:<?php echo esc_attr( round( $cnt / $maxp * 100 ) ); ?>%"></i></div></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</div>

			<div>
				<div class="mhx-card">
					<h3>mapdropdigital.com traffic</h3>
					<?php if ( $ga ) : ?>
						<p class="sub">Daily visits, last 28 days</p>
						<?php echo mdd_hqh_sparkline( $ga['series'], $b['accent'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- numeric points and escaped color. ?>
						<?php if ( $ga['pages'] ) :
							$maxv = max( 1, $ga['pages'][0]['m'][0] ); ?>
							<h3 style="font-size:.95rem">Top pages</h3>
							<ul class="mhx-bars" style="margin-top:10px">
								<?php foreach ( $ga['pages'] as $p ) : ?>
									<li><div class="row"><span><?php echo esc_html( $p['d'][0] ? $p['d'][0] : '(untitled)' ); ?></span><strong><?php echo esc_html( number_format( $p['m'][0] ) ); ?></strong></div><div class="bar"><i style="width:<?php echo esc_attr( round( $p['m'][0] / $maxv * 100 ) ); ?>%"></i></div></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( $ga['chan'] ) :
							$maxc = max( 1, $ga['chan'][0]['m'][0] ); ?>
							<h3 style="font-size:.95rem;margin-top:16px">Where visits come from</h3>
							<ul class="mhx-bars" style="margin-top:10px">
								<?php foreach ( $ga['chan'] as $c ) : ?>
									<li><div class="row"><span><?php echo esc_html( $c['d'][0] ); ?></span><strong><?php echo esc_html( number_format( $c['m'][0] ) ); ?></strong></div><div class="bar"><i style="width:<?php echo esc_attr( round( $c['m'][0] / $maxc * 100 ) ); ?>%;background:var(--n)"></i></div></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					<?php else : ?>
						<p class="mhx-muted">Analytics isn't available from Site Kit yet. In WordPress, open Site Kit, connect Analytics with michael@mapdropdigital.com, and the numbers fill in here.</p>
					<?php endif; ?>
				</div>

				<div class="mhx-card">
					<h3>Client portals</h3>
					<?php if ( $clients ) : ?>
						<div class="mhx-clients" style="grid-template-columns:1fr 1fr">
							<?php foreach ( $clients as $c ) : ?>
								<a class="mhx-client" href="<?php echo esc_url( mdd_portal_url( array( 'client' => $c['id'] ) ) ); ?>">
									<b><?php echo esc_html( $c['name'] ); ?></b>
									<small><?php echo esc_html( $c['open'] . ' open request' . ( 1 === $c['open'] ? '' : 's' ) ); ?><?php echo $c['urgent'] ? ' · <span style="color:#b3261e">' . esc_html( $c['urgent'] ) . ' urgent</span>' : ''; ?></small>
									<small>Profile <?php echo esc_html( $c['profile'] ); ?>% · Setup <?php echo esc_html( $c['onboard'] ); ?></small>
								</a>
							<?php endforeach; ?>
						</div>
					<?php else : ?>
						<p>No clients yet. <a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=mdd_client' ) ); ?>">Add one</a>.</p>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<div class="mhx-foot">
			<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'mdd_hq_refresh', 1, mdd_portal_url() ), 'mdd_hqh_refresh' ) ); ?>">Refresh data</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=mapdrop-hq' ) ); ?>">Full HQ (CRM + pipeline)</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=mapdrop-hq-settings' ) ); ?>">HQ Settings</a>
			<span>Portal v<?php echo esc_html( MDD_PORTAL_VERSION ); ?></span>
			<a href="<?php echo esc_url( wp_logout_url( mdd_portal_url() ) ); ?>">Log out</a>
		</div>
	</div>
	<?php
	return ob_get_clean();
}
