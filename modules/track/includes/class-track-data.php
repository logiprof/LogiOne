<?php
/**
 * LogiTrack — lecture des données d'un élève dans toute la suite.
 *
 * Lecture seule : aucune table créée, aucune donnée modifiée. Chaque source est lue
 * seulement si son module est chargé et si la personne connectée a le droit de l'ouvrir.
 *
 * Confidentialité (1.56.21) : un enseignant ne voit QUE ses propres résultats, administrateur compris.
 * - LogiExam : évaluations qu'il a créées (created_by) ;
 * - LogiProjet : travaux qu'il a créés (author_id) ;
 * - LogiInfo : remises attribuées à son compte de formateur ;
 * - LogiNotes et LogiClass : son espace personnel (LogiPilot_Spaces), jamais celui d'un collègue.
 * LogiNotes, LogiClass et les correspondances sont lus dans l'espace de l'enseignant
 * connecté (LogiPilot_Spaces) : un enseignant ne voit jamais les données d'un collègue.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LogiOne_Track_Data {

	/** Jours sans activité avant le signal « inactif ». */
	const INACTIVE_DAYS = 14;
	/** Note suisse insuffisante. */
	const PASS_MARK = 4.0;

	private static $tables     = array();
	private static $lessons    = array();
	private static $course_ids = array();
	private static $progress   = array();
	private static $rows       = array();

	/* =====================================================================
	 * Outils
	 * =================================================================== */

	public static function table_exists( string $table ): bool {
		global $wpdb;
		if ( ! array_key_exists( $table, self::$tables ) ) {
			self::$tables[ $table ] = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table; // phpcs:ignore WordPress.DB
		}
		return self::$tables[ $table ];
	}

	/** Date MySQL en heure locale (ou GMT) → horodatage. 0 si vide. */
	public static function ts( $value, bool $gmt = false ): int {
		$value = trim( (string) $value );
		if ( '' === $value || 0 === strpos( $value, '0000-00-00' ) ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		try {
			$date = new DateTimeImmutable( $value, $gmt ? new DateTimeZone( 'UTC' ) : wp_timezone() );
			return $date->getTimestamp();
		} catch ( Exception $e ) {
			return 0;
		}
	}

	public static function normalize( string $value ): string {
		$value = remove_accents( mb_strtolower( wp_strip_all_tags( $value ), 'UTF-8' ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $value ) );
	}

	/** Une source s'affiche si son module est chargé et si l'utilisateur peut ouvrir ce module. */
	public static function can( string $source ): bool {
		$loaded = static function ( string $module ): bool {
			return class_exists( 'LogiPilot_Plugin' ) && LogiPilot_Plugin::is_loaded( $module );
		};
		switch ( $source ) {
			case 'progress':
				return class_exists( 'LogiProgress_Sensei_Group_Progress_Tracker' ) && current_user_can( 'lp_progress_view' );
			case 'live':
				return $loaded( 'live' ) && current_user_can( 'lp_live_view' );
			case 'notes':
				return $loaded( 'notes' ) && current_user_can( 'lp_notes_view' );
			case 'classe':
				return $loaded( 'classe' ) && current_user_can( 'lp_classe_view' );
			case 'exam':
				return $loaded( 'exam' ) && current_user_can( 'lp_exam_teach' );
			case 'projet':
				return $loaded( 'projet' ) && class_exists( 'LogiProjet_Access' ) && LogiProjet_Access::is_teacher();
			case 'logiinfo':
				return $loaded( 'logiinfo' ) && class_exists( 'LogiOne_LogiInfo' ) && LogiOne_LogiInfo::can_view();
			case 'jeux':
				return $loaded( 'logiplay' ) && ( current_user_can( function_exists( 'jdr_cap' ) ? jdr_cap() : 'edit_others_posts' ) || current_user_can( 'lp_progress_view' ) );
		}
		return false;
	}

	/* =====================================================================
	 * Groupes classe Sensei et élèves
	 * =================================================================== */

	private static function members_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sensei_pro_groups_students';
	}

	public static function groups_available(): bool {
		return self::table_exists( self::members_table() );
	}

	/** Groupes classe Sensei : [id => titre], dans l'ordre alphabétique. */
	public static function groups(): array {
		$posts = get_posts(
			array(
				'post_type'      => 'group',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$out = array();
		foreach ( $posts as $post ) {
			$out[ (int) $post->ID ] = $post->post_title !== '' ? $post->post_title : sprintf( 'Groupe %d', $post->ID );
		}
		return $out;
	}

	/** Nombre d'élèves par groupe. */
	public static function group_counts(): array {
		global $wpdb;
		if ( ! self::groups_available() ) {
			return array();
		}
		$rows = $wpdb->get_results( 'SELECT group_id, COUNT(DISTINCT student_id) AS n FROM ' . self::members_table() . ' GROUP BY group_id' ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->group_id ] = (int) $row->n;
		}
		return $out;
	}

	public static function group_members( int $group_id ): array {
		global $wpdb;
		if ( ! self::groups_available() || $group_id <= 0 ) {
			return array();
		}
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT student_id FROM ' . self::members_table() . ' WHERE group_id = %d', $group_id ) ) ); // phpcs:ignore WordPress.DB
		$ids = array_values( array_filter( $ids, static fn( $id ) => $id > 0 && get_userdata( $id ) ) );
		usort( $ids, array( __CLASS__, 'compare_users' ) );
		return $ids;
	}

	public static function compare_users( int $a, int $b ): int {
		return strcmp( self::normalize( self::sort_name( $a ) ), self::normalize( self::sort_name( $b ) ) );
	}

	public static function user_groups( int $user_id ): array {
		global $wpdb;
		if ( ! self::groups_available() ) {
			return array();
		}
		$all = self::groups();
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT group_id FROM ' . self::members_table() . ' WHERE student_id = %d', $user_id ) ) ); // phpcs:ignore WordPress.DB
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $all[ $id ] ) ) {
				$out[ $id ] = $all[ $id ];
			}
		}
		asort( $out );
		return $out;
	}

	/**
	 * Seuls les élèves peuvent être consultés : membres d'un groupe classe Sensei
	 * (ou, sans groupes Sensei, comptes qui n'ont aucun accès enseignant à LogiOne).
	 */
	public static function is_student( int $user_id ): bool {
		global $wpdb;
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return false;
		}
		if ( self::groups_available() ) {
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . self::members_table() . ' WHERE student_id = %d LIMIT 1', $user_id ) ); // phpcs:ignore WordPress.DB
		}
		return ! user_can( $user_id, 'lp_access' ) && ! user_can( $user_id, 'edit_posts' );
	}

	public static function full_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}
		$name = trim( $user->first_name . ' ' . $user->last_name );
		return $name !== '' ? $name : (string) $user->display_name;
	}

	/** « Nom Prénom » pour trier comme dans LogiNotes. */
	public static function sort_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}
		$name = trim( $user->last_name . ' ' . $user->first_name );
		return $name !== '' ? $name : (string) $user->display_name;
	}

	public static function initials( string $name ): string {
		$parts = preg_split( '/\s+/', trim( $name ) );
		$out   = '';
		foreach ( array_slice( (array) $parts, 0, 2 ) as $part ) {
			$out .= mb_strtoupper( mb_substr( $part, 0, 1 ) );
		}
		return $out !== '' ? $out : '?';
	}

	/** Recherche d'un élève par nom, prénom, identifiant ou e-mail (élèves des groupes seulement). */
	public static function search( string $query, int $limit = 20 ): array {
		global $wpdb;
		$needle = self::normalize( $query );
		if ( mb_strlen( $needle ) < 2 ) {
			return array();
		}
		if ( self::groups_available() ) {
			$ids = array_map( 'intval', $wpdb->get_col( 'SELECT DISTINCT student_id FROM ' . self::members_table() ) ); // phpcs:ignore WordPress.DB
		} else {
			$ids = get_users( array( 'fields' => 'ID', 'number' => 2000 ) );
			$ids = array_values( array_filter( array_map( 'intval', $ids ), array( __CLASS__, 'is_student' ) ) );
		}
		$words = array_filter( explode( ' ', $needle ) );
		$found = array();
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			if ( ! $user ) {
				continue;
			}
			$hay = self::normalize( implode( ' ', array( $user->first_name, $user->last_name, $user->display_name, $user->user_login, $user->user_email ) ) );
			$ok  = true;
			foreach ( $words as $word ) {
				if ( strpos( $hay, $word ) === false ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				$found[] = $id;
			}
		}
		usort( $found, array( __CLASS__, 'compare_users' ) );
		return array_slice( $found, 0, $limit );
	}

	/* =====================================================================
	 * Progression Sensei (même règle que LogiProgress)
	 * =================================================================== */

	public static function course_ids( int $user_id ): array {
		global $wpdb;
		if ( isset( self::$course_ids[ $user_id ] ) ) {
			return self::$course_ids[ $user_id ];
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT comment_post_ID FROM {$wpdb->comments} WHERE user_id = %d AND comment_type = 'sensei_course_status'", $user_id ) );
		$from_lessons = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_value FROM {$wpdb->comments} c
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = c.comment_post_ID AND pm.meta_key = '_lesson_course'
				 WHERE c.user_id = %d AND c.comment_type = 'sensei_lesson_status'",
				$user_id
			)
		);
		$ids = array_unique( array_filter( array_map( 'intval', array_merge( (array) $ids, (array) $from_lessons ) ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			if ( 'course' === get_post_type( $id ) && 'publish' === get_post_status( $id ) ) {
				$out[] = $id;
			}
		}
		self::$course_ids[ $user_id ] = $out;
		return $out;
	}

	private static function course_lessons( int $course_id ): array {
		if ( ! isset( self::$lessons[ $course_id ] ) ) {
			$data                        = LogiProgress_Sensei_Group_Progress_Tracker::api_course_lessons( $course_id );
			self::$lessons[ $course_id ] = (array) ( $data['eligible'] ?? array() );
		}
		return self::$lessons[ $course_id ];
	}

	public static function status_label( string $status ): string {
		if ( LogiProgress_Sensei_Group_Progress_Tracker::api_is_complete_status( $status ) ) {
			return 'Terminée';
		}
		$labels = array(
			'in-progress' => 'En cours',
			'failed'      => 'À reprendre',
			'ungraded'    => 'Rendue, en attente de correction',
		);
		return $labels[ $status ] ?? 'Non commencée';
	}

	/**
	 * Progression par cours : leçons retenues par LogiProgress (exclusions comprises),
	 * une leçon validée une fois restant acquise.
	 */
	public static function progress( int $user_id ): array {
		if ( isset( self::$progress[ $user_id ] ) ) {
			return self::$progress[ $user_id ];
		}
		$courses = array();
		foreach ( self::course_ids( $user_id ) as $course_id ) {
			$lessons = self::course_lessons( $course_id );
			if ( ! $lessons ) {
				continue;
			}
			$statuses = (array) LogiProgress_Sensei_Group_Progress_Tracker::api_statuses( $user_id, array_keys( $lessons ) );
			$rows     = array();
			$done     = 0;
			$failed   = 0;
			$ungraded = 0;
			$last     = 0;
			foreach ( $lessons as $lesson_id => $title ) {
				$detail   = $statuses[ $lesson_id ] ?? null;
				$status   = $detail ? (string) $detail['status'] : '';
				$current  = $detail ? (string) ( $detail['current_status'] ?? $status ) : '';
				$complete = $detail && LogiProgress_Sensei_Group_Progress_Tracker::api_is_complete_status( $status );
				$done    += $complete ? 1 : 0;
				$failed  += 'failed' === $current ? 1 : 0;
				$ungraded += 'ungraded' === $current ? 1 : 0;
				$updated  = $detail ? self::ts( $detail['updated_at'] ) : 0;
				$last     = max( $last, $updated );
				$rows[]   = array(
					'id'        => (int) $lesson_id,
					'title'     => (string) $title,
					'status'    => $current,
					'label'     => $detail ? ( ! empty( $detail['retaking'] ) ? 'Terminée (reprise en cours)' : self::status_label( $current ) ) : 'Non commencée',
					'complete'  => $complete,
					'completed' => $detail ? self::ts( $detail['first_completed_at'] ) : 0,
					'updated'   => $updated,
				);
			}
			$total     = count( $lessons );
			$courses[] = array(
				'id'       => $course_id,
				'title'    => get_the_title( $course_id ),
				'done'     => $done,
				'total'    => $total,
				'pct'      => $total ? (int) round( 100 * $done / $total ) : 0,
				'failed'   => $failed,
				'ungraded' => $ungraded,
				'last'     => $last,
				'lessons'  => $rows,
			);
		}
		usort( $courses, static fn( $a, $b ) => $b['last'] <=> $a['last'] );
		self::$progress[ $user_id ] = $courses;
		return $courses;
	}

	/** Progression globale : leçons terminées / leçons retenues, tous cours confondus. */
	public static function progress_total( array $courses ): ?int {
		$done  = array_sum( array_column( $courses, 'done' ) );
		$total = array_sum( array_column( $courses, 'total' ) );
		return $total > 0 ? (int) round( 100 * $done / $total ) : null;
	}

	/* =====================================================================
	 * Activité (LogiLive et dernières leçons)
	 * =================================================================== */

	public static function activity( int $user_id, array $courses = array() ): array {
		$meta = static fn( string $key ) => get_user_meta( $user_id, $key, true );
		$last_seen  = (int) $meta( '_lslca_last_seen' );
		$last_login = $meta( '_lslca_last_login' );
		$last_login = is_numeric( $last_login ) ? (int) $last_login : self::ts( $last_login );
		$lesson_ts  = 0;
		foreach ( $courses as $course ) {
			$lesson_ts = max( $lesson_ts, (int) $course['last'] );
		}
		$last = max( $last_seen, $last_login, $lesson_ts );
		$user = get_userdata( $user_id );
		return array(
			'last'        => $last,
			'last_seen'   => $last_seen,
			'last_login'  => $last_login,
			'last_lesson' => $lesson_ts,
			'online'      => $last_seen > 0 && ( time() - $last_seen ) < 5 * MINUTE_IN_SECONDS && '' === (string) $meta( '_lslca_left_at' ),
			'page'        => sanitize_text_field( (string) $meta( '_lslca_last_title' ) ),
			'registered'  => $user ? self::ts( $user->user_registered, true ) : 0,
		);
	}

	/* =====================================================================
	 * LogiNotes (espace de l'enseignant connecté)
	 * =================================================================== */

	public static function notes( int $user_id ): array {
		global $wpdb;
		$out = array(
			'linked'      => false,
			'suggestion'  => '',
			'semesters'   => array(),
			'missing'     => 0,
			'latest'      => null,
		);
		$links    = LogiPilot_Install::table( 'student_links' );
		$students = LogiPilot_Spaces::notes_table( 'students' );
		$classes  = LogiPilot_Spaces::notes_table( 'classes' );
		if ( ! self::table_exists( $students ) ) {
			return $out;
		}
		$fiches = self::table_exists( $links ) ? $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.class_id, s.last_name, s.first_name, c.name AS class_name, c.school_year FROM {$links} l INNER JOIN {$students} s ON s.id = l.notes_student_id LEFT JOIN {$classes} c ON c.id = s.class_id WHERE l.wp_user_id = %d", $user_id ) ) : array(); // phpcs:ignore WordPress.DB
		$fiches = array_values( array_filter( (array) $fiches, static fn( $f ) => LogiPilot_Permissions::notes_class_allowed( (int) $f->class_id ) ) );
		if ( ! $fiches ) {
			// Aucune correspondance validée : on signale une fiche du même nom, sans la relier.
			$user = get_userdata( $user_id );
			if ( $user ) {
				$key = self::normalize( $user->last_name . ' ' . $user->first_name );
				if ( $key !== '' ) {
					if ( ! isset( self::$rows[ $students ] ) ) {
						self::$rows[ $students ] = (array) $wpdb->get_results( "SELECT s.last_name, s.first_name, c.name AS class_name FROM {$students} s LEFT JOIN {$classes} c ON c.id = s.class_id WHERE s.status = 'active'" ); // phpcs:ignore WordPress.DB
					}
					$rows = self::$rows[ $students ];
					foreach ( (array) $rows as $row ) {
						if ( self::normalize( $row->last_name . ' ' . $row->first_name ) === $key ) {
							$out['suggestion'] = trim( $row->last_name . ' ' . $row->first_name ) . ( $row->class_name ? ' (' . $row->class_name . ')' : '' );
							break;
						}
					}
				}
			}
			return $out;
		}
		$out['linked'] = true;
		$out['fiches'] = $fiches;

		$ids         = array_map( static fn( $f ) => (int) $f->id, $fiches );
		$grades      = LogiPilot_Spaces::notes_table( 'grades' );
		$evaluations = LogiPilot_Spaces::notes_table( 'evaluations' );
		$semesters   = LogiPilot_Spaces::notes_table( 'semesters' );
		$branches    = LogiPilot_Spaces::notes_table( 'branches' );
		$in          = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// Évaluations de la classe de l'élève, plus celles où il a une note (changement de classe).
		$class_ids = array_map( static fn( $f ) => (int) $f->class_id, $fiches );
		$in_class  = implode( ',', array_fill( 0, count( $class_ids ), '%d' ) );
		$rows      = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT e.id, e.module_name, e.evaluation_date, e.total_points, e.is_makeup AS eval_makeup, e.semester_id,
				        se.name AS semester_name, se.school_year, se.sort_order, se.start_date, b.name AS branch_name,
				        g.points_obtained, g.points_adjustment, g.note, g.is_cheating, g.is_makeup, g.status AS grade_status
				 FROM {$evaluations} e
				 LEFT JOIN {$grades} g ON g.evaluation_id = e.id AND g.student_id IN ($in)
				 LEFT JOIN {$semesters} se ON se.id = e.semester_id
				 LEFT JOIN {$branches} b ON b.id = e.branch_id
				 WHERE e.class_id IN ($in_class) OR g.id IS NOT NULL
				 ORDER BY se.start_date DESC, e.evaluation_date DESC, e.id DESC",
				array_merge( $ids, $class_ids )
			)
		);
		foreach ( (array) $rows as $row ) {
			$sid = (int) $row->semester_id;
			if ( ! isset( $out['semesters'][ $sid ] ) ) {
				$out['semesters'][ $sid ] = array(
					'name'        => $row->semester_name ? $row->semester_name . ( $row->school_year ? ' · ' . $row->school_year : '' ) : 'Sans semestre',
					'evaluations' => array(),
					'notes'       => array(),
				);
			}
			$status = in_array( (string) $row->grade_status, array( 'graded', 'missing', 'not_applicable' ), true ) ? (string) $row->grade_status : 'missing';
			$note   = ( 'graded' === $status && null !== $row->note ) ? (float) $row->note : null;
			if ( null !== $note ) {
				$out['semesters'][ $sid ]['notes'][] = $note; // même règle que le relevé LogiNotes
			}
			if ( 'missing' === $status ) {
				++$out['missing'];
			}
			$out['semesters'][ $sid ]['evaluations'][] = array(
				'id'       => (int) $row->id,
				'title'    => (string) $row->module_name,
				'branch'   => (string) $row->branch_name,
				'date'     => self::ts( $row->evaluation_date ),
				'points'   => null === $row->points_obtained ? null : (float) $row->points_obtained + (float) $row->points_adjustment,
				'total'    => (float) $row->total_points,
				'note'     => $note,
				'status'   => $status,
				'cheating' => (int) $row->is_cheating === 1,
				'makeup'   => (int) $row->is_makeup === 1,
			);
		}
		foreach ( $out['semesters'] as $sid => $semester ) {
			$notes = $semester['notes'];
			$out['semesters'][ $sid ]['average'] = $notes ? array_sum( $notes ) / count( $notes ) : null;
			$out['semesters'][ $sid ]['below']   = count( array_filter( $notes, static fn( $n ) => $n < self::PASS_MARK ) );
			if ( null === $out['latest'] && $notes ) {
				$out['latest'] = array( 'average' => $out['semesters'][ $sid ]['average'], 'name' => $semester['name'], 'below' => $out['semesters'][ $sid ]['below'] );
			}
		}
		return $out;
	}

	/* =====================================================================
	 * LogiExam (évaluations de l'enseignant ; toutes pour l'administration)
	 * =================================================================== */

	public static function exam( int $user_id ): array {
		global $wpdb;
		$p     = $wpdb->prefix . 'logieval_secure_';
		$eval  = $p . 'evaluations';
		$att   = $p . 'attempts';
		$res   = $p . 'results';
		if ( ! self::table_exists( $eval ) || ! self::table_exists( $att ) ) {
			return array();
		}
		// Seulement les évaluations de l'enseignant connecté, même pour un administrateur.
		$scope = $wpdb->prepare( ' AND e.created_by = %d', get_current_user_id() );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT e.id, e.title, e.total_points, e.opens_at, e.closes_at, a.status AS attempt_status, a.started_at, a.submitted_at,
				        r.status AS result_status, r.final_total, r.final_grade, r.corrected_at
				 FROM {$att} a
				 INNER JOIN {$eval} e ON e.id = a.evaluation_id
				 LEFT JOIN {$res} r ON r.attempt_id = a.id
				 WHERE a.user_id = %d AND e.status <> 'deleted'{$scope}
				 ORDER BY COALESCE(a.submitted_at, a.started_at, e.opens_at) DESC, a.id DESC",
				$user_id
			)
		);
		$formative = get_option( 'logiexam_formative', array() );
		$is_formative = static function ( int $id ) use ( $formative ): bool {
			if ( class_exists( 'LogiEval_Secure_Evaluations' ) && method_exists( 'LogiEval_Secure_Evaluations', 'is_formative' ) ) {
				return LogiEval_Secure_Evaluations::is_formative( $id );
			}
			return is_array( $formative ) && ! empty( $formative[ $id ] );
		};
		$out       = array();
		$seen      = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row->id;
			if ( isset( $seen[ $id ] ) ) {
				continue; // dernière tentative seulement
			}
			$seen[ $id ] = true;
			$graded      = 'graded' === $row->result_status || 'archived' === $row->result_status || 'graded' === $row->attempt_status;
			$state       = $graded ? 'graded' : ( in_array( (string) $row->attempt_status, array( 'in_progress', 'locked_exit_attempt' ), true ) && ! $row->submitted_at ? 'progress' : ( $row->submitted_at ? 'to_grade' : 'progress' ) );
			$labels      = array( 'graded' => 'Corrigée', 'to_grade' => 'Remise, à corriger', 'progress' => 'Commencée, non remise' );
			if ( 'suspected_cheating' === $row->result_status ) {
				$state = 'to_grade';
			}
			$out[] = array(
				'id'        => $id,
				'title'     => (string) $row->title,
				'date'      => self::ts( $row->submitted_at ?: ( $row->started_at ?: $row->opens_at ) ),
				'state'     => $state,
				'label'     => 'suspected_cheating' === $row->result_status ? 'Remise, triche suspectée' : $labels[ $state ],
				'points'    => $graded && null !== $row->final_total ? (float) $row->final_total : null,
				'total'     => (float) $row->total_points,
				'grade'     => $graded && null !== $row->final_grade && '' !== $row->final_grade ? (float) $row->final_grade : null,
				'formative' => $is_formative( $id ),
			);
		}
		// Évaluations publiées pour l'élève (ou son groupe), fermées, jamais commencées.
		$closed = $wpdb->get_results( $wpdb->prepare( "SELECT e.id, e.title, e.closes_at, e.student_user_ids, e.sensei_group_ids FROM {$eval} e WHERE e.status = 'published' AND e.closes_at IS NOT NULL AND e.closes_at > '1970-01-02' AND e.closes_at < %s{$scope}", current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB
		$groups = array_keys( self::user_groups( $user_id ) );
		$decode = static function ( $value ): array {
			if ( class_exists( 'LogiEval_Secure_Evaluations' ) && method_exists( 'LogiEval_Secure_Evaluations', 'decode_ids' ) ) {
				return array_map( 'intval', (array) LogiEval_Secure_Evaluations::decode_ids( (string) $value ) );
			}
			$ids = json_decode( (string) $value, true );
			return array_map( 'intval', is_array( $ids ) ? $ids : array_filter( explode( ',', (string) $value ) ) );
		};
		foreach ( (array) $closed as $row ) {
			if ( isset( $seen[ (int) $row->id ] ) ) {
				continue;
			}
			$users  = $decode( $row->student_user_ids );
			$gids   = $decode( $row->sensei_group_ids );
			$target = in_array( $user_id, $users, true ) || ( ! $users && array_intersect( $groups, $gids ) );
			if ( $target ) {
				$out[] = array(
					'id' => (int) $row->id, 'title' => (string) $row->title, 'date' => self::ts( $row->closes_at ), 'state' => 'absent',
					'label' => 'Non passée', 'points' => null, 'total' => 0, 'grade' => null, 'formative' => false,
				);
			}
		}
		usort( $out, static fn( $a, $b ) => $b['date'] <=> $a['date'] );
		return $out;
	}

	/* =====================================================================
	 * LogiProjet (travaux de l'enseignant ; tous pour l'administration)
	 * =================================================================== */

	public static function projet( int $user_id ): array {
		global $wpdb;
		$travaux = $wpdb->prefix . 'logiprojet_travaux';
		$depots  = $wpdb->prefix . 'logiprojet_depots';
		if ( ! self::table_exists( $travaux ) || ! self::table_exists( $depots ) ) {
			return array();
		}
		$like = '%' . $wpdb->esc_like( (string) $user_id ) . '%';
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT d.*, t.title, t.module, t.due_at, t.author_id, t.graded FROM {$depots} d INNER JOIN {$travaux} t ON t.id = d.travail_id
				 WHERE d.user1 = %d OR d.user2 = %d OR d.members LIKE %s ORDER BY COALESCE(d.submitted_at, d.updated_at) DESC",
				$user_id,
				$user_id,
				$like
			),
			ARRAY_A
		);
		// Mêmes libellés que l'export de LogiProjet.
		$labels = array(
			'groupe'  => 'En cours, pas remis',
			'depose'  => 'Remis',
			'propose' => 'À valider',
			'valide'  => 'Validé',
			'erreur'  => 'Erreur IA',
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$members = json_decode( (string) $row['members'], true );
			$members = is_array( $members ) && $members ? array_map( 'intval', $members ) : array_filter( array( (int) $row['user1'], (int) $row['user2'] ) );
			if ( ! in_array( $user_id, $members, true ) ) {
				continue;
			}
			if ( (int) $row['author_id'] !== get_current_user_id() ) { // ses travaux seulement, même pour un administrateur
				continue;
			}
			$partners = array();
			foreach ( $members as $member ) {
				if ( $member !== $user_id ) {
					$partners[] = self::full_name( $member );
				}
			}
			$status = (string) $row['status'];
			$out[]  = array(
				'title'    => (string) $row['title'],
				'module'   => (string) $row['module'],
				'status'   => $status,
				'label'    => $labels[ $status ] ?? ucfirst( $status ),
				'date'     => self::ts( $row['submitted_at'], true ),
				'due'      => self::ts( $row['due_at'], true ),
				'note'     => 'valide' === $status ? ( null !== $row['note_finale'] ? (float) $row['note_finale'] : ( null !== $row['note'] ? (float) $row['note'] : null ) ) : null,
				'partners' => array_filter( $partners ),
			);
		}
		return $out;
	}

	/* =====================================================================
	 * LogiInfo
	 * =================================================================== */

	public static function logiinfo( int $user_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'logiinfo_remises';
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND statut <> 'corbeille' ORDER BY created_at DESC, id DESC", $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		// Seulement les remises attribuées à l'enseignant connecté, même pour un administrateur.
		$mine = class_exists( 'LI_Formateurs' ) && method_exists( 'LI_Formateurs', 'of_user' ) ? array_map( 'intval', (array) LI_Formateurs::of_user( get_current_user_id() ) ) : array();
		$rows = array_filter( (array) $rows, static fn( $r ) => in_array( (int) ( $r['formateur_id'] ?? 0 ), $mine, true ) );
		$labels = class_exists( 'LIR_Core' ) && defined( 'LIR_Core::STATUTS' ) ? LIR_Core::STATUTS : array( 'depose' => 'À corriger', 'corrige' => 'Corrigé (non publié)', 'publie' => 'Retour publié' );
		$out    = array();
		$seen   = array();
		foreach ( (array) $rows as $row ) {
			$lecon = (int) $row['lecon'];
			if ( isset( $seen[ $lecon ] ) ) {
				continue; // dernière version rendue
			}
			$seen[ $lecon ] = true;
			$label = class_exists( 'LIR_Core' ) && method_exists( 'LIR_Core', 'lecon_label' ) ? LIR_Core::lecon_label( $lecon ) : sprintf( 'Leçon %d', $lecon );
			$out[] = array(
				'title'   => wp_strip_all_tags( (string) $label ),
				'version' => (int) $row['version'],
				'date'    => self::ts( $row['created_at'] ),
				'status'  => (string) $row['statut'],
				'label'   => $labels[ $row['statut'] ] ?? (string) $row['statut'],
				'note'    => '' !== (string) $row['note'] && null !== $row['note'] ? (string) $row['note'] : '',
				'auto'    => (int) $row['auto_max'] > 0 ? (int) $row['auto_score'] . ' / ' . (int) $row['auto_max'] : '',
			);
		}
		return $out;
	}

	/* =====================================================================
	 * Jeux de révision LogiPlay (tables wp_jdr_*)
	 * =================================================================== */

	public static function jeux( int $user_id ): array {
		global $wpdb;
		$prog = $wpdb->prefix . 'jdr_progression';
		$sess = $wpdb->prefix . 'jdr_sessions';
		$out  = array( 'games' => array(), 'sessions' => array(), 'month' => 0 );
		if ( ! self::table_exists( $prog ) ) {
			return $out;
		}
		$catalogue = function_exists( 'jdr_jeux' ) ? (array) jdr_jeux() : array();
		$title     = static function ( string $slug ) use ( $catalogue ): string {
			$game = $catalogue[ $slug ] ?? null;
			if ( is_array( $game ) ) {
				foreach ( array( 'titre', 'title', 'nom', 'label' ) as $key ) {
					if ( ! empty( $game[ $key ] ) ) {
						return wp_strip_all_tags( (string) $game[ $key ] );
					}
				}
			}
			return ucfirst( str_replace( array( '-', '_' ), ' ', $slug ) );
		};
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT jeu, xp, maitrise, objectifs, meilleure_note, maj_le FROM {$prog} WHERE user_id = %d ORDER BY maj_le DESC", $user_id ) ); // phpcs:ignore WordPress.DB
		foreach ( (array) $rows as $row ) {
			$out['games'][] = array(
				'title'    => $title( (string) $row->jeu ),
				'xp'       => (int) $row->xp,
				'mastery'  => (int) $row->maitrise,
				'best'     => (float) $row->meilleure_note > 0 ? (float) $row->meilleure_note : null,
				'date'     => self::ts( $row->maj_le ),
			);
		}
		if ( self::table_exists( $sess ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT jeu, titre, bonnes, total, note, cree_le FROM {$sess} WHERE user_id = %d ORDER BY cree_le DESC LIMIT 40", $user_id ) ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $row ) {
				$ts = self::ts( $row->cree_le );
				$out['sessions'][] = array(
					'title' => $row->titre !== '' ? (string) $row->titre : $title( (string) $row->jeu ),
					'score' => (int) $row->total > 0 ? (int) $row->bonnes . ' / ' . (int) $row->total : '',
					'note'  => (float) $row->note > 0 ? (float) $row->note : null,
					'date'  => $ts,
				);
				if ( $ts > time() - 30 * DAY_IN_SECONDS ) {
					++$out['month'];
				}
			}
		}
		return $out;
	}

	/* =====================================================================
	 * LogiClass (espace de l'enseignant connecté) : rapprochement par e-mail puis par nom
	 * =================================================================== */

	private static function gca_table( string $name ): string {
		global $wpdb;
		return class_exists( 'GCA_Database' ) ? GCA_Database::table( $name ) : $wpdb->prefix . 'gca_' . LogiPilot_Spaces::infix() . $name;
	}

	public static function classe( int $user_id ): array {
		global $wpdb;
		$students = self::gca_table( 'students' );
		$classes  = self::gca_table( 'classes' );
		$out      = array( 'found' => false, 'ambiguous' => 0 );
		$user     = get_userdata( $user_id );
		if ( ! $user || ! self::table_exists( $students ) ) {
			return $out;
		}
		// Lu une seule fois par page (liste d'un groupe).
		if ( ! isset( self::$rows[ $students ] ) ) {
			self::$rows[ $students ] = (array) $wpdb->get_results( "SELECT s.*, c.name AS class_name, c.school_year FROM {$students} s LEFT JOIN {$classes} c ON c.id = s.class_id WHERE s.archived_at IS NULL ORDER BY s.updated_at DESC" ); // phpcs:ignore WordPress.DB
		}
		$rows = self::$rows[ $students ];
		$by_mail = array();
		$by_name = array();
		$email   = strtolower( trim( (string) $user->user_email ) );
		$names   = array_filter( array_unique( array( self::normalize( $user->last_name . ' ' . $user->first_name ), self::normalize( $user->first_name . ' ' . $user->last_name ) ) ) );
		foreach ( (array) $rows as $row ) {
			if ( $email !== '' && strtolower( trim( (string) $row->email ) ) === $email ) {
				$by_mail[] = $row;
			}
			$key = self::normalize( $row->last_name . ' ' . $row->first_name );
			if ( $key !== '' && in_array( $key, $names, true ) ) {
				$by_name[] = $row;
			}
		}
		$match = null;
		$how   = '';
		if ( count( $by_mail ) === 1 ) {
			$match = $by_mail[0];
			$how   = 'e-mail';
		} elseif ( count( $by_name ) === 1 ) {
			$match = $by_name[0];
			$how   = 'nom';
		} elseif ( count( $by_name ) > 1 ) {
			$out['ambiguous'] = count( $by_name );
			return $out;
		}
		if ( ! $match ) {
			return $out;
		}
		$id    = (int) $match->id;
		$tasks = self::table_exists( self::gca_table( 'tasks' ) ) ? $wpdb->get_results( $wpdb->prepare( 'SELECT task_type, action_label, message, created_at FROM ' . self::gca_table( 'tasks' ) . " WHERE student_id = %d AND status = 'pending' ORDER BY created_at DESC", $id ) ) : array(); // phpcs:ignore WordPress.DB
		$today = wp_date( 'Y-m-d' );
		$out   = array(
			'found'      => true,
			'how'        => $how,
			'id'         => $id,
			'class'      => trim( (string) $match->class_name . ( $match->school_year ? ' · ' . $match->school_year : '' ) ),
			'company'    => trim( (string) $match->trainer_company ),
			'city'       => trim( (string) $match->trainer_company_city ),
			'trainer'    => array( 'name' => (string) $match->trainer_name, 'email' => (string) $match->trainer_email, 'phone' => (string) $match->trainer_phone ),
			'field'      => array( 'name' => (string) $match->field_trainer_name, 'email' => (string) $match->field_trainer_email, 'phone' => (string) $match->field_trainer_phone ),
			'legal'      => array_values( array_filter( array(
				array( 'name' => (string) $match->legal_rep1_name, 'email' => (string) $match->legal_rep1_email, 'phone' => (string) $match->legal_rep1_phone ),
				array( 'name' => (string) $match->legal_rep2_name, 'email' => (string) $match->legal_rep2_email, 'phone' => (string) $match->legal_rep2_phone ),
			), static fn( $r ) => trim( $r['name'] . $r['email'] . $r['phone'] ) !== '' ) ),
			'phone'      => (string) $match->phone,
			'absences'   => (float) $match->absence_count,
			'justified'  => (float) $match->absence_justified_count,
			'rate'       => (float) $match->absence_rate,
			'lateness'   => (int) $match->lateness_count,
			'removals'   => (int) $match->removal_count,
			'contract'   => (string) $match->contract_status,
			'break_date' => self::ts( $match->contract_break_date ),
			'warning'    => (int) $match->disciplinary_warning_received === 1 ? self::ts( $match->disciplinary_warning_date ) ?: -1 : 0,
			'expulsion'  => (int) $match->expulsion_received === 1,
			'council'    => (int) $match->wellbeing_council_convoked === 1 ? self::ts( $match->wellbeing_council_date ) ?: -1 : 0,
			'excluded'   => $match->exclusion_start && $match->exclusion_end && $match->exclusion_start <= $today && $match->exclusion_end >= $today,
			'exclusion'  => array( self::ts( $match->exclusion_start ), self::ts( $match->exclusion_end ) ),
			'tasks'      => array_map(
				static fn( $t ) => array(
					'label' => trim( (string) ( $t->action_label ?: $t->task_type ) ),
					'text'  => trim( wp_strip_all_tags( (string) $t->message ) ),
					'date'  => self::ts( $t->created_at ),
				),
				(array) $tasks
			),
			'updated'    => self::ts( $match->updated_at ),
		);
		return $out;
	}

	/* =====================================================================
	 * Synthèse : points d'attention et fil d'activité
	 * =================================================================== */

	/** Toutes les sources d'un élève (seulement celles que l'utilisateur peut voir). */
	public static function student( int $user_id ): array {
		$data = array( 'id' => $user_id, 'groups' => self::user_groups( $user_id ) );
		$data['progress'] = self::can( 'progress' ) ? self::progress( $user_id ) : null;
		$data['activity'] = self::activity( $user_id, (array) $data['progress'] );
		$data['notes']    = self::can( 'notes' ) ? self::notes( $user_id ) : null;
		$data['exam']     = self::can( 'exam' ) ? self::exam( $user_id ) : null;
		$data['projet']   = self::can( 'projet' ) ? self::projet( $user_id ) : null;
		$data['logiinfo'] = self::can( 'logiinfo' ) ? self::logiinfo( $user_id ) : null;
		$data['jeux']     = self::can( 'jeux' ) ? self::jeux( $user_id ) : null;
		$data['classe']   = self::can( 'classe' ) ? self::classe( $user_id ) : null;
		$data['alerts']   = self::alerts( $data );
		$data['timeline'] = self::timeline( $data );
		return $data;
	}

	/** Résumé léger pour la liste d'un groupe. */
	public static function summary( int $user_id ): array {
		$progress = self::can( 'progress' ) ? self::progress( $user_id ) : null;
		$data     = array(
			'id'       => $user_id,
			'progress' => $progress,
			'activity' => self::activity( $user_id, (array) $progress ),
			'notes'    => self::can( 'notes' ) ? self::notes( $user_id ) : null,
			'classe'   => self::can( 'classe' ) ? self::classe( $user_id ) : null,
			'exam'     => null,
			'projet'   => null,
			'logiinfo' => null,
			'jeux'     => null,
		);
		$data['pct']    = null !== $progress ? self::progress_total( $progress ) : null;
		$data['alerts'] = self::alerts( $data );
		return $data;
	}

	/**
	 * Points d'attention, du plus important au moins important.
	 * level : danger (à traiter), warning (à surveiller), info (action de l'enseignant).
	 */
	public static function alerts( array $d ): array {
		$alerts = array();
		$add    = static function ( string $level, string $text, string $anchor = '' ) use ( &$alerts ) {
			$alerts[] = array( 'level' => $level, 'text' => $text, 'anchor' => $anchor );
		};

		$c = $d['classe'] ?? null;
		if ( $c && ! empty( $c['found'] ) ) {
			if ( 'active' !== $c['contract'] && '' !== $c['contract'] ) {
				$add( 'danger', 'Contrat d’apprentissage rompu' . ( $c['break_date'] ? ' le ' . wp_date( 'd.m.Y', $c['break_date'] ) : '' ) . '.', 'ltk-classe' );
			}
			if ( $c['excluded'] ) {
				$add( 'danger', 'Exclusion en cours, jusqu’au ' . wp_date( 'd.m.Y', $c['exclusion'][1] ) . '.', 'ltk-classe' );
			}
			foreach ( $c['tasks'] as $task ) {
				$add( 'warning', 'Situation à traiter dans LogiClass : ' . ( $task['label'] !== '' ? $task['label'] : 'action en attente' ) . '.', 'ltk-classe' );
			}
		}

		$n = $d['notes'] ?? null;
		if ( $n && ! empty( $n['latest'] ) ) {
			if ( null !== $n['latest']['average'] && $n['latest']['average'] < self::PASS_MARK ) {
				$add( 'danger', sprintf( 'Moyenne insuffisante (%s) en %s.', self::num( $n['latest']['average'] ), $n['latest']['name'] ), 'ltk-notes' );
			} elseif ( $n['latest']['below'] > 0 ) {
				$add( 'warning', sprintf( _n( '%1$d note insuffisante en %2$s.', '%1$d notes insuffisantes en %2$s.', $n['latest']['below'] ), $n['latest']['below'], $n['latest']['name'] ), 'ltk-notes' );
			}
		}
		if ( $n && ! empty( $n['missing'] ) ) {
			$add( 'warning', sprintf( _n( '%d évaluation LogiNotes sans note.', '%d évaluations LogiNotes sans note.', $n['missing'] ), $n['missing'] ), 'ltk-notes' );
		}

		$a = $d['activity'] ?? array();
		if ( ! empty( $a ) ) {
			if ( empty( $a['last'] ) ) {
				$add( 'warning', 'Aucune activité enregistrée sur le site.', 'ltk-activite' );
			} elseif ( time() - $a['last'] > self::INACTIVE_DAYS * DAY_IN_SECONDS ) {
				$add( 'warning', sprintf( 'Aucune activité depuis %d jours.', floor( ( time() - $a['last'] ) / DAY_IN_SECONDS ) ), 'ltk-activite' );
			}
		}

		$failed   = 0;
		$ungraded = 0;
		foreach ( (array) ( $d['progress'] ?? array() ) as $course ) {
			$failed   += $course['failed'];
			$ungraded += $course['ungraded'];
		}
		if ( $failed ) {
			$add( 'warning', sprintf( _n( '%d leçon à reprendre (quiz échoué).', '%d leçons à reprendre (quiz échoué).', $failed ), $failed ), 'ltk-progression' );
		}
		if ( $ungraded ) {
			$add( 'info', sprintf( _n( '%d leçon rendue attend votre correction.', '%d leçons rendues attendent votre correction.', $ungraded ), $ungraded ), 'ltk-progression' );
		}

		$absent = 0;
		$todo   = 0;
		foreach ( (array) ( $d['exam'] ?? array() ) as $e ) {
			$absent += 'absent' === $e['state'] ? 1 : 0;
			$todo   += 'to_grade' === $e['state'] ? 1 : 0;
		}
		if ( $absent ) {
			$add( 'warning', sprintf( _n( '%d évaluation LogiExam non passée.', '%d évaluations LogiExam non passées.', $absent ), $absent ), 'ltk-exam' );
		}
		if ( $todo ) {
			$add( 'info', sprintf( _n( '%d copie LogiExam à corriger.', '%d copies LogiExam à corriger.', $todo ), $todo ), 'ltk-exam' );
		}
		$projets = count( array_filter( (array) ( $d['projet'] ?? array() ), static fn( $p ) => in_array( $p['status'], array( 'depose', 'propose', 'erreur' ), true ) ) );
		if ( $projets ) {
			$add( 'info', sprintf( _n( '%d travail LogiProjet à corriger ou valider.', '%d travaux LogiProjet à corriger ou valider.', $projets ), $projets ), 'ltk-projet' );
		}
		$late = count( array_filter( (array) ( $d['projet'] ?? array() ), static fn( $p ) => 'groupe' === $p['status'] && $p['due'] && $p['due'] < time() ) );
		if ( $late ) {
			$add( 'warning', sprintf( _n( '%d travail LogiProjet non déposé après l’échéance.', '%d travaux LogiProjet non déposés après l’échéance.', $late ), $late ), 'ltk-projet' );
		}
		$info = count( array_filter( (array) ( $d['logiinfo'] ?? array() ), static fn( $r ) => 'depose' === $r['status'] ) );
		if ( $info ) {
			$add( 'info', sprintf( _n( '%d exercice LogiInfo à corriger.', '%d exercices LogiInfo à corriger.', $info ), $info ), 'ltk-logiinfo' );
		}

		$order = array( 'danger' => 0, 'warning' => 1, 'info' => 2 );
		usort( $alerts, static fn( $x, $y ) => $order[ $x['level'] ] <=> $order[ $y['level'] ] );
		return $alerts;
	}

	/** Fil d'activité : les 30 derniers événements, toutes sources confondues. */
	public static function timeline( array $d ): array {
		$events = array();
		$add    = static function ( int $ts, string $type, string $text, string $detail = '', bool $allday = false ) use ( &$events ) {
			if ( $ts > 0 ) {
				$events[] = array( 'ts' => $ts, 'type' => $type, 'text' => $text, 'detail' => $detail, 'allday' => $allday );
			}
		};
		foreach ( (array) ( $d['progress'] ?? array() ) as $course ) {
			foreach ( $course['lessons'] as $lesson ) {
				if ( $lesson['complete'] && $lesson['completed'] ) {
					$add( $lesson['completed'], 'lesson', 'Leçon terminée : ' . $lesson['title'], $course['title'] );
				} elseif ( 'failed' === $lesson['status'] && $lesson['updated'] ) {
					$add( $lesson['updated'], 'alert', 'Quiz échoué : ' . $lesson['title'], $course['title'] );
				}
			}
		}
		if ( ! empty( $d['notes']['semesters'] ) ) {
			foreach ( $d['notes']['semesters'] as $semester ) {
				foreach ( $semester['evaluations'] as $e ) {
					if ( null !== $e['note'] ) {
						$add( $e['date'], 'note', 'Note ' . self::num( $e['note'] ) . ' : ' . $e['title'], $semester['name'], true );
					}
				}
			}
		}
		foreach ( (array) ( $d['exam'] ?? array() ) as $e ) {
			if ( 'absent' !== $e['state'] ) {
				$add( $e['date'], 'exam', 'LogiExam : ' . $e['title'], $e['label'] . ( null !== $e['grade'] ? ' · note ' . self::num( $e['grade'] ) : '' ) );
			}
		}
		foreach ( (array) ( $d['projet'] ?? array() ) as $p ) {
			$add( $p['date'], 'projet', 'Travail déposé : ' . $p['title'], $p['label'] );
		}
		foreach ( (array) ( $d['logiinfo'] ?? array() ) as $r ) {
			$add( $r['date'], 'logiinfo', 'Exercice rendu : ' . $r['title'], $r['label'] );
		}
		foreach ( (array) ( $d['jeux']['sessions'] ?? array() ) as $s ) {
			$add( $s['date'], 'jeu', 'Révision : ' . $s['title'], trim( $s['score'] . ( null !== $s['note'] ? ' · note ' . self::num( $s['note'] ) : '' ), ' ·' ) );
		}
		if ( ! empty( $d['activity']['last_login'] ) ) {
			$add( $d['activity']['last_login'], 'login', 'Dernière connexion au site' );
		}
		usort( $events, static fn( $a, $b ) => $b['ts'] <=> $a['ts'] );
		return array_slice( $events, 0, 30 );
	}

	/** Nombre à la suisse : 4,5 ; 5 → « 5 ». */
	public static function num( $value, int $decimals = 1 ): string {
		if ( null === $value || '' === $value ) {
			return '–';
		}
		$value = (float) $value;
		$text = number_format( $value, $decimals, ',', '\'' );
		if ( strpos( $text, ',' ) !== false ) {
			$text = rtrim( rtrim( $text, '0' ), ',' );
		}
		return $text;
	}
}
