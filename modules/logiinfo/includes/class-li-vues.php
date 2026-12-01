<?php
/**
 * 2.11.0 : vues de suivi pour le formateur.
 * - « Par exercice » : clic sur une tuile L01, XL03… → les élèves, classe par classe, avec leurs envois (fichiers à rouvrir),
 *   le statut, la note et le lien vers la correction ; plus les élèves de la classe qui n'ont pas encore rendu.
 * - « Par classe » : pour une classe, tableau élèves × exercices et historique de tout ce qui a été envoyé.
 * Chaque formateur ne voit que ses propres remises (même règle que la liste : LI_Formateurs::scope_sql / can_see).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class LI_Vues {

	/** Onglets en tête de la page « Remises des exercices ». */
	public static function tabs( $active ) {
		$tabs = array(
			'liste'   => array( 'Remises à traiter', admin_url( 'admin.php?page=fw-remises' ) ),
			'lecon'   => array( 'Par exercice', admin_url( 'admin.php?page=fw-remises&vue=lecon' ) ),
			'classes' => array( 'Par classe', admin_url( 'admin.php?page=fw-remises&vue=classes' ) ),
		);
		$h = '<nav class="nav-tab-wrapper fwr-tabs">';
		foreach ( $tabs as $k => $t ) {
			$h .= '<a class="nav-tab' . ( $k === $active ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $t[1] ) . '">' . esc_html( $t[0] ) . '</a>';
		}
		return $h . '</nav>';
	}

	/* ---------------------------------------------------------------- favoris (2.11.1) */
	const FAV  = 'logiinfo_classes_favorites'; // méta utilisateur : [ group_id, … ]
	const ONLY = 'logiinfo_favorites_only';    // méta utilisateur : '1' = n'afficher que les favoris
	public static function favorites() { return array_values( array_filter( array_map( 'absint', (array) get_user_meta( get_current_user_id(), self::FAV, true ) ) ) ); }
	private static function only_favorites() { return '1' === (string) get_user_meta( get_current_user_id(), self::ONLY, true ) && self::favorites(); }
	private static function back_url() {
		$keep = array( 'vue', 'lecon', 'classe' );
		$q    = array( 'page' => 'fw-remises' );
		foreach ( $keep as $k ) { if ( isset( $_GET[ $k ] ) ) { $q[ $k ] = sanitize_text_field( wp_unslash( $_GET[ $k ] ) ); } } // phpcs:ignore
		return add_query_arg( $q, admin_url( 'admin.php' ) );
	}
	private static function star( $g ) {
		if ( ! $g ) { return ''; }
		$on  = in_array( (int) $g, self::favorites(), true );
		$url = wp_nonce_url( add_query_arg( array( 'action' => 'li_fav', 'g' => (int) $g, 'back' => rawurlencode( self::back_url() ) ), admin_url( 'admin-post.php' ) ), 'li_fav' );
		return '<a class="fwr-star' . ( $on ? ' is-on' : '' ) . '" href="' . esc_url( $url ) . '" title="' . esc_attr( $on ? 'Retirer des favoris' : 'Ajouter aux favoris' ) . '" aria-label="' . esc_attr( $on ? 'Retirer des favoris' : 'Ajouter aux favoris' ) . '">' . ( $on ? '★' : '☆' ) . '</a>';
	}
	private static function only_toggle() {
		if ( ! self::favorites() ) { return '<p class="description fwr-fav-help">Astuce : cliquez sur l\'étoile ☆ d\'une classe pour l\'ajouter à vos favoris. Vos classes favorites s\'affichent en premier.</p>'; }
		$only = self::only_favorites();
		$url  = wp_nonce_url( add_query_arg( array( 'action' => 'li_fav', 'only' => $only ? 0 : 1, 'back' => rawurlencode( self::back_url() ) ), admin_url( 'admin-post.php' ) ), 'li_fav' );
		return '<p class="fwr-fav-bar"><a class="button' . ( $only ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '">★ Mes favoris seulement' . ( $only ? ' (activé)' : '' ) . '</a> <span class="description">' . count( self::favorites() ) . ' classe(s) favorite(s), affichées en premier.</span></p>';
	}
	public static function handle_fav() {
		check_admin_referer( 'li_fav' );
		if ( ! current_user_can( LIR_CAP ) ) { wp_die( 'Accès refusé.' ); }
		$uid = get_current_user_id();
		if ( isset( $_GET['g'] ) ) {
			$g    = absint( $_GET['g'] );
			$favs = self::favorites();
			if ( $g && isset( LI_Classes::groups()[ $g ] ) ) {
				$favs = in_array( $g, $favs, true ) ? array_values( array_diff( $favs, array( $g ) ) ) : array_merge( $favs, array( $g ) );
				update_user_meta( $uid, self::FAV, $favs );
			}
		}
		if ( isset( $_GET['only'] ) ) { update_user_meta( $uid, self::ONLY, absint( $_GET['only'] ) ? '1' : '0' ); }
		$back = isset( $_GET['back'] ) ? esc_url_raw( rawurldecode( wp_unslash( $_GET['back'] ) ) ) : admin_url( 'admin.php?page=fw-remises&vue=lecon' );
		wp_safe_redirect( wp_validate_redirect( $back, admin_url( 'admin.php?page=fw-remises&vue=lecon' ) ) );
		exit;
	}
	/** Favoris d'abord (dans l'ordre alphabétique), puis les autres ; « Mes favoris seulement » retire les autres. */
	private static function fav_order( $ids ) {
		$favs = self::favorites();
		$a    = array_values( array_filter( $ids, function ( $g ) use ( $favs ) { return in_array( (int) $g, $favs, true ); } ) );
		$b    = self::only_favorites() ? array() : array_values( array_filter( $ids, function ( $g ) use ( $favs ) { return ! in_array( (int) $g, $favs, true ); } ) );
		return array_merge( $a, $b );
	}

	/** Toutes les remises visibles (hors archives), plus récentes d'abord. */
	private static function rows( $where = '', $args = array() ) {
		global $wpdb;
		$t   = LIR_Core::table();
		$sql = "SELECT * FROM $t r WHERE r.statut <> 'corbeille'" . LI_Formateurs::scope_sql( 'r' ) . $where . ' ORDER BY r.created_at DESC, r.id DESC';
		$res = $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( array( 'LIR_Core', 'hydrate' ), (array) $res );
	}

	/** Étiquette de statut (vue formateur). */
	public static function badge( $r ) {
		if ( ! $r ) { return '<span class="fwr-b off">Pas rendu</span>'; }
		if ( 'depose' === $r['statut'] ) { return '<span class="fwr-b todo">⏳ À corriger</span>'; }
		if ( 'corrige' === $r['statut'] ) { return '<span class="fwr-b draft">📝 Corrigé, pas encore montré</span>'; }
		if ( 'valide' === $r['validation'] ) { return '<span class="fwr-b ok">✅ Validé</span>'; }
		if ( 'invalide' === $r['validation'] ) { return '<span class="fwr-b ko">❌ Non validé</span>'; }
		return '<span class="fwr-b ok">✔ Corrigé</span>';
	}
	/** Pastille courte pour le tableau par classe. */
	private static function dot( $r ) {
		if ( 'depose' === $r['statut'] ) { return array( '⏳', 'À corriger' ); }
		if ( 'corrige' === $r['statut'] ) { return array( '📝', 'Corrigé, pas encore montré à l\'élève' ); }
		if ( 'valide' === $r['validation'] ) { return array( '✅', 'Validé' ); }
		if ( 'invalide' === $r['validation'] ) { return array( '❌', 'Non validé' ); }
		return array( '✔', 'Corrigé' );
	}
	private static function fiche_url( $r ) { return admin_url( 'admin.php?page=fw-remises&vue=fiche&id=' . (int) $r['id'] ); }
	private static function files_html( $r ) {
		$out = array();
		foreach ( (array) $r['files'] as $k => $f ) {
			$out[] = '<a href="' . esc_url( LIR_Core::download_url( $r['id'], $k ) ) . '" title="Télécharger et ouvrir le fichier envoyé">📄 ' . esc_html( $f['name'] ) . '</a>';
		}
		return $out ? implode( '<br>', $out ) : '–';
	}

	/** Classes que ce formateur suit : celles qui lui sont rattachées et celles de ses remises. */
	private static function my_classes( $rows ) {
		$groups = LI_Classes::groups();
		$ids    = array();
		if ( LI_Formateurs::sees_all() ) {
			$ids = array_keys( $groups );
		} else {
			$mine = LI_Formateurs::of_user( get_current_user_id() );
			foreach ( LI_Classes::map() as $g => $fid ) { if ( in_array( (int) $fid, $mine, true ) ) { $ids[] = (int) $g; } }
		}
		foreach ( $rows as $r ) { if ( $r['groupe_id'] ) { $ids[] = (int) $r['groupe_id']; } }
		$ids = array_values( array_unique( array_filter( $ids, function ( $g ) use ( $groups ) { return isset( $groups[ $g ] ); } ) ) );
		usort( $ids, function ( $a, $b ) use ( $groups ) { return strnatcasecmp( $groups[ $a ], $groups[ $b ] ); } );
		return $ids;
	}
	/** Classe d'une remise : celle enregistrée au dépôt, sinon la classe actuelle de l'élève. */
	private static function class_of( $r ) {
		if ( $r['groupe_id'] ) { return (int) $r['groupe_id']; }
		$g = LI_Classes::of_user( $r['user_id'] );
		return $g ? (int) $g[0] : 0;
	}
	private static function name_sort( $uids ) {
		$uids = array_values( array_unique( array_map( 'intval', $uids ) ) );
		usort( $uids, function ( $a, $b ) { return strnatcasecmp( LIR_Core::user_label( $a ), LIR_Core::user_label( $b ) ); } );
		return $uids;
	}

	/* ---------------------------------------------------------------- par exercice */
	public static function page_lecon() {
		$lecon = isset( $_GET['lecon'] ) ? (int) $_GET['lecon'] : 0; // phpcs:ignore
		echo '<div class="wrap fwr-wrap"><h1 class="wp-heading-inline">Remises par exercice</h1><hr class="wp-header-end">';
		echo self::tabs( 'lecon' ); // phpcs:ignore
		self::tiles( $lecon );
		$L = $lecon ? LIR_Core::lecon( $lecon ) : null;
		if ( ! $L ) { echo '<p class="description">Cliquez sur un exercice ci-dessus pour voir les élèves, leurs envois et rouvrir leurs fichiers.</p></div>'; return; }

		$rows   = self::rows( ' AND r.lecon = %d', array( $lecon ) );
		$by     = array(); // [ classe ][ uid ] => [ remises, plus récente d'abord ]
		foreach ( $rows as $r ) { $by[ self::class_of( $r ) ][ (int) $r['user_id'] ][] = $r; }
		$groups = LI_Classes::groups();
		// 2.11.1 : seulement les classes dont au moins un élève a envoyé cet exercice, favoris d'abord.
		$order  = self::fav_order( array_values( array_filter( self::my_classes( $rows ), function ( $g ) use ( $by ) { return ! empty( $by[ $g ] ); } ) ) );
		if ( isset( $by[0] ) && ! self::only_favorites() ) { $order[] = 0; }

		echo '<h2 class="fwr-vh">' . esc_html( LIR_Core::lecon_label( $lecon ) ) . '</h2>';
		$n_eleves = 0; foreach ( $by as $us ) { $n_eleves += count( $us ); }
		echo '<p class="description">' . (int) $n_eleves . ' élève(s) ont envoyé cet exercice. Seules les classes avec au moins un envoi sont affichées. Cliquez sur un fichier pour le rouvrir, ou sur « Ouvrir la correction » pour l\'aperçu et la note.</p>';
		echo self::only_toggle(); // phpcs:ignore
		if ( ! $order ) { echo '<p class="fwr-missing">' . ( self::only_favorites() ? 'Aucun envoi dans vos classes favorites pour cet exercice. Désactivez « Mes favoris seulement » pour voir les autres classes.' : 'Aucun envoi pour cet exercice.' ) . '</p>'; }

		foreach ( $order as $g ) {
			$sent    = $by[ $g ] ?? array();
			$members = $g ? LI_Classes::members( $g ) : array();
			$missing = array_diff( $members, array_keys( $sent ) );
			if ( ! $sent ) { continue; }
			$title = $g ? ( $groups[ $g ] ?? LI_Classes::label( $g ) ) : 'Sans classe';
			echo '<details class="fwr-class" open><summary>' . self::star( $g ) . ' <b>' . esc_html( $title ) . '</b> <span>' . count( $sent ) . ' envoi(s)' . ( $members ? ' sur ' . count( $members ) . ' élève(s)' : '' ) . '</span></summary>';
			if ( $sent ) {
				echo '<table class="widefat striped fwr-vt"><thead><tr><th>Élève</th><th>Envois (fichiers à rouvrir)</th><th>Statut</th><th>Note</th><th></th></tr></thead><tbody>';
				foreach ( self::name_sort( array_keys( $sent ) ) as $uid ) {
					$list = $sent[ $uid ];
					$last = $list[0];
					$vers = array();
					foreach ( $list as $r ) {
						$vers[] = '<div class="fwr-ver"><span class="fwr-ver-h">v' . (int) $r['version'] . ' · ' . esc_html( mysql2date( 'd.m.Y H:i', $r['created_at'] ) ) . '</span> ' . self::files_html( $r ) . '</div>';
					}
					echo '<tr><td><b>' . esc_html( LIR_Core::user_label( $uid ) ) . '</b></td><td>' . implode( '', $vers ) . '</td><td>' . self::badge( $last ) . '</td><td>' . esc_html( (string) $last['note'] ) . '</td><td><a class="button button-small" href="' . esc_url( self::fiche_url( $last ) ) . '">Ouvrir la correction</a></td></tr>'; // phpcs:ignore
				}
				echo '</tbody></table>';
			}
			if ( $missing ) {
				echo '<p class="fwr-missing"><b>Pas encore rendu (' . count( $missing ) . ') :</b> ' . esc_html( implode( ', ', array_map( array( 'LIR_Core', 'user_label' ), self::name_sort( $missing ) ) ) ) . '</p>';
			}
			echo '</details>';
		}
		echo '</div>';
	}

	/** Tuiles des exercices (même aspect que la liste), avec l'exercice choisi mis en évidence. */
	public static function tiles( $current = 0 ) {
		global $wpdb;
		$t    = LIR_Core::table();
		$rows = $wpdb->get_results( "SELECT lecon, COUNT(DISTINCT user_id) n, SUM(statut='depose' AND " . LIR_Core::latest_sql( 'r' ) . ") a FROM $t r WHERE statut <> 'corbeille'" . LI_Formateurs::scope_sql( 'r' ) . ' GROUP BY lecon', ARRAY_A ); // phpcs:ignore WordPress.DB
		$by   = array(); foreach ( (array) $rows as $r ) { $by[ (int) $r['lecon'] ] = $r; }
		echo '<div class="fwr-stats">';
		foreach ( LIR_Core::lecons() as $n => $L ) {
			$r   = $by[ $n ] ?? array( 'n' => 0, 'a' => 0 );
			$url = admin_url( 'admin.php?page=fw-remises&vue=lecon&lecon=' . $n );
			echo '<a class="fwr-stat' . ( (int) $current === (int) $n ? ' is-on' : '' ) . ( $r['n'] ? '' : ' is-empty' ) . '" href="' . esc_url( $url ) . '" title="' . esc_attr( LIR_Core::lecon_label( $n ) ) . '"><b>' . esc_html( LIR_Core::code( $n ) ) . '</b><span>' . (int) $r['n'] . ' apprenti·e·s</span>' . ( $r['a'] ? '<em>' . (int) $r['a'] . ' à corriger</em>' : '' ) . '</a>';
		}
		echo '</div>';
	}

	/* ---------------------------------------------------------------- par classe */
	public static function page_classes() {
		$rows    = self::rows();
		$groups  = LI_Classes::groups();
		$favs    = self::favorites();
		$withs   = array();
		foreach ( $rows as $r ) { $withs[ self::class_of( $r ) ] = true; }
		// 2.11.1 : classes avec au moins un envoi, plus les favorites ; favoris d'abord.
		$classes = self::fav_order( array_values( array_filter( self::my_classes( $rows ), function ( $g ) use ( $withs, $favs ) { return ! empty( $withs[ $g ] ) || in_array( (int) $g, $favs, true ); } ) ) );
		$has0    = ! empty( $withs[0] ) && ! self::only_favorites();
		$g = isset( $_GET['classe'] ) ? (int) $_GET['classe'] : ( $classes ? $classes[0] : 0 ); // phpcs:ignore
		if ( $g && ! in_array( $g, $classes, true ) ) { $g = $classes ? $classes[0] : 0; }

		echo '<div class="wrap fwr-wrap"><h1 class="wp-heading-inline">Remises par classe</h1><hr class="wp-header-end">';
		echo self::tabs( 'classes' ); // phpcs:ignore
		echo self::only_toggle(); // phpcs:ignore
		if ( ! $classes && ! $has0 ) { echo '<p class="description">' . ( self::only_favorites() ? 'Aucune classe favorite. Désactivez « Mes favoris seulement ».' : 'Aucune classe ni aucune remise pour l\'instant.' ) . '</p></div>'; return; }
		echo '<p class="fwr-class-pick">';
		foreach ( $classes as $c ) {
			echo '<a class="button' . ( $c === $g ? ' button-primary' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=fw-remises&vue=classes&classe=' . $c ) ) . '">' . ( in_array( (int) $c, $favs, true ) ? '★ ' : '' ) . esc_html( $groups[ $c ] ) . '</a> ';
		}
		if ( $has0 ) { echo '<a class="button' . ( 0 === $g ? ' button-primary' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=fw-remises&vue=classes&classe=0' ) ) . '">Sans classe</a>'; }
		echo '</p>';

		$mine    = array_values( array_filter( $rows, function ( $r ) use ( $g ) { return self::class_of( $r ) === $g; } ) );
		$members = $g ? LI_Classes::members( $g ) : array();
		$latest  = array(); // [ uid ][ lecon ] => remise la plus récente
		$lecons  = array();
		foreach ( $mine as $r ) {
			if ( ! isset( $latest[ (int) $r['user_id'] ][ (int) $r['lecon'] ] ) ) { $latest[ (int) $r['user_id'] ][ (int) $r['lecon'] ] = $r; }
			$lecons[ (int) $r['lecon'] ] = true;
		}
		$lecons = array_keys( $lecons ); sort( $lecons );
		$uids   = self::name_sort( array_merge( $members, array_keys( $latest ) ) );

		echo '<h2 class="fwr-vh">' . self::star( $g ) . ' ' . esc_html( $g ? ( $groups[ $g ] ?? LI_Classes::label( $g ) ) : 'Sans classe' ) . '</h2>';
		echo '<p class="description">' . count( $uids ) . ' élève(s) · ' . count( $mine ) . ' envoi(s) · ' . count( $lecons ) . ' exercice(s) rendu(s). Légende : ⏳ à corriger · 📝 corrigé, pas encore montré · ✅ validé · ❌ non validé · ✔ corrigé · – pas rendu. Cliquez sur une case pour ouvrir la correction.</p>';
		if ( $lecons ) {
			echo '<div class="fwr-matrix-wrap"><table class="widefat fwr-matrix"><thead><tr><th>Élève</th>';
			foreach ( $lecons as $n ) {
				echo '<th><a href="' . esc_url( admin_url( 'admin.php?page=fw-remises&vue=lecon&lecon=' . $n ) ) . '" title="' . esc_attr( LIR_Core::lecon_label( $n ) ) . '">' . esc_html( LIR_Core::code( $n ) ) . '</a></th>';
			}
			echo '<th>Rendus</th></tr></thead><tbody>';
			foreach ( $uids as $uid ) {
				echo '<tr><td class="fwr-m-name">' . esc_html( LIR_Core::user_label( $uid ) ) . '</td>';
				$cnt = 0;
				foreach ( $lecons as $n ) {
					$r = $latest[ $uid ][ $n ] ?? null;
					if ( ! $r ) { echo '<td class="fwr-m-none">–</td>'; continue; }
					$cnt++;
					list( $ico, $lab ) = self::dot( $r );
					$tip = LIR_Core::code( $n ) . ' · v' . (int) $r['version'] . ' du ' . mysql2date( 'd.m.Y', $r['created_at'] ) . ' · ' . $lab . ( '' !== (string) $r['note'] ? ' · note ' . $r['note'] : '' );
					echo '<td><a class="fwr-m-cell" href="' . esc_url( self::fiche_url( $r ) ) . '" title="' . esc_attr( $tip ) . '">' . $ico . ( '' !== (string) $r['note'] ? '<small>' . esc_html( $r['note'] ) . '</small>' : '' ) . '</a></td>'; // phpcs:ignore
				}
				echo '<td class="fwr-m-count">' . (int) $cnt . ' / ' . count( $lecons ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		echo '<h3 class="fwr-vh">Historique de la classe</h3>';
		if ( ! $mine ) { echo '<p class="description">Aucun envoi pour cette classe.</p></div>'; return; }
		echo '<table class="widefat striped fwr-vt"><thead><tr><th>Date</th><th>Élève</th><th>Exercice</th><th>Version</th><th>Fichiers</th><th>Statut</th><th>Note</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $mine, 0, 500 ) as $r ) {
			echo '<tr><td>' . esc_html( mysql2date( 'd.m.Y H:i', $r['created_at'] ) ) . '</td><td>' . esc_html( LIR_Core::user_label( $r['user_id'] ) ) . '</td><td title="' . esc_attr( LIR_Core::lecon_label( $r['lecon'] ) ) . '">' . esc_html( LIR_Core::code( $r['lecon'] ) ) . '</td><td>v' . (int) $r['version'] . '</td><td>' . self::files_html( $r ) . '</td><td>' . self::badge( $r ) . '</td><td>' . esc_html( (string) $r['note'] ) . '</td><td><a class="button button-small" href="' . esc_url( self::fiche_url( $r ) ) . '">Ouvrir</a></td></tr>'; // phpcs:ignore
		}
		echo '</tbody></table>' . ( count( $mine ) > 500 ? '<p class="description">Les 500 envois les plus récents sont affichés.</p>' : '' ) . '</div>';
	}
}
