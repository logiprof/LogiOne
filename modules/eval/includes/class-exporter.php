<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * LOGIEVAL_Exporter
 *
 * Generates a .docx file using native PHP (ZipArchive + XML).
 * No Composer, no PhpWord dependency required.
 * DOCX format = ZIP archive containing XML files per OOXML spec.
 */
class LOGIEVAL_Exporter {

    private static function clean_filename_part( string $value ): string {
        $value = wp_strip_all_tags($value);
        $value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/[\/\\\\:*?"<>|]+/', '-', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        $value = trim($value, " .-_\t\n\r\0\x0B");
        return $value !== '' ? $value : 'evaluation';
    }

    private static function content_disposition_filename( string $filename ): string {
        $fallback = remove_accents($filename);
        $fallback = preg_replace('/[^\x20-\x7E]/', '', $fallback);
        $fallback = str_replace('"', '', $fallback);
        if ($fallback === '') $fallback = 'LogiEval.docx';
        return 'attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($filename);
    }

    /**
     * LogiOne 1.56.26 : lignes d'un objectif pour un élève : [ libellé, « obtenu / max », résultat oui|non|egalite|abstention ].
     * Utilisé par l'export Word et par le document PDF (impression), qui affichent ainsi les mêmes valeurs.
     */
    /* 1.56.51 : critère évalué par aucun enseignant, retiré des points et du maximum. */
    const NOT_COUNTED = 'Non évalué · non décompté';
    const NOT_COUNTED_NOTE = 'Les critères marqués « Non évalué · non décompté » n’ont été évalués par aucun enseignant (non évaluable ou sans réponse). Ils ne comptent ni dans les points obtenus ni dans le maximum : ils n’ont aucun effet sur la note.';

    public static function not_counted_pts( array $data, float $total_max ): float {
        return empty($data['old_rule']) && isset($data['max']) && $data['pts'] !== null ? max(0.0, $total_max - (float)$data['max']) : 0.0;
    }

    /**
     * 1.56.52 : résumé de ce qui n'a pas été observé (évalué par aucun enseignant), pour la première page.
     * Renvoie une liste de lignes « Objectif : a – critère, b – critère » ou « Objectif (en entier) ».
     */
    public static function not_observed( array $objectifs, array $sous_by_obj, array $data, string $mode_calcul, bool $hide_master_only ): array {
        if ( ! empty( $data['old_rule'] ) || ( $data['pts'] ?? null ) === null ) {
            return [];
        }
        $out = [];
        foreach ( $objectifs as $obj ) {
            if ( $hide_master_only && ! empty( $obj['maitre_seulement'] ) ) {
                continue;
            }
            $scs  = $sous_by_obj[ (int) $obj['id'] ] ?? [];
            $byid = [];
            foreach ( $scs as $sc ) {
                $byid[ (int) $sc['id'] ] = $sc;
            }
            $miss = [];
            foreach ( self::objective_rows( $obj, $scs, $data, $mode_calcul ) as $r ) {
                if ( $r[2] === 'ne' && isset( $byid[ (int) $r[3] ] ) ) {
                    $miss[] = $byid[ (int) $r[3] ]['lettre'] . ' – ' . $byid[ (int) $r[3] ]['libelle'];
                }
            }
            if ( ! $miss ) {
                continue;
            }
            $label = ( ! empty( $obj['maitre_seulement'] ) ? '[Maître] ' : '' ) . $obj['libelle'];
            $out[] = ( count( $miss ) === count( $scs ) || $obj['type'] === 'radio' ) ? $label . ' (objectif entier)' : $label . ' : ' . implode( ' ; ', $miss );
        }
        return $out;
    }

    public static function objective_rows( array $obj, array $scs, array $data, string $mode_calcul = 'majoritaire' ): array {
        $oid  = (int) $obj['id'];
        $rows = [];
        $w    = max( 0.1, (float) ( $obj['poids'] ?? 1 ) ); // 1.56.44 : sous-critères affichés sans le coefficient (indiqué à côté de l'objectif)
        if ( $obj['type'] === 'radio' ) {
            $radio_details = $data['details']['radio_'.$oid] ?? ['tally'=>[]];
            $tally = $radio_details['tally'] ?? [];
            $top = $tally ? reset($tally) : 0;
            $top_ids = $top > 0 ? array_keys(array_filter($tally, fn($count) => $count === $top)) : [];
            $radio_voters = array_sum($tally);
            $radio_out = $radio_voters === 0 && empty($data['old_rule']); // 1.56.51 : évalué par personne, non décompté
            $has_radio_tie = $top > 0 && count($top_ids) > 1;
            $highest_tied_pts = 0.0;
            $half_awarded_id = 0;
            if ($has_radio_tie) {
                foreach ($scs as $tie_sc) {
                    if (in_array((int)$tie_sc['id'], array_map('intval', $top_ids), true) && (float)$tie_sc['points'] > $highest_tied_pts) {
                        $highest_tied_pts = (float)$tie_sc['points'];
                        $half_awarded_id = (int)$tie_sc['id'];
                    }
                }
            }
            foreach ($scs as $sc) {
                if ($radio_out) {
                    $rows[] = [ $sc['lettre'].' - '.$sc['libelle'].' ('.number_format((float)$sc['points']/$w,1).' pt)', self::NOT_COUNTED, 'ne', (int)$sc['id'], 0.0 ];
                    continue;
                }
                if (empty($obj['maitre_seulement']) && $mode_calcul === 'proportionnel') {
                    $obtained = $radio_voters > 0 ? ((float)$sc['points']) * ((int)($tally[$sc['id']] ?? 0) / $radio_voters) : 0.0;
                    $row_result = $obtained > 0 ? 'oui' : 'non';
                } elseif (count($top_ids) === 1 && (int)$top_ids[0] === (int)$sc['id']) {
                    $obtained = (float)$sc['points'];
                    $row_result = 'oui';
                } elseif ($has_radio_tie && (int)$sc['id'] === $half_awarded_id) {
                    $obtained = $highest_tied_pts / 2;
                    $row_result = 'egalite';
                } else {
                    $obtained = 0.0;
                    $row_result = 'non';
                }
                $rows[] = [ $sc['lettre'].' - '.$sc['libelle'].' ('.number_format((float)$sc['points']/$w,1).' pt)', number_format($obtained/$w,2).' / '.number_format((float)$sc['points']/$w,2), $row_result, (int)$sc['id'], $obtained ];
            }
        } else {
            foreach ($scs as $sc) {
                $vr = $data['details'][$sc['id']] ?? ['result'=>'abstention'];
                $obtained = (float)($vr['awarded_points'] ?? 0.0);
                if ((int)($vr['total_votants'] ?? 0) === 0 && empty($data['old_rule'])) {
                    $rows[] = [ $sc['lettre'].' - '.$sc['libelle'].' ('.number_format((float)$sc['points']/$w,1).' pt)', self::NOT_COUNTED, 'ne', (int)$sc['id'], 0.0 ];
                    continue;
                }
                $rows[] = [ $sc['lettre'].' - '.$sc['libelle'].' ('.number_format((float)$sc['points']/$w,1).' pt)', number_format($obtained/$w,2).' / '.number_format((float)$sc['points']/$w,2), $vr['result'], (int)$sc['id'], $obtained ];
            }
        }
        return $rows;
    }

    public static function export_word( int $evaluation_id, int $only_eleve_id = 0 ): void {
        $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        $eval   = LOGIEVAL_Database::get_row( LOGIEVAL_Database::t('evaluations'), ['id' => $evaluation_id] );

        if ( ! $eval ) wp_die('Évaluation introuvable.');
        if ( $eval['statut'] !== 'cloturee' && ! current_user_can( 'lp_eval_admin' ) )
            wp_die('Évaluation pas encore clôturée.');
        if ( ! current_user_can( 'lp_eval_admin' ) && ( ! $ens_id || ! LOGIEVAL_Auth::is_maitre($ens_id,(int)$eval['classe_id']) ) )
            wp_die('Accès réservé au maître de classe.');
        if ( ! class_exists('ZipArchive') )
            wp_die('L\'extension PHP ZipArchive est requise pour l\'export Word. Contactez votre hébergeur.');

        global $wpdb;
        $t          = LOGIEVAL_Database::tables();
        $classe     = LOGIEVAL_Database::get_row($t['classes'],   ['id' => $eval['classe_id']]);
        $eleves     = LOGIEVAL_Database::eval_students($eval); // 1.53.1
        $grid        = LOGIEVAL_Calculator::grid($evaluation_id); // figée si l'évaluation est clôturée
        $objectifs   = $grid['objectifs'];
        $sous_by_obj = $grid['sous_by_obj'];
        // Objectifs « maître de classe » (absences, retards) : détaillés pour le maître de classe seulement.
        $viewer_ens  = LOGIEVAL_Auth::current_enseignant_id();
        $hide_master_only = ! ( $viewer_ens && LOGIEVAL_Auth::is_maitre( $viewer_ens, (int) $eval['classe_id'] ) );

        $ens_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT e.id, e.prenom, e.nom, ee.statut, ee.date_fin, COALESCE(ce.est_maitre,0) AS est_maitre
             FROM {$t['enseignants']} e
             INNER JOIN {$t['eval_enseignant']} ee ON ee.enseignant_id=e.id
             LEFT JOIN {$t['classe_enseignant']} ce ON ce.classe_id=%d AND ce.enseignant_id=e.id
             WHERE ee.evaluation_id=%d
             ORDER BY ce.est_maitre DESC, e.nom,e.prenom",
            $eval['classe_id'],
            $evaluation_id
        ), ARRAY_A) ?: [];
        $participants = array_values(array_filter($ens_rows, fn($e) => $e['statut'] === 'termine'));
        $pending_rows = array_values(array_filter($ens_rows, fn($e) => $e['statut'] !== 'termine'));
        $participant_names = array_map(fn($e) => $e['prenom'].' '.$e['nom'], $participants ?: $ens_rows);
        $pending_names = array_map(fn($e) => $e['prenom'].' '.$e['nom'], $pending_rows);

        // 1.56.7 : « Enseignants » = tous les enseignants affectés à la classe (maître de classe en premier).
        $class_teachers = $wpdb->get_results($wpdb->prepare(
            "SELECT e.prenom, e.nom, ce.est_maitre FROM {$t['enseignants']} e
             INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
             WHERE ce.classe_id=%d ORDER BY ce.est_maitre DESC, e.nom, e.prenom", $eval['classe_id']
        ), ARRAY_A) ?: [];
        $class_teacher_names = array_map(fn($e) => $e['prenom'].' '.$e['nom'], $class_teachers);

        $maitre_row = $wpdb->get_row($wpdb->prepare(
            "SELECT e.prenom, e.nom FROM {$t['enseignants']} e
             INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
             WHERE ce.classe_id=%d AND ce.est_maitre=1 LIMIT 1", $eval['classe_id']
        ), ARRAY_A);

        $votes      = LOGIEVAL_Calculator::get_votes($evaluation_id);
        $arbitrages = LOGIEVAL_Calculator::get_arbitrages($evaluation_id);
        $total_max  = (float) $grid['total_max'];
        $results    = LOGIEVAL_Calculator::full_results($evaluation_id);
        if ($only_eleve_id > 0) {
            $results = isset($results[$only_eleve_id]) ? [$only_eleve_id => $results[$only_eleve_id]] : [];
        }

        $refs_raw = $wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, note_calculee FROM {$t['notes_ref']} WHERE evaluation_id_dest=%d", $evaluation_id
        ), ARRAY_A) ?: [];
        $refs = array_column($refs_raw, 'note_calculee', 'eleve_id');

        // ── Build document XML ────────────────────────────────────
        $etablissement = get_option('logieval_etablissement', 'Centre professionnel du Nord vaudois');
        $doc = new LOGIEVAL_DocxBuilder();

        // LogiOne 1.56.6 : mise en page reprise de LogiExam / LogiProjet (bandeau anthracite, filet jaune),
        // police Century Gothic 10, résultats et note sur la première page.
        $maitre_name = $maitre_row ? $maitre_row['prenom'].' '.$maitre_row['nom'] : '—';
        $doc->addBand('Évaluation de votre posture professionnelle', ($classe['nom'] ?? '') . ' · ' . $eval['semestre'], LOGIEVAL_PATH . 'assets/logieval-logo-blanc.png');
        $info = [
            ['Classe', $classe['nom'] ?? '—'],
            ['Semestre', (string) $eval['semestre']],
            ['Établissement', $etablissement],
            ['Date d\'échéance', date_i18n('d.m.Y', strtotime($eval['date_echeance']))],
            ['Maître de classe', $maitre_name],
            ['Total des points', number_format($total_max, 2) . ' pts'],
            ['Enseignants de la classe', $class_teacher_names ? implode(', ', $class_teacher_names) : ($participant_names ? implode(', ', $participant_names) : '—')],
        ];
        if ($only_eleve_id > 0 && !empty($results[$only_eleve_id]['eleve'])) {
            array_unshift($info, ['Élève', $results[$only_eleve_id]['eleve']['prenom'].' '.$results[$only_eleve_id]['eleve']['nom'], 'highlight']);
        }
        $doc->addInfoGrid($info);
        $notes_valid = [];
        if ($only_eleve_id > 0) {
            // Un élève : sa note en grand, sur la première page.
            $data = $results[$only_eleve_id] ?? null;
            $doc->addSectionTitle('Résultat de l\'élève');
            if ($data) {
                $note    = $data['note'];
                $avg_pts = $data['avg_pts'] ?? $data['pts'] ?? null;
                $doc->addGradeBox(
                    $data['eleve']['prenom'].' '.$data['eleve']['nom'],
                    $note,
                    $avg_pts !== null ? number_format((float)$avg_pts,2).' / '.number_format((float)($data['max'] ?? $total_max),2).' pts' : 'pas encore évalué',
                    isset($refs[$only_eleve_id]) ? 'Semestre précédent : '.number_format((float)$refs[$only_eleve_id],1).' / 6' : ''
                );
                $missing = self::not_observed($objectifs, $sous_by_obj, $data, (string)($eval['mode_calcul'] ?? 'majoritaire'), $hide_master_only);
                if ($missing) {
                    $doc->addSectionTitle('Ce qui n\'a pas été observé');
                    foreach ($missing as $m) $doc->addBullet($m);
                    $doc->addNoteBox('Non décompté', number_format(self::not_counted_pts($data, $total_max), 2).' pts retirés du maximum. Aucun enseignant n\'a pu observer ces critères : ils ne comptent ni dans les points obtenus ni dans le maximum, et n\'ont donc aucun effet sur la note.');
                }
            }
        } else {
            $doc->addSectionTitle('Résultats par élève');
            $headers = ['Élève', 'Points moy.', 'Note /6'];
            if (!empty($refs)) $headers[] = 'S. préc.';
            $doc->openTable();
            $doc->addTableHeaderRow($headers);
            foreach ($results as $eleve_id => $data) {
                $note    = $data['note'];
                $avg_pts = $data['avg_pts'] ?? $data['pts'] ?? null;
                $row     = [
                    $data['eleve']['nom'].' '.$data['eleve']['prenom'],
                    $avg_pts !== null ? number_format($avg_pts,2).'/'.number_format((float)($data['max'] ?? $total_max),2) : '—',
                    $note    !== null ? number_format($note,1) : '—',
                ];
                if (!empty($refs)) $row[] = isset($refs[$eleve_id]) ? number_format((float)$refs[$eleve_id],1) : '—';
                $doc->addTableRow($row, $note);
                if ($note !== null) $notes_valid[] = $note;
            }
            $doc->closeTable();
            if ($notes_valid) {
                $moy = LOGIEVAL_Calculator::round_half(array_sum($notes_valid) / count($notes_valid));
                $doc->addBold('Moyenne de classe : ' . number_format($moy, 1) . ' / 6');
            }
            $any_missing = false;
            foreach ($results as $data) {
                $missing = self::not_observed($objectifs, $sous_by_obj, $data, (string)($eval['mode_calcul'] ?? 'majoritaire'), $hide_master_only);
                if (!$missing) continue;
                if (!$any_missing) { $doc->addSectionTitle('Ce qui n\'a pas été observé'); $any_missing = true; }
                $doc->addBullet($data['eleve']['nom'].' '.$data['eleve']['prenom'].' (−'.number_format(self::not_counted_pts($data, $total_max), 2).' pts au maximum) : '.implode(' · ', $missing));
            }
            if ($any_missing) {
                $doc->addNoteBox('Non décompté', 'Aucun enseignant n\'a pu observer ces critères : ils ne comptent ni dans les points obtenus ni dans le maximum de l\'élève, et n\'ont donc aucun effet sur sa note.');
            }

            $doc->addSectionTitle('Enseignants de la classe');
            $doc->openTable();
            $doc->addTableHeaderRow(['Enseignant', 'Rôle']);
            foreach ($class_teachers as $ct) {
                $doc->addTableRow([
                    $ct['prenom'].' '.$ct['nom'],
                    !empty($ct['est_maitre']) ? 'Maître de classe' : 'Enseignant',
                ]);
            }
            $doc->closeTable();
        }

        // Detail per student (vote-based results)
        $doc->pageBreak();
        $doc->addSectionTitle('Résultats détaillés par objectif');
        $ens_ids_arr = array_column($ens_rows, 'id');

        foreach ($results as $eleve_id => $data) {
            if ($only_eleve_id === 0) $doc->addStudentTitle(
                $data['eleve']['nom'].' '.$data['eleve']['prenom'],
                $data['note'] !== null ? number_format($data['note'],1).'/6 ('.number_format((float)$data['pts'],2).'/'.number_format((float)($data['max'] ?? $total_max),2).' pts)' : 'pas encore évalué'
            );

            $hidden_master_pts = 0.0;
            foreach ($objectifs as $obj) {
                if ($hide_master_only && !empty($obj['maitre_seulement'])) {
                    $hidden_master_pts += (float)($data['details']['radio_'.(int)$obj['id']]['pts'] ?? 0.0);
                    continue;
                }
                $rows = self::objective_rows($obj, $sous_by_obj[(int)$obj['id']] ?? [], $data, (string)($eval['mode_calcul'] ?? 'majoritaire')); // 1.56.26 : partagé avec le PDF
                $label = ($obj['maitre_seulement']?'[Maître] ':'') . $obj['libelle'] . (LOGIEVAL_Calculator::coef_label($obj) !== '' ? ' ('.LOGIEVAL_Calculator::coef_label($obj).')' : '');
                $doc->addObjectiveResultTable($label, $rows);
            }
            if ($hide_master_only && $hidden_master_pts > 0) {
                $doc->addInfo('Objectifs du maître de classe', number_format($hidden_master_pts, 2).' pts (détail visible par le maître de classe)');
            }
            $nc_pts = self::not_counted_pts($data, $total_max);
            if ($nc_pts > 0.001) {
                $doc->addInfo('Critères non décomptés', number_format($nc_pts, 2).' pts retirés du maximum ('.number_format((float)$data['max'], 2).' pts au lieu de '.number_format($total_max, 2).'). '.self::NOT_COUNTED_NOTE);
            }
            $doc->addSpace();
        }

        // 1.56.6 : plus de signature ; mention du maître de classe qui a géré et édité le rapport.
        $doc->addClosing('Rapport d\'évaluation géré et édité par ' . $maitre_name . ', maître de classe' . (!empty($classe['nom']) ? ' de la classe ' . $classe['nom'] : '') . ', le ' . date_i18n('d.m.Y') . '.');

        // ── Stream DOCX ───────────────────────────────────────────
        $filename_base = 'LogiEval_' . ($classe['nom'] ?? 'classe');
        if ($only_eleve_id > 0 && !empty($results[$only_eleve_id]['eleve'])) {
            $eleve = $results[$only_eleve_id]['eleve'];
            $filename_base .= '_' . ($eval['semestre'] ?? 'semestre');
            $filename_base .= '_' . trim(($eleve['prenom'] ?? '') . ' ' . ($eleve['nom'] ?? ''));
        }
        $filename = self::clean_filename_part($filename_base).'.docx';
        $docx_data = $doc->build();

        header('Content-Description: File Transfer');
        header('Content-Disposition: '.self::content_disposition_filename($filename));
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Length: '.strlen($docx_data));
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Expires: 0');
        echo $docx_data;
        exit;
    }
}

/* ══════════════════════════════════════════════════════════════
 * LOGIEVAL_DocxBuilder
 * Builds a minimal but complete DOCX file using ZipArchive + XML
 * Colors: green #1B6B3A, dark #1A1A2E, orange #D97706
 * ══════════════════════════════════════════════════════════════ */
class LOGIEVAL_DocxBuilder {

    /** 1.56.6 : charte LogiExam / LogiProjet. */
    const FONT   = 'Century Gothic';
    const DARK   = '313A45';
    const YELLOW = 'F5C400';
    const LINE   = 'C9D2DC';
    const SOFT   = 'F8FAFC';
    const MUTED  = '5B6672';

    private array $body_parts = [];
    private bool  $in_table   = false;
    private ?array $image      = null;

    /* ── Helpers ────────────────────────────────────────────── */
    private static function x( string $text ): string {
        return htmlspecialchars($text, ENT_XML1, 'UTF-8');
    }

    private static function rgb_to_hex( float $note ): string {
        if ($note >= 4.5) return '1B6B3A';
        if ($note >= 3.0) return 'D97706';
        return 'C0392B';
    }

    private function para( string $xml ): void {
        $this->body_parts[] = '<w:p>'.$xml.'</w:p>';
    }

    private function run( string $text, array $opts = [] ): string {
        $f   = !empty($opts['font']) ? $opts['font'] : self::FONT;
        $rpr = '<w:rPr><w:rFonts w:ascii="'.$f.'" w:hAnsi="'.$f.'" w:cs="'.$f.'" w:eastAsia="'.$f.'"/>';
        if (!empty($opts['bold']))   $rpr .= '<w:b/><w:bCs/>';
        if (!empty($opts['italic'])) $rpr .= '<w:i/>';
        if (!empty($opts['caps']))   $rpr .= '<w:caps/>';
        if (!empty($opts['color']))  $rpr .= '<w:color w:val="'.$opts['color'].'"/>';
        if (!empty($opts['size']))   $rpr .= '<w:sz w:val="'.(int)round($opts['size']*2).'"/><w:szCs w:val="'.(int)round($opts['size']*2).'"/>';
        $rpr .= '</w:rPr>';
        return '<w:r>'.$rpr.'<w:t xml:space="preserve">'.self::x($text).'</w:t></w:r>';
    }

    private function ppr( array $opts = [] ): string {
        $ppr = '<w:pPr>';
        if (!empty($opts['spacing_before'])) $ppr .= '<w:spacing w:before="'.$opts['spacing_before'].'" w:after="'.($opts['spacing_after']??80).'"/>';
        if (!empty($opts['shading']))        $ppr .= '<w:shd w:val="clear" w:color="auto" w:fill="'.$opts['shading'].'"/>';
        if (!empty($opts['indent']))         $ppr .= '<w:ind w:left="'.$opts['indent'].'"/>';
        if (!empty($opts['align']))          $ppr .= '<w:jc w:val="'.$opts['align'].'"/>';
        $ppr .= '</w:pPr>';
        return $ppr;
    }

    private function imageRun( string $rid, int $cx, int $cy ): string {
        return '<w:r><w:drawing>'
            .'<wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" distT="0" distB="0" distL="0" distR="0">'
            .'<wp:extent cx="'.$cx.'" cy="'.$cy.'"/>'
            .'<wp:docPr id="1" name="CPNV"/>'
            .'<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            .'<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            .'<pic:nvPicPr><pic:cNvPr id="0" name="CPNV"/><pic:cNvPicPr/></pic:nvPicPr>'
            .'<pic:blipFill><a:blip r:embed="'.$rid.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            .'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            .'</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    }

    /* ── Content methods ────────────────────────────────────── */

    private static function no_borders(): string {
        return '<w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>';
    }

    /** Bandeau anthracite (logo LogiEval blanc, titre, sous-titre) et filet jaune, comme LogiExam. */
    public function addBand( string $title, string $subtitle, string $logo_path ): void {
        if (is_readable($logo_path)) {
            $this->image = ['path' => $logo_path, 'name' => 'logieval-logo.png', 'rid' => 'rId3'];
        }
        $cell = static function ( int $w, string $inner, string $align = 'left' ): string {
            return '<w:tc><w:tcPr><w:tcW w:w="'.$w.'" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="'.self::DARK.'"/><w:vAlign w:val="center"/>'
                .'<w:tcMar><w:top w:w="200" w:type="dxa"/><w:bottom w:w="200" w:type="dxa"/><w:left w:w="240" w:type="dxa"/><w:right w:w="240" w:type="dxa"/></w:tcMar></w:tcPr>'
                .str_replace('%ALIGN%', $align, $inner).'</w:tc>';
        };
        $logo = '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr>'.($this->image ? $this->imageRun('rId3', 1900000, 571000) : $this->run('LogiEval', ['bold'=>true,'size'=>20,'color'=>'FFFFFF'])).'</w:p>';
        $text = '<w:p><w:pPr><w:jc w:val="right"/><w:spacing w:before="0" w:after="40"/></w:pPr>'.$this->run($title, ['bold'=>true,'size'=>15,'color'=>'FFFFFF']).'</w:p>'
              . '<w:p><w:pPr><w:jc w:val="right"/><w:spacing w:before="0" w:after="0"/></w:pPr>'.$this->run($subtitle, ['size'=>10,'color'=>'C9D1D9']).'</w:p>';
        $this->body_parts[] = '<w:tbl><w:tblPr><w:tblW w:w="9638" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            .'<w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/><w:bottom w:val="single" w:sz="36" w:color="'.self::YELLOW.'"/></w:tblBorders>'
            .'<w:tblCellMar><w:left w:w="0" w:type="dxa"/><w:right w:w="0" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid><w:gridCol w:w="3400"/><w:gridCol w:w="6238"/></w:tblGrid><w:tr>'
            .$cell(3400, $logo).$cell(6238, $text)
            .'</w:tr></w:tbl>';
        $this->para('<w:pPr><w:spacing w:before="0" w:after="120"/></w:pPr>');
    }

    /** Titre de partie : gras anthracite, filet gris et trait jaune (comme les PDF LogiExam). */
    public function addSectionTitle( string $text ): void {
        $this->para(
            '<w:pPr><w:keepNext/><w:pBdr><w:bottom w:val="single" w:sz="18" w:space="3" w:color="'.self::YELLOW.'"/></w:pBdr><w:spacing w:before="320" w:after="160"/></w:pPr>'
            .$this->run($text, ['bold'=>true,'size'=>15,'color'=>self::DARK])
        );
    }

    /** Grille d'informations (2 colonnes), fond clair, petits intitulés en capitales. */
    public function addInfoGrid( array $pairs ): void {
        $w   = 4819;
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="9638" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            .'<w:tblBorders><w:top w:val="single" w:sz="4" w:color="'.self::LINE.'"/><w:left w:val="single" w:sz="4" w:color="'.self::LINE.'"/><w:bottom w:val="single" w:sz="4" w:color="'.self::LINE.'"/><w:right w:val="single" w:sz="4" w:color="'.self::LINE.'"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>'
            .'<w:tblCellMar><w:top w:w="90" w:type="dxa"/><w:left w:w="200" w:type="dxa"/><w:bottom w:w="90" w:type="dxa"/><w:right w:w="200" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid><w:gridCol w:w="'.$w.'"/><w:gridCol w:w="'.$w.'"/></w:tblGrid>';
        $cells = [];
        foreach ($pairs as $p) {
            $hl   = ($p[2] ?? '') === 'highlight';
            $wide = mb_strlen((string)$p[1]) > 46;
            $cells[] = ['xml' => '<w:p><w:pPr><w:spacing w:before="0" w:after="20"/></w:pPr>'.$this->run((string)$p[0], ['bold'=>true,'size'=>8,'caps'=>true,'color'=>self::MUTED]).'</w:p>'
                .'<w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr>'.$this->run((string)$p[1], ['size'=>10,'bold'=>$hl,'color'=>$hl ? '067030' : '1F2933']).'</w:p>', 'wide' => $wide];
        }
        $row = [];
        $flush = function () use (&$row, &$xml, $w) {
            if (!$row) return;
            $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
            foreach ($row as $c) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.($c['span'] ? 9638 : $w).'" w:type="dxa"/>'.($c['span'] ? '<w:gridSpan w:val="2"/>' : '').'<w:shd w:val="clear" w:color="auto" w:fill="'.self::SOFT.'"/></w:tcPr>'.$c['xml'].'</w:tc>';
            }
            if (count($row) === 1 && !$row[0]['span']) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$w.'" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="'.self::SOFT.'"/></w:tcPr><w:p/></w:tc>';
            }
            $xml .= '</w:tr>';
            $row = [];
        };
        foreach ($cells as $c) {
            if ($c['wide']) { $flush(); $row = [$c + ['span' => true]]; $flush(); continue; }
            $row[] = $c + ['span' => false];
            if (count($row) === 2) $flush();
        }
        $flush();
        $this->body_parts[] = $xml.'</w:tbl>';
    }

    /** Encadré « À savoir » (bord gauche anthracite). */
    public function addNoteBox( string $label, string $text ): void {
        $this->para(
            '<w:pPr><w:pBdr><w:left w:val="single" w:sz="24" w:space="8" w:color="'.self::DARK.'"/></w:pBdr><w:shd w:val="clear" w:color="auto" w:fill="'.self::SOFT.'"/><w:spacing w:before="160" w:after="60"/><w:ind w:left="200"/></w:pPr>'
            .$this->run($label.' · ', ['bold'=>true,'size'=>10,'color'=>self::DARK])
            .$this->run($text, ['size'=>10])
        );
    }

    /** Note de l'élève en grand (première page). */
    public function addGradeBox( string $name, $note, string $points, string $extra = '' ): void {
        $col  = $note !== null ? self::rgb_to_hex((float)$note) : '888888';
        $fill = $note === null ? 'F1F5F9' : ((float)$note >= 4.5 ? 'E8F5EC' : ((float)$note >= 3.0 ? 'FEF3C7' : 'FDECEA'));
        $left = '<w:p><w:pPr><w:spacing w:before="0" w:after="40"/></w:pPr>'.$this->run('Élève', ['bold'=>true,'size'=>8,'caps'=>true,'color'=>self::MUTED]).'</w:p>'
              . '<w:p><w:pPr><w:spacing w:before="0" w:after="80"/></w:pPr>'.$this->run($name, ['bold'=>true,'size'=>16,'color'=>self::DARK]).'</w:p>'
              . '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr>'.$this->run('Points obtenus : '.$points, ['size'=>10,'color'=>'1F2933']).'</w:p>'
              . ($extra !== '' ? '<w:p><w:pPr><w:spacing w:before="40" w:after="0"/></w:pPr>'.$this->run($extra, ['size'=>10,'color'=>self::MUTED]).'</w:p>' : '');
        $right = '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="0" w:after="0"/></w:pPr>'.$this->run('Note', ['bold'=>true,'size'=>9,'caps'=>true,'color'=>self::MUTED]).'</w:p>'
               . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>'.$this->run($note !== null ? number_format((float)$note, 1) : '—', ['bold'=>true,'size'=>48,'color'=>$col]).$this->run(' / 6', ['bold'=>true,'size'=>16,'color'=>$col]).'</w:p>';
        $this->body_parts[] = '<w:tbl><w:tblPr><w:tblW w:w="9638" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            .'<w:tblBorders><w:top w:val="single" w:sz="8" w:color="'.self::LINE.'"/><w:left w:val="single" w:sz="8" w:color="'.self::LINE.'"/><w:bottom w:val="single" w:sz="8" w:color="'.self::LINE.'"/><w:right w:val="single" w:sz="8" w:color="'.self::LINE.'"/><w:insideH w:val="nil"/><w:insideV w:val="single" w:sz="8" w:color="'.self::LINE.'"/></w:tblBorders>'
            .'<w:tblCellMar><w:top w:w="200" w:type="dxa"/><w:left w:w="260" w:type="dxa"/><w:bottom w:w="200" w:type="dxa"/><w:right w:w="260" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            .'<w:tblGrid><w:gridCol w:w="6138"/><w:gridCol w:w="3500"/></w:tblGrid><w:tr><w:trPr><w:cantSplit/></w:trPr>'
            .'<w:tc><w:tcPr><w:tcW w:w="6138" w:type="dxa"/><w:vAlign w:val="center"/></w:tcPr>'.$left.'</w:tc>'
            .'<w:tc><w:tcPr><w:tcW w:w="3500" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="'.$fill.'"/><w:vAlign w:val="center"/></w:tcPr>'.$right.'</w:tc>'
            .'</w:tr></w:tbl>';
    }

    /** Mention finale : qui a géré et édité le rapport (remplace la signature). */
    public function addClosing( string $text ): void {
        $this->para(
            '<w:pPr><w:keepLines/><w:pBdr><w:top w:val="single" w:sz="6" w:space="8" w:color="'.self::LINE.'"/></w:pBdr><w:spacing w:before="480" w:after="0"/></w:pPr>'
            .$this->run($text, ['italic'=>true,'size'=>10,'color'=>self::MUTED])
        );
    }

    public function addLogoTitle( string $text, string $image_path ): void {
        $has_image = is_readable($image_path);
        if ($has_image) {
            $this->image = [
                'path' => $image_path,
                'name' => 'cpnv-logo.png',
                'rid'  => 'rId3',
            ];
        }

        $this->body_parts[] = '<w:tbl>'
            .'<w:tblPr><w:tblW w:w="9026" w:type="dxa"/>'
            .'<w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>'
            .'</w:tblPr>'
            .'<w:tr>'
            .'<w:tc><w:tcPr><w:tcW w:w="5850" w:type="dxa"/></w:tcPr>'
            .'<w:p>'.$this->ppr(['spacing_before'=>200,'spacing_after'=>120])
            .$this->run($text, ['bold'=>true,'size'=>20,'color'=>'1A1A2E','font'=>self::FONT])
            .'</w:p></w:tc>'
            .'<w:tc><w:tcPr><w:tcW w:w="3176" w:type="dxa"/></w:tcPr>'
            .'<w:p><w:pPr><w:jc w:val="right"/></w:pPr>'
            .($has_image ? $this->imageRun('rId3', 1778000, 624000) : '')
            .'</w:p></w:tc>'
            .'</w:tr>'
            .'</w:tbl>';
    }

    public function addTitle( string $text ): void {
        $this->para(
            $this->ppr(['spacing_before'=>240,'shading'=>'1A1A2E','align'=>'center'])
            .$this->run($text, ['bold'=>true,'size'=>18,'color'=>'FFFFFF','font'=>self::FONT])
        );
    }

    public function addSubtitle( string $text ): void {
        $this->para(
            $this->ppr(['spacing_before'=>40,'spacing_after'=>120])
            .$this->run($text, ['size'=>10,'color'=>'334155','font'=>self::FONT])
        );
    }

    public function addInfo( string $label, string $value ): void {
        $this->para(
            $this->ppr(['spacing_before'=>60,'spacing_after'=>60,'indent'=>200])
            .$this->run($label.' : ', ['bold'=>true,'size'=>10,'color'=>self::DARK])
            .$this->run($value, ['size'=>10])
        );
    }

    public function addHeading( string $text ): void {
        $this->para(
            $this->ppr(['spacing_before'=>220,'spacing_after'=>100])
            .$this->run($text, ['bold'=>true,'size'=>14,'color'=>self::DARK])
        );
    }

    public function addBullet( string $text ): void {
        $this->para(
            $this->ppr(['spacing_before'=>40,'spacing_after'=>40,'indent'=>400])
            .$this->run('• ', ['color'=>'1B6B3A','font'=>self::FONT,'size'=>10])
            .$this->run($text, ['size'=>10,'font'=>self::FONT])
        );
    }

    public function addBold( string $text ): void {
        $this->para(
            $this->ppr(['spacing_before'=>160,'spacing_after'=>80])
            .$this->run($text, ['bold'=>true,'size'=>10,'color'=>self::DARK])
        );
    }

    public function addSpace(): void {
        $this->para('<w:pPr><w:spacing w:before="80" w:after="80"/></w:pPr>');
    }

    public function pageBreak(): void {
        $this->para('<w:r><w:br w:type="page"/></w:r>');
    }

    public function addStudentTitle( string $name, string $note ): void {
        $this->para(
            '<w:pPr><w:keepNext/><w:shd w:val="clear" w:color="auto" w:fill="'.self::SOFT.'"/><w:spacing w:before="280" w:after="80"/></w:pPr>'
            .$this->run($name, ['bold'=>true,'size'=>13,'color'=>self::DARK])
            .$this->run('   '.$note, ['bold'=>true,'size'=>13,'color'=>'067030'])
        );
    }

    public function addObjectifLine( string $label, string $score, string $result='' ): void {
        $is_maitre   = strpos($label, '[Maître]') === 0;
        $color       = $is_maitre ? '92400E' : '334155';
        $bg          = $is_maitre ? 'FFFBEB' : 'F8FAFC';
        $score_color = $result==='oui'?'1B6B3A':($result==='non'?'C0392B':($result==='egalite'?'D97706':'888888'));
        $this->para(
            $this->ppr(['spacing_before'=>40,'spacing_after'=>40,'shading'=>$bg,'indent'=>300])
            .$this->run($label, ['size'=>10,'color'=>$color,'font'=>self::FONT])
            .$this->run('  →  '.$score, ['bold'=>true,'size'=>10,'color'=>$score_color,'font'=>self::FONT])
        );
    }

    public function addObjectiveResultTable( string $title, array $rows ): void {
        $is_maitre = strpos($title, '[Maître]') === 0;
        $title_col = $is_maitre ? '92400E' : self::DARK;
        $this->para(
            '<w:pPr><w:keepNext/><w:spacing w:before="200" w:after="60"/></w:pPr>'
            .$this->run($title, ['bold'=>true,'size'=>10,'color'=>$title_col])
        );

        $this->body_parts[] = '<w:tbl>'
            .'<w:tblPr>'
            .'<w:tblStyle w:val="TableGrid"/>'
            .'<w:tblW w:w="9638" w:type="dxa"/>'
            .'<w:tblBorders>'
            .'<w:top w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:bottom w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:left w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:right w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:insideH w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:insideV w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'</w:tblBorders>'
            .'<w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:left w:w="120" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/><w:right w:w="120" w:type="dxa"/></w:tblCellMar>'
            .'</w:tblPr>';

        $this->addObjectiveTableRow(['Sous-critère', 'Point obtenu'], true);
        foreach ($rows as $row) {
            $this->addObjectiveTableRow([$row[0], $row[1]], false, $row[2] ?? '');
        }
        $this->body_parts[] = '</w:tbl>';
    }

    private function addObjectiveTableRow( array $cols, bool $header = false, string $result = '' ): void {
        $bg = $header ? self::DARK : 'FFFFFF';
        $score_color = $result==='oui'?'1B6B3A':($result==='non'?'C0392B':($result==='egalite'?'D97706':'555555'));
        $widths = [7426, 2212];
        $xml = $header ? '<w:tr><w:trPr><w:cantSplit/><w:tblHeader/></w:trPr>' : '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
        foreach ($cols as $i => $val) {
            $color = $header ? 'FFFFFF' : ($i === 1 ? $score_color : '1F2933');
            $bold = $header || $i === 1;
            $xml .= '<w:tc>'
                .'<w:tcPr>'
                .'<w:tcW w:w="'.$widths[$i].'" w:type="dxa"/>'
                .'<w:shd w:val="clear" w:color="auto" w:fill="'.$bg.'"/>'
                .'</w:tcPr>'
                .'<w:p><w:pPr>'.($header ? '<w:keepNext/>' : '').($i === 1 ? '<w:jc w:val="center"/>' : '').'</w:pPr>'
                .$this->run((string)$val, ['size'=>$header ? 9 : 10,'color'=>$color,'bold'=>$bold])
                .'</w:p>'
                .'</w:tc>';
        }
        $xml .= '</w:tr>';
        $this->body_parts[] = $xml;
    }

    /* ── Table ──────────────────────────────────────────────── */
    public function openTable(): void {
        $this->in_table = true;
        $this->body_parts[] = '<w:tbl>'
            .'<w:tblPr>'
            .'<w:tblStyle w:val="TableGrid"/>'
            .'<w:tblW w:w="9638" w:type="dxa"/>'
            .'<w:tblBorders>'
            .'<w:top w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:bottom w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:left w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:right w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:insideH w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'<w:insideV w:val="single" w:sz="4" w:color="C9D2DC"/>'
            .'</w:tblBorders>'
            .'<w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:left w:w="120" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/><w:right w:w="120" w:type="dxa"/></w:tblCellMar>'
            .'</w:tblPr>';
    }

    public function addTableHeaderRow( array $cols ): void {
        $n    = count($cols);
        $wide = 9638;
        $col_w = (int)($wide / $n);
        $xml = '<w:tr>';
        foreach ($cols as $col) {
            $xml .= '<w:tc>'
                .'<w:tcPr>'
                .'<w:tcW w:w="'.$col_w.'" w:type="dxa"/>'
                .'<w:shd w:val="clear" w:color="auto" w:fill="'.self::DARK.'"/>'
                .'</w:tcPr>'
                .'<w:p><w:pPr><w:jc w:val="center"/></w:pPr>'
                .$this->run($col, ['bold'=>true,'size'=>10,'color'=>'FFFFFF'])
                .'</w:p>'
                .'</w:tc>';
        }
        $xml .= '</w:tr>';
        $this->body_parts[] = $xml;
    }

    public function addTableRow( array $cols, ?float $note = null ): void {
        static $row_idx = 0;
        $row_idx++;
        $bg   = 'FFFFFF';
        $n    = count($cols);
        $col_w = (int)(9638 / $n);
        $xml  = '<w:tr>';
        foreach ($cols as $i => $val) {
            // Color the note column
            $color = '1F2933';
            $bold  = false;
            $size  = 10;
            if ($i === 2 && $note !== null) {
                $color = self::rgb_to_hex($note);
                $bold  = true;
                $size  = 14; // 1.56.6 : note plus grande
            }
            $xml .= '<w:tc>'
                .'<w:tcPr>'
                .'<w:tcW w:w="'.$col_w.'" w:type="dxa"/>'
                .'<w:shd w:val="clear" w:color="auto" w:fill="'.$bg.'"/>'
                .'</w:tcPr>'
                .'<w:p>'.($i > 0 ? '<w:pPr><w:jc w:val="center"/></w:pPr>' : '')
                .$this->run((string)$val, ['size'=>$size,'color'=>$color,'bold'=>$bold])
                .'</w:p>'
                .'</w:tc>';
        }
        $xml .= '</w:tr>';
        $this->body_parts[] = $xml;
    }

    public function closeTable(): void {
        $this->body_parts[] = '</w:tbl>';
        $this->in_table = false;
    }

    public function addSignatureLine(): void {
        // Signature box: date line + signature line
        $this->para(
            $this->ppr(['spacing_before'=>200,'spacing_after'=>60,'indent'=>200])
            .$this->run('Date : ___________________', ['size'=>10,'font'=>self::FONT])
        );
        $this->para(
            $this->ppr(['spacing_before'=>400,'spacing_after'=>60,'indent'=>200])
            .$this->run('Signature : ', ['size'=>10,'font'=>self::FONT])
            .$this->run('_________________________________________', ['size'=>10,'color'=>'CCCCCC','font'=>self::FONT])
        );
    }

    /* ── Build DOCX ─────────────────────────────────────────── */
    public function build(): string {
        $body_xml = implode("\n", $this->body_parts);

        // ── [Content_Types].xml
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="png" ContentType="image/png"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            .'<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            .'</Types>';

        // ── _rels/.rels
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>';

        // ── word/_rels/document.xml.rels
        $doc_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            .($this->image ? '<Relationship Id="'.$this->image['rid'].'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/'.$this->image['name'].'"/>' : '')
            .'</Relationships>';

        // ── word/settings.xml
        $settings = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:defaultTabStop w:val="720"/>'
            .'</w:settings>';

        // ── word/styles.xml (minimal)
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:docDefaults><w:rPrDefault><w:rPr>'
            .'<w:rFonts w:ascii="Century Gothic" w:hAnsi="Century Gothic" w:cs="Century Gothic" w:eastAsia="Century Gothic"/>'
            .'<w:sz w:val="20"/><w:szCs w:val="20"/><w:lang w:val="fr-CH"/>'
            .'</w:rPr></w:rPrDefault></w:docDefaults>'
            .'<w:style w:type="table" w:styleId="TableGrid">'
            .'<w:name w:val="Table Grid"/>'
            .'<w:tblPr><w:tblBorders>'
            .'<w:top w:val="single" w:sz="4" w:color="auto"/>'
            .'<w:left w:val="single" w:sz="4" w:color="auto"/>'
            .'<w:bottom w:val="single" w:sz="4" w:color="auto"/>'
            .'<w:right w:val="single" w:sz="4" w:color="auto"/>'
            .'<w:insideH w:val="single" w:sz="4" w:color="auto"/>'
            .'<w:insideV w:val="single" w:sz="4" w:color="auto"/>'
            .'</w:tblBorders></w:tblPr>'
            .'</w:style>'
            .'</w:styles>';

        // ── word/document.xml
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document '.$ns.'>'
            .'<w:body>'
            .$body_xml
            .'<w:sectPr>'
            .'<w:pgSz w:w="11906" w:h="16838"/>'
            .'<w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="709" w:footer="709"/>'
            .'</w:sectPr>'
            .'</w:body>'
            .'</w:document>';

        // ── Build ZIP in memory
        $tmp = tempnam(sys_get_temp_dir(), 'logieval_docx_');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml',           $ct);
        $zip->addFromString('_rels/.rels',                   $rels);
        $zip->addFromString('word/document.xml',             $document);
        $zip->addFromString('word/styles.xml',               $styles);
        $zip->addFromString('word/settings.xml',             $settings);
        $zip->addFromString('word/_rels/document.xml.rels',  $doc_rels);
        if ($this->image) {
            $zip->addFile($this->image['path'], 'word/media/'.$this->image['name']);
        }
        $zip->close();

        $data = file_get_contents($tmp);
        unlink($tmp);
        return $data;
    }
}
