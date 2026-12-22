<?php
defined( 'ABSPATH' ) || exit;

/**
 * Charts: thumbs up/down votes on live tracks, rolled into Week / Month Top 10.
 *
 *  POST /cb-radio/v1/vote                     (public, nonce + fingerprint dedupe)
 *  GET  /cb-radio/v1/charts/{week|month}      (public, cached)
 *  [cb_radio_charts]                          Top 10 shortcode with period toggle
 *
 * Score = upvotes − downvotes inside the window. Ties break on raw upvotes,
 * then most-recent vote. Only status='live', submission_type='track' rows
 * chart, and only with a POSITIVE net score — a track the listeners are
 * voting down never appears on a Top 10 (Jacob, 2026-12-22). Downvotes also
 * cost airplay over time: see apply_vote_weight().
 */
class CB_Radio_Charts {

	const VOTES_TABLE = 'cb_radio_votes';

	const WEIGHT_HOOK = 'cb_radio_vote_weight';

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
		add_shortcode( 'cb_radio_charts', [ __CLASS__, 'shortcode' ] );
		add_action( self::WEIGHT_HOOK, [ __CLASS__, 'apply_vote_weight' ] );
		self::ensure_weight_scheduled();
	}

	public static function ensure_weight_scheduled() {
		if ( ! wp_next_scheduled( self::WEIGHT_HOOK ) ) {
			wp_schedule_event( time() + 300, 'daily', self::WEIGHT_HOOK );
		}
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::VOTES_TABLE;
	}

	/** Called from CB_Radio_Install::activate() and the upgrade routine. */
	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// voter_key: "u:{user_id}" for logged-in, "a:{sha256(ip|ua|salt)}" for anonymous.
		// One row per voter per track — re-voting updates the row (change your mind).
		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			submission_id BIGINT UNSIGNED NOT NULL,
			voter_key VARCHAR(72) NOT NULL,
			vote TINYINT NOT NULL,
			voted_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY voter_track (submission_id, voter_key),
			KEY track_time (submission_id, voted_at)
		) {$charset};";

		dbDelta( $sql );
	}

	public static function routes() {
		register_rest_route( 'cb-radio/v1', '/vote', [
			'methods'             => 'POST',
			'callback'            => [ __CLASS__, 'cast_vote' ],
			'permission_callback' => '__return_true', // fingerprint + rate limit below
			'args'                => [
				'submission_id' => [ 'required' => true, 'type' => 'integer' ],
				'vote'          => [ 'required' => true, 'enum' => [ 1, -1 ] ],
			],
		] );

		register_rest_route( 'cb-radio/v1', '/charts/(?P<period>week|month)', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'chart' ],
			'permission_callback' => '__return_true',
		] );

		register_rest_route( 'cb-radio/v1', '/my-vote/(?P<submission_id>\d+)', [
			'methods'             => 'GET',
			'callback'            => [ __CLASS__, 'my_vote_route' ],
			'permission_callback' => '__return_true', // scoped to the requester's own voter_key — reveals nothing about anyone else
		] );
	}

	/** REST wrapper for my_vote() — never cached, since caching would leak one visitor's vote state to another. */
	public static function my_vote_route( WP_REST_Request $req ) {
		return [ 'vote' => self::my_vote( absint( $req->get_param( 'submission_id' ) ) ) ];
	}

	/** Stable-but-anonymous voter identity. */
	private static function voter_key() {
		if ( is_user_logged_in() ) {
			return 'u:' . get_current_user_id();
		}
		$ip = $_SERVER['REMOTE_ADDR'] ?? '';
		$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
		// Salted with WordPress's own auth salt (always present, unique per
		// install) so keys aren't reversible rainbow-table style — no plugin
		// setting required for this to be secure.
		// NOTE: anonymous dedupe is best-effort — shared IPs (dorms, offices)
		// collide, and determined ballot-stuffers can rotate. Fine for a local
		// chart; if it ever matters, require login to vote (flip a setting, TODO).
		return 'a:' . hash( 'sha256', $ip . '|' . $ua . '|' . wp_salt() );
	}

	public static function cast_vote( WP_REST_Request $req ) {
		global $wpdb;

		$submission_id = absint( $req->get_param( 'submission_id' ) );
		$vote          = (int) $req->get_param( 'vote' );
		$voter         = self::voter_key();

		// Soft rate limit: 30 votes / 10 min per voter.
		$rl_key = 'cb_radio_rl_' . md5( $voter );
		$count  = (int) get_transient( $rl_key );
		if ( $count > 30 ) {
			return new WP_Error( 'slow_down', 'Easy on the dial, sailor.', [ 'status' => 429 ] );
		}
		set_transient( $rl_key, $count + 1, 10 * MINUTE_IN_SECONDS );

		$row = CB_Radio_Helpers::get_submission( $submission_id );
		if ( ! $row || 'live' !== $row->status || 'track' !== $row->submission_type ) {
			return new WP_Error( 'not_votable', 'That track is not on the air.', [ 'status' => 404 ] );
		}

		// Upsert: new vote, or change of heart.
		$wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . self::table() . ' (submission_id, voter_key, vote, voted_at)
			 VALUES (%d, %s, %d, %s)
			 ON DUPLICATE KEY UPDATE vote = VALUES(vote), voted_at = VALUES(voted_at)',
			$submission_id, $voter, $vote, current_time( 'mysql', true )
		) );

		// Charts change, so drop chart caches.
		delete_transient( 'cb_radio_chart_week' );
		delete_transient( 'cb_radio_chart_month' );
		if ( ! empty( $row->channel_slug ) ) {
			delete_transient( 'cb_radio_chart_week_' . $row->channel_slug );
			delete_transient( 'cb_radio_chart_month_' . $row->channel_slug );
		}

		// Deliberately NOT returning aggregate up/down totals here. The
		// whole point of hiding vote counts is that nobody — including the
		// person who just voted — should see the tally and be nudged by it.
		// Only the Top 10 chart (an explicit ranking feature) shows numbers.
		return [
			'ok'   => true,
			'vote' => $vote,
		];
	}

	/** The requesting visitor's own vote on a submission: 1, -1, or 0 if they haven't voted. */
	public static function my_vote( $submission_id ) {
		global $wpdb;
		$vote = $wpdb->get_var( $wpdb->prepare(
			'SELECT vote FROM ' . self::table() . ' WHERE submission_id = %d AND voter_key = %s',
			$submission_id, self::voter_key()
		) );
		return null === $vote ? 0 : (int) $vote;
	}

	public static function chart( WP_REST_Request $req ) {
		$period = $req->get_param( 'period' );

		// Optional genre view: ?channel=<slug> narrows the same chart to one
		// station. Unknown slugs fall back to the overall chart.
		$channel_filter = sanitize_key( (string) $req->get_param( 'channel' ) );
		if ( '' !== $channel_filter && null === CB_Radio_Helpers::channel( $channel_filter ) ) {
			$channel_filter = '';
		}

		$cache_key = 'cb_radio_chart_' . $period . ( '' !== $channel_filter ? '_' . $channel_filter : '' );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$days  = 'week' === $period ? 7 : 30;
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$votes = self::table();
		$subs  = CB_Radio_Helpers::table();

		$channel_sql = '';
		if ( '' !== $channel_filter ) {
			$channel_sql = $wpdb->prepare( ' AND s.channel_slug = %s', $channel_filter );
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id, s.track_title, s.channel_slug, s.artist_post_id, s.art_attachment_id,
				s.azuracast_media_id, s.azuracast_station_id,
				SUM(v.vote = 1)  AS up,
				SUM(v.vote = -1) AS down,
				SUM(v.vote)      AS score,
				MAX(v.voted_at)  AS last_vote
			 FROM {$votes} v
			 INNER JOIN {$subs} s ON s.id = v.submission_id
			 WHERE v.voted_at >= %s
			   AND s.status = 'live'
			   AND s.submission_type = 'track'{$channel_sql}
			 GROUP BY v.submission_id
			 HAVING score > 0
			 ORDER BY score DESC, up DESC, last_vote DESC
			 LIMIT 10",
			$since
		) );

		$entries = [];
		foreach ( $rows as $i => $r ) {
			$channel  = CB_Radio_Helpers::channel( $r->channel_slug );
			$entries[] = [
				'rank'    => $i + 1,
				'id'      => (int) $r->id,
				'title'   => $r->track_title,
				'channel' => $channel['label'] ?? $r->channel_slug,
				'artist'  => CB_Radio_Artists::payload( $r->artist_post_id ),
				'art'     => $r->art_attachment_id ? wp_get_attachment_image_url( $r->art_attachment_id, 'thumbnail' ) : '',
				'up'      => (int) $r->up,
				'down'    => (int) $r->down,
				'score'   => (int) $r->score,
			];
		}
		self::fill_azuracast_art( $entries, $rows );

		// ---- PLACEHOLDER MODE ----
		// No real votes yet: demo chart so the page is viewable end-to-end.
		// Overall chart only — a genre view with no votes stays empty rather
		// than dressing demo rows up as that genre's chart.
		$demo = false;
		if ( empty( $entries ) && '' === $channel_filter ) {
			$entries = self::demo_chart();
			$demo    = true;
		}

		$payload = [
			'period'  => $period,
			'days'    => $days,
			'demo'    => $demo,
			'channel' => $channel_filter,
			'entries' => $entries,
		];

		set_transient( $cache_key, $payload, 5 * MINUTE_IN_SECONDS );
		return $payload;
	}

	/**
	 * Album art for chart entries (Jacob, 2026-12-22: "The top 10 isn't
	 * using the album images"). Seeded tracks carry NO WordPress attachment
	 * art (0 of 1,430 live rows had art_attachment_id set), so the chart
	 * rendered the placeholder flag for everyone. The art lives in
	 * AzuraCast: each media record carries a public art URL. Fill any entry
	 * still missing art from its AzuraCast file, one files() call per
	 * station involved; the chart response is transient-cached, so this
	 * cost is paid at most once per cache window.
	 */
	private static function fill_azuracast_art( &$entries, $rows ) {
		$want = []; // station_id => [ media_id => entry index ]
		foreach ( $entries as $i => $e ) {
			if ( '' !== $e['art'] ) {
				continue;
			}
			$r = $rows[ $i ] ?? null;
			if ( ! $r || empty( $r->azuracast_media_id ) || empty( $r->azuracast_station_id ) ) {
				continue;
			}
			$want[ (int) $r->azuracast_station_id ][ (string) $r->azuracast_media_id ] = $i;
		}
		foreach ( $want as $station_id => $media_map ) {
			$files = CB_Radio_AzuraCast::files( $station_id );
			if ( is_wp_error( $files ) ) {
				continue;
			}
			foreach ( (array) $files as $f ) {
				$mid = (string) ( $f['id'] ?? '' );
				if ( isset( $media_map[ $mid ] ) && ! empty( $f['art'] ) ) {
					$entries[ $media_map[ $mid ] ]['art'] = (string) $f['art'];
				}
			}
		}
	}

	/**
	 * Daily vote-weight pass (Jacob, 2026-12-22): a thumbs down has to cost a
	 * track airplay, not just chart position — and a track that earns its
	 * score back has to win its airplay back too. The design, v2:
	 *
	 *  - WINDOWED: only votes from the last 30 days count. Old downvotes
	 *    age out, so no track is haunted forever and recovery is always
	 *    possible on new votes alone.
	 *  - VOLUME FLOORS: a handful of votes can never move a track. Demotion
	 *    needs at least 5 votes in the window; retirement needs at least 10.
	 *  - DEMOTE at net -3 or worse: the track's AzuraCast file moves to the
	 *    station's lightest everyday playlist (an enabled 'default' playlist
	 *    with weight 3 or less), so it plays a fraction as often. Genre
	 *    lists and The Heat sit far above that weight, never a target.
	 *  - RESTORE at net 0 or better: a demoted track automatically returns
	 *    to the playlist(s) it was demoted from (saved at demotion time).
	 *    The gap between -3 and 0 is deliberate hysteresis, so a track near
	 *    the line does not flap in and out day to day. If a human has moved
	 *    the file somewhere else in the meantime, the human wins and the
	 *    saved demotion is simply forgotten.
	 *  - RETIRE at net -8 or worse, with downvotes in the majority: the
	 *    submission is handed to the queue's 'retiring' flow, which
	 *    unassigns it from every playlist — out of rotation altogether.
	 *    The file stays in AzuraCast's library, so a human can bring it
	 *    back. Retirement stays a high bar on purpose (Jacob: "3 strikes
	 *    is rough").
	 *
	 * State lives in the cb_radio_vote_tiers option:
	 * submission_id => [ 'playlists' => [ids], 'station_id' => n ].
	 */
	public static function apply_vote_weight() {
		global $wpdb;
		$votes = self::table();
		$subs  = CB_Radio_Helpers::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.id, s.channel_slug, s.azuracast_media_id, s.azuracast_station_id,
				SUM(v.vote = 1)  AS up,
				SUM(v.vote = -1) AS down,
				SUM(v.vote)      AS score,
				COUNT(*)         AS total
			 FROM {$votes} v
			 INNER JOIN {$subs} s ON s.id = v.submission_id
			 WHERE s.status = 'live' AND s.submission_type = 'track'
			   AND v.voted_at >= %s
			 GROUP BY v.submission_id",
			$since
		) );
		$tiers = get_option( 'cb_radio_vote_tiers', [] );
		if ( ! is_array( $tiers ) ) {
			$tiers = [];
		}
		$seen = [];
		foreach ( (array) $rows as $r ) {
			$id    = (int) $r->id;
			$seen[ $id ] = true;
			$score = (int) $r->score;
			$down  = (int) $r->down;
			$total = (int) $r->total;
			if ( $score <= -8 && $total >= 10 && $down > (int) $r->up ) {
				$wpdb->update( $subs, [
					'status'       => 'retiring',
					'review_notes' => sprintf( 'Auto-retired by listener votes (30-day): net %d (%d up, %d down).', $score, (int) $r->up, $down ),
				], [ 'id' => $id ] );
				unset( $tiers[ $id ] );
				continue;
			}
			if ( ! isset( $tiers[ $id ] ) && $score <= -3 && $total >= 5 ) {
				$saved = self::demote( $r );
				if ( $saved ) {
					$tiers[ $id ] = $saved;
				}
				continue;
			}
			if ( isset( $tiers[ $id ] ) && $score >= 0 ) {
				self::restore( $r, $tiers[ $id ] );
				unset( $tiers[ $id ] );
			}
		}
		// A demoted track with NO votes left in the window has a clean slate:
		// its 30-day score is 0, which meets the restore bar.
		foreach ( array_keys( $tiers ) as $id ) {
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT id, channel_slug, azuracast_media_id, azuracast_station_id FROM {$subs} WHERE id = %d AND status = 'live'",
				(int) $id
			) );
			if ( $row ) {
				self::restore( $row, $tiers[ $id ] );
			}
			unset( $tiers[ $id ] );
		}
		update_option( 'cb_radio_vote_tiers', $tiers, false );
	}

	/**
	 * Move one live track's AzuraCast file to its station's lightest
	 * everyday playlist. Returns the saved state (original playlists +
	 * station) for a later restore, or null when nothing was moved.
	 */
	private static function demote( $r ) {
		$station_id = (int) $r->azuracast_station_id;
		$media_id   = (string) $r->azuracast_media_id;
		if ( ! $station_id || '' === $media_id ) {
			return null;
		}
		$playlists = CB_Radio_AzuraCast::playlists( $station_id );
		$files     = CB_Radio_AzuraCast::files( $station_id );
		if ( is_wp_error( $playlists ) || is_wp_error( $files ) ) {
			return null;
		}
		$by_id  = [];
		$target = null;
		foreach ( (array) $playlists as $p ) {
			$by_id[ (int) ( $p['id'] ?? 0 ) ] = $p;
			if ( empty( $p['is_enabled'] ) || ( $p['type'] ?? '' ) !== 'default' ) {
				continue;
			}
			$w = (int) ( $p['weight'] ?? 0 );
			if ( $w > 3 ) {
				continue;
			}
			if ( null === $target || $w < (int) $target['weight'] ) {
				$target = $p;
			}
		}
		if ( ! $target ) {
			return null; // Nowhere lighter to send it on this station.
		}
		foreach ( (array) $files as $f ) {
			if ( (string) ( $f['id'] ?? '' ) !== $media_id ) {
				continue;
			}
			$current = [];
			foreach ( (array) ( $f['playlists'] ?? [] ) as $p ) {
				$current[] = (int) ( $p['id'] ?? 0 );
			}
			if ( [ (int) $target['id'] ] === $current ) {
				return null; // Already in the lightest playlist; nothing to save.
			}
			$heavier = false;
			foreach ( $current as $pid ) {
				if ( isset( $by_id[ $pid ] ) && (int) ( $by_id[ $pid ]['weight'] ?? 0 ) > (int) $target['weight'] ) {
					$heavier = true;
				}
			}
			if ( ! $heavier ) {
				return null;
			}
			$res = CB_Radio_AzuraCast::set_playlists( $station_id, $media_id, [ (int) $target['id'] ] );
			if ( is_wp_error( $res ) ) {
				return null;
			}
			return [ 'playlists' => $current, 'station_id' => $station_id, 'target' => (int) $target['id'] ];
		}
		return null;
	}

	/**
	 * Put a demoted track back where it was demoted from — but only if the
	 * file is still sitting in the demotion playlist. If a human moved it
	 * somewhere else since, their placement wins and we do nothing.
	 */
	private static function restore( $r, $saved ) {
		$station_id = (int) $r->azuracast_station_id;
		$media_id   = (string) $r->azuracast_media_id;
		if ( ! $station_id || '' === $media_id || empty( $saved['playlists'] ) ) {
			return;
		}
		$files = CB_Radio_AzuraCast::files( $station_id );
		if ( is_wp_error( $files ) ) {
			return;
		}
		foreach ( (array) $files as $f ) {
			if ( (string) ( $f['id'] ?? '' ) !== $media_id ) {
				continue;
			}
			$current = [];
			foreach ( (array) ( $f['playlists'] ?? [] ) as $p ) {
				$current[] = (int) ( $p['id'] ?? 0 );
			}
			if ( [ (int) ( $saved['target'] ?? 0 ) ] === $current ) {
				CB_Radio_AzuraCast::set_playlists( $station_id, $media_id, array_map( 'intval', (array) $saved['playlists'] ) );
			}
			return;
		}
	}

	private static function demo_chart() {
		$demo = [
			[ 'Harbor Lights', 'Demo Artist', 'Baltimore Club', 41, 3 ],
			[ 'Crab Mallet Anthem', 'The Placeholder Trio', 'Hip-Hop', 33, 5 ],
			[ '695 Loop', 'Test Pattern', 'Baltimore Club', 28, 2 ],
			[ 'Natty Boh Nights', 'Sample Signal', 'Rock', 22, 4 ],
			[ 'Formstone Dreams', 'Rowhouse Choir', 'R&B', 19, 1 ],
			[ 'Duckpin Strike', 'Lane 7', 'Punk', 17, 6 ],
			[ 'Arabber Song', 'Fruit Cart Collective', 'Folk', 14, 2 ],
			[ 'Chessie Sighting', 'Bay Cryptids', 'Electronic', 12, 3 ],
			[ 'Snowball Stand Summer', 'Egg Custard', 'Pop', 9, 1 ],
			[ 'Last Call at the Horse', 'Fells Pt. Irregulars', 'Rock', 7, 2 ],
		];
		$entries = [];
		foreach ( $demo as $i => $d ) {
			$entries[] = [
				'rank'    => $i + 1,
				'id'      => 0,
				'title'   => $d[0],
				'channel' => $d[2],
				'artist'  => [ 'name' => $d[1], 'url' => '#', 'photo' => '', 'hood' => '', 'links' => [] ],
				'art'     => '',
				'up'      => $d[3],
				'down'    => $d[4],
				'score'   => $d[3] - $d[4],
			];
		}
		return $entries;
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( [ 'period' => 'week' ], $atts, 'cb_radio_charts' );

		wp_enqueue_style( 'cb-radio-tuner' );
		wp_enqueue_script( 'cb-radio-tuner' );
		wp_localize_script( 'cb-radio-tuner', 'CB_RADIO', [
			'apiBase'   => esc_url_raw( rest_url( 'cb-radio/v1/now-playing/' ) ),
			'voteUrl'   => esc_url_raw( rest_url( 'cb-radio/v1/vote' ) ),
			'chartBase' => esc_url_raw( rest_url( 'cb-radio/v1/charts/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'poll'      => 15000,
		] );

		ob_start();
		$default_period = in_array( $atts['period'], [ 'week', 'month' ], true ) ? $atts['period'] : 'week';
		include CB_RADIO_DIR . 'templates/charts.php';
		echo self::fair_play_block();
		return ob_get_clean();
	}

	/**
	 * The Heat panel, appended after the chart on the radio page. Static
	 * house-style block (same cream panel + button as the Fair Play page
	 * itself) branding the twice-daily Spotlight Hours as "The Heat" and
	 * pointing artists at the full fairness write-up. Rendered from the
	 * plugin, not page content, so it survives page-editor saves.
	 */
	private static function fair_play_block() {
		$url = esc_url( 'https://captainbaltimore.com/radio/fair-play/' );
		return <<<HTML
<div class="cb-fair-play" style="background:#fffdf4;border:3px solid #111111;box-shadow:6px 6px 0 #111111;padding:34px 30px;max-width:860px;margin:26px auto;">
	<p style="margin:0 0 8px;font-family:'Poppins',sans-serif;font-weight:800;letter-spacing:.18em;text-transform:uppercase;font-size:13px;color:#ff2e88;">For Artists</p>
	<h2 style="margin:0 0 14px;font-family:'Poppins',sans-serif;font-weight:800;font-size:30px;line-height:1.05;text-transform:uppercase;color:#111111;">The Heat</h2>
	<p style="margin:0 0 24px;font-size:17px;line-height:1.6;color:#111111;">Pirate Radio plays Baltimore artists, and twice a day every music station drops the shuffle and plays its hottest songs back to back, about 10 to 20 songs in the hour. That is The Heat. It runs every day, from 9 to 10 in the morning and 9 to 10 at night. The seats are counted, not picked: most of them are earned by songs that hold their listeners, and they are re-earned every week. The rest rotate in daily, longest waiting first, so every artist in the pool gets a turn in the hot hour. Every count comes from the plays the stations actually logged. No favorites. No pay to play.</p>
	<p style="margin:0;"><a href="{$url}" style="display:inline-block;font-family:'Poppins',sans-serif;font-weight:700;color:#ffffff;background:#111111;border:3px solid #111111;padding:13px 26px;box-shadow:4px 4px 0 #ff2e88;text-decoration:none;">See How The Heat Works</a></p>
</div>
HTML;
	}
}
