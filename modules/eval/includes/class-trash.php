<?php
/**
 * LogiOne 1.56.39 : corbeille des évaluations LogiEval.
 *
 * Quand un maître de classe supprime une évaluation, tout ce qui la compose (évaluation, enseignants attribués,
 * réponses, « non évaluable », arbitrages, notes de référence, grille figée) est d'abord copié dans une option
 * WordPress (non chargée automatiquement), puis retiré des tables comme avant. Aucune table n'est modifiée.
 * Le maître de classe de cette classe, et lui seul, peut ensuite la restaurer telle quelle ou la supprimer
 * définitivement.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class LOGIEVAL_Trash {

    const INDEX  = 'logieval_trash_index';
    const PREFIX = 'logieval_trash_';

    /** Tables liées à une évaluation => colonne qui porte l'identifiant de l'évaluation. */
    private static function children(): array {
        return [
            'eval_enseignant' => [ 'evaluation_id' ],
            'reponses'        => [ 'evaluation_id' ],
            'non_evaluables'  => [ 'evaluation_id' ],
            'arbitrages'      => [ 'evaluation_id' ],
            'notes_ref'       => [ 'evaluation_id_dest', 'evaluation_id_source' ],
        ];
    }

    /** Copie l'évaluation dans la corbeille puis la retire des tables. Renvoie false si rien n'a été copié. */
    public static function archive_and_delete( int $eval_id, int $ens_id ): bool {
        global $wpdb;
        $t    = LOGIEVAL_Database::tables();
        $eval = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['evaluations']} WHERE id=%d", $eval_id ), ARRAY_A );
        if ( ! $eval ) return false;

        $snap = [ 'evaluation' => $eval, 'rows' => [], 'grid' => get_option( 'logieval_grid_' . $eval_id, null ) ];
        foreach ( self::children() as $table => $cols ) {
            foreach ( $cols as $col ) {
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t[$table]} WHERE {$col}=%d", $eval_id ), ARRAY_A ) ?: [];
                foreach ( $rows as $r ) {
                    $snap['rows'][ $table ][] = $r;
                }
            }
        }
        // Sauvegarde AVANT toute suppression : si elle échoue, on ne supprime rien.
        update_option( self::PREFIX . $eval_id, $snap, false );
        if ( ! is_array( get_option( self::PREFIX . $eval_id, null ) ) ) return false;

        $classe = LOGIEVAL_Database::get_row( $t['classes'], [ 'id' => (int) $eval['classe_id'] ] );
        $ens    = LOGIEVAL_Database::get_row( $t['enseignants'], [ 'id' => $ens_id ] );
        $index  = self::index();
        $index[ $eval_id ] = [
            'classe_id'  => (int) $eval['classe_id'],
            'classe_nom' => (string) ( $classe['nom'] ?? '' ),
            'semestre'   => (string) $eval['semestre'],
            'statut'     => (string) $eval['statut'],
            'echeance'   => (string) $eval['date_echeance'],
            'deleted_at' => current_time( 'mysql' ),
            'deleted_by' => $ens ? trim( $ens['prenom'] . ' ' . $ens['nom'] ) : 'l’administrateur',
            'nb_rep'     => count( $snap['rows']['reponses'] ?? [] ),
        ];
        update_option( self::INDEX, $index, false );

        self::delete_rows( $eval_id );
        return true;
    }

    /** Suppression dans les tables (identique à l'ancienne suppression directe). */
    private static function delete_rows( int $eval_id ): void {
        global $wpdb;
        $t = LOGIEVAL_Database::tables();
        $wpdb->delete( $t['notes_ref'],       [ 'evaluation_id_dest'   => $eval_id ] );
        $wpdb->delete( $t['notes_ref'],       [ 'evaluation_id_source' => $eval_id ] );
        $wpdb->delete( $t['non_evaluables'],  [ 'evaluation_id'        => $eval_id ] );
        $wpdb->delete( $t['arbitrages'],      [ 'evaluation_id'        => $eval_id ] );
        $wpdb->delete( $t['reponses'],        [ 'evaluation_id'        => $eval_id ] );
        $wpdb->delete( $t['eval_enseignant'], [ 'evaluation_id'        => $eval_id ] );
        $wpdb->delete( $t['evaluations'],     [ 'id'                   => $eval_id ] );
        LOGIEVAL_Calculator::unfreeze_grid( $eval_id );
        delete_transient( 'logieval_class_report_key_' . $eval_id );
    }

    public static function index(): array {
        $i = get_option( self::INDEX, [] );
        return is_array( $i ) ? $i : [];
    }

    /** Évaluations supprimées des classes données (celles dont l'enseignant est maître). */
    public static function for_classes( array $class_ids ): array {
        $class_ids = array_map( 'intval', $class_ids );
        $out = [];
        foreach ( self::index() as $id => $meta ) {
            if ( in_array( (int) ( $meta['classe_id'] ?? 0 ), $class_ids, true ) ) {
                $out[ (int) $id ] = $meta;
            }
        }
        uasort( $out, fn( $a, $b ) => strcmp( (string) $b['deleted_at'], (string) $a['deleted_at'] ) );
        return $out;
    }

    /** Le maître de classe de la classe concernée, et lui seul. */
    public static function can_manage( int $trash_id, int $ens_id ): bool {
        $meta = self::index()[ $trash_id ] ?? null;
        return $meta && $ens_id && LOGIEVAL_Auth::is_maitre( $ens_id, (int) $meta['classe_id'] );
    }

    /** Restaure l'évaluation telle qu'elle était. Renvoie l'identifiant de l'évaluation restaurée (0 en cas d'échec). */
    public static function restore( int $trash_id ): int {
        global $wpdb;
        $t    = LOGIEVAL_Database::tables();
        $snap = get_option( self::PREFIX . $trash_id, null );
        if ( ! is_array( $snap ) || empty( $snap['evaluation'] ) ) return 0;

        $eval   = $snap['evaluation'];
        $old_id = (int) $eval['id'];
        // Même identifiant si libre (liens et rapports restent valables), sinon un nouveau.
        $taken = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$t['evaluations']} WHERE id=%d", $old_id ) );
        if ( $taken ) unset( $eval['id'] );
        if ( false === $wpdb->insert( $t['evaluations'], $eval ) ) return 0;
        $new_id = $taken ? (int) $wpdb->insert_id : $old_id;

        foreach ( self::children() as $table => $cols ) {
            foreach ( (array) ( $snap['rows'][ $table ] ?? [] ) as $row ) {
                unset( $row['id'] );
                foreach ( $cols as $col ) {
                    if ( isset( $row[ $col ] ) && (int) $row[ $col ] === $old_id ) $row[ $col ] = $new_id;
                }
                $wpdb->insert( $t[ $table ], $row );
            }
        }
        if ( is_array( $snap['grid'] ?? null ) ) {
            update_option( 'logieval_grid_' . $new_id, $snap['grid'], false );
        }
        self::forget( $trash_id );
        return $new_id;
    }

    /** Suppression définitive depuis la corbeille. */
    public static function forget( int $trash_id ): void {
        delete_option( self::PREFIX . $trash_id );
        $index = self::index();
        unset( $index[ $trash_id ] );
        update_option( self::INDEX, $index, false );
    }
}
