<?php
/**
 * LogiOne 1.56.50 : export des notes d'un travail LogiProjet vers LogiNotes.
 *
 * - Une évaluation LogiNotes par classe du travail, dans l'espace LogiNotes de l'enseignant
 *   connecté (jamais dans celui d'un collègue).
 * - Chaque membre d'un groupe reçoit la note du groupe.
 * - La note est écrite telle que LogiNotes la recalcule à l'identique s'il réenregistre la fiche :
 *   maximum = points de la grille, points = (note finale − 1) × maximum ÷ 5, sans bonus / malus.
 *   Le détail (points de la grille, bonus oral, retard, pénalité) est noté dans la remarque.
 * - Un nouvel export met à jour la même évaluation ; une note modifiée à la main dans LogiNotes
 *   depuis le dernier export n'est pas écrasée sans le demander.
 * - Aucune table n'est modifiée : le lien travail → évaluation LogiNotes est gardé dans une option.
 *
 * @package LogiProjet
 */

defined( 'ABSPATH' ) || exit;

class LogiProjet_LogiNotes {

	const OPTION = 'logiprojet_loginotes';

	public static function available() {
		global $wpdb;
		if ( ! class_exists( 'LogiPilot_Spaces' ) || ! class_exists( 'LogiPilot_Plugin' ) || ! LogiPilot_Plugin::is_loaded( 'notes' ) ) {
			return false;
		}
		$t = LogiPilot_Spaces::notes_table( 'evaluations' );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
	}

	private static function space() {
		return (int) LogiPilot_Spaces::current();
	}

	/** Liens déjà faits pour ce travail, dans l'espace de l'enseignant connecté : [gid => [...]]. */
	private static function links( $travail_id ) {
		$all = get_option( self::OPTION, array() );
		$key = (int) $travail_id . ':' . self::space();
		return is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
	}

	private static function save_links( $travail_id, $links ) {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ (int) $travail_id . ':' . self::space() ] = $links;
		update_option( self::OPTION, $all, false );
	}

	private static function norm( $s ) {
		$s = remove_accents( mb_strtolower( wp_strip_all_tags( (string) $s ), 'UTF-8' ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $s ) );
	}

	private static function classes() {
		global $wpdb;
		$t    = LogiPilot_Spaces::notes_table( 'classes' );
		$rows = $wpdb->get_results( "SELECT id, name, school_year, status FROM {$t} ORDER BY status = 'active' DESC, school_year DESC, name ASC", ARRAY_A ); // phpcs:ignore WordPress.DB
		// Périmètre de classes du compte (comme dans LogiNotes).
		$allowed = class_exists( 'LogiPilot_Permissions' ) && method_exists( 'LogiPilot_Permissions', 'notes_allowed_class_ids' ) ? LogiPilot_Permissions::notes_allowed_class_ids() : null;
		if ( is_array( $allowed ) ) {
			$allowed = array_map( 'intval', $allowed );
			$rows    = array_values( array_filter( $rows, function ( $c ) use ( $allowed ) { return in_array( (int) $c['id'], $allowed, true ); } ) );
		}
		return $rows;
	}

	private static function semesters() {
		global $wpdb;
		$t = LogiPilot_Spaces::notes_table( 'semesters' );
		return $wpdb->get_results( "SELECT id, name, school_year, start_date, end_date FROM {$t} WHERE status = 'active' ORDER BY school_year DESC, sort_order ASC, id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private static function class_students( $class_id ) {
		global $wpdb;
		$t = LogiPilot_Spaces::notes_table( 'students' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, first_name, last_name FROM {$t} WHERE class_id = %d AND status = 'active' ORDER BY last_name, first_name", $class_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	private static function class_exists_here( $class_id ) {
		foreach ( self::classes() as $c ) {
			if ( (int) $c['id'] === (int) $class_id ) {
				return true;
			}
		}
		return false;
	}

	/** Classe LogiNotes proposée pour une classe (groupe) du travail. */
	private static function suggest_class( $gid, $title, $classes ) {
		if ( class_exists( 'LogiPilot_Links' ) ) {
			$id = (int) LogiPilot_Links::notes_class_for_group( (int) $gid );
			if ( $id && self::class_exists_here( $id ) ) {
				return $id;
			}
		}
		$n    = self::norm( $title );
		$best = 0;
		foreach ( $classes as $c ) {
			if ( 'active' !== $c['status'] ) {
				continue;
			}
			$cn = self::norm( $c['name'] );
			if ( '' === $cn ) {
				continue;
			}
			if ( $cn === $n ) {
				return (int) $c['id'];
			}
			if ( ! $best && ( false !== strpos( ' ' . $n . ' ', ' ' . $cn . ' ' ) || false !== strpos( ' ' . $cn . ' ', ' ' . $n . ' ' ) ) ) {
				$best = (int) $c['id'];
			}
		}
		return $best;
	}

	/** Fiche LogiNotes d'un apprenti (compte WordPress) dans une classe LogiNotes. */
	private static function match_student( $uid, $students ) {
		$ids = array_map( function ( $s ) { return (int) $s['id']; }, $students );
		if ( class_exists( 'LogiPilot_Links' ) ) {
			$sid = (int) LogiPilot_Links::notes_student_for_user( (int) $uid, 0 );
			if ( $sid && in_array( $sid, $ids, true ) ) {
				return $sid;
			}
		}
		$u = get_userdata( (int) $uid );
		if ( ! $u ) {
			return 0;
		}
		$names = array_filter( array_unique( array(
			self::norm( $u->last_name . ' ' . $u->first_name ),
			self::norm( $u->first_name . ' ' . $u->last_name ),
			self::norm( $u->display_name ),
			self::norm( LogiProjet_Sensei::user_label( $uid ) ),
		) ) );
		$hits = array();
		foreach ( $students as $s ) {
			$a = self::norm( $s['last_name'] . ' ' . $s['first_name'] );
			$b = self::norm( $s['first_name'] . ' ' . $s['last_name'] );
			if ( in_array( $a, $names, true ) || in_array( $b, $names, true ) ) {
				$hits[] = (int) $s['id'];
			}
		}
		return 1 === count( $hits ) ? $hits[0] : 0;
	}

	/** Notes du travail par apprenti : [uid => [note, detail, status, depot_id, groupe]]. */
	private static function notes_by_user( $t ) {
		$out = array();
		foreach ( LogiProjet_Store::depots( $t['id'] ) as $d ) {
			if ( ! in_array( $d['status'], array( 'corrige', 'valide' ), true ) ) {
				continue;
			}
			$k = LogiProjet_Grading::compute( $t, (array) $d['scores'], (array) $d['oral'], $d );
			if ( null === $k['note_finale'] ) {
				continue;
			}
			$total  = LogiProjet_Grading::total( $t['grille'] );
			$detail = 'LogiProjet : ' . self::num( $k['points'] ) . ' / ' . self::num( $total ) . ' pts, note ' . self::num( $k['note'] );
			if ( $k['bonus'] ) {
				$detail .= ', bonus oral +' . self::num( $k['bonus'] );
			}
			if ( 'note1' === $k['penalite'] ) {
				$detail .= ', retard de plus de 14 jours : note 1';
			} elseif ( $k['penalite'] ) {
				$detail .= ', retard ' . (int) $k['retard'] . ' j −' . self::num( $k['penalite'] );
			}
			if ( ! empty( $k['penalite_manuelle'] ) ) {
				$detail .= ', pénalité −' . self::num( $k['penalite_manuelle'] ) . ( $k['penalite_motif'] ? ' (' . $k['penalite_motif'] . ')' : '' );
			}
			$detail .= ' → ' . self::num( $k['note_finale'] ) . '.';
			$members = array_map( 'intval', (array) $d['members'] );
			$names   = array_map( array( 'LogiProjet_Sensei', 'user_label' ), $members );
			foreach ( $members as $uid ) {
				$out[ $uid ] = array(
					'note'     => (float) $k['note_finale'],
					'detail'   => $detail,
					'status'   => $d['status'],
					'depot_id' => (int) $d['id'],
					'groupe'   => implode( ' & ', $names ),
				);
			}
		}
		return $out;
	}

	private static function num( $x ) {
		return str_replace( '.', ',', rtrim( rtrim( number_format( (float) $x, 2, '.', '' ), '0' ), '.' ) );
	}

	/**
	 * Aperçu : classes du travail, classe LogiNotes proposée, apprentis appariés et notes.
	 * $map : [gid => notes_class_id] choisi par l'enseignant (sinon la proposition).
	 */
	public static function preview( $t, $titles, $of, $map = array() ) {
		if ( ! self::available() ) {
			return new WP_Error( 'logiprojet', 'LogiNotes n’est pas activé sur ce site.', array( 'status' => 400 ) );
		}
		$classes   = self::classes();
		$semesters = self::semesters();
		$links     = self::links( $t['id'] );
		$notes     = self::notes_by_user( $t );
		$today     = wp_date( 'Y-m-d' );
		$due       = $t['due_at'] ? get_date_from_gmt( $t['due_at'], 'Y-m-d' ) : $today;
		$date      = $due > $today ? $today : $due;
		$sem       = class_exists( 'LogiPilot_Links' ) ? (int) LogiPilot_Links::semester_for_date( $date ) : 0;
		$total     = LogiProjet_Grading::total( $t['grille'] );
		$blocks    = array();

		foreach ( $titles as $gid => $title ) {
			$uids = array();
			foreach ( $of as $uid => $g ) {
				if ( (int) $g === (int) $gid && isset( $notes[ $uid ] ) ) {
					$uids[] = (int) $uid;
				}
			}
			if ( ! $uids ) {
				continue;
			}
			$link     = $links[ $gid ] ?? null;
			$class_id = isset( $map[ $gid ] ) ? (int) $map[ $gid ] : ( $link ? (int) $link['class_id'] : self::suggest_class( $gid, $title, $classes ) );
			if ( $class_id && ! self::class_exists_here( $class_id ) ) {
				$class_id = 0;
			}
			$students = $class_id ? self::class_students( $class_id ) : array();
			$rows     = array();
			foreach ( $uids as $uid ) {
				$saved  = $link && (int) $link['class_id'] === $class_id && isset( $link['students'][ $uid ] ) ? (int) $link['students'][ $uid ] : 0;
				$rows[] = array(
					'uid'        => $uid,
					'name'       => LogiProjet_Sensei::user_label( $uid ),
					'groupe'     => $notes[ $uid ]['groupe'],
					'note'       => $notes[ $uid ]['note'],
					'status'     => $notes[ $uid ]['status'],
					'student_id' => $saved ? $saved : ( $students ? self::match_student( $uid, $students ) : 0 ),
				);
			}
			usort( $rows, function ( $a, $b ) { return strnatcasecmp( $a['name'], $b['name'] ); } );
			$exists = $link ? self::evaluation_row( (int) $link['evaluation_id'] ) : null;
			$blocks[] = array(
				'gid'         => (int) $gid,
				'classe'      => $title,
				'class_id'    => $class_id,
				'suggested'   => self::suggest_class( $gid, $title, $classes ),
				'students'    => array_map( function ( $s ) { return array( 'id' => (int) $s['id'], 'name' => trim( $s['last_name'] . ' ' . $s['first_name'] ) ); }, $students ),
				'rows'        => $rows,
				'deja'        => $exists && (int) $exists['class_id'] === $class_id ? array(
					'evaluation_id' => (int) $exists['id'],
					'titre'         => $exists['module_name'],
					'date'          => $link['at'] ?? '',
				) : null,
				'semester_id' => $exists ? (int) $exists['semester_id'] : $sem,
				'date'        => $exists && $exists['evaluation_date'] ? $exists['evaluation_date'] : $date,
			);
		}

		return array(
			'titre'     => trim( ( $t['module'] ? $t['module'] . ' – ' : '' ) . $t['title'] ),
			'total'     => $total,
			'classes'   => array_map( function ( $c ) { return array( 'id' => (int) $c['id'], 'name' => $c['name'] . ( $c['school_year'] ? ' (' . $c['school_year'] . ')' : '' ), 'active' => 'active' === $c['status'] ); }, $classes ),
			'semesters' => array_map( function ( $s ) { return array( 'id' => (int) $s['id'], 'name' => $s['name'] . ( $s['school_year'] ? ' · ' . $s['school_year'] : '' ) ); }, $semesters ),
			'blocks'    => $blocks,
			'non_corriges' => self::not_graded_count( $t ),
		);
	}

	private static function not_graded_count( $t ) {
		$n = 0;
		foreach ( LogiProjet_Store::depots( $t['id'] ) as $d ) {
			if ( ! in_array( $d['status'], array( 'corrige', 'valide', 'groupe' ), true ) ) {
				++$n;
			}
		}
		return $n;
	}

	private static function evaluation_row( $id ) {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$t = LogiPilot_Spaces::notes_table( 'evaluations' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB
	}

	/**
	 * Export. $blocks : [{gid, class_id, semester_id, date, title, rows:[{uid, student_id}]}].
	 * $force : remplace aussi les notes modifiées à la main dans LogiNotes depuis le dernier export.
	 */
	public static function export( $t, $titles, $of, $blocks, $force = false ) {
		global $wpdb;
		if ( ! self::available() ) {
			return new WP_Error( 'logiprojet', 'LogiNotes n’est pas activé sur ce site.', array( 'status' => 400 ) );
		}
		$notes  = self::notes_by_user( $t );
		$links  = self::links( $t['id'] );
		$total  = (float) LogiProjet_Grading::total( $t['grille'] );
		$ev_t   = LogiPilot_Spaces::notes_table( 'evaluations' );
		$gr_t   = LogiPilot_Spaces::notes_table( 'grades' );
		$sem_ok = wp_list_pluck( self::semesters(), 'id' );
		$now    = current_time( 'mysql' );
		$report = array();
		if ( $total <= 0 ) {
			return new WP_Error( 'logiprojet', 'La grille n’a pas de points.', array( 'status' => 400 ) );
		}

		foreach ( (array) $blocks as $b ) {
			$gid      = (int) ( $b['gid'] ?? 0 );
			$class_id = (int) ( $b['class_id'] ?? 0 );
			if ( ! isset( $titles[ $gid ] ) ) {
				continue;
			}
			if ( ! $class_id || ! self::class_exists_here( $class_id ) ) {
				return new WP_Error( 'logiprojet', 'Choisissez la classe LogiNotes pour ' . $titles[ $gid ] . '.', array( 'status' => 400 ) );
			}
			$sem = (int) ( $b['semester_id'] ?? 0 );
			if ( ! in_array( (string) $sem, array_map( 'strval', $sem_ok ), true ) ) {
				return new WP_Error( 'logiprojet', 'Choisissez le semestre pour ' . $titles[ $gid ] . '.', array( 'status' => 400 ) );
			}
			$date  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $b['date'] ?? '' ) ) ? $b['date'] : wp_date( 'Y-m-d' );
			$title = mb_substr( sanitize_text_field( (string) ( $b['title'] ?? $t['title'] ) ), 0, 190 );
			$title = '' !== $title ? $title : mb_substr( $t['title'], 0, 190 );

			$students = wp_list_pluck( self::class_students( $class_id ), 'id' );
			$students = array_map( 'intval', $students );
			$link     = $links[ $gid ] ?? array();
			$ev       = ! empty( $link['evaluation_id'] ) ? self::evaluation_row( (int) $link['evaluation_id'] ) : null;
			if ( $ev && (int) $ev['class_id'] !== $class_id ) {
				$ev = null; // autre classe choisie : nouvelle évaluation, l'ancienne reste telle quelle
			}
			if ( $ev ) {
				$wpdb->update( $ev_t, array( 'module_name' => $title, 'semester_id' => $sem, 'evaluation_date' => $date, 'total_points' => $total, 'updated_at' => $now ), array( 'id' => (int) $ev['id'] ) );
				$eid = (int) $ev['id'];
			} else {
				$wpdb->insert( $ev_t, array(
					'class_id'        => $class_id,
					'semester_id'     => $sem,
					'branch_id'       => 0,
					'module_name'     => $title,
					'evaluation_date' => $date,
					'is_makeup'       => 0,
					'total_points'    => $total,
					'created_by'      => get_current_user_id(),
					'created_at'      => $now,
					'updated_at'      => $now,
				) );
				$eid = (int) $wpdb->insert_id;
				if ( $eid <= 0 ) {
					return new WP_Error( 'logiprojet', 'Création de l’évaluation LogiNotes impossible.', array( 'status' => 500 ) );
				}
				$link = array( 'sent' => array() );
			}

			$sent   = isset( $link['sent'] ) && (int) ( $link['evaluation_id'] ?? 0 ) === $eid ? (array) $link['sent'] : array();
			$map    = array();
			$done   = 0;
			$kept   = array();
			$used   = array();
			foreach ( (array) ( $b['rows'] ?? array() ) as $r ) {
				$uid = (int) ( $r['uid'] ?? 0 );
				$sid = (int) ( $r['student_id'] ?? 0 );
				if ( ! $uid || ! $sid || ! isset( $notes[ $uid ] ) || ( $of[ $uid ] ?? 0 ) !== $gid || ! in_array( $sid, $students, true ) || isset( $used[ $sid ] ) ) {
					continue;
				}
				$used[ $sid ] = true;
				$map[ $uid ]  = $sid;
				$note   = $notes[ $uid ]['note'];
				$points = round( ( $note - 1 ) * $total / 5, 2 );
				$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$gr_t} WHERE evaluation_id = %d AND student_id = %d", $eid, $sid ) ); // phpcs:ignore WordPress.DB
				if ( $row && ! $force && null !== $row->note ) {
					$last = $sent[ $sid ] ?? null;
					if ( null === $last || abs( (float) $row->note - (float) $last ) > 0.001 ) {
						if ( abs( (float) $row->note - $note ) > 0.001 ) {
							$kept[] = LogiProjet_Sensei::user_label( $uid ) . ' (' . self::num( $row->note ) . ' dans LogiNotes)';
							continue;
						}
					}
				}
				$data = array(
					'points_obtained'   => $points,
					'points_adjustment' => 0,
					'note'              => $note,
					'is_cheating'       => 0,
					'is_makeup'         => 0,
					'makeup_date'       => null,
					'status'            => 'graded',
					'status_note'       => $notes[ $uid ]['detail'],
					'updated_at'        => $now,
				);
				if ( $row ) {
					$wpdb->update( $gr_t, $data, array( 'id' => (int) $row->id ) );
				} else {
					$wpdb->insert( $gr_t, $data + array( 'evaluation_id' => $eid, 'student_id' => $sid, 'reminded_at' => null, 'created_at' => $now ) );
				}
				$sent[ $sid ] = $note;
				++$done;
			}
			$links[ $gid ] = array(
				'evaluation_id' => $eid,
				'class_id'      => $class_id,
				'students'      => $map + (array) ( $link['students'] ?? array() ),
				'sent'          => $sent,
				'at'            => wp_date( 'Y-m-d H:i' ),
			);
			if ( class_exists( 'LogiPilot_Links' ) && ! LogiPilot_Links::notes_meta( $eid ) ) {
				LogiPilot_Links::save_notes_meta( $eid, array( 'origin' => 'paper', 'course_id' => (int) ( $t['course_id'] ?? 0 ) ) );
			}
			$report[] = array(
				'classe'        => $titles[ $gid ],
				'evaluation_id' => $eid,
				'url'           => admin_url( 'admin.php?page=gne_app&gne_tab=evaluations&evaluation_id=' . $eid ),
				'notes'         => $done,
				'gardees'       => $kept,
			);
		}
		self::save_links( $t['id'], $links );
		if ( class_exists( 'LogiPilot_Log' ) ) {
			LogiPilot_Log::add( 'projet_to_notes', 'projet_travail', (int) $t['id'], array( 'classes' => count( $report ) ) );
		}
		return array( 'classes' => $report );
	}
}
