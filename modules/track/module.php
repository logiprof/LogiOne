<?php
/**
 * Module LogiTrack de LogiOne : la fiche de suivi d'un élève.
 *
 * L'enseignant trouve un élève directement (recherche) ou passe par son groupe classe Sensei,
 * puis ouvre une fiche qui réunit tout ce que la suite sait de lui : progression dans les cours,
 * notes, évaluations LogiExam, travaux LogiProjet, exercices LogiInfo, jeux de révision,
 * absences et situations LogiClass, dernière activité.
 *
 * - Lecture seule : aucune table, aucune donnée modifiée.
 * - Une section n'apparaît que si son module est actif et que l'enseignant a le droit de l'ouvrir.
 * - LogiNotes et LogiClass sont lus dans l'espace de l'enseignant connecté.
 * - Code court : [logitrack] (aussi dans le portail LogiOne) ; menu LogiOne › LogiTrack.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-track-data.php';

final class LogiOne_Track {

	const VERSION       = '1.0.0';
	const CAP           = 'lp_track_view';
	const SLUG          = 'logitrack';
	const HANDLE        = 'logitrack';
	const AJAX_SEARCH   = 'logitrack_search';
	const P_GROUP       = 'ltk_groupe';
	const P_STUDENT     = 'ltk_eleve';
	const P_QUERY       = 'ltk_q';

	private static $admin = false;

	public static function init(): void {
		add_shortcode( 'logitrack', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_ajax_' . self::AJAX_SEARCH, array( __CLASS__, 'ajax_search' ) );
	}

	public static function can_view(): bool {
		return is_user_logged_in() && current_user_can( self::CAP );
	}

	/* =====================================================================
	 * Administration, code court, fichiers
	 * =================================================================== */

	public static function register_admin_page(): void {
		add_submenu_page( 'logione', 'LogiTrack – suivi des élèves', 'LogiTrack', self::CAP, self::SLUG, array( __CLASS__, 'render_admin_page' ) );
	}

	public static function render_admin_page(): void {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'Accès non autorisé.', 'logipilot' ), '', array( 'response' => 403 ) );
		}
		self::$admin = true;
		echo '<div class="wrap ltk-wrap"><h1 class="screen-reader-text">Suivi des élèves</h1>';
		echo self::render_app(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML échappé dans render_app.
		echo '</div>';
	}

	public static function register_assets(): void {
		if ( wp_style_is( self::HANDLE, 'registered' ) ) {
			return;
		}
		$url = plugin_dir_url( __FILE__ ) . 'assets/';
		wp_register_style( self::HANDLE, $url . 'logitrack.css', array(), defined( 'LOGIPILOT_VERSION' ) ? LOGIPILOT_VERSION : self::VERSION );
		wp_register_script( self::HANDLE, $url . 'logitrack.js', array(), defined( 'LOGIPILOT_VERSION' ) ? LOGIPILOT_VERSION : self::VERSION, true );
	}

	public static function shortcode( $atts = array() ): string {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Connectez-vous pour suivre vos élèves.', 'logipilot' ) . '</p>';
		}
		if ( ! self::can_view() ) {
			return '<p>' . esc_html__( 'Le suivi des élèves est réservé aux enseignants autorisés.', 'logipilot' ) . '</p>';
		}
		self::$admin = is_admin();
		return self::render_app();
	}

	/* =====================================================================
	 * Adresses : les paramètres de la page (portail, menu) sont conservés
	 * =================================================================== */

	private static function base_url(): string {
		if ( self::$admin ) {
			return admin_url( 'admin.php?page=' . self::SLUG );
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$url  = set_url_scheme( 'http://' . $host . $uri );
		return remove_query_arg( array( self::P_GROUP, self::P_STUDENT, self::P_QUERY ), $url );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args ) ), self::base_url() );
	}

	/** Champs cachés : les autres paramètres de l'adresse (lp_module, page…) suivent le formulaire. */
	private static function hidden_fields( array $drop ): string {
		$html = '';
		$base = wp_parse_url( self::base_url(), PHP_URL_QUERY );
		parse_str( (string) $base, $params );
		foreach ( $params as $key => $value ) {
			if ( in_array( $key, $drop, true ) || is_array( $value ) ) {
				continue;
			}
			$html .= '<input type="hidden" name="' . esc_attr( sanitize_key( $key ) ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		return $html;
	}

	/* =====================================================================
	 * Recherche instantanée (AJAX)
	 * =================================================================== */

	public static function ajax_search(): void {
		check_ajax_referer( self::AJAX_SEARCH, 'nonce' );
		if ( ! self::can_view() ) {
			wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
		}
		$query = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) );
		$out   = array();
		foreach ( LogiOne_Track_Data::search( $query, 8 ) as $id ) {
			$name  = LogiOne_Track_Data::full_name( $id );
			$out[] = array(
				'id'       => $id,
				'name'     => $name,
				'initials' => LogiOne_Track_Data::initials( $name ),
				'groups'   => implode( ', ', LogiOne_Track_Data::user_groups( $id ) ),
			);
		}
		wp_send_json_success( $out );
	}

	/* =====================================================================
	 * Application
	 * =================================================================== */

	private static function render_app(): string {
		self::register_assets();
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- simple navigation en lecture.
		$group   = absint( $_GET[ self::P_GROUP ] ?? 0 );
		$student = absint( $_GET[ self::P_STUDENT ] ?? 0 );
		$query   = sanitize_text_field( wp_unslash( $_GET[ self::P_QUERY ] ?? '' ) );
		// phpcs:enable
		$groups = LogiOne_Track_Data::groups();
		if ( $group && ! isset( $groups[ $group ] ) ) {
			$group = 0;
		}
		$invalid = $student && ! LogiOne_Track_Data::is_student( $student );
		if ( $invalid ) {
			$student = 0;
		}

		if ( $student ) {
			$title = LogiOne_Track_Data::full_name( $student );
			$lead  = 'Tout ce que LogiOne sait de cet élève, au même endroit.';
		} elseif ( '' !== $query ) {
			$title = 'Recherche';
			$lead  = sprintf( 'Élèves correspondant à « %s ».', $query );
		} elseif ( $group ) {
			$title = $groups[ $group ];
			$lead  = 'Choisissez un élève pour ouvrir sa fiche de suivi.';
		} else {
			$title = 'Qui voulez-vous suivre ?';
			$lead  = 'Cherchez un élève par son nom, ou choisissez son groupe classe.';
		}

		$classes = 'ltk-app' . ( self::$admin ? ' is-admin' : ' is-wide' ) . ( $student ? ' is-student' : '' );
		$html    = '<section class="' . esc_attr( $classes ) . '" data-ltk-app'
			. ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"'
			. ' data-nonce="' . esc_attr( wp_create_nonce( self::AJAX_SEARCH ) ) . '"'
			. ' data-student-url="' . esc_url( self::url( array_filter( array( self::P_GROUP => $group, self::P_STUDENT => '__ID__' ) ) ) ) . '">';

		// Bandeau
		$html .= '<header class="ltk-hero"><div class="ltk-hero-top"><span class="ltk-brand"><img class="ltk-logo" src="' . esc_url( plugin_dir_url( __FILE__ ) . 'assets/logitrack-logo-blanc.svg' ) . '" alt="LogiTrack by LogiProf" width="304" height="80" decoding="async"></span>';
		if ( $student ) {
			$html .= '<button type="button" class="ltk-btn ltk-btn-ghost ltk-print" data-ltk-print>' . self::icon( 'print' ) . 'Imprimer la fiche</button>';
		}
		$html .= '</div><div class="ltk-hero-main"><p class="ltk-kicker">Suivi des élèves</p><h2 class="ltk-title">' . esc_html( $title ) . '</h2><p class="ltk-lead">' . esc_html( $lead ) . '</p>';
		$html .= self::render_finder( $groups, $group, $query );
		$html .= '</div></header>';

		$html .= '<div class="ltk-body">';
		$html .= self::render_trail( $groups, $group, $student, $query );
		if ( $invalid ) {
			$html .= self::notice( 'Cet élève est introuvable, ou ce compte n’appartient à aucun groupe classe.' );
		}
		if ( ! LogiOne_Track_Data::groups_available() ) {
			$html .= self::notice( 'Les groupes Sensei ne sont pas disponibles sur ce site (Sensei Pro, Groupes). La recherche par nom reste possible.', 'info' );
		}
		if ( $student ) {
			$html .= self::render_student( $student, $group );
		} elseif ( '' !== $query ) {
			$html .= self::render_search( $query, $group );
		} elseif ( $group ) {
			$html .= self::render_group( $group );
		} else {
			$html .= self::render_home( $groups );
		}
		$html .= '</div></section>';

		return $html;
	}

	/** Recherche directe et choix du groupe, dans le bandeau. */
	private static function render_finder( array $groups, int $group, string $query ): string {
		$html  = '<div class="ltk-finder">';
		$html .= '<form class="ltk-search" method="get" role="search" data-ltk-search>' . self::hidden_fields( array( self::P_GROUP, self::P_STUDENT, self::P_QUERY ) );
		$html .= '<label class="ltk-field ltk-field-search"><span>Trouver un élève</span><span class="ltk-search-box">' . self::icon( 'search' )
			. '<input type="search" name="' . esc_attr( self::P_QUERY ) . '" value="' . esc_attr( $query ) . '" placeholder="Nom, prénom ou e-mail" autocomplete="off" data-ltk-search-input aria-autocomplete="list" aria-controls="ltk-suggest">'
			. '</span></label><button class="ltk-btn ltk-btn-yellow" type="submit">Chercher</button>'
			. '<div class="ltk-suggest" id="ltk-suggest" role="listbox" hidden data-ltk-suggest></div></form>';
		if ( $groups ) {
			$html .= '<form class="ltk-group-form" method="get">' . self::hidden_fields( array( self::P_GROUP, self::P_STUDENT, self::P_QUERY ) );
			$html .= '<label class="ltk-field"><span>ou choisir un groupe classe</span><select name="' . esc_attr( self::P_GROUP ) . '" data-ltk-autosubmit><option value="0">Choisir un groupe…</option>';
			foreach ( $groups as $id => $name ) {
				$html .= '<option value="' . (int) $id . '"' . selected( $group, $id, false ) . '>' . esc_html( $name ) . '</option>';
			}
			$html .= '</select></label><noscript><button class="ltk-btn ltk-btn-yellow" type="submit">Afficher</button></noscript></form>';
		}
		return $html . '</div>';
	}

	/** Fil d'Ariane : Groupes › Groupe › Élève. */
	private static function render_trail( array $groups, int $group, int $student, string $query ): string {
		if ( ! $group && ! $student && '' === $query ) {
			return '';
		}
		$items   = array( '<a href="' . esc_url( self::url() ) . '">Tous les groupes</a>' );
		if ( $group ) {
			$items[] = $student ? '<a href="' . esc_url( self::url( array( self::P_GROUP => $group ) ) ) . '">' . esc_html( $groups[ $group ] ) . '</a>' : '<span aria-current="page">' . esc_html( $groups[ $group ] ) . '</span>';
		}
		if ( '' !== $query && ! $student ) {
			$items[] = '<span aria-current="page">Recherche</span>';
		}
		if ( $student ) {
			$items[] = '<span aria-current="page">' . esc_html( LogiOne_Track_Data::full_name( $student ) ) . '</span>';
		}
		$html = '<nav class="ltk-trail" aria-label="Fil d’Ariane">' . implode( '<span class="ltk-sep" aria-hidden="true">›</span>', $items ) . '</nav>';

		// Élève précédent / suivant dans le groupe.
		if ( $student && $group ) {
			$members = LogiOne_Track_Data::group_members( $group );
			$pos     = array_search( $student, $members, true );
			if ( false !== $pos ) {
				$prev  = $members[ $pos - 1 ] ?? 0;
				$next  = $members[ $pos + 1 ] ?? 0;
				$html .= '<div class="ltk-pager">';
				$html .= $prev ? '<a class="ltk-btn ltk-btn-light" href="' . esc_url( self::url( array( self::P_GROUP => $group, self::P_STUDENT => $prev ) ) ) . '">' . self::icon( 'prev' ) . '<span>' . esc_html( LogiOne_Track_Data::full_name( $prev ) ) . '</span></a>' : '<span></span>';
				$html .= '<span class="ltk-pager-pos">' . esc_html( sprintf( 'Élève %d sur %d', $pos + 1, count( $members ) ) ) . '</span>';
				$html .= $next ? '<a class="ltk-btn ltk-btn-light" href="' . esc_url( self::url( array( self::P_GROUP => $group, self::P_STUDENT => $next ) ) ) . '"><span>' . esc_html( LogiOne_Track_Data::full_name( $next ) ) . '</span>' . self::icon( 'next' ) . '</a>' : '<span></span>';
				$html .= '</div>';
			}
		}
		return '<div class="ltk-trailbar">' . $html . '</div>';
	}

	/* =====================================================================
	 * Accueil : les groupes classe
	 * =================================================================== */

	private static function render_home( array $groups ): string {
		if ( ! $groups ) {
			return self::empty_state( 'Aucun groupe classe Sensei pour l’instant. Utilisez la recherche pour trouver un élève.' );
		}
		$counts = LogiOne_Track_Data::group_counts();
		$html   = '<h3 class="ltk-h">Vos groupes classe</h3><div class="ltk-groups">';
		foreach ( $groups as $id => $name ) {
			$n     = (int) ( $counts[ $id ] ?? 0 );
			$html .= '<a class="ltk-group-card" href="' . esc_url( self::url( array( self::P_GROUP => $id ) ) ) . '"><span class="ltk-group-cube" aria-hidden="true">' . self::icon( 'group' ) . '</span><strong>' . esc_html( $name ) . '</strong><span class="ltk-muted">' . esc_html( sprintf( _n( '%d élève', '%d élèves', $n ), $n ) ) . '</span></a>';
		}
		return $html . '</div>';
	}

	/* =====================================================================
	 * Liste d'un groupe
	 * =================================================================== */

	private static function render_group( int $group ): string {
		$members = LogiOne_Track_Data::group_members( $group );
		if ( ! $members ) {
			return self::empty_state( 'Ce groupe classe ne compte aucun élève.' );
		}
		$show_progress = LogiOne_Track_Data::can( 'progress' );
		$show_notes    = LogiOne_Track_Data::can( 'notes' );
		$show_classe   = LogiOne_Track_Data::can( 'classe' );
		$rows          = array();
		$flagged       = 0;
		foreach ( $members as $id ) {
			$summary = LogiOne_Track_Data::summary( $id );
			$flagged += self::has_serious( $summary['alerts'] ) ? 1 : 0;
			$rows[]   = $summary;
		}

		$html  = '<div class="ltk-listbar"><h3 class="ltk-h">' . esc_html( sprintf( _n( '%d élève', '%d élèves', count( $members ) ), count( $members ) ) ) . '</h3>';
		$html .= '<div class="ltk-list-tools"><label class="ltk-filter"><span class="screen-reader-text">Filtrer la liste</span>' . self::icon( 'search' ) . '<input type="search" placeholder="Filtrer la liste" data-ltk-filter></label>';
		if ( $flagged ) {
			$html .= '<label class="ltk-check"><input type="checkbox" data-ltk-only-flagged> ' . esc_html( sprintf( 'Seulement les %d élèves à surveiller', $flagged ) ) . '</label>';
		}
		$html .= '</div></div>';

		$html .= '<div class="ltk-table ltk-students" role="table" aria-label="Élèves du groupe"><div class="ltk-tr ltk-thead" role="row">';
		$html .= '<span role="columnheader"><button type="button" data-ltk-sort="name" aria-sort="ascending">Élève</button></span>';
		$html .= '<span role="columnheader"><button type="button" data-ltk-sort="activity">Dernière activité</button></span>';
		if ( $show_progress ) {
			$html .= '<span role="columnheader"><button type="button" data-ltk-sort="progress">Progression</button></span>';
		}
		if ( $show_notes ) {
			$html .= '<span role="columnheader"><button type="button" data-ltk-sort="average">Moyenne</button></span>';
		}
		if ( $show_classe ) {
			$html .= '<span role="columnheader"><button type="button" data-ltk-sort="absence">Absences</button></span>';
		}
		$html .= '<span role="columnheader"><button type="button" data-ltk-sort="alerts">À surveiller</button></span></div>';

		foreach ( $rows as $row ) {
			$id      = $row['id'];
			$name    = LogiOne_Track_Data::full_name( $id );
			$sort    = LogiOne_Track_Data::normalize( LogiOne_Track_Data::sort_name( $id ) );
			$act     = $row['activity'];
			$average = $row['notes']['latest']['average'] ?? null;
			$classe  = $row['classe'] ?? null;
			$rate    = ( $classe && ! empty( $classe['found'] ) ) ? (float) $classe['rate'] : null;
			$score   = self::alert_score( $row['alerts'] );
			$sub     = ( $classe && ! empty( $classe['found'] ) && $classe['company'] ) ? $classe['company'] : (string) get_userdata( $id )->user_email;
			$html   .= '<a class="ltk-tr" role="row" href="' . esc_url( self::url( array( self::P_GROUP => $group, self::P_STUDENT => $id ) ) ) . '"'
				. ' data-name="' . esc_attr( $sort ) . '" data-search="' . esc_attr( LogiOne_Track_Data::normalize( $name . ' ' . $sub ) ) . '"'
				. ' data-activity="' . (int) $act['last'] . '" data-progress="' . esc_attr( null === $row['pct'] ? -1 : $row['pct'] ) . '"'
				. ' data-average="' . esc_attr( null === $average ? 99 : round( $average, 2 ) ) . '" data-absence="' . esc_attr( null === $rate ? -1 : $rate ) . '"'
				. ' data-alerts="' . (int) $score . '" data-flagged="' . ( self::has_serious( $row['alerts'] ) ? '1' : '0' ) . '">';
			$html .= '<span role="cell" class="ltk-who"><span class="ltk-avatar' . ( $act['online'] ? ' is-online' : '' ) . '" aria-hidden="true">' . esc_html( LogiOne_Track_Data::initials( $name ) ) . '</span><span><strong>' . esc_html( $name ) . '</strong><small>' . esc_html( $sub ) . '</small></span></span>';
			$html .= '<span role="cell" class="ltk-cell" data-label="Dernière activité">' . ( $act['online'] ? '<span class="ltk-dot"></span>En ligne' : esc_html( self::ago( $act['last'] ) ) ) . '</span>';
			if ( $show_progress ) {
				$html .= '<span role="cell" class="ltk-cell" data-label="Progression">' . ( null === $row['pct'] ? '<span class="ltk-muted">Aucun cours</span>' : self::bar( $row['pct'] ) ) . '</span>';
			}
			if ( $show_notes ) {
				$html .= '<span role="cell" class="ltk-cell" data-label="Moyenne">' . ( null === $average ? ( empty( $row['notes']['linked'] ) ? '<span class="ltk-muted" title="Aucune fiche LogiNotes reliée">Non reliée</span>' : '<span class="ltk-muted">–</span>' ) : self::note_pill( $average ) ) . '</span>';
			}
			if ( $show_classe ) {
				$html .= '<span role="cell" class="ltk-cell" data-label="Absences">' . ( null === $rate ? '<span class="ltk-muted">–</span>' : esc_html( LogiOne_Track_Data::num( $rate ) . ' %' ) . ' <small class="ltk-muted">' . esc_html( LogiOne_Track_Data::num( $classe['absences'] ) . ' pér.' ) . '</small>' ) . '</span>';
			}
			$html .= '<span role="cell" class="ltk-cell ltk-flags" data-label="À surveiller">' . self::alert_badges( $row['alerts'] ) . '</span>';
			$html .= '</a>';
		}
		$html .= '</div><p class="ltk-empty-filter" hidden data-ltk-no-match>Aucun élève ne correspond au filtre.</p>';
		return $html;
	}

	/* =====================================================================
	 * Résultats de recherche
	 * =================================================================== */

	private static function render_search( string $query, int $group ): string {
		$found = LogiOne_Track_Data::search( $query, 50 );
		if ( ! $found ) {
			return self::empty_state( 'Aucun élève trouvé. Essayez avec une partie du nom ou du prénom.' );
		}
		$html = '<h3 class="ltk-h">' . esc_html( sprintf( _n( '%d élève trouvé', '%d élèves trouvés', count( $found ) ), count( $found ) ) ) . '</h3><div class="ltk-results">';
		foreach ( $found as $id ) {
			$name   = LogiOne_Track_Data::full_name( $id );
			$groups = LogiOne_Track_Data::user_groups( $id );
			$html  .= '<a class="ltk-result" href="' . esc_url( self::url( array_filter( array( self::P_GROUP => count( $groups ) === 1 ? key( $groups ) : 0, self::P_STUDENT => $id ) ) ) ) . '"><span class="ltk-avatar" aria-hidden="true">' . esc_html( LogiOne_Track_Data::initials( $name ) ) . '</span><span><strong>' . esc_html( $name ) . '</strong><small>' . esc_html( $groups ? implode( ', ', $groups ) : 'Aucun groupe' ) . '</small></span>' . self::icon( 'next' ) . '</a>';
		}
		return $html . '</div>';
	}

	/* =====================================================================
	 * Fiche élève
	 * =================================================================== */

	private static function render_student( int $id, int $group ): string {
		$d    = LogiOne_Track_Data::student( $id );
		$user = get_userdata( $id );
		$name = LogiOne_Track_Data::full_name( $id );
		$act  = $d['activity'];
		$c    = $d['classe'];

		// En-tête : identité
		$html  = '<div class="ltk-id"><span class="ltk-avatar ltk-avatar-lg' . ( $act['online'] ? ' is-online' : '' ) . '" aria-hidden="true">' . esc_html( LogiOne_Track_Data::initials( $name ) ) . '</span><div class="ltk-id-main">';
		$html .= '<div class="ltk-chips">';
		foreach ( $d['groups'] as $gid => $gname ) {
			$html .= '<a class="ltk-chip" href="' . esc_url( self::url( array( self::P_GROUP => $gid ) ) ) . '">' . esc_html( $gname ) . '</a>';
		}
		if ( $act['online'] ) {
			$html .= '<span class="ltk-chip ltk-chip-live"><span class="ltk-dot"></span>En ligne maintenant</span>';
		}
		$html .= '</div><dl class="ltk-facts">';
		$html .= '<div><dt>E-mail</dt><dd><a href="mailto:' . esc_attr( $user->user_email ) . '">' . esc_html( $user->user_email ) . '</a></dd></div>';
		$html .= '<div><dt>Identifiant</dt><dd>' . esc_html( $user->user_login ) . '</dd></div>';
		if ( $c && ! empty( $c['found'] ) ) {
			if ( $c['company'] ) {
				$html .= '<div><dt>Entreprise formatrice</dt><dd>' . esc_html( $c['company'] . ( $c['city'] ? ', ' . $c['city'] : '' ) ) . '</dd></div>';
			}
			if ( $c['trainer']['name'] ) {
				$html .= '<div><dt>Formateur</dt><dd>' . esc_html( $c['trainer']['name'] ) . ( $c['trainer']['phone'] ? ' · <a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $c['trainer']['phone'] ) ) . '">' . esc_html( $c['trainer']['phone'] ) . '</a>' : '' ) . '</dd></div>';
			}
		}
		$html .= '</dl></div></div>';

		// Chiffres clés
		$kpis = array();
		if ( null !== $d['progress'] ) {
			$pct    = LogiOne_Track_Data::progress_total( $d['progress'] );
			$done   = array_sum( array_column( $d['progress'], 'done' ) );
			$total  = array_sum( array_column( $d['progress'], 'total' ) );
			$kpis[] = array( 'Progression', null === $pct ? '–' : $pct . ' %', $total ? sprintf( '%d leçons sur %d', $done, $total ) : 'Aucun cours commencé', null === $pct ? '' : ( $pct >= 70 ? 'good' : ( $pct < 40 ? 'warn' : '' ) ), 'ltk-progression' );
		}
		if ( null !== $d['notes'] ) {
			$latest = $d['notes']['latest'];
			$kpis[] = array( 'Moyenne', $latest ? LogiOne_Track_Data::num( $latest['average'] ) : '–', $latest ? $latest['name'] : ( $d['notes']['linked'] ? 'Aucune note' : 'Fiche LogiNotes non reliée' ), $latest ? ( $latest['average'] < LogiOne_Track_Data::PASS_MARK ? 'bad' : ( $latest['average'] >= 5 ? 'good' : '' ) ) : '', 'ltk-notes' );
		}
		if ( $c && ! empty( $c['found'] ) ) {
			$kpis[] = array( 'Absences', LogiOne_Track_Data::num( $c['rate'] ) . ' %', sprintf( '%s périodes, dont %s excusées', LogiOne_Track_Data::num( $c['absences'] ), LogiOne_Track_Data::num( $c['justified'] ) ), $c['rate'] >= 10 ? 'bad' : ( $c['rate'] >= 5 ? 'warn' : '' ), 'ltk-classe' );
		}
		$kpis[] = array( 'Dernière activité', $act['online'] ? 'En ligne' : self::ago( $act['last'] ), $act['last'] ? wp_date( 'd.m.Y à H:i', $act['last'] ) : 'Jamais', ( $act['last'] && time() - $act['last'] > LogiOne_Track_Data::INACTIVE_DAYS * DAY_IN_SECONDS ) || ! $act['last'] ? 'warn' : 'good', 'ltk-activite' );
		$html  .= '<div class="ltk-kpis">';
		foreach ( $kpis as $k ) {
			$html .= '<a class="ltk-kpi' . ( $k[3] ? ' is-' . $k[3] : '' ) . '" href="#' . esc_attr( $k[4] ) . '"><span class="ltk-kpi-label">' . esc_html( $k[0] ) . '</span><strong>' . esc_html( $k[1] ) . '</strong><small>' . esc_html( $k[2] ) . '</small></a>';
		}
		$html .= '</div>';

		// Points d'attention
		$html .= '<section class="ltk-card ltk-alerts" aria-labelledby="ltk-alerts-h"><h3 id="ltk-alerts-h" class="ltk-card-h">' . self::icon( 'flag' ) . 'Points d’attention</h3>';
		if ( $d['alerts'] ) {
			$html .= '<ul class="ltk-alert-list">';
			foreach ( $d['alerts'] as $a ) {
				$html .= '<li class="ltk-alert is-' . esc_attr( $a['level'] ) . '"><span class="ltk-alert-dot" aria-hidden="true"></span><span>' . esc_html( $a['text'] ) . '</span>' . ( $a['anchor'] ? ' <a href="#' . esc_attr( $a['anchor'] ) . '">Voir</a>' : '' ) . '</li>';
			}
			$html .= '</ul>';
		} else {
			$html .= '<p class="ltk-ok">' . self::icon( 'check' ) . 'Rien à signaler pour l’instant.</p>';
		}
		$html .= '</section>';

		// Sections
		$sections = array();
		if ( null !== $d['progress'] ) {
			$sections['ltk-progression'] = array( 'Progression des cours', self::section_progress( $d['progress'] ) );
		}
		if ( null !== $d['notes'] ) {
			$sections['ltk-notes'] = array( 'Notes', self::section_notes( $d['notes'] ) );
		}
		if ( null !== $d['exam'] ) {
			$sections['ltk-exam'] = array( 'Évaluations LogiExam', self::section_exam( $d['exam'] ) );
		}
		if ( null !== $d['projet'] ) {
			$sections['ltk-projet'] = array( 'Travaux LogiProjet', self::section_projet( $d['projet'] ) );
		}
		if ( null !== $d['logiinfo'] ) {
			$sections['ltk-logiinfo'] = array( 'Exercices LogiInfo', self::section_logiinfo( $d['logiinfo'] ) );
		}
		if ( null !== $d['jeux'] ) {
			$sections['ltk-jeux'] = array( 'Jeux LogiPlay', self::section_jeux( $d['jeux'] ) );
		}
		if ( null !== $c ) {
			$sections['ltk-classe'] = array( 'Présence et situation', self::section_classe( $c ) );
		}
		$sections['ltk-activite'] = array( 'Activité récente', self::section_activity( $act, $d['timeline'] ) );

		$html .= '<nav class="ltk-sections-nav" aria-label="Sections de la fiche">';
		foreach ( $sections as $anchor => $s ) {
			$html .= '<a href="#' . esc_attr( $anchor ) . '">' . esc_html( $s[0] ) . '</a>';
		}
		$html .= '</nav>';
		foreach ( $sections as $anchor => $s ) {
			$html .= '<section class="ltk-card" id="' . esc_attr( $anchor ) . '" aria-labelledby="' . esc_attr( $anchor ) . '-h"><h3 class="ltk-card-h" id="' . esc_attr( $anchor ) . '-h">' . esc_html( $s[0] ) . '</h3>' . $s[1] . '</section>';
		}
		$html .= '<p class="ltk-footnote">Fiche en lecture seule, établie le ' . esc_html( wp_date( 'd.m.Y à H:i' ) ) . '. Elle ne montre que vos propres évaluations, notes, travaux et exercices : aucun collègue ne voit les résultats que vos élèves obtiennent chez vous.</p>';
		return $html;
	}

	private static function section_progress( array $courses ): string {
		if ( ! $courses ) {
			return self::empty_inline( 'Aucun cours commencé pour l’instant.' );
		}
		$html = '<div class="ltk-courses">';
		foreach ( $courses as $course ) {
			$html .= '<details class="ltk-course"><summary><span class="ltk-course-title"><strong>' . esc_html( $course['title'] ) . '</strong><small>' . esc_html( sprintf( '%d leçons sur %d', $course['done'], $course['total'] ) . ( $course['last'] ? ' · ' . self::ago( $course['last'] ) : '' ) ) . '</small></span>' . self::bar( $course['pct'] );
			$tags = '';
			if ( $course['failed'] ) {
				$tags .= '<span class="ltk-tag is-warn">' . esc_html( sprintf( '%d à reprendre', $course['failed'] ) ) . '</span>';
			}
			if ( $course['ungraded'] ) {
				$tags .= '<span class="ltk-tag is-info">' . esc_html( sprintf( '%d à corriger', $course['ungraded'] ) ) . '</span>';
			}
			$html .= ( $tags ? '<span class="ltk-tags">' . $tags . '</span>' : '' ) . '</summary><ol class="ltk-lessons">';
			foreach ( $course['lessons'] as $lesson ) {
				$state = $lesson['complete'] ? 'done' : ( 'failed' === $lesson['status'] ? 'warn' : ( 'ungraded' === $lesson['status'] ? 'info' : ( 'in-progress' === $lesson['status'] ? 'progress' : 'todo' ) ) );
				$date  = $lesson['complete'] && $lesson['completed'] ? wp_date( 'd.m.Y', $lesson['completed'] ) : ( $lesson['updated'] ? wp_date( 'd.m.Y', $lesson['updated'] ) : '' );
				$html .= '<li class="is-' . $state . '"><span class="ltk-lesson-mark" aria-hidden="true"></span><span class="ltk-lesson-title">' . esc_html( $lesson['title'] ) . '</span><span class="ltk-lesson-state">' . esc_html( $lesson['label'] ) . ( $date ? ' · ' . esc_html( $date ) : '' ) . '</span></li>';
			}
			$html .= '</ol></details>';
		}
		return $html . '</div>';
	}

	private static function section_notes( array $n ): string {
		if ( empty( $n['linked'] ) ) {
			$text = 'Ce compte n’est relié à aucune fiche de votre carnet LogiNotes.';
			if ( $n['suggestion'] ) {
				$text .= ' Une fiche porte le même nom : ' . $n['suggestion'] . '.';
			}
			$html = self::empty_inline( $text );
			if ( current_user_can( 'lp_integration_link' ) ) {
				$html .= '<p><a class="ltk-btn ltk-btn-light" href="' . esc_url( admin_url( 'admin.php?page=logione-links' ) ) . '">Relier dans Correspondances</a></p>';
			}
			return $html;
		}
		if ( ! $n['semesters'] ) {
			return self::empty_inline( 'Aucune évaluation pour l’instant.' );
		}
		$html = '';
		foreach ( $n['semesters'] as $semester ) {
			$html .= '<div class="ltk-semester"><div class="ltk-semester-head"><h4>' . esc_html( $semester['name'] ) . '</h4><span>Moyenne ' . ( null === $semester['average'] ? '<span class="ltk-muted">–</span>' : self::note_pill( $semester['average'] ) ) . '</span></div>';
			$html .= '<table class="ltk-grid"><thead><tr><th>Date</th><th>Évaluation</th><th>Points</th><th>Note</th></tr></thead><tbody>';
			foreach ( $semester['evaluations'] as $e ) {
				$flags = '';
				if ( $e['makeup'] ) {
					$flags .= ' <span class="ltk-tag">Rattrapage</span>';
				}
				if ( $e['cheating'] ) {
					$flags .= ' <span class="ltk-tag is-bad">Triche</span>';
				}
				if ( 'graded' === $e['status'] && null !== $e['note'] ) {
					$note = self::note_pill( $e['note'] );
				} elseif ( 'not_applicable' === $e['status'] ) {
					$note = '<span class="ltk-muted">Non concerné</span>';
				} else {
					$note = '<span class="ltk-tag is-warn">Note manquante</span>';
				}
				$points = null !== $e['points'] && 'graded' === $e['status'] ? LogiOne_Track_Data::num( $e['points'], 2 ) . ' / ' . LogiOne_Track_Data::num( $e['total'], 2 ) : '–';
				$html  .= '<tr><td data-label="Date">' . esc_html( $e['date'] ? wp_date( 'd.m.Y', $e['date'] ) : '–' ) . '</td><td data-label="Évaluation"><strong>' . esc_html( $e['title'] ) . '</strong>' . ( $e['branch'] ? '<small>' . esc_html( $e['branch'] ) . '</small>' : '' ) . $flags . '</td><td data-label="Points">' . esc_html( $points ) . '</td><td data-label="Note">' . $note . '</td></tr>';
			}
			$html .= '</tbody></table></div>';
		}
		return $html;
	}

	private static function section_exam( array $rows ): string {
		if ( ! $rows ) {
			return self::empty_inline( 'Aucune de vos évaluations LogiExam pour cet élève.' );
		}
		$html = '<table class="ltk-grid"><thead><tr><th>Date</th><th>Évaluation</th><th>État</th><th>Points</th><th>Note</th></tr></thead><tbody>';
		foreach ( $rows as $e ) {
			$state = array( 'graded' => 'is-good', 'to_grade' => 'is-info', 'progress' => 'is-warn', 'absent' => 'is-bad' )[ $e['state'] ] ?? '';
			$html .= '<tr><td data-label="Date">' . esc_html( $e['date'] ? wp_date( 'd.m.Y', $e['date'] ) : '–' ) . '</td><td data-label="Évaluation"><strong>' . esc_html( $e['title'] ) . '</strong>' . ( $e['formative'] ? ' <span class="ltk-tag">Formatif</span>' : '' ) . '</td><td data-label="État"><span class="ltk-tag ' . esc_attr( $state ) . '">' . esc_html( $e['label'] ) . '</span></td><td data-label="Points">' . esc_html( null !== $e['points'] ? LogiOne_Track_Data::num( $e['points'], 2 ) . ' / ' . LogiOne_Track_Data::num( $e['total'], 2 ) : '–' ) . '</td><td data-label="Note">' . ( null !== $e['grade'] ? self::note_pill( $e['grade'] ) : '<span class="ltk-muted">–</span>' ) . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	private static function section_projet( array $rows ): string {
		if ( ! $rows ) {
			return self::empty_inline( 'Aucun de vos travaux LogiProjet pour cet élève.' );
		}
		$html = '<table class="ltk-grid"><thead><tr><th>Travail</th><th>Avec</th><th>État</th><th>Remis le</th><th>Note</th></tr></thead><tbody>';
		foreach ( $rows as $p ) {
			$state = array( 'valide' => 'is-good', 'depose' => 'is-info', 'propose' => 'is-info', 'erreur' => 'is-warn' )[ $p['status'] ] ?? ( 'groupe' === $p['status'] && $p['due'] && $p['due'] < time() ? 'is-bad' : '' );
			$html .= '<tr><td data-label="Travail"><strong>' . esc_html( $p['title'] ) . '</strong>' . ( $p['module'] ? '<small>' . esc_html( $p['module'] ) . '</small>' : '' ) . ( $p['due'] ? '<small>Échéance ' . esc_html( wp_date( 'd.m.Y', $p['due'] ) ) . '</small>' : '' ) . '</td><td data-label="Avec">' . esc_html( $p['partners'] ? implode( ', ', $p['partners'] ) : 'Seul·e' ) . '</td><td data-label="État"><span class="ltk-tag ' . esc_attr( $state ) . '">' . esc_html( $p['label'] ) . '</span></td><td data-label="Remis le">' . esc_html( $p['date'] ? wp_date( 'd.m.Y', $p['date'] ) : '–' ) . '</td><td data-label="Note">' . ( null !== $p['note'] ? self::note_pill( $p['note'] ) : '<span class="ltk-muted">–</span>' ) . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	private static function section_logiinfo( array $rows ): string {
		if ( ! $rows ) {
			return self::empty_inline( 'Aucun exercice LogiInfo rendu chez vous.' );
		}
		$html = '<table class="ltk-grid"><thead><tr><th>Exercice</th><th>Rendu le</th><th>État</th><th>Contrôle auto.</th><th>Note</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$state = array( 'publie' => 'is-good', 'corrige' => 'is-info', 'depose' => 'is-warn' )[ $r['status'] ] ?? '';
			$html .= '<tr><td data-label="Exercice"><strong>' . esc_html( $r['title'] ) . '</strong>' . ( $r['version'] > 1 ? '<small>Version ' . (int) $r['version'] . '</small>' : '' ) . '</td><td data-label="Rendu le">' . esc_html( $r['date'] ? wp_date( 'd.m.Y', $r['date'] ) : '–' ) . '</td><td data-label="État"><span class="ltk-tag ' . esc_attr( $state ) . '">' . esc_html( $r['label'] ) . '</span></td><td data-label="Contrôle auto.">' . esc_html( $r['auto'] ?: '–' ) . '</td><td data-label="Note">' . ( '' !== $r['note'] && is_numeric( str_replace( ',', '.', $r['note'] ) ) ? self::note_pill( (float) str_replace( ',', '.', $r['note'] ) ) : esc_html( $r['note'] ?: '–' ) ) . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	private static function section_jeux( array $j ): string {
		if ( ! $j['games'] ) {
			return self::empty_inline( 'Aucun jeu LogiPlay commencé.' );
		}
		$html = '<p class="ltk-muted">' . esc_html( sprintf( _n( '%d partie ces 30 derniers jours.', '%d parties ces 30 derniers jours.', $j['month'] ), $j['month'] ) ) . '</p><div class="ltk-games">';
		foreach ( $j['games'] as $g ) {
			$html .= '<div class="ltk-game"><strong>' . esc_html( $g['title'] ) . '</strong><span class="ltk-game-meta">Maîtrise</span>' . self::bar( $g['mastery'] ) . '<span class="ltk-game-meta">' . esc_html( sprintf( '%s XP', number_format_i18n( $g['xp'] ) ) ) . ( null !== $g['best'] ? ' · meilleure note ' . esc_html( LogiOne_Track_Data::num( $g['best'] ) ) : '' ) . ' · ' . esc_html( self::ago( $g['date'] ) ) . '</span></div>';
		}
		return $html . '</div>';
	}

	private static function section_classe( array $c ): string {
		if ( empty( $c['found'] ) ) {
			return self::empty_inline( ! empty( $c['ambiguous'] ) ? sprintf( '%d fiches LogiClass portent ce nom : impossible de savoir laquelle est la bonne.', $c['ambiguous'] ) : 'Aucune fiche LogiClass trouvée pour cet élève dans votre espace (recherche par e-mail, puis par nom).' );
		}
		$html  = '<p class="ltk-muted">Fiche LogiClass ' . esc_html( $c['class'] ) . ' · trouvée par ' . esc_html( $c['how'] ) . ( $c['updated'] ? ' · mise à jour ' . esc_html( wp_date( 'd.m.Y', $c['updated'] ) ) : '' ) . '</p>';
		$html .= '<div class="ltk-stats">';
		$stats = array(
			array( 'Taux d’absence', LogiOne_Track_Data::num( $c['rate'] ) . ' %', $c['rate'] >= 10 ? 'bad' : ( $c['rate'] >= 5 ? 'warn' : '' ) ),
			array( 'Périodes d’absence', LogiOne_Track_Data::num( $c['absences'] ), '' ),
			array( 'Dont excusées', LogiOne_Track_Data::num( $c['justified'] ), '' ),
			array( 'Retards', (string) $c['lateness'], $c['lateness'] >= 3 ? 'warn' : '' ),
			array( 'Renvois de cours', (string) $c['removals'], $c['removals'] > 0 ? 'warn' : '' ),
		);
		foreach ( $stats as $s ) {
			$html .= '<div class="ltk-stat' . ( $s[2] ? ' is-' . $s[2] : '' ) . '"><strong>' . esc_html( $s[1] ) . '</strong><span>' . esc_html( $s[0] ) . '</span></div>';
		}
		$html .= '</div>';

		$facts = array();
		$facts[] = array( 'Contrat', 'active' === $c['contract'] || '' === $c['contract'] ? 'En cours' : 'Rompu' . ( $c['break_date'] ? ' le ' . wp_date( 'd.m.Y', $c['break_date'] ) : '' ) );
		if ( $c['warning'] ) {
			$facts[] = array( 'Avertissement', 'Reçu' . ( $c['warning'] > 0 ? ' le ' . wp_date( 'd.m.Y', $c['warning'] ) : '' ) );
		}
		if ( $c['council'] ) {
			$facts[] = array( 'Conseil de bien-être', 'Convoqué' . ( $c['council'] > 0 ? ' le ' . wp_date( 'd.m.Y', $c['council'] ) : '' ) );
		}
		if ( $c['expulsion'] ) {
			$facts[] = array( 'Renvoi', 'Prononcé' );
		}
		if ( $c['exclusion'][0] ) {
			$facts[] = array( 'Exclusion', sprintf( 'du %s au %s', wp_date( 'd.m.Y', $c['exclusion'][0] ), $c['exclusion'][1] ? wp_date( 'd.m.Y', $c['exclusion'][1] ) : '?' ) . ( $c['excluded'] ? ' (en cours)' : '' ) );
		}
		$html .= '<dl class="ltk-facts ltk-facts-inline">';
		foreach ( $facts as $f ) {
			$html .= '<div><dt>' . esc_html( $f[0] ) . '</dt><dd>' . esc_html( $f[1] ) . '</dd></div>';
		}
		$html .= '</dl>';

		if ( $c['tasks'] ) {
			$html .= '<h4 class="ltk-sub">Situations à traiter</h4><ul class="ltk-alert-list">';
			foreach ( $c['tasks'] as $t ) {
				$html .= '<li class="ltk-alert is-warning"><span class="ltk-alert-dot" aria-hidden="true"></span><span><strong>' . esc_html( $t['label'] ) . '</strong>' . ( $t['text'] ? ' — ' . esc_html( wp_trim_words( $t['text'], 30 ) ) : '' ) . ( $t['date'] ? ' <small class="ltk-muted">' . esc_html( wp_date( 'd.m.Y', $t['date'] ) ) . '</small>' : '' ) . '</span></li>';
			}
			$html .= '</ul>';
		}

		$contacts = array();
		if ( trim( $c['trainer']['name'] . $c['trainer']['email'] ) !== '' ) {
			$contacts[] = array( 'Formateur en entreprise', $c['trainer'] );
		}
		if ( trim( $c['field']['name'] . $c['field']['email'] ) !== '' ) {
			$contacts[] = array( 'Responsable sur le terrain', $c['field'] );
		}
		foreach ( $c['legal'] as $i => $rep ) {
			$contacts[] = array( 'Représentant légal' . ( count( $c['legal'] ) > 1 ? ' ' . ( $i + 1 ) : '' ), $rep );
		}
		if ( $contacts ) {
			$html .= '<details class="ltk-contacts"><summary>Contacts (' . count( $contacts ) . ')</summary><div class="ltk-contact-grid">';
			foreach ( $contacts as $contact ) {
				$p     = $contact[1];
				$html .= '<div class="ltk-contact"><span class="ltk-muted">' . esc_html( $contact[0] ) . '</span><strong>' . esc_html( $p['name'] ?: '–' ) . '</strong>';
				$html .= $p['email'] ? '<a href="mailto:' . esc_attr( $p['email'] ) . '">' . esc_html( $p['email'] ) . '</a>' : '';
				$html .= $p['phone'] ? '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $p['phone'] ) ) . '">' . esc_html( $p['phone'] ) . '</a>' : '';
				$html .= '</div>';
			}
			$html .= '</div></details>';
		}
		return $html;
	}

	private static function section_activity( array $act, array $timeline ): string {
		$html  = '<dl class="ltk-facts ltk-facts-inline">';
		$html .= '<div><dt>Dernière activité</dt><dd>' . esc_html( $act['last'] ? wp_date( 'd.m.Y à H:i', $act['last'] ) : 'Jamais' ) . '</dd></div>';
		if ( $act['last_login'] ) {
			$html .= '<div><dt>Dernière connexion</dt><dd>' . esc_html( wp_date( 'd.m.Y à H:i', $act['last_login'] ) ) . '</dd></div>';
		}
		if ( $act['page'] && LogiOne_Track_Data::can( 'live' ) ) {
			$html .= '<div><dt>Dernière page ouverte</dt><dd>' . esc_html( $act['page'] ) . '</dd></div>';
		}
		if ( $act['registered'] ) {
			$html .= '<div><dt>Compte créé le</dt><dd>' . esc_html( wp_date( 'd.m.Y', $act['registered'] ) ) . '</dd></div>';
		}
		$html .= '</dl>';
		if ( ! $timeline ) {
			return $html . self::empty_inline( 'Aucun événement à afficher.' );
		}
		$html .= '<ol class="ltk-timeline">';
		$day   = '';
		foreach ( $timeline as $e ) {
			$this_day = wp_date( 'Y-m-d', $e['ts'] );
			if ( $this_day !== $day ) {
				$day   = $this_day;
				$html .= '<li class="ltk-tl-day">' . esc_html( ucfirst( wp_date( 'l j F Y', $e['ts'] ) ) ) . '</li>';
			}
			$html .= '<li class="ltk-tl-item is-' . esc_attr( $e['type'] ) . '"><span class="ltk-tl-time">' . esc_html( empty( $e['allday'] ) ? wp_date( 'H:i', $e['ts'] ) : '' ) . '</span><span class="ltk-tl-dot" aria-hidden="true"></span><span class="ltk-tl-text">' . esc_html( $e['text'] ) . ( $e['detail'] ? '<small>' . esc_html( $e['detail'] ) . '</small>' : '' ) . '</span></li>';
		}
		return $html . '</ol>';
	}

	/* =====================================================================
	 * Petits éléments
	 * =================================================================== */

	private static function has_serious( array $alerts ): bool {
		foreach ( $alerts as $a ) {
			if ( 'info' !== $a['level'] ) {
				return true;
			}
		}
		return false;
	}

	private static function alert_score( array $alerts ): int {
		$score = 0;
		foreach ( $alerts as $a ) {
			$score += array( 'danger' => 100, 'warning' => 10, 'info' => 1 )[ $a['level'] ];
		}
		return $score;
	}

	private static function alert_badges( array $alerts ): string {
		$count = array( 'danger' => 0, 'warning' => 0, 'info' => 0 );
		$texts = array( 'danger' => array(), 'warning' => array(), 'info' => array() );
		foreach ( $alerts as $a ) {
			++$count[ $a['level'] ];
			$texts[ $a['level'] ][] = $a['text'];
		}
		$html = '';
		$names = array( 'danger' => 'à traiter', 'warning' => 'à surveiller', 'info' => 'à corriger' );
		foreach ( $count as $level => $n ) {
			if ( $n ) {
				$html .= '<span class="ltk-badge is-' . $level . '" title="' . esc_attr( implode( "\n", $texts[ $level ] ) ) . '">' . (int) $n . ' <span class="ltk-badge-text">' . esc_html( $names[ $level ] ) . '</span></span>';
			}
		}
		return $html !== '' ? $html : '<span class="ltk-ok-mini">' . self::icon( 'check' ) . '<span class="screen-reader-text">Rien à signaler</span></span>';
	}

	private static function bar( int $pct ): string {
		$pct = max( 0, min( 100, $pct ) );
		return '<span class="ltk-bar' . ( $pct >= 70 ? ' is-good' : ( $pct < 40 ? ' is-low' : '' ) ) . '" role="img" aria-label="' . esc_attr( $pct . ' %' ) . '"><span class="ltk-bar-track"><span class="ltk-bar-fill" style="width:' . $pct . '%"></span></span><span class="ltk-bar-value">' . $pct . ' %</span></span>';
	}

	private static function note_pill( float $note ): string {
		$class = $note < LogiOne_Track_Data::PASS_MARK ? 'is-bad' : ( $note >= 5 ? 'is-good' : '' );
		return '<span class="ltk-note ' . $class . '">' . esc_html( LogiOne_Track_Data::num( $note ) ) . '</span>';
	}

	private static function ago( int $ts ): string {
		if ( $ts <= 0 ) {
			return 'Jamais';
		}
		$diff = time() - $ts;
		if ( $diff < 0 ) {
			return wp_date( 'd.m.Y', $ts );
		}
		if ( $diff < 2 * MINUTE_IN_SECONDS ) {
			return 'À l’instant';
		}
		if ( $diff < HOUR_IN_SECONDS ) {
			return sprintf( 'Il y a %d min', floor( $diff / MINUTE_IN_SECONDS ) );
		}
		if ( wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d' ) ) {
			return sprintf( 'Aujourd’hui, %s', wp_date( 'H:i', $ts ) );
		}
		if ( wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) ) {
			return sprintf( 'Hier, %s', wp_date( 'H:i', $ts ) );
		}
		if ( $diff < 30 * DAY_IN_SECONDS ) {
			return sprintf( 'Il y a %d jours', max( 2, (int) round( $diff / DAY_IN_SECONDS ) ) );
		}
		return wp_date( 'd.m.Y', $ts );
	}

	private static function notice( string $text, string $level = 'warning' ): string {
		return '<p class="ltk-notice is-' . esc_attr( $level ) . '">' . esc_html( $text ) . '</p>';
	}

	private static function empty_state( string $text ): string {
		return '<div class="ltk-empty">' . self::icon( 'group' ) . '<p>' . esc_html( $text ) . '</p></div>';
	}

	private static function empty_inline( string $text ): string {
		return '<p class="ltk-empty-inline">' . esc_html( $text ) . '</p>';
	}

	private static function icon( string $key ): string {
		$paths = array(
			'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
			'print'  => '<path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/>',
			'prev'   => '<path d="M15 6l-6 6 6 6"/>',
			'next'   => '<path d="m9 6 6 6-6 6"/>',
			'flag'   => '<path d="M5 21V4"/><path d="M5 4h11l-2 4 2 4H5"/>',
			'check'  => '<path d="m5 12 5 5 9-10"/>',
			'group'  => '<circle cx="9" cy="8" r="3"/><path d="M3 20a6 6 0 0 1 12 0"/><circle cx="17" cy="9" r="2.5"/><path d="M15.5 14.2A5 5 0 0 1 21 19"/>',
		);
		return '<svg class="ltk-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( $paths[ $key ] ?? '' ) . '</svg>';
	}
}

LogiOne_Track::init();
