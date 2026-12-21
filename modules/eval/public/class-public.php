<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class LOGIEVAL_Public {

    public function __construct() {
        // Registered on init: block themes render the shortcode before wp_enqueue_scripts.
        add_action( 'init',                           [ __CLASS__, 'register_assets' ] );
        add_action( 'wp_enqueue_scripts',             [ $this, 'enqueue_assets' ] );
        add_action( 'template_redirect',              [ $this, 'maybe_handle_direct_document' ], 0 );
        // Connexion par identifiant traitée AVANT l'affichage de la page : avec un thème classique (Divi…),
        // le cookie ne pouvait pas être posé pendant l'affichage, et l'enseignant sans compte devait
        // ressaisir son identifiant à chaque clic.
        add_action( 'template_redirect',              [ $this, 'maybe_handle_auth' ], 1 );
        add_shortcode( 'logieval_login',              [ $this, 'shortcode_login' ] );
        // LogiOne 1.56.23 : la page LogiEval ne doit jamais être servie depuis un cache de pages
        // (FlyingPress, WP Rocket, LiteSpeed…) : sinon, après la connexion par identifiant ou le lancement
        // de la démo, le visiteur reçoit la copie « non connecté » gardée en cache, avec un jeton expiré.
        add_filter( 'flying_press_is_cacheable',      [ __CLASS__, 'flying_press_is_cacheable' ] );
        add_action( 'template_redirect',              [ __CLASS__, 'no_page_cache' ], -1 );
        // LogiOne 1.56.25 : mode application (sans le thème, plein écran, installable sur l'écran d'accueil).
        add_filter( 'template_include',               [ __CLASS__, 'app_template' ], 99 );
        add_action( 'wp_ajax_nopriv_logieval_public', [ $this, 'handle_ajax' ] );
        add_action( 'wp_ajax_logieval_public',        [ $this, 'handle_ajax' ] );
        $export_handler = function() {
            $nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
            if (!self::verify_nonce($nonce)) {
                wp_die('Lien expiré. Rechargez la page et réessayez.');
            }
            $id = intval($_POST['eval_id'] ?? 0);
            $eleve_id = intval($_POST['eleve_id'] ?? 0);
            if (!current_user_can( 'lp_eval_admin' ) && (!LOGIEVAL_Auth::is_logged_in() || !$this->current_teacher_can_see_results($id))) {
                wp_die('Accès refusé.');
            }
            if ($id) LOGIEVAL_Exporter::export_word($id, $eleve_id);
        };
        add_action( 'wp_ajax_logieval_export_front',        $export_handler );
        add_action( 'wp_ajax_nopriv_logieval_export_front', $export_handler ); // enseignants sans compte sur le site
        add_action( 'wp_ajax_logieval_print_front', [ $this, 'handle_print' ] );
        add_action( 'wp_ajax_nopriv_logieval_print_front', [ $this, 'handle_print' ] );
    }

    /** Résultat de la connexion / déconnexion traitée avant l'affichage : 'ok', 'fail', 'rate', 'logout'. */
    private static $auth_state = null;

    /** Requête qui touche LogiEval : page avec le code court, formulaire LogiEval envoyé, ou enseignant connecté par identifiant. */
    public static function is_logieval_request(): bool {
        if ( ! empty( $_COOKIE[ LOGIEVAL_Auth::COOKIE_NAME ] ) || isset( $_POST['logieval_login_submit'] ) || isset( $_POST['logieval_demo_start'] ) || isset( $_GET['logieval_logout'] ) ) {
            return true;
        }
        $post = get_queried_object();
        return $post instanceof WP_Post && has_shortcode( (string) $post->post_content, 'logieval_login' );
    }

    public static function no_page_cache(): void {
        if ( is_admin() || ! self::is_logieval_request() ) return;
        if ( ! defined( 'DONOTCACHEPAGE' ) ) define( 'DONOTCACHEPAGE', true ); // WP Rocket, W3TC, LiteSpeed, WP Super Cache…
        if ( ! headers_sent() ) {
            nocache_headers();
            header( 'X-LiteSpeed-Cache-Control: no-cache' );
        }
    }

    public static function flying_press_is_cacheable( $is_cacheable ) {
        return self::is_logieval_request() ? false : $is_cacheable;
    }

    public function maybe_handle_auth(): void {
        if ( is_admin() ) return;
        if ( isset( $_POST['logieval_login_submit'] ) ) {
            $identifier = sanitize_text_field( wp_unslash( $_POST['logieval_identifier'] ?? '' ) );
            $shared     = ! empty( $_POST['logieval_shared'] );
            if ( LOGIEVAL_Auth::login( $identifier, $shared ) ) {
                self::$auth_state = 'ok';
                // Redirection après connexion : actualiser la page ne renvoie pas le formulaire.
                if ( ! headers_sent() ) {
                    nocache_headers();
                    wp_safe_redirect( remove_query_arg( 'logieval_logout', add_query_arg( [] ) ), 303 );
                    exit;
                }
            } else {
                self::$auth_state = LOGIEVAL_Auth::is_rate_limited() ? 'rate' : 'fail';
            }
            nocache_headers();
        } elseif ( isset( $_POST['logieval_demo_switch'] ) || isset( $_POST['logieval_demo_restart'] ) ) {
            // 1.56.2 : changer de rôle dans la démonstration, ou la recommencer.
            if ( class_exists( 'LOGIEVAL_Demo' ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_lgedemo'] ?? '' ) ), 'logieval_demo_role_' . LOGIEVAL_Auth::current_enseignant_id() ) ) {
                $switch = isset( $_POST['logieval_demo_switch'] );
                $switch ? LOGIEVAL_Demo::switch_role() : LOGIEVAL_Demo::restart();
            }
            if ( ! headers_sent() ) {
                nocache_headers();
                // Changer de rôle garde la page ouverte (accueil ou évaluation) ; recommencer ramène à l'accueil.
                wp_safe_redirect( remove_query_arg( ! empty( $switch ) ? [ 'logieval_logout', 'logieval_demo' ] : [ 'logieval_logout', 'logieval_eval', 'logieval_demo' ], add_query_arg( [] ) ), 303 );
                exit;
            }
        } elseif ( isset( $_POST['logieval_demo_start'] ) && class_exists( 'LOGIEVAL_Demo' ) && ( LOGIEVAL_Demo::enabled() || LOGIEVAL_Auth::linked_enseignant_id() > 0 ) ) {
            // 1.53.19 : mode démonstration : un espace d'essai par visiteur, sans identifiant.
            // 1.56.2 : aussi pour l'enseignant reconnu par son compte LogiOne, depuis son accueil LogiEval.
            $profil  = sanitize_key( wp_unslash( $_POST['logieval_demo_profil'] ?? '' ) );
            $prenom  = sanitize_text_field( wp_unslash( $_POST['logieval_demo_prenom'] ?? '' ) );
            $account = LOGIEVAL_Auth::linked_enseignant_id() > 0 && ! LOGIEVAL_Demo::current_sandbox();
            if ( $account && '' === $prenom ) {
                $real   = LOGIEVAL_Database::get_row( LOGIEVAL_Database::t( 'enseignants' ), [ 'id' => LOGIEVAL_Auth::linked_enseignant_id() ] );
                $prenom = $real ? (string) $real['prenom'] : '';
            }
            if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_lgedemo'] ?? '' ) ), 'logieval_demo_start' ) && LOGIEVAL_Demo::start( $profil, $prenom, $account ) ) {
                self::$auth_state = 'ok';
                if ( ! headers_sent() ) {
                    nocache_headers();
                    wp_safe_redirect( remove_query_arg( [ 'logieval_logout', 'logieval_eval', 'logieval_demo' ], add_query_arg( [] ) ), 303 );
                    exit;
                }
            } else {
                self::$auth_state = 'demo_fail';
            }
            nocache_headers();
        } elseif ( isset( $_GET['logieval_logout'] ) ) {
            $demo_sb = class_exists( 'LOGIEVAL_Demo' ) ? LOGIEVAL_Demo::current_sandbox() : null;
            LOGIEVAL_Auth::logout();
            if ( $demo_sb ) LOGIEVAL_Demo::delete_sandbox( (int) $demo_sb['classe_id'] ); // « Quitter la démonstration » : l'essai est effacé
            if ( $demo_sb && LOGIEVAL_Auth::linked_enseignant_id() > 0 && ! headers_sent() ) {
                // 1.56.2 : l'enseignant reconnu par son compte revient directement à son accueil.
                nocache_headers();
                wp_safe_redirect( remove_query_arg( [ 'logieval_logout', 'logieval_eval' ], add_query_arg( [] ) ), 303 );
                exit;
            }
            self::$auth_state = 'logout';
            nocache_headers();
        }
    }

    /* Nonce bound to the LogiEval teacher (WordPress nonces of logged-out visitors are
       identical for everyone, so they gave no CSRF protection on their own). */
    private static function nonce_action(): string {
        return 'logieval_public_' . LOGIEVAL_Auth::current_enseignant_id();
    }

    public static function create_nonce(): string {
        return wp_create_nonce( self::nonce_action() );
    }

    private static function verify_nonce( string $nonce ): bool {
        return (bool) wp_verify_nonce( $nonce, self::nonce_action() );
    }

    /** « dans 4 jours », « aujourd'hui », « en retard de 2 jours ». */
    private static function days_label( string $date ): string {
        $today = new DateTime( current_time( 'Y-m-d' ) );
        $due   = DateTime::createFromFormat( '!Y-m-d', $date );
        if ( ! $due ) return '';
        $d = (int) $today->diff( $due )->format( '%r%a' );
        if ( $d === 0 ) return "aujourd'hui";
        if ( $d === 1 ) return 'demain';
        if ( $d > 1 ) return "dans {$d} jours";
        return $d === -1 ? 'en retard d’un jour' : 'en retard de ' . abs( $d ) . ' jours';
    }

    private static function days_left( string $date ): int {
        $today = new DateTime( current_time( 'Y-m-d' ) );
        $due   = DateTime::createFromFormat( '!Y-m-d', $date );
        return $due ? (int) $today->diff( $due )->format( '%r%a' ) : 0;
    }

    private static function valid_date( string $date ): bool {
        $d = DateTime::createFromFormat( 'Y-m-d', $date );
        return $d && $d->format( 'Y-m-d' ) === $date;
    }

    /** Vrai quand LogiEval est ouvert dans le portail LogiOne. */
    private static function in_logione(): bool {
        return class_exists('LogiPilot_Portal') && method_exists('LogiPilot_Portal', 'current_tool') && LogiPilot_Portal::current_tool() !== '';
    }

    private static function portal_url(): string {
        if ( self::in_logione() ) {
            return get_permalink() ?: home_url('/'); // adresse du portail, outil LogiEval ouvert
        }
        $page_id = (int) get_option('logieval_login_page', 0);
        $url = $page_id ? get_permalink($page_id) : get_permalink();
        return $url ?: home_url('/');
    }

    /** Lien vers une vue de LogiEval sur la page courante (page LogiEval, ou portail LogiOne avec l'outil ouvert). */
    private static function page_link( array $args ): string {
        return add_query_arg( $args, self::portal_url() );
    }

    private static function logout_url(): string {
        return add_query_arg('logieval_logout', 1, self::portal_url());
    }

    /* ── Bandeau LogiOne : anthracite, pleine largeur ──────────────── */
    private static function hero_art(): string {
        return '<svg class="lge-iso" viewBox="24 -60 252 290" aria-hidden="true" focusable="false"><g class="c" style="--i:0"><polygon class="t" points="150.0,86.0 189.84,109.0 150.0,132.0 110.16,109.0"/><polygon class="l" points="110.16,109.0 150.0,132.0 150.0,178.0 110.16,155.0"/><polygon class="r" points="189.84,109.0 150.0,132.0 150.0,178.0 189.84,155.0"/></g><g class="c" style="--i:6"><polygon class="t" points="150.0,40.0 189.84,63.0 150.0,86.0 110.16,63.0"/><polygon class="l" points="110.16,63.0 150.0,86.0 150.0,132.0 110.16,109.0"/><polygon class="r" points="189.84,63.0 150.0,86.0 150.0,132.0 189.84,109.0"/></g><g class="c mark" style="--i:9"><polygon class="t" points="150.0,-6.0 189.84,17.0 150.0,40.0 110.16,17.0"/><polygon class="l" points="110.16,17.0 150.0,40.0 150.0,86.0 110.16,63.0"/><polygon class="r" points="189.84,17.0 150.0,40.0 150.0,86.0 189.84,63.0"/></g><g class="c" style="--i:1"><polygon class="t" points="189.84,109.0 229.67,132.0 189.84,155.0 150.0,132.0"/><polygon class="l" points="150.0,132.0 189.84,155.0 189.84,201.0 150.0,178.0"/><polygon class="r" points="229.67,132.0 189.84,155.0 189.84,201.0 229.67,178.0"/></g><g class="c" style="--i:2"><polygon class="t" points="110.16,109.0 150.0,132.0 110.16,155.0 70.33,132.0"/><polygon class="l" points="70.33,132.0 110.16,155.0 110.16,201.0 70.33,178.0"/><polygon class="r" points="150.0,132.0 110.16,155.0 110.16,201.0 150.0,178.0"/></g><g class="c" style="--i:7"><polygon class="t" points="189.84,63.0 229.67,86.0 189.84,109.0 150.0,86.0"/><polygon class="l" points="150.0,86.0 189.84,109.0 189.84,155.0 150.0,132.0"/><polygon class="r" points="229.67,86.0 189.84,109.0 189.84,155.0 229.67,132.0"/></g><g class="c" style="--i:8"><polygon class="t" points="110.16,63.0 150.0,86.0 110.16,109.0 70.33,86.0"/><polygon class="l" points="70.33,86.0 110.16,109.0 110.16,155.0 70.33,132.0"/><polygon class="r" points="150.0,86.0 110.16,109.0 110.16,155.0 150.0,132.0"/></g><g class="c" style="--i:3"><polygon class="t" points="229.67,132.0 269.51,155.0 229.67,178.0 189.84,155.0"/><polygon class="l" points="189.84,155.0 229.67,178.0 229.67,224.0 189.84,201.0"/><polygon class="r" points="269.51,155.0 229.67,178.0 229.67,224.0 269.51,201.0"/></g><g class="c" style="--i:4"><polygon class="t" points="150.0,132.0 189.84,155.0 150.0,178.0 110.16,155.0"/><polygon class="l" points="110.16,155.0 150.0,178.0 150.0,224.0 110.16,201.0"/><polygon class="r" points="189.84,155.0 150.0,178.0 150.0,224.0 189.84,201.0"/></g><g class="c" style="--i:5"><polygon class="t" points="70.33,132.0 110.16,155.0 70.33,178.0 30.49,155.0"/><polygon class="l" points="30.49,155.0 70.33,178.0 70.33,224.0 30.49,201.0"/><polygon class="r" points="110.16,155.0 70.33,178.0 70.33,224.0 110.16,201.0"/></g><g class="c star" style="--i:10"><polygon points="150.00,-54.00 155.00,-40.88 169.02,-40.18 158.08,-31.37 161.76,-17.82 150.00,-25.50 138.24,-17.82 141.92,-31.37 130.98,-40.18 145.00,-40.88" fill="#f5c400"/></g></svg>';
    }

    /**
     * $o : title, kicker, lead (texte), meta (HTML déjà échappé), back (bool),
     *      actions (HTML déjà échappé), user (tableau enseignant ou null), art (bool)
     */
    private static function hero( array $o ): string {
        $user = $o['user'] ?? null;
        $h  = '<header class="lge-hero">';
        $h .= '<div class="lge-hero-top">';
        $h .= '<a class="lge-brand" href="' . esc_url(self::portal_url()) . '"><img class="lge-logo" src="' . esc_url(LOGIEVAL_URL . 'assets/logieval-logo-blanc.svg') . '" alt="LogiEval by LogiProf" width="300" height="80" decoding="async"></a>';
        // 1.53.12 : bouton « Aide » → guide PDF de l'enseignant
        $help = '<a class="lge-help" href="' . esc_url( LOGIEVAL_Mailer::guide_url() ) . '" target="_blank" rel="noopener" title="Guide de l’enseignant (PDF)" style="display:inline-flex;align-items:center;gap:6px;background:#f5c400;color:#313a45 !important;font-weight:700;border-radius:999px;padding:5px 12px;text-decoration:none"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="12" cy="12" r="9.5" fill="none" stroke="currentColor" stroke-width="2.2"/><path d="M9.5 9.3a2.6 2.6 0 0 1 5 .9c0 1.8-2.5 2.2-2.5 3.8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/><circle cx="12" cy="17.2" r="1.3" fill="currentColor"/></svg>Aide</a>';
        if ( $user ) { $help .= self::tutorial_button(); } // seulement quand le bandeau affiche les boutons
        if ( $user && LOGIEVAL_Auth::is_linked() ) {
            $h .= '<div class="lge-user"><span>' . esc_html(trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''))) . ' · reconnu par votre compte</span>' . $help . '</div>';
        } elseif ( $user ) {
            $h .= '<div class="lge-user"><span>Identifiant <code>' . esc_html($user['identifiant_unique']) . '</code></span>'
                . $help . '<a href="' . esc_url(self::logout_url()) . '">Se déconnecter</a></div>';
        }
        $h .= '</div>';
        if ( ! empty($o['back']) || ! empty($o['actions']) ) {
            $h .= '<div class="lge-toolbar">';
            if ( ! empty($o['back']) ) {
                $h .= '<a class="lge-back" href="' . esc_url(self::portal_url()) . '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>Retour au portail</a>';
            }
            $h .= ! empty($o['actions']) ? '<div class="lge-actions">' . $o['actions'] . '</div>' : '';
            $h .= '</div>';
        }
        $h .= '<div class="lge-hero-main' . ( ! empty($o['art']) ? ' has-art' : '' ) . '"><div class="lge-hero-text">';
        $h .= ! empty($o['kicker']) ? '<p class="lge-kicker">' . esc_html($o['kicker']) . '</p>' : '';
        $h .= '<h2 class="lge-hello">' . esc_html($o['title'] ?? '') . '</h2>';
        $h .= ! empty($o['lead']) ? '<p class="lge-lead">' . esc_html($o['lead']) . '</p>' : '';
        $h .= $o['meta'] ?? '';
        $h .= '</div>';
        $h .= ! empty($o['art']) ? '<div class="lge-art">' . self::hero_art() . '</div>' : '';
        $h .= '</div></header>';
        return $h;
    }

    const APP_OPTION = 'logieval_app_mode';

    /** Mode application activé (par défaut : oui). */
    public static function app_mode(): bool {
        return '0' !== (string) get_option( self::APP_OPTION, '1' );
    }

    public static function app_template( $template ) {
        if ( ! self::app_mode() || is_admin() || ! is_singular() ) return $template;
        $post = get_queried_object();
        if ( ! $post instanceof WP_Post || ! has_shortcode( (string) $post->post_content, 'logieval_login' ) || post_password_required( $post ) ) return $template;
        return LOGIEVAL_PATH . 'public/app-template.php';
    }

    public static function manifest_url(): string {
        return add_query_arg( 'logieval_manifest', 1, get_permalink() ?: home_url( '/' ) );
    }

    private static function send_manifest(): void {
        $start = remove_query_arg( 'logieval_manifest', ( is_ssl() ? 'https://' : 'http://' ) . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) . sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
        nocache_headers();
        header( 'Content-Type: application/manifest+json; charset=utf-8' );
        echo wp_json_encode( array(
            'name'             => 'LogiEval',
            'short_name'       => 'LogiEval',
            'description'      => 'Évaluation de la posture professionnelle',
            'start_url'        => esc_url_raw( $start ),
            'scope'            => esc_url_raw( strtok( $start, '?' ) ),
            'display'          => 'standalone',
            'background_color' => '#313A45',
            'theme_color'      => '#313A45',
            'lang'             => 'fr',
            'icons'            => array(
                array( 'src' => LOGIEVAL_URL . 'assets/logieval-app-icon-192.png', 'sizes' => '192x192', 'type' => 'image/png' ),
                array( 'src' => LOGIEVAL_URL . 'assets/logieval-app-icon.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable' ),
            ),
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        exit;
    }

    public function maybe_handle_direct_document(): void {
        if (is_admin()) return;
        if ( isset( $_GET['logieval_manifest'] ) ) {
            self::send_manifest();
        }
        if (isset($_GET['logieval_print'])) {
            $this->handle_print();
        }
        if (isset($_GET['logieval_export'])) {
            $this->handle_front_export();
        }
    }

    /* Assets are only loaded on pages that use LogiEval (they used to be added to every page of the site). */
    public static function register_assets(): void {
        wp_register_style( 'logieval-public', LOGIEVAL_URL.'public/css/public.css', [], LOGIEVAL_VERSION . '-' . LOGIPILOT_VERSION );
        wp_register_script( 'logieval-public', LOGIEVAL_URL.'public/js/public.js', ['jquery'], LOGIEVAL_VERSION, true );
    }

    public function enqueue_assets(): void {
        if ( self::page_uses_logieval() ) {
            self::load_assets();
        }
    }

    private static function page_uses_logieval(): bool {
        if ( isset( $_GET['logieval_eval'] ) || isset( $_GET['logieval_new_eval'] ) ) return true;
        $post = get_post();
        if ( $post && has_shortcode( (string) $post->post_content, 'logieval_login' ) ) return true;
        $page_id = (int) get_option( 'logieval_login_page', 0 );
        return $page_id && is_page( $page_id );
    }

    private static function load_assets(): void {
        static $done = false;
        if ( $done ) return;
        $done = true;
        wp_enqueue_style( 'logieval-public' );
        wp_enqueue_script( 'logieval-public' );
        wp_localize_script( 'logieval-public', 'logievalPublic', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => self::create_nonce(),
        ]);
    }

    public function handle_print(): void {
        $eval_id  = intval($_GET['eval_id'] ?? 0);
        $eleve_id = intval($_GET['eleve_id'] ?? 0);
        $print_mode = sanitize_key(wp_unslash($_GET['print_mode'] ?? ''));
        if (!in_array($print_mode, ['', 'students'], true)) $print_mode = '';
        if (!$eval_id) wp_die('Évaluation manquante.');
        $has_report_key = $this->valid_report_key($eval_id);
        if ($has_report_key) {
            $eleve_id = 0;
            $print_mode = '';
        }
        if (!$has_report_key) {
            $nonce = sanitize_text_field(wp_unslash($_GET['nonce'] ?? ''));
            if (!self::verify_nonce($nonce)) {
                wp_die('Lien expiré. Rechargez la page et réessayez.');
            }
            if (!LOGIEVAL_Auth::is_logged_in() && !current_user_can( 'lp_eval_admin' )) {
                wp_die('Session expirée. Veuillez vous reconnecter.');
            }
        } elseif (!LOGIEVAL_Auth::is_logged_in() && !current_user_can( 'lp_eval_admin' )) {
            wp_die('Connectez-vous avec votre identifiant enseignant pour ouvrir ce rapport.');
        }
        // Lien du rapport envoyé par e-mail : enseignants de l'évaluation ; sinon : maître de classe seulement.
        $allowed = $has_report_key ? $this->current_teacher_can_access_eval($eval_id) : $this->current_teacher_can_see_results($eval_id);
        if (!$allowed) {
            wp_die('Accès refusé : l’impression des résultats est réservée au maître de classe.');
        }
        if (!$has_report_key && $eleve_id === 0 && $this->current_teacher_can_see_results($eval_id)) {
            self::suivi_mark($eval_id, $print_mode === 'students' ? 'students' : 'class'); // 1.56.48 : suivi des impressions
        }
        $this->render_print_document($eval_id, $eleve_id, $print_mode);
    }

    public function handle_front_export(): void {
        $nonce = sanitize_text_field(wp_unslash($_GET['nonce'] ?? ''));
        if (!self::verify_nonce($nonce)) {
            wp_die('Lien expiré. Rechargez la page et réessayez.');
        }
        if (!LOGIEVAL_Auth::is_logged_in() && !current_user_can( 'lp_eval_admin' )) {
            wp_die('Session expirée. Veuillez vous reconnecter.');
        }
        $eval_id  = intval($_GET['eval_id'] ?? 0);
        $eleve_id = intval($_GET['eleve_id'] ?? 0);
        if (!$eval_id || !$this->current_teacher_can_see_results($eval_id)) {
            wp_die('Accès refusé : l’export des résultats est réservé au maître de classe.');
        }
        if ($eleve_id === 0) self::suivi_mark($eval_id, 'students', 'Word'); // 1.56.48
        LOGIEVAL_Exporter::export_word($eval_id, $eleve_id);
    }

    /**
     * Notes, absences et export de toute la classe : réservés au maître de classe (et à l'administrateur).
     * Les autres enseignants de l'évaluation ne voient que leurs propres réponses.
     */
    /* ------------------------------------------------------------------
     * 1.56.48 : suivi des évaluations clôturées (maître de classe) —
     * détail de classe imprimé, fiches élèves imprimées / exportées, rapport envoyé aux enseignants.
     * Option « logieval_suivi » : [eval_id => [clé => ['at' => horodatage, 'by' => nom, 'info' => texte, 'manual' => bool]]].
     * ------------------------------------------------------------------ */
    const SUIVI = [
        'class'    => ['🖨', 'Détail classe'],
        'students' => ['📄', 'Fiches élèves'],
        'mail'     => ['✉', 'Envoyé aux enseignants'],
    ];

    public static function suivi_all(): array {
        $s = get_option('logieval_suivi', []);
        return is_array($s) ? $s : [];
    }

    public static function suivi_mark( int $eval_id, string $key, string $info = '', bool $manual = false ): void {
        if (!$eval_id || !isset(self::SUIVI[$key])) return;
        $all = self::suivi_all();
        $ens = LOGIEVAL_Database::get_row(LOGIEVAL_Database::t('enseignants'), ['id' => (int) LOGIEVAL_Auth::current_enseignant_id()]);
        $all[$eval_id][$key] = [
            'at'     => current_time('timestamp'),
            'by'     => $ens ? trim($ens['prenom'] . ' ' . $ens['nom']) : '',
            'info'   => $info,
            'manual' => $manual,
        ];
        update_option('logieval_suivi', $all, false);
    }

    public static function suivi_unmark( int $eval_id, string $key ): void {
        $all = self::suivi_all();
        unset($all[$eval_id][$key]);
        if (empty($all[$eval_id])) unset($all[$eval_id]);
        update_option('logieval_suivi', $all, false);
    }

    private static function suivi_chips( int $eval_id ): string {
        $s = self::suivi_all()[$eval_id] ?? [];
        $h = '<div class="lge-suivi">';
        foreach (self::SUIVI as $k => $def) {
            $done = isset($s[$k]);
            $tip  = $done
                ? ($s[$k]['manual'] ? 'Marqué comme fait' : ($k === 'mail' ? 'Envoyé' : 'Ouvert pour impression')) . ' le ' . date_i18n('d.m.Y à H:i', (int) $s[$k]['at']) . ($s[$k]['info'] ? ' · ' . $s[$k]['info'] : '') . ($s[$k]['by'] ? ' · ' . $s[$k]['by'] : '') . '. Cliquer pour annuler.'
                : 'Pas encore fait. Cliquer pour le marquer comme fait (par exemple si vous l’avez fait autrement).';
            $h .= '<form method="post" class="lge-suivi-form">' . wp_nonce_field('logieval_suivi_' . $eval_id, '_wpnonce', true, false)
                . '<input type="hidden" name="logieval_suivi_eval" value="' . (int) $eval_id . '"><input type="hidden" name="logieval_suivi_key" value="' . esc_attr($k) . '">'
                . '<button type="submit" class="lge-suivi-chip ' . ($done ? 'is-done' : 'is-todo') . '" title="' . esc_attr($tip) . '">'
                . ($done ? '✓ ' : $def[0] . ' ') . esc_html($def[1]) . ($done ? ' <small>' . esc_html(date_i18n('d.m', (int) $s[$k]['at'])) . '</small>' : '')
                . '</button></form>';
        }
        return $h . '</div>';
    }

    private static function suivi_complete( int $eval_id ): bool {
        $s = self::suivi_all()[$eval_id] ?? [];
        return count(array_intersect_key($s, self::SUIVI)) === count(self::SUIVI);
    }

    private function current_teacher_can_see_results( int $eval_id, int $ens_id = 0 ): bool {
        if ( current_user_can( 'lp_eval_admin' ) && ! LOGIEVAL_Auth::current_enseignant_id() ) return true;
        if ( ! $ens_id ) $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        if ( ! $eval_id || ! $ens_id ) return current_user_can( 'lp_eval_admin' );
        $eval = LOGIEVAL_Database::get_row( LOGIEVAL_Database::t('evaluations'), ['id' => $eval_id] );
        return $eval && ( LOGIEVAL_Auth::is_maitre( $ens_id, (int) $eval['classe_id'] ) || current_user_can( 'lp_eval_admin' ) );
    }

    private function current_teacher_can_access_eval( int $eval_id, int $ens_id = 0 ): bool {
        if ( current_user_can( 'lp_eval_admin' ) ) return true;
        if ( ! $ens_id ) $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        if ( ! $eval_id || ! $ens_id ) return false;
        $t = LOGIEVAL_Database::tables();
        $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id' => $eval_id]);
        if ( ! $eval ) return false;
        if ( LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id']) ) return true;
        return (bool) LOGIEVAL_Database::get_row($t['eval_enseignant'], [
            'evaluation_id' => $eval_id,
            'enseignant_id' => $ens_id,
        ]);
    }

    /**
     * Votes qui comptent dans les décomptes affichés : enseignants encore attribués à l'évaluation,
     * hors objectifs qu'ils ont marqués « non évaluable » (leurs réponses y sont gardées mais mises de côté).
     */
    private static function counted_votes_sql( string $alias = 'r' ): string {
        $t = LOGIEVAL_Database::tables();
        // 1.53.7 : une évaluation clôturée ne compte que les enseignants qui ont terminé (comme le calcul des notes) :
        // les votes d'un enseignant resté « en cours » ne s'affichent plus dans les décomptes.
        return " AND {$alias}.enseignant_id IN (SELECT ee_c.enseignant_id FROM {$t['eval_enseignant']} ee_c WHERE ee_c.evaluation_id={$alias}.evaluation_id"
             . " AND (ee_c.statut='termine' OR NOT EXISTS (SELECT 1 FROM {$t['evaluations']} ev_c WHERE ev_c.id=ee_c.evaluation_id AND ev_c.statut='cloturee')))"
             . " AND NOT EXISTS (SELECT 1 FROM {$t['non_evaluables']} ne_c INNER JOIN {$t['sous_criteres']} sc_c ON sc_c.objectif_id=ne_c.objectif_id"
             . " WHERE ne_c.evaluation_id={$alias}.evaluation_id AND ne_c.enseignant_id={$alias}.enseignant_id AND ne_c.eleve_id={$alias}.eleve_id AND sc_c.id={$alias}.sous_critere_id)";
    }

    private function filter_active_class_enseignants( array $enseignant_ids, int $classe_id ): array {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $enseignant_ids))));
        if (empty($ids) || !$classe_id) return [];

        $t = LOGIEVAL_Database::tables();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $params = array_merge([$classe_id], $ids);
        $active = $wpdb->get_col($wpdb->prepare(
            "SELECT e.id
             FROM {$t['enseignants']} e
             INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
             WHERE ce.classe_id=%d AND e.actif=1 AND e.id IN ($placeholders)",
            ...$params
        )) ?: [];

        return array_values(array_map('intval', $active));
    }

    private function validate_teacher_write_context( int $eval_id, int $ens_id, int $eleve_id = 0, int $sc_id = 0 ): array {
        $t = LOGIEVAL_Database::tables();
        $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id' => $eval_id]);
        if ( ! $eval || $eval['statut'] === 'cloturee' ) {
            return ['ok' => false, 'message' => "Évaluation clôturée ou introuvable."];
        }
        $assignment = LOGIEVAL_Database::get_row($t['eval_enseignant'], ['evaluation_id' => $eval_id, 'enseignant_id' => $ens_id]);
        if ( ! $assignment ) {
            return ['ok' => false, 'message' => "Vous n'êtes pas attribué à cette évaluation."];
        }
        if ( ($assignment['statut'] ?? '') === 'termine' ) {
            return ['ok' => false, 'message' => "Votre évaluation est déjà marquée comme terminée. Réouvrez-la avant de modifier vos réponses."];
        }
        if ( $eleve_id ) {
            $eleve = LOGIEVAL_Database::get_row($t['eleves'], ['id' => $eleve_id]);
            if ( ! $eleve || (int)$eleve['classe_id'] !== (int)$eval['classe_id'] ) {
                return ['ok' => false, 'message' => "Élève non lié à cette évaluation."];
            }
        }
        $sc = null;
        $obj = null;
        if ( $sc_id ) {
            $sc = LOGIEVAL_Database::get_row($t['sous_criteres'], ['id' => $sc_id]);
            $obj = $sc ? LOGIEVAL_Database::get_row($t['objectifs'], ['id' => $sc['objectif_id']]) : null;
            $demo_ok = $obj && class_exists('LOGIEVAL_Demo') && LOGIEVAL_Demo::is_demo_eval($eval) && in_array((int)$obj['id'], LOGIEVAL_Demo::objective_ids_for_eval($eval), true);
            if ( ! $sc || ! $obj || ( empty($obj['actif']) && ! $demo_ok ) ) {
                return ['ok' => false, 'message' => "Critère introuvable."];
            }
            if ( ! empty($obj['maitre_seulement']) && ! LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id']) ) {
                return ['ok' => false, 'message' => "Réservé au maître de classe."];
            }
        }
        return ['ok' => true, 'eval' => $eval, 'sc' => $sc, 'obj' => $obj];
    }

    private function print_url( int $eval_id, int $eleve_id = 0, string $print_mode = '' ): string {
        $page_id = (int) get_option('logieval_login_page', 0);
        $base = $page_id ? get_permalink($page_id) : home_url('/');
        $args = [
            'logieval_print' => 1,
            'eval_id' => $eval_id,
            'nonce' => self::create_nonce(),
        ];
        if ($eleve_id > 0) $args['eleve_id'] = $eleve_id;
        if ($print_mode !== '') $args['print_mode'] = $print_mode;
        return add_query_arg($args, $base);
    }

    private function class_report_email_url( int $eval_id ): string {
        $page_id = (int) get_option('logieval_login_page', 0);
        $base = $page_id ? get_permalink($page_id) : home_url('/');
        $key = wp_generate_password(32, false, false);
        set_transient('logieval_class_report_key_'.$eval_id, $key, 7 * DAY_IN_SECONDS);
        return add_query_arg([
            'logieval_print' => 1,
            'eval_id' => $eval_id,
            'report_key' => $key,
        ], $base);
    }

    private function valid_report_key( int $eval_id ): bool {
        $key = sanitize_text_field(wp_unslash($_GET['report_key'] ?? ''));
        if (!$eval_id || $key === '') return false;
        $saved = (string) get_transient('logieval_class_report_key_'.$eval_id);
        if ($saved === '' || !hash_equals($saved, $key)) return false;
        $eval = LOGIEVAL_Database::get_row(LOGIEVAL_Database::t('evaluations'), ['id'=>$eval_id]);
        return $eval && $eval['statut'] === 'cloturee';
    }

    private function export_url( int $eval_id, int $eleve_id = 0 ): string {
        $page_id = (int) get_option('logieval_login_page', 0);
        $base = $page_id ? get_permalink($page_id) : home_url('/');
        $args = [
            'logieval_export' => 1,
            'eval_id' => $eval_id,
            'nonce' => self::create_nonce(),
        ];
        if ($eleve_id > 0) $args['eleve_id'] = $eleve_id;
        return add_query_arg($args, $base);
    }

    /* ── 1.53.5 : barre « Administration LogiEval » pour l'administration, dans LogiOne et sur la page LogiEval ── */
    const ADMIN_SECTIONS = [
        ''             => ['🔑', 'Accès enseignant'],
        'dashboard'    => ['🏠', 'Tableau de bord',  'logieval'],
        'evaluations'  => ['📋', 'Évaluations',      'logieval-evaluations'],
        'classes'      => ['🏫', 'Classes',          'logieval-classes'],
        'eleves'       => ['🎓', 'Élèves',           'logieval-eleves'],
        'enseignants'  => ['👨‍🏫', 'Enseignants et codes', 'logieval-enseignants'],
        'objectifs'    => ['🎯', 'Objectifs',        'logieval-objectifs'],
        'import'       => ['📥', 'Import',           'logieval-import'],
        'settings'     => ['⚙️', 'Réglages',         'logieval-settings'],
    ];

    public function shortcode_login( $atts = [] ): string {
        if ( ! current_user_can( 'lp_eval_admin' ) || isset($_GET['logieval_print']) || isset($_GET['logieval_export']) ) {
            return $this->shortcode_login_inner( $atts );
        }
        $section = sanitize_key( wp_unslash( $_GET['logieval_admin'] ?? '' ) );
        if ( ! isset( self::ADMIN_SECTIONS[ $section ] ) ) $section = '';
        $here = remove_query_arg( ['logieval_admin','logieval_eval','logieval_new_eval','logieval_logout'], wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
        $nav  = '<nav class="lge-adminbar" aria-label="Administration LogiEval"><span class="lge-adminbar-title">Administration</span>';
        foreach ( self::ADMIN_SECTIONS as $key => $def ) {
            $url  = $key === '' ? $here : add_query_arg( 'logieval_admin', $key, $here );
            $nav .= '<a href="' . esc_url( $url ) . '"' . ( $key === $section ? ' aria-current="page" class="is-on"' : '' ) . '><span aria-hidden="true">' . $def[0] . '</span> ' . esc_html( $def[1] ) . '</a>';
        }
        $nav .= '</nav>';
        $css = '<style>.lge-adminbar{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:0 0 16px;padding:10px 12px;background:#ecfeff;border:1px solid #a5f3fc;border-radius:10px;font-size:14px}'
             . '.lge-adminbar-title{font-weight:700;color:#155e75;margin-right:6px}'
             . '.lge-adminbar a{padding:6px 10px;border-radius:7px;text-decoration:none;color:#0e7490;background:#fff;border:1px solid #cffafe;line-height:1.2}'
             . '.lge-adminbar a:hover{border-color:#0e7490}.lge-adminbar a.is-on{background:#0e7490;color:#fff;border-color:#0e7490}'
             . '.lge-adminframe{width:100%;min-height:720px;border:1px solid #e2e8f0;border-radius:10px;background:#f0f0f1;display:block}'
             . '.lge-adminframe-note{font-size:13px;color:#64748b;margin:6px 0 0}</style>';
        if ( $section === '' ) {
            return $css . $nav . $this->shortcode_login_inner( $atts );
        }
        $src = add_query_arg( ['page' => self::ADMIN_SECTIONS[ $section ][2], 'lp_embed' => 1], admin_url( 'admin.php' ) );
        $full = remove_query_arg( 'lp_embed', $src );
        $js = '<script>(function(){var f=document.getElementById("lge-adminframe");window.addEventListener("message",function(e){'
            . 'if(e.origin!==location.origin||!e.data)return;if(e.data.lgeScrollTo!==undefined){var fr=f.getBoundingClientRect();window.scrollTo({top:Math.max(0,window.scrollY+fr.top+(e.data.lgeScrollTo|0)-window.innerHeight/2),behavior:"smooth"});return;}if(e.data.lgeHeight===undefined)return;var h=Math.max(720,Math.min(60000,(e.data.lgeHeight|0)+20));if(Math.abs((parseFloat(f.style.height)||0)-h)>4)f.style.height=h+"px";});})();</script>';
        return $css . $nav
            . '<iframe id="lge-adminframe" class="lge-adminframe" src="' . esc_url( $src ) . '" title="Administration LogiEval : ' . esc_attr( self::ADMIN_SECTIONS[ $section ][1] ) . '"></iframe>'
            . '<p class="lge-adminframe-note">Même écran que dans l’administration WordPress. <a href="' . esc_url( $full ) . '" target="_blank" rel="noopener">Ouvrir en pleine page ↗</a></p>' . $js;
    }

    private function shortcode_login_inner( $atts = [] ): string {
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        self::load_assets(); // shortcode placed outside the page content (widget, page builder…)
        nocache_headers();
        if (isset($_GET['logieval_print'])) {
            $this->handle_print();
            return '';
        }
        if (isset($_GET['logieval_export'])) {
            $this->handle_front_export();
            return '';
        }
        if ( isset($_POST['logieval_login_submit']) ) {
            $identifier = sanitize_text_field( wp_unslash( $_POST['logieval_identifier'] ?? '' ) );
            // Normalement déjà traité avant l'affichage (maybe_handle_auth) ; sinon (page affichée autrement), ici.
            if ( null === self::$auth_state ) {
                self::$auth_state = LOGIEVAL_Auth::login( $identifier, ! empty( $_POST['logieval_shared'] ) ) ? 'ok' : ( LOGIEVAL_Auth::is_rate_limited() ? 'rate' : 'fail' );
            }
            if ( 'ok' === self::$auth_state ) {
                // Cookie is set — render portal directly without redirect
                // (redirect can lose cookies on some mobile browsers)
                if ( isset($_GET['logieval_eval']) ) {
                    return $this->render_evaluation( intval($_GET['logieval_eval']) );
                }
                return $this->render_portal();
            }
            // Login failed
            if ( 'rate' === self::$auth_state ) {
                $error = '<p class="logieval-error">Trop de tentatives depuis cet appareil. Réessayez dans 15 minutes.</p>';
            } else {
                $identifier_display = esc_html( strtoupper($identifier) );
                $error = '<p class="logieval-error">Identifiant invalide : <code>' . $identifier_display . '</code><br>Vérifiez le code reçu par e-mail (majuscules, tiret inclus).</p>';
            }
        }
        if (isset($_GET['logieval_logout'])) {
            if ( 'logout' !== self::$auth_state ) LOGIEVAL_Auth::logout();
            return $this->render_login_form('<p class="logieval-logout-msg">Vous avez été déconnecté.</p>');
        }
        if ( (LOGIEVAL_Auth::is_logged_in() || current_user_can( 'lp_eval_admin' )) && isset($_GET['logieval_eval']) )
            return $this->render_evaluation( intval($_GET['logieval_eval']) );
        if ( LOGIEVAL_Auth::is_logged_in() && isset($_GET['logieval_new_eval']) )
            return $this->render_new_evaluation_form();
        if ( LOGIEVAL_Auth::is_logged_in() ) return $this->render_portal();
        return $this->render_login_form($error ?? '');
    }

    /** 1.53.19 : carte « Essayer LogiEval » sur l'écran de connexion (mode démonstration activé). */
    private static function demo_card(): string {
        if ( ! class_exists( 'LOGIEVAL_Demo' ) || ! LOGIEVAL_Demo::enabled() ) return '';
        $err = 'demo_fail' === self::$auth_state ? '<p class="logieval-error">La démonstration n’a pas pu démarrer. Rechargez la page et réessayez.</p>' : '';
        $action = esc_url( remove_query_arg( [ 'logieval_logout', 'logieval_eval' ], wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) );
        $nonce  = wp_create_nonce( 'logieval_demo_start' );
        ob_start(); ?>
        <div class="logieval-login-card lge-demo-card">
            <span class="lge-demo-kicker">Démonstration</span>
            <h3>Essayer LogiEval sans identifiant</h3>
            <p class="lge-demo-lead">Vous recevez votre propre classe fictive (2 élèves) et une évaluation test avec la vraie grille des objectifs, et 3 collègues fictifs. Vous pouvez changer de rôle pendant l’essai. Rien n’est envoyé, rien ne compte : l’essai est effacé quand vous quittez la démonstration.</p>
            <?= $err ?>
            <form method="post" action="<?= $action ?>" class="lge-demo-form">
                <input type="hidden" name="_lgedemo" value="<?= esc_attr( $nonce ) ?>">
                <input type="hidden" name="logieval_demo_start" value="1">
                <label class="lge-demo-name">Votre prénom <span>(facultatif)</span><input type="text" name="logieval_demo_prenom" maxlength="40" autocomplete="given-name" placeholder="ex. Julie"></label>
                <p class="lge-demo-q">Avec quel profil voulez-vous essayer ?</p>
                <div class="lge-demo-choices">
                    <button type="submit" name="logieval_demo_profil" value="maitre" class="lge-demo-choice"><b>Maître de classe</b><span>Vous suivez vos collègues, arbitrez, clôturez et imprimez les résultats.</span></button>
                    <button type="submit" name="logieval_demo_profil" value="enseignant" class="lge-demo-choice"><b>Enseignant·e</b><span>Vous répondez pour chaque élève, puis marquez votre évaluation comme terminée.</span></button>
                </div>
            </form>
        </div>
        <style>
        .lge-demo-card{border:2px dashed #f5c400;background:#fffbea;margin-top:0}
        .lge-demo-kicker{display:inline-block;background:#f5c400;color:#313a45;font-weight:700;font-size:12px;letter-spacing:.06em;text-transform:uppercase;padding:3px 10px;border-radius:99px}
        .lge-demo-card h3{margin:10px 0 6px}
        .lge-demo-lead{margin:0 0 12px;font-size:14px;line-height:1.5;color:#4a5563}
        .lge-demo-name{display:flex;flex-direction:column;gap:4px;font-weight:600;font-size:14px;margin-bottom:10px}
        .lge-demo-name span{font-weight:400;color:#5b6672}
        .lge-demo-name input{padding:9px 11px;border:1px solid #d9ddd6;border-radius:8px;font-size:15px;max-width:280px}
        .lge-demo-q{margin:4px 0 8px;font-weight:600;font-size:14px}
        .lge-demo-choices{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px}
        .lge-demo-choice{display:flex;flex-direction:column;gap:4px;text-align:left;padding:14px 16px;border:2px solid #313a45;border-radius:12px;background:#fff;color:#313a45 !important;cursor:pointer;font:inherit}
        .lge-demo-choice:hover,.lge-demo-choice:focus{border-color:#067030;background:#f0faf3}
        .lge-demo-choice b{font-size:16px}
        .lge-demo-choice span{font-size:13px;line-height:1.45;color:#4a5563}
        </style>
        <?php return ob_get_clean();
    }

    /**
     * 1.56.2 : carte « Démonstration » sur l'accueil de l'enseignant reconnu par son compte LogiOne :
     * pour présenter LogiEval aux collègues sans toucher à ses vraies classes.
     */
    private static function demo_portal_card(): string {
        if ( ! class_exists( 'LOGIEVAL_Demo' ) || LOGIEVAL_Demo::current_sandbox() || LOGIEVAL_Auth::linked_enseignant_id() <= 0 ) return '';
        $nonce  = wp_create_nonce( 'logieval_demo_start' );
        $action = esc_url( remove_query_arg( [ 'logieval_logout', 'logieval_eval' ], wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) );
        ob_start(); ?>
        <details class="lge-demo-portal">
            <summary><span class="lge-demo-kicker">Démonstration</span> <b>Présenter LogiEval à des collègues</b> <span class="lge-demo-portal-hint">évaluation test, sans toucher à vos vraies classes</span></summary>
            <p class="lge-demo-lead">Vous recevez une classe fictive de 2 élèves et une évaluation test avec la vraie grille de LogiEval (les mêmes objectifs et sous-critères que dans une vraie évaluation). Trois collègues fictifs y participent : Paul a terminé, Marie a commencé, Sophie n’a pas encore commencé. Pendant la démonstration, vous passez d’un rôle à l’autre d’un clic (bandeau jaune). Rien n’est envoyé, rien ne compte ; « Quitter la démonstration » efface l’essai et vous ramène à votre compte.</p>
            <form method="post" action="<?= $action ?>" class="lge-demo-form">
                <input type="hidden" name="_lgedemo" value="<?= esc_attr( $nonce ) ?>">
                <input type="hidden" name="logieval_demo_start" value="1">
                <p class="lge-demo-q">Commencer comme :</p>
                <div class="lge-demo-choices">
                    <button type="submit" name="logieval_demo_profil" value="maitre" class="lge-demo-choice"><b>Maître de classe</b><span>Vous suivez les collègues, voyez les désaccords, arbitrez, clôturez et imprimez les résultats.</span></button>
                    <button type="submit" name="logieval_demo_profil" value="enseignant" class="lge-demo-choice"><b>Enseignant·e sans maîtrise de classe</b><span>Vous répondez pour chaque élève, puis marquez votre évaluation comme terminée.</span></button>
                </div>
            </form>
        </details>
        <style>
        .lge-demo-portal{border:2px dashed #f5c400;background:#fffbea;border-radius:12px;padding:12px 16px;margin:22px 0}
        .lge-demo-portal summary{cursor:pointer;display:flex;flex-wrap:wrap;align-items:center;gap:8px}
        .lge-demo-portal-hint{color:#5b6672;font-size:14px}
        .lge-demo-portal .lge-demo-kicker{display:inline-block;background:#f5c400;color:#313a45;font-weight:700;font-size:12px;letter-spacing:.06em;text-transform:uppercase;padding:3px 10px;border-radius:99px}
        .lge-demo-portal .lge-demo-lead{margin:12px 0;font-size:14px;line-height:1.5;color:#4a5563}
        .lge-demo-portal .lge-demo-q{margin:4px 0 8px;font-weight:600;font-size:14px}
        .lge-demo-portal .lge-demo-choices{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px}
        .lge-demo-portal .lge-demo-choice{display:flex;flex-direction:column;gap:4px;text-align:left;padding:14px 16px;border:2px solid #313a45;border-radius:12px;background:#fff;color:#313a45 !important;cursor:pointer;font:inherit}
        .lge-demo-portal .lge-demo-choice:hover,.lge-demo-portal .lge-demo-choice:focus{border-color:#067030;background:#f0faf3}
        .lge-demo-portal .lge-demo-choice b{font-size:16px}
        .lge-demo-portal .lge-demo-choice span{font-size:13px;line-height:1.45;color:#4a5563}
        </style>
        <?php return ob_get_clean();
    }

    /** 1.53.19 : bandeau du visiteur en démonstration (accueil et évaluation). */
    private static function demo_banner(): string {
        $sb = class_exists( 'LOGIEVAL_Demo' ) ? LOGIEVAL_Demo::current_sandbox() : null;
        if ( ! $sb ) return '';
        $maitre = 'maitre' === $sb['profil'];
        $role   = $maitre ? 'maître de classe' : 'enseignant·e sans maîtrise de classe (Marie Exemple est la maîtresse de classe)';
        $quit   = self::logout_url();
        $nonce  = wp_create_nonce( 'logieval_demo_role_' . LOGIEVAL_Auth::current_enseignant_id() );
        $action = esc_url( remove_query_arg( [ 'logieval_logout', 'logieval_eval' ], wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) );
        return '<div class="lge-demo-banner" role="status"><div class="lge-demo-banner-text"><b>Mode démonstration</b> · Vous êtes <b>' . esc_html( $role ) . '</b>. '
            . 'Classe fictive de 2 élèves, 3 collègues fictifs : Paul a terminé, Marie a commencé, Sophie n’a pas encore commencé. Aucun e-mail n’est envoyé.</div>'
            . '<form method="post" action="' . $action . '" class="lge-demo-banner-actions"><input type="hidden" name="_lgedemo" value="' . esc_attr( $nonce ) . '">'
            . '<button type="submit" name="logieval_demo_switch" value="1" class="lge-demo-switch">⇄ Passer en ' . ( $maitre ? 'enseignant·e (sans maîtrise de classe)' : 'maître de classe' ) . '</button>'
            . '<button type="submit" name="logieval_demo_restart" value="1" class="lge-demo-restart" onclick="return confirm(\'Recommencer la démonstration ? Vos réponses d’essai sont effacées et la classe fictive repart de zéro.\')">↺ Recommencer</button>'
            . '<a href="' . esc_url( $quit ) . '">Quitter la démonstration</a></form></div>'
            . '<style>.lge-demo-banner{background:#fffbea;border:2px dashed #f5c400;border-radius:12px;padding:10px 14px;margin:0 0 16px;font-size:14px;line-height:1.5;color:#313a45;display:flex;flex-wrap:wrap;align-items:center;gap:10px 16px}.lge-demo-banner-text{flex:1 1 380px}.lge-demo-banner-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0}.lge-demo-banner a{color:#067030;font-weight:600}.lge-demo-switch,.lge-demo-restart{font:inherit;font-weight:700;border-radius:999px;padding:6px 14px;cursor:pointer;border:2px solid #313a45;background:#313a45;color:#fff}.lge-demo-restart{background:#fff;color:#313a45}</style>';
    }

    /**
     * 1.53.25 : bouton « Tutoriel vidéo » (si un lien est réglé). La vidéo s'ouvre dans une fenêtre sur le site ;
     * « Ouvrir sur YouTube » reste proposé. La fenêtre et son script ne sont ajoutés qu'une fois par page.
     */
    private static function tutorial_button( string $style = 'pill' ): string {
        $v = LOGIEVAL_Mailer::tutorial_video();
        if ( ! $v ) return '';
        $icon = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><circle cx="12" cy="12" r="10" fill="currentColor" opacity=".18"/><path d="M10 8.2v7.6l6-3.8z" fill="currentColor"/></svg>';
        $attrs = ' data-lge-video="' . esc_attr( $v['src'] ) . '" data-lge-video-type="' . esc_attr( $v['type'] ) . '" data-lge-video-watch="' . esc_attr( $v['watch'] ) . '"';
        $btn = 'link' === $style
            ? '<a href="' . esc_url( $v['watch'] ) . '" class="lge-video-btn lge-video-link"' . $attrs . ' style="font-weight:600">▶️ Tutoriel vidéo</a>'
            : '<a href="' . esc_url( $v['watch'] ) . '" class="lge-video-btn"' . $attrs . ' title="Tutoriel vidéo" style="display:inline-flex;align-items:center;gap:6px;background:#fff;color:#313a45 !important;font-weight:700;border-radius:999px;padding:5px 12px;text-decoration:none">' . $icon . 'Tutoriel vidéo</a>';
        static $modal = false;
        if ( $modal ) return $btn;
        $modal = true;
        return $btn . '<dialog class="lge-video-dlg" aria-label="Tutoriel vidéo LogiEval"><div class="lge-video-head"><strong>Tutoriel vidéo · LogiEval</strong><span><a class="lge-video-yt" href="#" target="_blank" rel="noopener">Ouvrir sur YouTube ↗</a><button type="button" class="lge-video-close" aria-label="Fermer" autofocus>✕</button></span></div><div class="lge-video-box"></div></dialog>'
            . '<style>.lge-video-dlg{width:min(1100px,94vw);max-width:none;padding:0;border:0;border-radius:14px;background:#1f2730;color:#fff;box-shadow:0 20px 60px rgba(0,0,0,.45)}.lge-video-dlg::backdrop{background:rgba(15,20,26,.75)}.lge-video-head{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 14px;font-size:15px}.lge-video-head span{display:flex;align-items:center;gap:12px}.lge-video-yt{color:#f5c400 !important;font-weight:600;text-decoration:none;font-size:14px}.lge-video-close{background:none;border:0;color:#fff;font-size:20px;line-height:1;cursor:pointer;padding:4px 6px}.lge-video-box{position:relative;aspect-ratio:16/9;background:#000;border-radius:0 0 14px 14px;overflow:hidden}.lge-video-box iframe,.lge-video-box video{position:absolute;inset:0;width:100%;height:100%;border:0}</style>'
            . '<script>(function(){var d=document.querySelector(".lge-video-dlg");if(!d||!d.showModal)return;var box=d.querySelector(".lge-video-box"),yt=d.querySelector(".lge-video-yt");'
            . 'function close(){box.innerHTML="";if(d.open)d.close();}'
            . 'window.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-lge-video]");if(!b)return;e.preventDefault();e.stopPropagation();var src=b.getAttribute("data-lge-video"),type=b.getAttribute("data-lge-video-type");'
            . 'box.innerHTML=type==="file"?\'<video controls autoplay playsinline preload="metadata"></video>\':\'<iframe title="Tutoriel vidéo LogiEval" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>\';'
            . 'box.firstChild.src=src;yt.href=b.getAttribute("data-lge-video-watch");yt.style.display=type==="file"?"none":"";d.showModal();},true);'
            . 'd.querySelector(".lge-video-close").addEventListener("click",close);d.addEventListener("click",function(e){if(e.target===d)close();});d.addEventListener("close",function(){box.innerHTML="";});})();</script>';
    }

    private function render_login_form( string $message = '' ): string {
        $action_url = esc_url(remove_query_arg(['logieval_logout'], wp_unslash($_SERVER['REQUEST_URI'] ?? '')));
        ob_start(); ?>
        <div class="logieval-app logieval-login-wrap">
            <?= self::hero(['title'=>'Accès enseignant', 'kicker'=>'Évaluation de la posture professionnelle', 'lead'=>(is_user_logged_in() && current_user_can('lp_eval_use')) ? 'Votre compte n’est pas encore relié à LogiEval. Saisissez une seule fois votre identifiant reçu par e-mail : la prochaine fois, vous serez reconnu automatiquement.' : 'Saisissez votre identifiant unique reçu par e-mail.', 'art'=>true]) ?>
            <div class="lge-body">
            <div class="logieval-login-card">
                <h3>Se connecter</h3>
                <?= $message ?>
                <form method="post" action="<?=$action_url?>" class="logieval-login-form">
                    <label class="lge-sr" for="logieval-identifier">Identifiant</label>
                    <input type="text" id="logieval-identifier" name="logieval_identifier" value="" placeholder="ex. ENS-A3F7K2C9" class="logieval-input-code" autocomplete="off" autocapitalize="characters" spellcheck="false" autofocus>
                    <button type="submit" name="logieval_login_submit" class="logieval-btn logieval-btn-primary">Se connecter →</button>
                    <label class="logieval-shared"><input type="checkbox" name="logieval_shared" value="1"> Ordinateur partagé (salle des maîtres…) : me déconnecter en fermant le navigateur</label>
                    <p class="logieval-login-help">Pas besoin de compte sur le site : votre identifiant personnel, reçu par e-mail, suffit.<br><a href="<?= esc_url( LOGIEVAL_Mailer::guide_url() ) ?>" target="_blank" rel="noopener">📘 Guide de l’enseignant (PDF)</a></p>
                    <?php if ( LOGIEVAL_Mailer::tutorial_video() ) : ?><p class="logieval-login-help" style="margin-top:4px"><?= self::tutorial_button( 'link' ) ?></p><?php endif; ?>
                </form>
            </div>
            <?= self::demo_card() ?>
            </div>
        </div>
        <?php return ob_get_clean();
    }

    private function render_portal(): string {
        if (isset($_POST['logieval_reopen_eval_id'])) {
            $reopen_eval_id = intval($_POST['logieval_reopen_eval_id']);
            $ens_id_reopen  = LOGIEVAL_Auth::current_enseignant_id();
            if ($reopen_eval_id && $ens_id_reopen
                && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'logieval_reopen_eval_' . $reopen_eval_id)
            ) {
                $t_reopen  = LOGIEVAL_Database::tables();
                $eval_reopen = LOGIEVAL_Database::get_row($t_reopen['evaluations'], ['id' => $reopen_eval_id]);
                if ($eval_reopen && LOGIEVAL_Auth::is_maitre($ens_id_reopen, (int)$eval_reopen['classe_id'])) {
                    LOGIEVAL_Database::update($t_reopen['evaluations'], ['statut' => 'active', 'last_teacher_reminder_sent' => 0], ['id' => $reopen_eval_id]);
                    LOGIEVAL_Calculator::unfreeze_grid($reopen_eval_id);
                    delete_transient('logieval_class_report_key_'.$reopen_eval_id);
                    $reopen_success = true;
                } else {
                    $reopen_error = "Réouverture refusée : vous n'êtes pas maître de cette classe.";
                }
            } else {
                $reopen_error = "Erreur de sécurité. Rechargez la page et réessayez.";
            }
        }

        // 1.56.38 : « J'ai compris » sur une bulle de nouveauté (mémorisé par enseignant, sans toucher aux tables)
        if (isset($_POST['logieval_news_seen'])) {
            $news_id = sanitize_key(wp_unslash($_POST['logieval_news_seen']));
            $ens_id_news = LOGIEVAL_Auth::current_enseignant_id();
            if ($ens_id_news && isset(self::NEWS[$news_id])
                && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'logieval_news_' . $news_id)) {
                $seen = get_option('logieval_news_seen', []);
                if (!is_array($seen)) $seen = [];
                $seen[$news_id] = array_values(array_unique(array_merge(array_map('intval', (array) ($seen[$news_id] ?? [])), [$ens_id_news])));
                update_option('logieval_news_seen', $seen, false);
            }
        }

        // 1.56.39 : corbeille (restaurer / supprimer définitivement), réservée au maître de la classe
        // 1.56.48 : suivi (marquer / annuler à la main) — maître de la classe seulement
        if (isset($_POST['logieval_suivi_eval'], $_POST['logieval_suivi_key'])) {
            $sv_eval = intval($_POST['logieval_suivi_eval']);
            $sv_key  = sanitize_key(wp_unslash($_POST['logieval_suivi_key']));
            if (wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'logieval_suivi_' . $sv_eval)
                && isset(self::SUIVI[$sv_key]) && $this->current_teacher_can_see_results($sv_eval)) {
                if (isset(self::suivi_all()[$sv_eval][$sv_key])) self::suivi_unmark($sv_eval, $sv_key);
                else self::suivi_mark($sv_eval, $sv_key, '', true);
            }
        }

        if (isset($_POST['logieval_trash_action'], $_POST['logieval_trash_id']) && class_exists('LOGIEVAL_Trash')) {
            $trash_id = intval($_POST['logieval_trash_id']);
            $trash_act = sanitize_key(wp_unslash($_POST['logieval_trash_action']));
            $ens_id_tr = LOGIEVAL_Auth::current_enseignant_id();
            if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'logieval_trash_' . $trash_id)) {
                $delete_error = "Erreur de sécurité. Rechargez la page et réessayez.";
            } elseif (!LOGIEVAL_Trash::can_manage($trash_id, (int)$ens_id_tr)) {
                $delete_error = "Action refusée : vous n'êtes pas maître de cette classe.";
            } elseif ($trash_act === 'restore') {
                if (LOGIEVAL_Trash::restore($trash_id)) { $restore_success = true; }
                else { $delete_error = "La restauration n'a pas pu être faite."; }
            } elseif ($trash_act === 'purge') {
                LOGIEVAL_Trash::forget($trash_id);
                $purge_success = true;
            }
        }

        // Handle evaluation deletion (POST form, no JS required)
        if (isset($_POST['logieval_delete_eval_id'])) {
            $del_eval_id = intval($_POST['logieval_delete_eval_id']);
            $ens_id_del  = LOGIEVAL_Auth::current_enseignant_id();
            if ($del_eval_id && $ens_id_del
                && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'logieval_delete_eval_' . $del_eval_id)
            ) {
                $t_del  = LOGIEVAL_Database::tables();
                $eval_del = LOGIEVAL_Database::get_row($t_del['evaluations'], ['id' => $del_eval_id]);
                if ($eval_del && LOGIEVAL_Auth::is_maitre($ens_id_del, (int)$eval_del['classe_id'])) {
                    // 1.56.39 : archivée dans la corbeille du maître de classe avant d'être retirée.
                    if (class_exists('LOGIEVAL_Trash') && LOGIEVAL_Trash::archive_and_delete($del_eval_id, $ens_id_del)) {
                        $delete_success = true;
                    } else {
                        $delete_error = "La suppression n'a pas pu être faite (archivage impossible). Rien n'a été effacé.";
                    }
                } else {
                    $delete_error = "Suppression refusée : vous n'êtes pas maître de cette classe.";
                }
            } else {
                $delete_error = "Erreur de sécurité. Rechargez la page et réessayez.";
            }
        }

        $ens = LOGIEVAL_Auth::current_enseignant();
        $eid = (int)$ens['id'];
        global $wpdb; $t = LOGIEVAL_Database::tables();
        $evals = $wpdb->get_results($wpdb->prepare(
            "SELECT ev.*,cl.nom AS classe_nom,ee.statut AS mon_statut,
                    (SELECT COUNT(*) FROM {$t['eval_enseignant']} ea WHERE ea.evaluation_id=ev.id) AS nb_ens,
                    (SELECT COUNT(*) FROM {$t['eval_enseignant']} eb WHERE eb.evaluation_id=ev.id AND eb.statut='termine') AS nb_done,
                    (SELECT COUNT(DISTINCT ec.enseignant_id) FROM {$t['eval_enseignant']} ec
                       INNER JOIN {$t['reponses']} rc ON rc.evaluation_id=ec.evaluation_id AND rc.enseignant_id=ec.enseignant_id AND rc.vote_set=1
                      WHERE ec.evaluation_id=ev.id AND ec.statut<>'termine') AS nb_started
             FROM {$t['evaluations']} ev
             INNER JOIN {$t['eval_enseignant']} ee ON ee.evaluation_id=ev.id AND ee.enseignant_id=%d
             INNER JOIN {$t['classes']} cl ON cl.id=ev.classe_id
             WHERE ev.statut='active' AND ee.statut!='termine' ORDER BY ev.date_echeance ASC",$eid),ARRAY_A)?:[];
        $history = $wpdb->get_results($wpdb->prepare(
            "SELECT ev.*, cl.nom AS classe_nom, ee.statut AS mon_statut,
                    (SELECT MAX(ee2.date_fin)
                     FROM {$t['eval_enseignant']} ee2
                     WHERE ee2.evaluation_id=ev.id AND ee2.statut='termine') AS date_cloture
             FROM {$t['evaluations']} ev
             INNER JOIN {$t['eval_enseignant']} ee ON ee.evaluation_id=ev.id AND ee.enseignant_id=%d
             INNER JOIN {$t['classes']} cl ON cl.id=ev.classe_id
             WHERE ev.statut='cloturee' OR ee.statut='termine'
             ORDER BY ev.date_echeance DESC, ev.date_creation DESC
             LIMIT 20", $eid
        ), ARRAY_A) ?: [];
        ob_start(); ?>
        <div class="logieval-app logieval-portal-wrap">
            <?= self::hero(['title'=>'Bonjour '.$ens['prenom'], 'lead'=>'Vos évaluations de la posture professionnelle des apprenti·es, au même endroit.', 'user'=>$ens, 'art'=>true]) ?>
            <div class="lge-body">
            <?= self::demo_banner() ?>
            <?php if (!empty($delete_success) || !empty($reopen_success) || !empty($restore_success) || !empty($purge_success)): ?>
            <script>if (window.history && history.replaceState) { history.replaceState(null, '', location.href); }</script>
            <?php endif ?>
            <?php if (!empty($delete_success)): ?>
            <div class="logieval-notice-success">✅ Évaluation supprimée. Elle est gardée dans « Évaluations supprimées » (en bas de « Mes classes ») : vous pouvez la restaurer en cas d'erreur.</div>
            <?php elseif (!empty($restore_success)): ?>
            <div class="logieval-notice-success">✅ Évaluation restaurée, avec toutes les réponses des enseignants.</div>
            <?php elseif (!empty($purge_success)): ?>
            <div class="logieval-notice-success">✅ Évaluation supprimée définitivement.</div>
            <?php elseif (!empty($reopen_success)): ?>
            <div class="logieval-notice-success">✅ Évaluation réouverte avec succès.</div>
            <?php elseif (!empty($delete_error)): ?>
            <div class="logieval-error-banner"><span>⚠ </span><span><?=esc_html($delete_error)?></span></div>
            <?php elseif (!empty($reopen_error)): ?>
            <div class="logieval-error-banner"><span>⚠ </span><span><?=esc_html($reopen_error)?></span></div>
            <?php endif ?>

            <?php
            // Classes dont je suis maître de classe, avec toutes leurs évaluations
            $classes_as_maitre = $wpdb->get_results($wpdb->prepare(
                "SELECT cl.id, cl.nom FROM {$t['classes']} cl
                 INNER JOIN {$t['classe_enseignant']} ce ON ce.classe_id=cl.id
                 WHERE ce.enseignant_id=%d AND ce.est_maitre=1
                 ORDER BY cl.nom", $eid
            ), ARRAY_A) ?: [];
            $classes_as_maitre = LOGIEVAL_Rollover::without_archived($classes_as_maitre); // 1.53.0 : classes archivées masquées
            $maitre_class_ids = array_map('intval', array_column($classes_as_maitre, 'id'));
            $all_maitre_evals = [];
            if ($maitre_class_ids) {
                $placeholders = implode(',', array_fill(0, count($maitre_class_ids), '%d'));
                $all_maitre_evals = $wpdb->get_results($wpdb->prepare(
                    "SELECT ev.*, cl.nom AS classe_nom,
                            COUNT(DISTINCT ee.id)       AS nb_ens,
                            SUM(ee.statut='termine')    AS nb_done,
                            MAX(CASE WHEN ee.statut='termine' THEN ee.date_fin ELSE NULL END) AS date_cloture
                     FROM {$t['evaluations']} ev
                     INNER JOIN {$t['classes']} cl ON cl.id=ev.classe_id
                     LEFT JOIN  {$t['eval_enseignant']} ee ON ee.evaluation_id=ev.id
                     WHERE ev.classe_id IN ($placeholders)
                     GROUP BY ev.id
                     ORDER BY ev.statut ASC, ev.date_echeance DESC",
                    ...$maitre_class_ids
                ), ARRAY_A) ?: [];
            }
            // L'historique ne répète pas ce qui figure déjà dans « Mes classes »
            $history = array_values(array_filter($history, fn($h) => !in_array((int)$h['classe_id'], $maitre_class_ids, true)));
            ?>

            <?= self::news_bubbles($eid, !empty($classes_as_maitre)) ?>

            <h3>À faire</h3>
            <?php if (empty($evals)): ?>
            <div class="lge-all-done">✓ Rien à faire pour le moment : vous avez répondu à toutes vos évaluations.</div>
            <?php else: ?>
            <p class="lge-section-help">Les évaluations où vous devez encore donner vos réponses, la plus urgente en premier.</p>
            <div class="logieval-eval-grid">
            <?php foreach ($evals as $ev):
                $days = self::days_left($ev['date_echeance']);
                $urg  = $days < 0 || $days <= 3 ? 'logieval-card-urgent' : ($days <= 7 ? 'logieval-card-warning' : '');
                $due  = $days < 0 ? 'is-late' : ($days <= 7 ? 'is-soon' : '');
            ?><div class="logieval-eval-card logieval-clickable-card <?=esc_attr($urg)?>" data-href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$ev['id']]))?>">
                <h4><?=esc_html($ev['classe_nom'])?></h4>
                <p class="logieval-semestre"><?=esc_html($ev['semestre'])?></p>
                <p class="lge-due <?=esc_attr($due)?>">À rendre le <?=esc_html(date_i18n('d.m.Y', strtotime($ev['date_echeance'])))?> · <?=esc_html(self::days_label($ev['date_echeance']))?></p>
                <?php $nb_ens = (int)($ev['nb_ens'] ?? 0); $nb_done = (int)($ev['nb_done'] ?? 0); $nb_started = min((int)($ev['nb_started'] ?? 0), max(0, $nb_ens - $nb_done)); if ($nb_ens > 0): // 1.56.34 / 1.56.40 : avancement des collègues ?>
                <div class="lge-team" title="Terminé = l'enseignant a cliqué sur « Marquer terminé »">
                    <span class="lge-team-txt">Terminé par <strong><?=$nb_done?>/<?=$nb_ens?></strong> enseignant<?=$nb_ens>1?'s':''?><?php if ($nb_started): ?><small class="lge-team-started"><?=$nb_started?> en cours de saisie</small><?php endif ?></span>
                    <span class="lge-team-dots" aria-hidden="true"><?php for ($i = 0; $i < $nb_ens; $i++): ?><i class="<?=$i < $nb_done ? 'is-done' : ($i < $nb_done + $nb_started ? 'is-started' : '')?>"></i><?php endfor ?></span>
                </div>
                <?php endif ?>
                <a href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$ev['id']]))?>" class="logieval-btn logieval-btn-primary">Évaluer →</a>
            </div><?php endforeach ?></div>
            <?php endif ?>

            <?php if (!empty($classes_as_maitre)): ?>
            <div class="logieval-maitre-section lge-classes">
                <div class="logieval-maitre-header">
                    <h3>Mes classes</h3>
                    <a href="<?=esc_url(self::page_link(['logieval_new_eval'=>1]))?>" class="logieval-btn logieval-btn-create">+ Nouvelle évaluation</a>
                </div>
                <p class="lge-section-help">Vous êtes maître de classe de <?=esc_html(implode(', ', array_column($classes_as_maitre, 'nom')))?>. Suivez ici l'avancement des collègues, imprimez et gérez les évaluations.</p>
                <?php if (empty($all_maitre_evals)): ?>
                <p class="logieval-empty">Aucune évaluation pour vos classes. Commencez par « Nouvelle évaluation ».</p>
                <?php else: ?>
                <?php
                $closed_ids = array_map('intval', array_column(array_filter($all_maitre_evals, fn($m) => $m['statut'] !== 'active'), 'id'));
                $todo_ids   = array_values(array_filter($closed_ids, fn($i) => !self::suivi_complete($i)));
                if ($closed_ids): ?>
                <div class="lge-suivi-summary <?= $todo_ids ? 'is-todo' : 'is-done' ?>">
                    <?php if ($todo_ids): ?>
                    <strong><?=count($todo_ids)?> évaluation<?=count($todo_ids)>1?'s':''?> clôturée<?=count($todo_ids)>1?'s':''?> à finaliser</strong> — il manque l’impression du détail de classe, des fiches élèves ou l’envoi aux enseignants (pastilles grises ci-dessous).
                    <?php else: ?>
                    <strong>✓ Tout est fait</strong> : toutes vos évaluations clôturées sont imprimées et envoyées.
                    <?php endif ?>
                    <small>Les pastilles se cochent toutes seules quand vous imprimez ou envoyez depuis l’évaluation ; cliquez sur une pastille pour la cocher ou la décocher à la main.</small>
                </div>
                <?php endif ?>
                <div class="logieval-maitre-evals">
                    <?php foreach ($all_maitre_evals as $mev):
                        $is_active = $mev['statut'] === 'active';
                        $nb_ens    = (int)$mev['nb_ens'];
                        $nb_done   = (int)$mev['nb_done'];
                        $pct       = $nb_ens > 0 ? round(($nb_done/$nb_ens)*100) : 0;
                        $days      = self::days_left($mev['date_echeance']);
                        $urg_cls   = $is_active && $days <= 3 ? 'logieval-meval-urgent' : ($is_active && $days <= 7 ? 'logieval-meval-warning' : '');
                    ?>
                    <div class="logieval-meval-row <?=esc_attr($urg_cls)?>">
                        <div class="logieval-meval-info">
                            <span class="logieval-meval-classe"><?=esc_html($mev['classe_nom'])?></span>
                            <span class="logieval-meval-sem"><?=esc_html($mev['semestre'])?></span>
                            <?php if ($is_active): ?>
                            <span class="logieval-meval-date">À rendre le <?=esc_html(date_i18n('d.m.Y', strtotime($mev['date_echeance'])))?> · <?=esc_html(self::days_label($mev['date_echeance']))?></span>
                            <?php elseif (!empty($mev['date_cloture'])): ?>
                            <span class="logieval-meval-date">Clôturée le <?=esc_html(date_i18n('d.m.Y', strtotime($mev['date_cloture'])))?></span>
                            <?php endif ?>
                            <?php if (!$is_active): ?><?= self::suivi_chips((int)$mev['id']) ?><?php endif ?>
                        </div>
                        <div class="logieval-meval-status">
                            <?php if ($is_active): ?>
                                <div class="logieval-meval-progress">
                                    <span><?=$nb_done?> sur <?=$nb_ens?> enseignants ont terminé</span>
                                    <div class="logieval-progress-bar" style="width:160px"><div class="logieval-progress-fill" style="width:<?=(int)$pct?>%"></div></div>
                                </div>
                            <?php else: ?>
                                <span class="logieval-badge logieval-badge-green">✓ Clôturée</span>
                            <?php endif ?>
                        </div>
                        <div class="logieval-meval-actions">
                            <a href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$mev['id']]))?>" class="logieval-btn-meval logieval-btn-meval-view"><?=$is_active ? 'Ouvrir' : 'Voir les résultats'?></a>
                            <?php if (!$is_active): ?>
                            <form method="post" style="display:inline"
                                  onsubmit="return confirm('Réouvrir cette évaluation ? Les enseignants pourront corriger leurs réponses.')">
                                <?php wp_nonce_field('logieval_reopen_eval_'.$mev['id']) ?>
                                <input type="hidden" name="logieval_reopen_eval_id" value="<?=(int)$mev['id']?>">
                                <button type="submit" class="logieval-btn-meval logieval-btn-meval-reopen">Réouvrir</button>
                            </form>
                            <?php endif ?>
                            <form method="post" style="display:inline"
                                  onsubmit="return confirm('Supprimer l’évaluation <?=esc_attr(esc_js($mev['classe_nom'].' – '.$mev['semestre']))?> ?\n\nElle disparaît pour tous les enseignants. Vous pourrez la restaurer depuis « Évaluations supprimées », en bas de « Mes classes ».') ? confirm('Confirmer la suppression ?') : false">
                                <?php wp_nonce_field('logieval_delete_eval_'.$mev['id']) ?>
                                <input type="hidden" name="logieval_delete_eval_id" value="<?=(int)$mev['id']?>">
                                <button type="submit" class="logieval-btn-meval logieval-btn-meval-del" title="Supprimer cette évaluation">Supprimer</button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach ?>
                </div>
                <?php endif ?>
                <?php $trash = class_exists('LOGIEVAL_Trash') ? LOGIEVAL_Trash::for_classes($maitre_class_ids) : []; if ($trash): ?>
                <details class="lge-trash">
                    <summary>🗑 Évaluations supprimées (<?=count($trash)?>)</summary>
                    <p class="lge-section-help">Visibles par vous seul, maître de classe. « Restaurer » remet l'évaluation exactement comme avant, avec toutes les réponses des enseignants.</p>
                    <?php foreach ($trash as $tid => $tm): ?>
                    <div class="logieval-meval-row lge-trash-row">
                        <div class="logieval-meval-info">
                            <span class="logieval-meval-classe"><?=esc_html($tm['classe_nom'])?></span>
                            <span class="logieval-meval-sem"><?=esc_html($tm['semestre'])?></span>
                            <span class="logieval-meval-date">Supprimée le <?=esc_html(date_i18n('d.m.Y à H:i', strtotime($tm['deleted_at'])))?><?=$tm['deleted_by'] !== '' ? ' par '.esc_html($tm['deleted_by']) : ''?> · <?=(int)$tm['nb_rep']?> réponse<?=(int)$tm['nb_rep'] > 1 ? 's' : ''?></span>
                        </div>
                        <div class="logieval-meval-actions">
                            <form method="post" style="display:inline" onsubmit="return confirm('Restaurer cette évaluation avec toutes ses réponses ?')">
                                <?php wp_nonce_field('logieval_trash_'.$tid) ?>
                                <input type="hidden" name="logieval_trash_id" value="<?=(int)$tid?>">
                                <button type="submit" name="logieval_trash_action" value="restore" class="logieval-btn-meval logieval-btn-meval-view">↩ Restaurer</button>
                            </form>
                            <form method="post" style="display:inline" onsubmit="return confirm('Supprimer DÉFINITIVEMENT cette évaluation ?\n\nElle ne pourra plus être restaurée.') ? confirm('Dernière confirmation : supprimer définitivement ?') : false">
                                <?php wp_nonce_field('logieval_trash_'.$tid) ?>
                                <input type="hidden" name="logieval_trash_id" value="<?=(int)$tid?>">
                                <button type="submit" name="logieval_trash_action" value="purge" class="logieval-btn-meval logieval-btn-meval-del">Supprimer définitivement</button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach ?>
                </details>
                <?php endif ?>
            </div>
            <?php endif ?>

            <?= self::demo_portal_card() ?>

            <?php if (!empty($history)): ?>
            <details class="lge-history">
                <summary>Mes évaluations terminées (<?=count($history)?>)</summary>
                <div class="logieval-eval-grid">
                <?php foreach ($history as $hev): ?><div class="logieval-eval-card logieval-card-closed logieval-clickable-card" data-href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$hev['id']]))?>">
                    <h4><?=esc_html($hev['classe_nom'])?></h4>
                    <p class="logieval-semestre"><?=esc_html($hev['semestre'])?></p>
                    <p><?= $hev['statut']==='cloturee'
                        ? '<span class="logieval-badge logieval-badge-green">✓ Clôturée</span>'
                        : '<span class="logieval-badge logieval-badge-orange">Vous avez terminé · en attente des collègues</span>' ?></p>
                    <a href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$hev['id']]))?>" class="logieval-btn logieval-btn-secondary">Voir</a>
                </div><?php endforeach ?></div>
            </details>
            <?php endif ?>
            </div>
        </div>
        <?php return ob_get_clean();
    }

    /** 1.56.35 : administrateur LogiEval connecté comme enseignant ET attribué à cette évaluation. */
    private static function admin_observer( int $ens_id, int $eval_id ): bool {
        if ( ! $ens_id || ! $eval_id || ! current_user_can( 'lp_eval_admin' ) ) return false;
        global $wpdb; $t = LOGIEVAL_Database::tables();
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$t['eval_enseignant']} WHERE evaluation_id=%d AND enseignant_id=%d LIMIT 1", $eval_id, $ens_id
        ) );
    }

    /**
     * 1.56.38 : bulles « Nouveau » sur l'accueil enseignant. Pour en ajouter une : une entrée ici.
     * audience : 'maitre' (maîtres de classe) ou 'all'. until : dernière date d'affichage. page : page du guide PDF.
     */
    const NEWS = [
        'suppr-eval-2026-12' => [
            'audience' => 'maitre',
            'until'    => '2027-02-28',
            'title'    => 'Supprimer une évaluation',
            'text'     => 'Une erreur à la création (mauvaise classe, mauvais semestre…) ? Le bouton « Supprimer l’évaluation » se trouve maintenant en haut de chaque évaluation de vos classes, en cours ou clôturée. Une erreur ? Elle reste récupérable dans « Évaluations supprimées », en bas de « Mes classes ».',
            'page'     => 11,
        ],
    ];

    private static function news_bubbles( int $ens_id, bool $is_maitre ): string {
        if ( ! $ens_id ) return '';
        $seen  = get_option( 'logieval_news_seen', [] );
        $today = current_time( 'Y-m-d' );
        $out   = '';
        foreach ( self::NEWS as $id => $n ) {
            if ( $n['audience'] === 'maitre' && ! $is_maitre ) continue;
            if ( ! empty( $n['until'] ) && $today > $n['until'] ) continue;
            if ( is_array( $seen ) && in_array( $ens_id, array_map( 'intval', (array) ( $seen[ $id ] ?? [] ) ), true ) ) continue;
            $guide = LOGIEVAL_Mailer::guide_url() . ( ! empty( $n['page'] ) ? '#page=' . (int) $n['page'] : '' );
            $out  .= '<div class="lge-news" role="status">'
                . '<span class="lge-news-badge">Nouveau</span>'
                . '<div class="lge-news-body"><strong>' . esc_html( $n['title'] ) . '</strong><p>' . esc_html( $n['text'] ) . '</p></div>'
                . '<div class="lge-news-actions">'
                . '<a class="lge-news-cta" href="' . esc_url( $guide ) . '" target="_blank" rel="noopener">📘 Voir dans le guide' . ( ! empty( $n['page'] ) ? ' (page ' . (int) $n['page'] . ')' : '' ) . '</a>'
                . '<form method="post">' . wp_nonce_field( 'logieval_news_' . $id, '_wpnonce', true, false )
                . '<input type="hidden" name="logieval_news_seen" value="' . esc_attr( $id ) . '">'
                . '<button type="submit" class="lge-news-ok">J’ai compris</button></form>'
                . '</div></div>';
        }
        return $out;
    }

    private function render_evaluation( int $eval_id ): string {
        // A LogiEval teacher session takes priority over the WordPress admin role.
        // This lets an administrator who is also an assigned teacher submit votes.
        $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        $is_site_admin = current_user_can( 'lp_eval_admin' ) && !$ens_id;
        if (!$ens_id && !$is_site_admin) return $this->shortcode_login([]);
        global $wpdb; $t = LOGIEVAL_Database::tables();
        $ee     = $ens_id ? LOGIEVAL_Database::get_row($t['eval_enseignant'],['evaluation_id'=>$eval_id,'enseignant_id'=>$ens_id]) : null;
        $eval   = LOGIEVAL_Database::get_row($t['evaluations'],['id'=>$eval_id]);
        $classe = $eval?LOGIEVAL_Database::get_row($t['classes'],['id'=>$eval['classe_id']]):null;
        // Maître de classe pas attribué à l'évaluation (créée depuis l'administration) : il voit tout
        // en lecture, avec une explication, au lieu d'un message « accès refusé ».
        $not_assigned = false;
        if (!$is_site_admin && !$ee && $eval && $classe && LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
            $not_assigned = true;
            $ee = ['statut' => 'termine'];
        }
        if ((!$is_site_admin && !$ee)||!$eval||!$classe) return '<p class="logieval-error">Évaluation introuvable, ou vous n’êtes pas attribué à cette évaluation. Demandez au maître de classe de vous ajouter.</p>';
        $is_closed = $eval['statut']==='cloturee';
        $is_test_mode = !empty($_GET['logieval_test']);
        $is_maitre = !$is_site_admin && $ens_id && LOGIEVAL_Auth::is_maitre($ens_id,(int)$eval['classe_id']);
        $can_view_master_reserved = $is_maitre;
        // 1.56.35 : un administrateur LogiEval attribué à l'évaluation voit en lecture les notations des collègues,
        // même s'il n'est pas maître de classe. Les objectifs réservés au maître et les actions de gestion restent exclus.
        $is_admin_observer = !$is_maitre && !$not_assigned && self::admin_observer($ens_id, $eval_id);
        $can_view_scores = $can_view_master_reserved || $is_admin_observer;
        $can_view_peer_details = $can_view_master_reserved || $is_site_admin || $is_admin_observer;
        $eleves    = LOGIEVAL_Database::eval_students($eval); // 1.53.1
        $grid      = LOGIEVAL_Calculator::grid($eval_id); // figée si l'évaluation est clôturée
        $objectifs = $grid['objectifs'];
        $sous_by_obj = $grid['sous_by_obj'];
        // Load MY explicit votes: [eleve_id][sc_id] => 'oui'|'non'|'abstention'
        $my_votes_raw = $wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, sous_critere_id, vote, vote_set, commentaire
             FROM {$t['reponses']} WHERE evaluation_id=%d AND enseignant_id=%d",
            $eval_id, $ens_id
        ), ARRAY_A) ?: [];
        $my_votes = [];
        $my_comments = [];
        foreach ($my_votes_raw as $r) {
            if (!empty($r['vote_set'])) {
                $my_votes[$r['eleve_id']][$r['sous_critere_id']] = $r['vote'];
            }
            $my_comments[$r['eleve_id']][$r['sous_critere_id']] = $r['commentaire'] ?? '';
        }

        // Load ALL votes for visibility: [eleve_id][sc_id] => [ens_id => vote]
        $all_votes_raw = $wpdb->get_results($wpdb->prepare(
            "SELECT r.eleve_id, r.sous_critere_id, r.enseignant_id, r.vote
             FROM {$t['reponses']} r WHERE r.evaluation_id=%d AND r.vote_set=1" . self::counted_votes_sql('r'),
            $eval_id
        ), ARRAY_A) ?: [];
        $all_votes = [];
        foreach ($all_votes_raw as $r) {
            $all_votes[$r['eleve_id']][$r['sous_critere_id']][$r['enseignant_id']] = $r['vote'];
        }

        // Load arbitrages (maître decisions on ties): [eleve_id][sc_id] => 0|1
        $arbitrages_raw = $wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, sous_critere_id, decision
             FROM {$t['arbitrages']} WHERE evaluation_id=%d",
            $eval_id
        ), ARRAY_A) ?: [];
        $arbitrages = [];
        foreach ($arbitrages_raw as $a) {
            $arbitrages[$a['eleve_id']][$a['sous_critere_id']] = (int)$a['decision'];
        }

        // Load assigned teacher IDs for vote counting
        $closed_teacher_filter = $eval['statut'] === 'cloturee' ? " AND statut='termine'" : '';
        $closed_teacher_join_filter = $eval['statut'] === 'cloturee' ? " AND ee.statut='termine'" : '';
        $ens_ids_eval = $wpdb->get_col($wpdb->prepare(
            "SELECT enseignant_id FROM {$t['eval_enseignant']} WHERE evaluation_id=%d{$closed_teacher_filter}", $eval_id
        )) ?: [];
        $class_teachers = [];
        $assigned_teacher_ids = [];
        $stats = [];
        if ($is_admin_observer) {
            $stats = LOGIEVAL_Calculator::completion_stats($eval_id);
        }
        if ($can_view_master_reserved) {
            $class_teachers = $wpdb->get_results($wpdb->prepare(
                "SELECT e.id, e.prenom, e.nom
                 FROM {$t['enseignants']} e
                 INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
                 WHERE ce.classe_id=%d AND e.actif=1
                 ORDER BY e.nom, e.prenom",
                $eval['classe_id']
            ), ARRAY_A) ?: [];
            $assigned_teacher_ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT enseignant_id FROM {$t['eval_enseignant']} WHERE evaluation_id=%d",
                $eval_id
            )) ?: []);
            $stats = LOGIEVAL_Calculator::completion_stats($eval_id);
        }
        $total_max=(float)$grid['total_max'];
        $refs_raw=$wpdb->get_results($wpdb->prepare("SELECT eleve_id,note_calculee FROM {$t['notes_ref']} WHERE evaluation_id_dest=%d",$eval_id),ARRAY_A)?:[];
        $refs=array_column($refs_raw,'note_calculee','eleve_id');
        $votes_by_teacher = LOGIEVAL_Calculator::get_votes($eval_id);
        $non_evaluables_by_teacher = LOGIEVAL_Calculator::get_non_evaluables($eval_id);

        $my_non_eval_raw = $wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, objectif_id FROM {$t['non_evaluables']}
             WHERE evaluation_id=%d AND enseignant_id=%d",
            $eval_id, $ens_id
        ), ARRAY_A) ?: [];
        $my_non_eval = [];
        foreach ($my_non_eval_raw as $ne) {
            $my_non_eval[$ne['eleve_id']][$ne['objectif_id']] = true;
        }

        $others_by_eleve_sc = [];
        $comments_by_eleve_sc = [];
        if ($can_view_peer_details) {
            // Visible only for the maître de classe/admin. Other teachers must not see peer votes/comments.
            $others_raw = $wpdb->get_results($wpdb->prepare(
                "SELECT r.eleve_id, r.sous_critere_id, r.vote, CONCAT(e.prenom,' ',e.nom) AS ens_nom
                 FROM {$t['reponses']} r
                 INNER JOIN {$t['enseignants']} e ON e.id = r.enseignant_id
                 WHERE r.evaluation_id = %d AND r.enseignant_id != %d AND r.vote_set=1" . self::counted_votes_sql('r') . "
                 ORDER BY e.nom, e.prenom",
                $eval_id, $is_site_admin ? 0 : $ens_id
            ), ARRAY_A) ?: [];
            foreach ($others_raw as $or) {
                $others_by_eleve_sc[$or['eleve_id']][$or['sous_critere_id']][$or['vote']][] = $or['ens_nom'];
            }
            $comments_raw = $wpdb->get_results($wpdb->prepare(
                "SELECT r.eleve_id, r.sous_critere_id, r.commentaire, CONCAT(e.prenom,' ',e.nom) AS ens_nom
                 FROM {$t['reponses']} r
                 INNER JOIN {$t['enseignants']} e ON e.id = r.enseignant_id
                 WHERE r.evaluation_id = %d AND r.enseignant_id != %d
                   AND r.commentaire IS NOT NULL AND r.commentaire <> ''" . self::counted_votes_sql('r') . "
                 ORDER BY e.nom, e.prenom",
                $eval_id, $is_site_admin ? 0 : $ens_id
            ), ARRAY_A) ?: [];
            foreach ($comments_raw as $cr) {
                $comments_by_eleve_sc[$cr['eleve_id']][$cr['sous_critere_id']][] = $cr;
            }
        }

        // Actions du maître de classe : deux boutons au plus, selon l'état de l'évaluation.
        ob_start(); ?>
                    <?php if ($is_maitre && !$is_closed): ?>
                    <button class="logieval-btn logieval-btn-create" id="btn-send-pending-reminder" data-eval="<?=(int)$eval_id?>">Relancer les retardataires</button>
                    <?php endif ?>
                    <?php if ($is_maitre): ?>
                    <details class="lge-menu">
                        <summary class="logieval-btn logieval-btn-secondary"><?=$is_closed ? 'Imprimer / exporter' : 'Imprimer'?></summary>
                        <div class="lge-menu-list">
                            <a target="_blank" rel="noopener" href="<?=esc_url($this->print_url($eval_id))?>"><strong>Imprimer la classe</strong><small>Récapitulatif et détail de chaque élève<?=$is_closed ? '' : ' (état actuel)'?></small></a>
                            <?php if ($is_closed): ?>
                            <a target="_blank" rel="noopener" href="<?=esc_url($this->print_url($eval_id, 0, 'students'))?>"><strong>Fiches élèves (PDF)</strong><small>Une fiche par élève, même présentation que le Word</small></a>
                            <a href="<?=esc_url($this->export_url($eval_id))?>"><strong>Export Word</strong><small>Document .docx modifiable</small></a>
                            <button type="button" id="btn-send-class-report" data-eval="<?=(int)$eval_id?>"><strong>Envoyer le rapport par e-mail</strong><small>Aux enseignants de l'évaluation</small></button>
                            <?php endif ?>
                        </div>
                    </details>
                    <?php endif ?>
                    <?php if ($is_maitre && $is_closed): ?>
                    <button class="logieval-btn logieval-btn-secondary" id="btn-reopen-evaluation" data-eval="<?=(int)$eval_id?>">Réouvrir</button>
                    <?php endif ?>
        <?php
        $hero_actions = ob_get_clean();
        if ($is_test_mode) {
            // Entraînement : aucune action réelle (rappels, impression, réouverture…) n'est proposée.
            $hero_actions = '';
        }
        $hero_meta = '';
        if ($is_closed) {
            $hero_meta .= '<p class="lge-meta"><span class="logieval-badge logieval-badge-green">Clôturée</span></p>';
        } else {
            $hero_meta .= '<p class="lge-meta">À rendre le <strong>' . esc_html(date_i18n('d.m.Y', strtotime($eval['date_echeance']))) . '</strong> · ' . esc_html(self::days_label($eval['date_echeance'])) . '</p>';
        }
        ob_start(); ?>
        <div class="logieval-app logieval-eval-wrap" data-can-peer="<?=$can_view_peer_details ? 1 : 0?>">
            <?= self::hero(['title'=>$classe['nom'], 'kicker'=>$eval['semestre'], 'meta'=>$hero_meta, 'back'=>true, 'actions'=>$hero_actions, 'user'=>$ens_id ? LOGIEVAL_Auth::current_enseignant() : null]) ?>
            <div class="lge-body">
            <?= self::demo_banner() ?>
            <?php if ($is_test_mode): ?>
            <div class="logieval-test-banner">
                <strong>Entraînement</strong>
                <span>Vous pouvez tout essayer : rien n'est enregistré.</span>
                <span class="lge-overall" id="lge-overall"></span>
                <span id="logieval-save-status">Prêt</span>
                <a class="logieval-btn logieval-btn-secondary" href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$eval_id]))?>">Quitter l'entraînement</a>
            </div>
            <?php endif ?>
            <?php if ($is_admin_observer): ?>
            <div class="logieval-notice-info">Vue administrateur : vous voyez en lecture les réponses, les commentaires et l'avancement de vos collègues. Les objectifs réservés au maître de classe restent masqués.</div>
            <?php endif ?>
            <?php if ($can_view_scores): ?>
            <?php $nb_done = count(array_filter($stats, fn($x) => $x['statut']==='termine')); ?>
            <div class="logieval-ens-status-bar">
                <span class="lge-status-title">Enseignants : <?=$nb_done?> sur <?=count($stats)?> ont terminé</span>
                <?php foreach ($stats as $s): $done = $s['statut']==='termine'; ?>
                <div class="logieval-ens-chip <?=$done?'done':'pending'?>">
                    <span><?=$done ? '✓' : '○'?> <?=esc_html($s['prenom'].' '.$s['nom'])?></span>
                    <small><?=$done ? 'terminé'.(!empty($s['date_fin']) ? ' le '.esc_html(date_i18n('d.m', strtotime($s['date_fin']))) : '') : ((int)($s['eleves_saisis'] ?? 0) > 0 ? 'en cours · '.min((int)$s['eleves_saisis'], count($eleves)).'/'.count($eleves).' élèves' : 'pas commencé')?></small>
                    <?php if ($is_maitre && !$is_closed && !$is_test_mode && $s['statut']==='termine' && (int)$s['id'] !== (int)$ens_id): ?>
                    <button type="button"
                            class="logieval-chip-action logieval-master-mark-undone"
                            data-eval="<?=$eval_id?>"
                            data-teacher="<?=(int)$s['id']?>"
                            title="Permettre à cet enseignant de modifier son évaluation">
                        Réouvrir
                    </button>
                    <?php endif ?>
                </div>
                <?php endforeach ?>
            </div>
            <?php endif ?>
            <?php if (!$is_closed && $can_view_master_reserved && !$is_test_mode): ?>
            <div class="logieval-manage-eval-card">
                <div class="logieval-manage-eval-head">
                    <h3>Modifier l'évaluation</h3>
                    <span>Maître de classe</span>
                </div>
                <div class="logieval-manage-eval-grid">
                    <label>
                        <strong>Date de remise requise</strong>
                        <input type="date" id="front-eval-echeance" value="<?=esc_attr($eval['date_echeance'])?>">
                    </label>
                    <div>
                        <strong>Enseignants attribués</strong>
                        <div class="logieval-front-ens-checks">
                        <?php foreach ($class_teachers as $teacher): ?>
                            <label>
                                <input type="checkbox" class="front-eval-ens-check"
                                       value="<?=(int)$teacher['id']?>"
                                       <?=in_array((int)$teacher['id'], $assigned_teacher_ids, true) ? 'checked' : ''?>>
                                <?=esc_html($teacher['nom'].' '.$teacher['prenom'])?>
                            </label>
                        <?php endforeach ?>
                        </div>
                    </div>
                </div>
                <button class="logieval-btn logieval-btn-secondary" id="btn-update-eval-settings" data-eval="<?=$eval_id?>">
                    Enregistrer les modifications
                </button>
            </div>
            <?php endif ?>
            <?php if ($is_maitre && !$is_test_mode): // 1.56.36 : le maître de classe peut toujours supprimer l'évaluation depuis sa page ?>
            <form method="post" class="lge-delete-eval" action="<?=esc_url(self::page_link([]))?>"
                  onsubmit="return confirm('Supprimer l’évaluation <?=esc_attr(esc_js($classe['nom'].' – '.$eval['semestre']))?> ?\n\nElle disparaît pour tous les enseignants. Vous pourrez la restaurer depuis « Évaluations supprimées », en bas de « Mes classes » sur votre accueil.') ? confirm('Confirmer la suppression ?') : false">
                <?php wp_nonce_field('logieval_delete_eval_'.$eval_id) ?>
                <input type="hidden" name="logieval_delete_eval_id" value="<?=(int)$eval_id?>">
                <span>Erreur à la création (mauvaise classe, mauvais semestre…) ? Vous pouvez supprimer cette évaluation.</span>
                <button type="submit" class="logieval-btn-meval logieval-btn-meval-del">Supprimer l'évaluation</button>
            </form>
            <?php endif ?>
            <?php if ($not_assigned): ?>
            <div class="logieval-notice-info">Vous n’êtes pas attribué à cette évaluation : vous voyez l’avancement et les résultats, sans donner de réponses. <?php if (!$is_closed): ?>Pour évaluer aussi, cochez votre nom dans « Modifier l’évaluation » ci-dessus.<?php endif ?></div>
            <?php endif ?>
            <?php if (!$is_closed && !$is_site_admin && !$is_test_mode && !$not_assigned): ?>
            <div class="logieval-autosave-bar">
                <?php if ($ee['statut']!=='termine'): ?>
                <div class="lge-overall-wrap">
                    <span class="lge-overall" id="lge-overall"></span>
                    <span class="lge-bar"><span class="lge-bar-fill" id="lge-overall-fill"></span></span>
                </div>
                <span id="logieval-save-status">Les réponses sont enregistrées automatiquement</span>
                <button class="logieval-btn logieval-btn-secondary" id="lge-goto-missing">Aller au premier critère manquant</button>
                <button class="logieval-btn logieval-btn-success" id="btn-mark-done" data-eval="<?=(int)$eval_id?>">Marquer terminé</button>
                <?php else: ?>
                <span class="logieval-badge logieval-badge-green">✓ Vous avez terminé</span>
                <span id="logieval-save-status">Vos réponses sont verrouillées.</span>
                <button class="logieval-btn logieval-btn-secondary" id="btn-mark-undone" data-eval="<?=(int)$eval_id?>">Corriger mes réponses</button>
                <?php if ($is_maitre): ?>
                <span class="lge-close-help">L'évaluation se clôture seule quand tous les enseignants ont terminé. Vous pouvez aussi la clôturer maintenant : les enseignants encore en cours ne seront pas comptés.</span>
                <button class="logieval-btn logieval-btn-export" id="btn-force-close-finished" data-eval="<?=(int)$eval_id?>">Clôturer maintenant</button>
                <?php endif ?>
                <?php endif ?>
            </div>
            <?php if ($ee['statut']!=='termine'): ?>
            <p class="lge-practice"><a href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$eval_id, 'logieval_test'=>1]))?>">S'entraîner sans enregistrer</a></p>
            <?php endif ?>
            <?php endif ?>

            <?php if (empty($eleves)): ?>
            <div class="logieval-notice-info">Aucun élève dans cette classe pour le moment : l’administrateur doit les ajouter (LogiEval › Élèves ou Import). Vous pourrez ensuite répondre.</div>
            <?php elseif (empty($objectifs)): ?>
            <div class="logieval-notice-info">Aucun objectif actif : l’administrateur doit en activer (LogiEval › Objectifs).</div>
            <?php endif ?>
            <div class="logieval-students-list">
            <?php $student_index = 0; foreach ($eleves as $el):
                $student_index++;
                $eid2=(int)$el['id'];
                // Compute current voted result for this student
                $computed = LOGIEVAL_Calculator::compute_student_points(
                    $eid2, $objectifs, $sous_by_obj,
                    $votes_by_teacher,
                    $arbitrages, $ens_ids_eval,
                    $non_evaluables_by_teacher,
                    $eval['mode_calcul'] ?? 'majoritaire'
                );
                if ((int)($grid['rule'] ?? 2) < 2) { $computed['pts'] = $computed['raw_pts']; $computed['max'] = $total_max; }
                $my_pts  = $computed['pts'];
                $my_max  = $computed['max'];
                $my_ties = $computed['ties'];
                // Pas encore de réponse pour cet élève : pas de note (auparavant 1.0 s'affichait en rouge).
                $my_note = $my_pts !== null ? LOGIEVAL_Calculator::points_to_note($my_pts, $my_max) : null;
                $nc      = $my_note === null ? 'logieval-note-none' : ($my_note < 3 ? 'logieval-note-red' : ($my_note < 4.5 ? 'logieval-note-orange' : 'logieval-note-green'));
                $ref_note=$refs[$eid2]??null;
            ?>
            <div class="logieval-student-card" data-eleve="<?=$eid2?>">
                <div class="logieval-student-header" onclick="toggleStudent(<?=$eid2?>)">
                    <span class="logieval-student-name"><?=esc_html($el['nom'].' '.$el['prenom'])?></span>
                    <span class="logieval-student-score">
                        <span class="lge-progress" id="prog-<?=$eid2?>" hidden></span>
                        <?php if ($can_view_scores): ?>
                        <?php if ($ref_note!==null): ?><span class="logieval-ref-note" title="Note de l’évaluation précédente">Semestre précédent : <?=number_format((float)$ref_note,1)?></span><?php endif ?>
                        <span class="logieval-my-score <?=$nc?>" id="score-<?=$eid2?>">
                            <?php if ($my_note === null): ?>
                            <strong>—</strong> <small>pas encore évalué</small>
                            <?php else: ?>
                            <strong><?=number_format($my_note,1)?>/6</strong>
                            <small>(<?=number_format($my_pts,2)?>/<?=number_format($my_max,2)?> pts)</small>
                            <?php endif ?>
                        </span>
                        <?php endif ?>
                        <span class="logieval-chevron" id="chev-<?=$eid2?>"><?=$student_index === 1 ? '▲' : '▼'?></span>
                        <?php if ($is_maitre && !$is_test_mode): ?>
                            <a class="logieval-print-student"
                               target="_blank"
                               onclick="event.stopPropagation()"
                               href="<?=esc_url($this->print_url($eval_id, $eid2))?>">
                                Imprimer
                            </a>
                        <?php endif ?>
                    </span>
                </div>
                <div class="logieval-student-body <?=$student_index === 1 ? '' : 'logieval-hidden'?>" id="body-<?=$eid2?>">
                <?php if (!$is_site_admin && (!$is_closed || $is_test_mode) && (($ee['statut'] ?? '') !== 'termine' || $is_test_mode)): ?>
                <div class="lge-student-tools">
                    <button type="button" class="lge-fill" data-eleve="<?=$eid2?>" data-obj="">✓ Oui à tous les critères restants</button>
                    <span>Remplit seulement les critères Oui / Non pas encore renseignés. Vous corrigez ensuite les exceptions.</span>
                </div>
                <?php endif ?>
                <?php foreach ($objectifs as $obj):
                    $oid=(int)$obj['id']; $scs=$sous_by_obj[$oid]??[];
                    $maitre_only=(bool)$obj['maitre_seulement'];
                    $can_view_maitre = $is_maitre;
                    // Absences/retards and other master-only objectives remain exclusively visible to the class master.
                    if ($maitre_only && $is_site_admin) continue;
                    if ($maitre_only && !$can_view_maitre) continue;
                    $can_edit=!$maitre_only||$can_view_maitre;
                    $locked=(!$is_test_mode && ($is_site_admin||$is_closed||($ee['statut'] ?? '')==='termine'))||!$can_edit;
                    $pts_obj=0.0;
                    // Points currently obtained for this objective.
                    if ($obj['type']==='radio') {
                        $pts_obj = $computed['details']['radio_'.$oid]['pts'] ?? 0.0;
                    } else {
                        foreach ($scs as $sc) {
                            $pts_obj += (float)($computed['details'][(int)$sc['id']]['awarded_points'] ?? 0.0);
                        }
                    }
                    $pts_max_obj=$obj['type']==='radio'
                        ? ($scs ? max(array_column($scs,'points')) : 0)
                        : array_sum(array_column($scs,'points'));
                ?>
                <div class="logieval-objectif <?=$maitre_only?'logieval-obj-maitre':''?>">
                    <?php
                        $is_ne     = isset($my_non_eval[$eid2][$oid]);
                        $ne_class  = $is_ne ? 'logieval-obj-ne' : '';
                        $can_ne    = !$is_site_admin && !$maitre_only && (!$is_closed || $is_test_mode) && (($ee['statut'] ?? '') !== 'termine' || $is_test_mode); // teacher can toggle NE
                    ?>
                    <div class="logieval-obj-header <?=$ne_class?>">
                        <div class="logieval-obj-title">
                            <?php if ($maitre_only): ?><span class="logieval-maitre-badge">👑 Maître de classe</span><?php endif ?>
                            <?=esc_html($obj['libelle'])?>
                            <?php $coef = LOGIEVAL_Calculator::coef_label($obj); if ($coef !== ''): // 1.56.44 : coefficient à côté de l'objectif ?><span class="lge-coef" title="Cet objectif compte <?=esc_attr(substr($coef, 6))?> fois dans la note"><?=esc_html($coef)?></span><?php endif ?>
                        </div>
                        <div class="logieval-obj-right">
                            <?php if ($can_ne && $obj['type']==='checkbox' && !$is_ne): ?>
                            <button type="button" class="lge-fill lge-fill-obj" data-eleve="<?=$eid2?>" data-obj="<?=$oid?>">✓ Tout Oui</button>
                            <?php endif ?>
                            <?php if ($can_ne): ?>
                            <button class="logieval-btn-ne <?=$is_ne?'logieval-btn-ne-active':''?>"
                                    data-eleve="<?=$eid2?>" data-obj="<?=$oid?>"
                                    data-ne="<?=$is_ne?1:0?>"
                                    title="<?=$is_ne ? 'Rétablir' : 'Non évaluable'?>"
                                    onclick="logievalToggleNE(this)">
                                <?=$is_ne ? '↩ Rétablir' : '⊘ Non évaluable'?>
                            </button>
                            <?php endif ?>
                            <?php if ($can_view_scores): ?>
                            <div class="logieval-obj-score <?=$is_ne?'logieval-obj-score-ne':''?>" id="obj-score-<?=$eid2?>-<?=$oid?>">
                                <?php if ($is_ne): ?>
                                <span class="logieval-ne-label">Non évaluable</span>
                                <?php else: ?>
                                <span><?=number_format($pts_obj,2)?></span> / <?=number_format($pts_max_obj,2)?> pt<?=$pts_max_obj>1?'s':''?>
                                <?php endif ?>
                            </div>
                            <?php endif ?>
                        </div>
                    </div>
                    <div class="logieval-sc-list <?=$obj['type']==='radio'?'logieval-sc-radio':'logieval-sc-checkbox'?> <?=$is_ne?'logieval-sc-list-ne':''?>"
                         id="sc-list-<?=$eid2?>-<?=$oid?>">
                    <?php foreach ($scs as $sc):
                    ?>
                    <?php
                        $others_for_sc = $others_by_eleve_sc[$eid2][$sc['id']] ?? ['oui'=>[], 'non'=>[], 'abstention'=>[]];
                        $others_oui = $others_for_sc['oui'] ?? [];
                        $others_non = $others_for_sc['non'] ?? [];
                        $others_abs = $others_for_sc['abstention'] ?? [];
                        $others_comments = $comments_by_eleve_sc[$eid2][$sc['id']] ?? [];
                    ?>
                    <?php
                        $my_vote    = $my_votes[$eid2][$sc['id']] ?? '';
                        $sc_votes   = $all_votes[$eid2][$sc['id']] ?? [];
                        $my_comment = $my_comments[$eid2][$sc['id']] ?? '';
                        // Tally for display
                        $nb_oui_sc = count(array_filter($sc_votes, fn($v)=>$v==='oui'));
                        $nb_non_sc = count(array_filter($sc_votes, fn($v)=>$v==='non'));
                        $nb_abs_sc = count(array_filter($sc_votes, fn($v)=>$v==='abstention'));
                        $is_tie_sc = $nb_oui_sc === $nb_non_sc && $nb_oui_sc > 0;
                    ?>
                    <div class="logieval-sc-wrapper <?=$is_tie_sc && !$is_closed?'logieval-sc-tie':''?>">
                    <div class="logieval-sc-row">
                        <span class="logieval-sc-lettre"><?=esc_html($sc['lettre'])?></span>
                        <span class="logieval-sc-text"><?=esc_html($sc['libelle'])?></span>
                        <?php $sc_base = (float)($sc['points_base'] ?? $sc['points']); // 1.56.44 : points du sous-critère sans le coefficient ?>
                        <span class="logieval-sc-pts"><?=number_format($sc_base,1)?> pt<?=$sc_base>1?'s':''?></span>
                    </div>
                    <!-- Vote buttons for this SC -->
                    <div class="logieval-vote-row">
                        <?php if (!$is_site_admin && !$locked): ?>
                        <div class="logieval-vote-btns" data-eleve="<?=$eid2?>" data-sc="<?=$sc['id']?>" data-obj="<?=$oid?>" data-type="<?=$obj['type']?>" data-pts="<?=$sc['points']?>">
                            <?php if ($obj['type']==='radio'): ?>
                            <button type="button"
                                class="logieval-vote-btn logieval-vote-oui <?=$my_vote==='oui'?'active':''?>"
                                onclick="logievalVote(this,'oui')"><?=$my_vote==='oui'?'✓ Choisi':'Choisir'?></button>
                            <?php else: ?>
                            <button type="button"
                                class="logieval-vote-btn logieval-vote-oui <?=$my_vote==='oui'?'active':''?>"
                                onclick="logievalVote(this,'oui')">✓ Oui</button>
                            <button type="button"
                                class="logieval-vote-btn logieval-vote-non <?=$my_vote==='non'?'active':''?>"
                                onclick="logievalVote(this,'non')">✗ Non</button>
                            <button type="button"
                                class="logieval-vote-btn logieval-vote-abs <?=$my_vote==='abstention'?'active':''?>"
                                onclick="logievalVote(this,'abstention')" title="Je ne peux pas me prononcer (ne compte pas dans le calcul)">⊘ Sans avis</button>
                            <?php endif ?>
                        </div>
                        <?php elseif (!$is_site_admin): ?>
                        <div class="logieval-vote-readonly">
                            <?php if ($my_vote==='oui'): ?><span class="logieval-vote-ro-oui"><?=$obj['type']==='radio'?'✓ Choisi':'✓ Oui'?></span>
                            <?php elseif ($my_vote==='non'): ?><span class="logieval-vote-ro-non">✗ Non</span>
                            <?php elseif ($my_vote==='abstention'): ?><span class="logieval-vote-ro-abs">⊘ Sans avis</span>
                            <?php else: ?><span class="logieval-vote-ro-missing">Non renseigné</span><?php endif ?>
                        </div>
                        <?php endif ?>

                        <!-- Tally of all teachers -->
                        <?php if ($obj['type']!=='radio' && $can_view_peer_details): ?>
                        <div class="logieval-tally">
                            <?php if ($nb_oui_sc > 0 || $nb_non_sc > 0 || $nb_abs_sc > 0): ?>
                            <span class="logieval-tally-oui" title="<?=$nb_oui_sc?> vote<?=$nb_oui_sc>1?'s':''?> Oui">
                                ✓ <?=$nb_oui_sc?>
                            </span>
                            <span class="logieval-tally-non" title="<?=$nb_non_sc?> vote<?=$nb_non_sc>1?'s':''?> Non">
                                ✗ <?=$nb_non_sc?>
                            </span>
                            <?php if ($nb_abs_sc > 0): ?>
                            <span class="logieval-tally-abs" title="<?=$nb_abs_sc?> abstention<?=$nb_abs_sc>1?'s':''?>">
                                ⊘ <?=$nb_abs_sc?>
                            </span>
                            <?php endif ?>
                            <?php if ($is_tie_sc): ?>
                                <span class="logieval-tally-tie">Égalité : 50 % des points</span>
                            <?php endif ?>
                            <?php endif ?>
                        </div>
                        <?php endif ?>
                    </div>

                    <?php if ($can_view_peer_details): ?>
                    <div class="logieval-others" data-eleve="<?=$eid2?>" data-sc="<?=$sc['id']?>">
                        <?php if ($others_oui || $others_non || $others_abs): ?>
                            <?php if ($others_oui): ?>
                            <div class="logieval-others-line logieval-others-oui">
                                <strong><?=$obj['type']==='radio'?'Choisi par':'Oui'?> :</strong>
                                <?=esc_html(implode(', ', $others_oui))?>
                            </div>
                            <?php endif ?>
                            <?php if ($others_non): ?>
                            <div class="logieval-others-line logieval-others-non">
                                <strong>Non :</strong> <?=esc_html(implode(', ', $others_non))?>
                            </div>
                            <?php endif ?>
                            <?php if ($others_abs): ?>
                            <div class="logieval-others-line logieval-others-abs">
                                <strong>Sans avis :</strong> <?=esc_html(implode(', ', $others_abs))?>
                            </div>
                            <?php endif ?>
                        <?php endif ?>
                    </div>
                    <?php endif ?>

                    <!-- Comment field -->
                    <?php if (!$locked): ?>
                    <div class="logieval-comment-wrap">
                        <?php if ($my_comment === '' || $my_comment === null): ?>
                        <button type="button" class="lge-add-comment">+ Commentaire</button>
                        <?php endif ?>
                        <textarea class="logieval-comment-input<?=($my_comment === '' || $my_comment === null) ? ' logieval-hidden' : ''?>"
                                  data-eleve="<?=$eid2?>" data-sc="<?=(int)$sc['id']?>"
                                  aria-label="Commentaire"
                                  placeholder="Commentaire (optionnel, visible seulement par les enseignants)…"
                                  rows="1"><?=esc_textarea($my_comment)?></textarea>
                    </div>
                    <?php elseif ($my_comment): ?>
                    <div class="logieval-comment-ro"><strong>Mon commentaire :</strong> <?=esc_html($my_comment)?></div>
                    <?php endif ?>
                    <?php if ($can_view_peer_details && $others_comments): ?>
                    <div class="logieval-others-comments">
                        <?php foreach ($others_comments as $oc): ?>
                        <div class="logieval-comment-ro">
                            <strong><?=esc_html($oc['ens_nom'])?> :</strong> <?=esc_html($oc['commentaire'])?>
                        </div>
                        <?php endforeach ?>
                    </div>
                    <?php endif ?>

                    </div><!-- /sc-wrapper -->
                    <?php endforeach ?>
                    </div>
                    <?php if (!$can_edit&&!$is_closed): ?><p class="logieval-locked-msg">🔒 Réservé au maître de classe</p><?php endif ?>
                </div>
                <?php endforeach ?>
                <?php $next = $eleves[$student_index] ?? null; ?>
                <div class="lge-student-next">
                    <?php if ($next): ?>
                    <button type="button" class="logieval-btn logieval-btn-primary lge-next" data-next="<?=(int)$next['id']?>">Élève suivant : <?=esc_html($next['nom'].' '.$next['prenom'])?> →</button>
                    <?php else: ?>
                    <span>C'était le dernier élève.</span>
                    <?php endif ?>
                </div>
                </div>
            </div>
            <?php endforeach ?>
            </div>

            <?php if ($can_view_scores): ?>
            <div class="logieval-legend">
                <span class="logieval-note-green">■</span> ≥ 4.5 Très satisfaisant &nbsp;
                <span class="logieval-note-orange">■</span> 3 – 4.5 Satisfaisant &nbsp;
                <span class="logieval-note-red">■</span> &lt; 3 Insuffisant
            </div>
            <?php endif ?>
            </div>
        </div>
        <script>
        window.logievalEvalId=<?=(int)$eval_id?>;
        window.logievalNonce=<?=wp_json_encode(self::create_nonce())?>;
        window.logievalTotalMax=<?=(float)$total_max?>;
        window.logievalTestMode=<?=$is_test_mode ? 1 : 0?>;
        function toggleStudent(id, noScroll){
            var targetBody = null;
            document.querySelectorAll('.logieval-student-body').forEach(function(body){
                var isTarget = body.id === 'body-'+id;
                body.classList.toggle('logieval-hidden', !isTarget);
                if (isTarget) targetBody = body;
            });
            document.querySelectorAll('.logieval-chevron').forEach(function(chev){
                chev.textContent = chev.id === 'chev-'+id ? '▲' : '▼';
            });
            if (targetBody ? !noScroll : false) {
                window.requestAnimationFrame(function(){
                    var card = targetBody.closest('.logieval-student-card');
                    var bar = document.querySelector('.logieval-autosave-bar');
                    var offset = (bar ? bar.offsetHeight : 0) + 24;
                    window.scrollTo({top: card.getBoundingClientRect().top + window.scrollY - offset, behavior: 'smooth'});
                });
            }
        }
        </script>
        <?php return ob_get_clean();
    }

    /* ── New evaluation form (maître de classe only) ───────────── */
    private function render_new_evaluation_form(): string {
        $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        $ens    = LOGIEVAL_Auth::current_enseignant();
        if (!$ens_id) return $this->shortcode_login([]);

        global $wpdb;
        $t = LOGIEVAL_Database::tables();

        // Get classes where this teacher is maître
        $classes_as_maitre = $wpdb->get_results($wpdb->prepare(
            "SELECT cl.id, cl.nom, cl.annee_scolaire FROM {$t['classes']} cl
             INNER JOIN {$t['classe_enseignant']} ce ON ce.classe_id=cl.id
             WHERE ce.enseignant_id=%d AND ce.est_maitre=1
             ORDER BY cl.nom", $ens_id
        ), ARRAY_A) ?: [];
        $classes_as_maitre = LOGIEVAL_Rollover::without_archived($classes_as_maitre); // 1.53.0

        if (empty($classes_as_maitre)) {
            return '<div class="logieval-app logieval-eval-wrap"><div class="lge-body"><p class="logieval-error">Vous n\'êtes maître d\'aucune classe.</p>
                    <a href="'.esc_url(self::portal_url()).'">← Retour</a></div></div>';
        }

        // Get all enseignants per class for the multi-select
        $all_ens_by_class = [];
        foreach ($classes_as_maitre as $cl) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT e.id, e.prenom, e.nom, e.actif FROM {$t['enseignants']} e
                 INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
                 WHERE ce.classe_id=%d ORDER BY e.actif DESC, e.nom, e.prenom", $cl['id']
            ), ARRAY_A) ?: [];
            $all_ens_by_class[$cl['id']] = $rows;
        }

        // Previous evaluations per class (for "reprise" option)
        $prev_by_class = [];
        foreach ($classes_as_maitre as $cl) {
            $prev = $wpdb->get_row($wpdb->prepare(
                "SELECT id, semestre FROM {$t['evaluations']} WHERE classe_id=%d ORDER BY date_creation DESC LIMIT 1",
                $cl['id']
            ), ARRAY_A);
            if ($prev) $prev_by_class[$cl['id']] = $prev;
        }

        // Handle form submission
        $success_msg = '';
        $error_msg   = '';
        if (isset($_POST['logieval_create_eval']) && check_admin_referer('logieval_create_eval')) {
            $result = $this->do_create_evaluation($ens_id);
            if ($result['success']) {
                if (!headers_sent()) {
                    wp_safe_redirect(self::portal_url());
                    exit;
                }
                // Thème qui a déjà commencé la page : retour au portail par le navigateur.
                $back = esc_url(self::portal_url());
                return '<div class="logieval-app"><p class="logieval-success">Évaluation créée. <a href="' . $back . '">Retour au portail</a></p></div><script>window.location.replace(' . wp_json_encode(self::portal_url()) . ');</script>';
            }
            $error_msg = $result['message'];
        }

        ob_start(); ?>
        <div class="logieval-app logieval-eval-wrap">
            <?= self::hero(['title'=>'Nouvelle évaluation', 'kicker'=>'Espace maître de classe', 'lead'=>'Maître de classe : '.$ens['prenom'].' '.$ens['nom'], 'back'=>true, 'user'=>$ens]) ?>
            <div class="lge-body">

            <?php if ($error_msg): ?>
            <div class="logieval-error-banner" style="margin:16px 0">
                <span>⚠ </span><span><?=esc_html($error_msg)?></span>
            </div>
            <?php endif ?>

            <div class="logieval-create-form-card">
                <form method="post" id="logieval-create-form" onsubmit="var b=this.querySelector('button[type=submit]');if(b){if(b.disabled)return false;b.disabled=true;b.textContent='Création en cours…';}">
                    <?php wp_nonce_field('logieval_create_eval') ?>
                    <input type="hidden" name="logieval_create_eval" value="1">

                    <div class="logieval-form-group">
                        <label class="logieval-form-label">Classe <span class="logieval-required">*</span></label>
                        <select name="classe_id" id="create-classe-id" class="logieval-form-select" required onchange="updateEnseignants(this.value)">
                            <option value="">— Sélectionner une classe —</option>
                            <?php foreach ($classes_as_maitre as $cl): ?>
                            <option value="<?=$cl['id']?>"><?=esc_html(LOGIEVAL_Database::class_label($cl))?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                    <div class="logieval-form-group">
                        <label class="logieval-form-label">Semestre <span class="logieval-required">*</span></label>
                        <input type="text" name="semestre" class="logieval-form-input"
                               placeholder="ex. Semestre 1 2024-2025" required
                               value="<?=esc_attr(wp_unslash($_POST['semestre'] ?? ''))?>">
                    </div>

                    <div class="logieval-form-group">
                        <label class="logieval-form-label">Date d'échéance <span class="logieval-required">*</span></label>
                        <input type="date" name="date_echeance" class="logieval-form-input"
                               required min="<?=date('Y-m-d')?>"
                               value="<?=esc_attr(wp_unslash($_POST['date_echeance'] ?? ''))?>">
                    </div>

                    <!-- Enseignants per class (shown dynamically) -->
                    <?php foreach ($classes_as_maitre as $cl):
                        $ens_list = $all_ens_by_class[$cl['id']] ?? [];
                    ?>
                    <div class="logieval-ens-select logieval-hidden" id="ens-group-<?=$cl['id']?>">
                        <label class="logieval-form-label">Enseignants participants</label>
                        <?php if (empty($ens_list)): ?>
                            <p class="logieval-empty">Aucun enseignant affecté à cette classe.</p>
                        <?php else: ?>
                        <div class="logieval-ens-checkboxes">
                            <?php $inactifs = 0; foreach ($ens_list as $e): $on = ! empty($e['actif']); if (!$on) $inactifs++; ?>
                            <label class="logieval-ens-check-label"<?= $on ? '' : ' style="opacity:.55"' ?>>
                                <input type="checkbox" name="enseignant_ids[]"
                                       value="<?=$e['id']?>" <?= $on ? 'checked' : 'disabled' ?>>
                                <?=esc_html($e['nom'].' '.$e['prenom'])?><?= $on ? '' : ' <small>(compte pas encore activé)</small>' ?>
                            </label>
                            <?php endforeach ?>
                        </div>
                        <?php if ($inactifs): ?>
                        <p style="font-size:13px;color:#92400E;margin:6px 0 0">⚠ <?= (int) $inactifs ?> collègue(s) de la classe n’ont pas encore de compte actif : l’administrateur doit compléter leur e-mail et les activer. Vous pourrez ensuite les ajouter avec « Modifier l’évaluation ».</p>
                        <?php endif ?>
                        <?php endif ?>
                    </div>
                    <?php endforeach ?>

                    <!-- Previous semester option -->
                    <?php foreach ($classes_as_maitre as $cl): ?>
                    <div class="logieval-prev-select logieval-hidden" id="prev-group-<?=$cl['id']?>">
                        <?php if (isset($prev_by_class[$cl['id']])): $prev=$prev_by_class[$cl['id']]; ?>
                        <label class="logieval-form-label" style="display:flex;align-items:center;gap:10px">
                            <input type="checkbox" name="import_previous" value="1">
                            <span>Reprendre les notes du semestre précédent
                                <small style="color:#666;display:block"><?=esc_html($prev['semestre'])?></small>
                            </span>
                        </label>
                        <?php endif ?>
                    </div>
                    <?php endforeach ?>

                    <div class="logieval-form-group">
                        <label class="logieval-form-label">Notifications optionnelles</label>
                        <div class="logieval-ens-checkboxes">
                            <label class="logieval-ens-check-label">
                                <input type="checkbox" name="mail_teacher_completed" value="1" <?=!empty($_POST['mail_teacher_completed'])?'checked':''?>>
                                Informer les enseignants en attente lorsqu’un collègue termine
                            </label>
                            <label class="logieval-ens-check-label">
                                <input type="checkbox" name="mail_all_completed" value="1" <?=!empty($_POST['mail_all_completed'])?'checked':''?>>
                                Informer le maître de classe lorsque tous les enseignants ont terminé
                            </label>
                            <label class="logieval-ens-check-label">
                                <input type="checkbox" name="mail_closure_maitre" value="1" <?=!empty($_POST['mail_closure_maitre'])?'checked':''?>>
                                Informer le maître de classe lorsque l’évaluation est clôturée
                            </label>
                        </div>
                        <small class="logieval-form-help">
                            L’attribution initiale, le rappel avant échéance et la relance du dernier enseignant en attente sont toujours envoyés.
                        </small>
                    </div>

                    <div class="logieval-form-actions">
                        <button type="submit" class="logieval-btn logieval-btn-primary logieval-btn-large">
                            ✚ Créer & notifier les enseignants
                        </button>
                        <a href="<?=esc_url(self::portal_url())?>" class="logieval-btn logieval-btn-secondary">
                            Annuler
                        </a>
                    </div>
                </form>
            </div>
            </div>
        </div>

        <script>
        var ensGroups = <?=json_encode(array_column($classes_as_maitre, 'id'))?>;
        var prevGroups = <?=json_encode(array_keys($prev_by_class))?>;

        function updateEnseignants(classeId) {
            ensGroups.forEach(function(id) {
                var el = document.getElementById('ens-group-' + id);
                if (el) el.classList.toggle('logieval-hidden', String(id) !== String(classeId));
                // Uncheck all checkboxes in hidden groups so they don't submit
                if (el ? String(id) !== String(classeId) : false) {
                    el.querySelectorAll('input[type="checkbox"]').forEach(function(cb){ cb.name = ''; });
                } else if (el) {
                    el.querySelectorAll('input[type="checkbox"]').forEach(function(cb){ cb.name = 'enseignant_ids[]'; });
                }
            });
            prevGroups.forEach(function(id) {
                var el = document.getElementById('prev-group-' + id);
                if (el) el.classList.toggle('logieval-hidden', String(id) !== String(classeId));
            });
        }
        </script>
        <?php return ob_get_clean();
    }

    /* ── Process evaluation creation ────────────────────────────── */
    private function do_create_evaluation( int $ens_id ): array {
        global $wpdb;
        $classe_id     = intval($_POST['classe_id'] ?? 0);
        $semestre      = sanitize_text_field(wp_unslash($_POST['semestre'] ?? ''));
        $date_echeance = sanitize_text_field(wp_unslash($_POST['date_echeance'] ?? ''));
        $import_prev   = !empty($_POST['import_previous']);

        if (!$classe_id)     return ['success'=>false, 'message'=>'Veuillez sélectionner une classe.'];
        if (!$semestre)      return ['success'=>false, 'message'=>'Le semestre est obligatoire.'];
        if (!$date_echeance) return ['success'=>false, 'message'=>'La date d\'échéance est obligatoire.'];
        if (!self::valid_date($date_echeance)) return ['success'=>false, 'message'=>'Date d\'échéance invalide.'];
        if (strtotime($date_echeance) <= time()) return ['success'=>false, 'message'=>'La date d\'échéance doit être dans le futur.'];

        // Verify this teacher is maître of this class
        if (!LOGIEVAL_Auth::is_maitre($ens_id, $classe_id)) {
            return ['success'=>false, 'message'=>'Vous n\'êtes pas maître de cette classe.'];
        }

        $t = LOGIEVAL_Database::tables();
        // Anti double-clic : même classe + même semestre créée il y a moins de 60 s
        $dup = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$t['evaluations']} WHERE classe_id=%d AND semestre=%s AND date_creation >= (NOW() - INTERVAL 60 SECOND) LIMIT 1",
            $classe_id, $semestre
        ));
        if ($dup) return ['success'=>true, 'message'=>'Évaluation déjà créée.', 'eval_id'=>$dup];
        $ens_ids = $this->filter_active_class_enseignants(
            array_map('intval', (array)($_POST['enseignant_ids'] ?? [])),
            $classe_id
        );

        // Create evaluation
        $eval_id = LOGIEVAL_Database::insert($t['evaluations'], [
            'classe_id'     => $classe_id,
            'semestre'      => $semestre,
            'date_echeance' => $date_echeance,
            'created_by'    => 0, // front-end creation
            'statut'        => 'active',
            'mode_calcul'   => 'proportionnel',
            'mail_teacher_completed' => !empty($_POST['mail_teacher_completed']) ? 1 : 0,
            'mail_all_completed'     => !empty($_POST['mail_all_completed']) ? 1 : 0,
            'mail_closure_maitre'    => !empty($_POST['mail_closure_maitre']) ? 1 : 0,
        ]);

        if (!$eval_id) return ['success'=>false, 'message'=>'Erreur lors de la création en base de données.'];

        // Assign teachers (fall back to all class teachers if none selected)
        if (empty($ens_ids)) {
            $ens_ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ce.enseignant_id
                 FROM {$t['classe_enseignant']} ce
                 INNER JOIN {$t['enseignants']} e ON e.id = ce.enseignant_id
                 WHERE ce.classe_id=%d AND e.actif=1",
                $classe_id
            )) ?: [];
        }
        if (empty($ens_ids)) {
            LOGIEVAL_Database::delete($t['evaluations'], ['id' => $eval_id]);
            return ['success'=>false, 'message'=>'Aucun enseignant actif n’est affecté à cette classe. Activez au moins un profil enseignant avant de créer l’évaluation.'];
        }
        foreach ($ens_ids as $eid) {
            if ($eid > 0) {
                LOGIEVAL_Database::insert($t['eval_enseignant'], [
                    'evaluation_id' => $eval_id,
                    'enseignant_id' => $eid,
                ]);
            }
        }

        // Import previous semester notes if requested
        if ($import_prev) {
            $prev = $wpdb->get_row($wpdb->prepare(
                "SELECT id FROM {$t['evaluations']} WHERE classe_id=%d AND id!=%d ORDER BY date_creation DESC LIMIT 1",
                $classe_id, $eval_id
            ), ARRAY_A);
            if ($prev) {
                $results = LOGIEVAL_Calculator::full_results((int)$prev['id']);
                foreach ($results as $eleve_id => $data) {
                    if ($data['note'] !== null) {
                        LOGIEVAL_Database::insert($t['notes_ref'], [
                            'evaluation_id_source' => $prev['id'],
                            'evaluation_id_dest'   => $eval_id,
                            'eleve_id'             => $eleve_id,
                            'note_calculee'        => $data['note'],
                            'points_obtenus'       => $data['avg_pts'] ?? $data['pts'] ?? 0,
                        ]);
                    }
                }
            }
        }

        // Send notifications
        LOGIEVAL_Mailer::later('notify_assignment', [$eval_id]);

        return ['success'=>true, 'eval_id'=>$eval_id];
    }

    public function handle_ajax(): void {
        // Use wp_verify_nonce instead of check_ajax_referer so we return JSON on failure
        $nonce = sanitize_text_field($_POST['nonce'] ?? '');
        if (!self::verify_nonce($nonce)) {
            // Page restée ouverte longtemps : si l'enseignant est toujours connecté, on lui donne un nouveau
            // jeton et la page refait la demande toute seule (rien n'est perdu).
            if (LOGIEVAL_Auth::is_logged_in() || current_user_can( 'lp_eval_admin' )) {
                wp_send_json_error(['message' => "La page a expiré. Nouvel essai…", 'code' => 'nonce_expired', 'nonce' => self::create_nonce()]);
            }
            wp_send_json_error(['message' => "Votre session a expiré : rechargez la page et saisissez à nouveau votre identifiant.", 'code' => 'session_expired']);
            return;
        }
        if (!LOGIEVAL_Auth::is_logged_in() && !current_user_can( 'lp_eval_admin' )) {
            wp_send_json_error(['message' => "Votre session a expiré : rechargez la page et saisissez à nouveau votre identifiant.", 'code' => 'session_expired']);
            return;
        }
        $a = sanitize_key(wp_unslash($_POST['sub_action'] ?? ''));
        switch ($a) {

            case 'mark_done':             $this->ajax_mark_done();             break;
            case 'update_eval_settings':  $this->ajax_update_eval_settings();  break;
            case 'force_close_finished':  $this->ajax_force_close_finished();  break;
            case 'reopen_evaluation':     $this->ajax_reopen_evaluation();     break;
            case 'send_class_report':      $this->ajax_send_class_report();     break;
            case 'send_pending_reminder':  $this->ajax_send_pending_reminder(); break;
            case 'mark_undone':           $this->ajax_mark_undone();           break;
            case 'master_mark_teacher_undone': $this->ajax_master_mark_teacher_undone(); break;
            case 'get_others_responses':  $this->ajax_get_others_responses();  break;
            case 'delete_evaluation':     $this->ajax_delete_evaluation();     break;
            case 'toggle_ne':             $this->ajax_toggle_ne();             break;
            case 'save_vote':             $this->ajax_save_vote();             break;
            case 'fill_yes':              $this->ajax_fill_yes();              break;
            case 'save_comment':          $this->ajax_save_comment();          break;
            case 'save_arbitrage':        $this->ajax_save_arbitrage();        break;
            default:
                wp_send_json_error(['message' => "Action inconnue."]);
        }
    }



    private function ajax_mark_done(): void {
        try {
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);
            if (!$ens_id) { wp_send_json_error(['message'=>"Session expirée. Veuillez vous reconnecter."]); return; }
            if (!$eval_id) { wp_send_json_error(['message'=>"Identifiant d'évaluation manquant."]); return; }

            $t = LOGIEVAL_Database::tables();
            $ee = LOGIEVAL_Database::get_row($t['eval_enseignant'],['evaluation_id'=>$eval_id,'enseignant_id'=>$ens_id]);
            if (!$ee) { wp_send_json_error(['message'=>"Vous n'êtes pas attribué à cette évaluation."]); return; }
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id' => $eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if ($eval['statut'] !== 'active') { wp_send_json_error(['message'=>"Cette évaluation est clôturée."]); return; }
            $missing = $this->missing_required_votes($eval_id, $ens_id);
            if (!empty($missing)) {
                $preview = implode(', ', array_slice($missing, 0, 5));
                $suffix  = count($missing) > 5 ? '…' : '';
                wp_send_json_error(['message'=>"Impossible de terminer : certains critères ne sont pas renseignés. À compléter : {$preview}{$suffix}"]);
                return;
            }

            global $wpdb;
            $changed_to_done = (bool) $wpdb->update($t['eval_enseignant'],
                ['statut'=>'termine','date_fin'=>current_time('mysql')],
                ['evaluation_id'=>$eval_id,'enseignant_id'=>$ens_id,'statut'=>'en_cours']
            );
            $pending = LOGIEVAL_Database::pending_teacher_count($eval_id);
            if ($changed_to_done && $pending === 1) {
                LOGIEVAL_Mailer::later('notify_last_teacher_pending', [$eval_id]);
            } elseif ($changed_to_done) {
                LOGIEVAL_Mailer::later('notify_teacher_completed', [$eval_id, $ens_id]);
            }
            if ($pending === 0) {
                if ($changed_to_done) {
                    LOGIEVAL_Mailer::later('notify_all_teachers_completed', [$eval_id, false]);
                }
                $closed = $wpdb->update($t['evaluations'], ['statut'=>'cloturee'], ['id'=>$eval_id, 'statut'=>'active']);
                if ($closed) {
                    LOGIEVAL_Calculator::freeze_grid($eval_id);
                    LOGIEVAL_Mailer::later('notify_closure', [$eval_id]);
                }
            }
            wp_send_json_success([
                'auto_closed' => $pending===0,
                'pending' => $pending,
            ]);
        } catch (Exception $e) {
            error_log('LogiEval mark done exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_update_eval_settings(): void {
        try {
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);
            $date_echeance = sanitize_text_field(wp_unslash($_POST['date_echeance'] ?? ''));
            $enseignant_ids = array_values(array_unique(array_map('intval', (array)($_POST['enseignant_ids'] ?? []))));
            if (!$ens_id || !$eval_id || !$date_echeance || empty($enseignant_ids)) {
                wp_send_json_error(['message'=>"Paramètres manquants."]);
                return;
            }
            if (!self::valid_date($date_echeance)) {
                wp_send_json_error(['message'=>"Date de remise invalide."]);
                return;
            }

            global $wpdb;
            $t = LOGIEVAL_Database::tables();
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if ($eval['statut'] === 'cloturee') { wp_send_json_error(['message'=>"Une évaluation clôturée doit d'abord être réouverte."]); return; }
            if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
                wp_send_json_error(['message'=>"Action réservée au maître de classe."]);
                return;
            }
            if (LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id']) && !in_array($ens_id, $enseignant_ids, true)) {
                $enseignant_ids[] = $ens_id;
            }
            $enseignant_ids = $this->filter_active_class_enseignants($enseignant_ids, (int)$eval['classe_id']);
            if (empty($enseignant_ids) || !in_array($ens_id, $enseignant_ids, true)) {
                wp_send_json_error(['message'=>"Sélectionnez au moins un enseignant actif de cette classe, dont le maître de classe."]);
                return;
            }

            LOGIEVAL_Database::update($t['evaluations'], [
                'date_echeance'=>$date_echeance,
                'last_teacher_reminder_sent'=>0,
            ], ['id'=>$eval_id]);

            $existing_ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT enseignant_id FROM {$t['eval_enseignant']} WHERE evaluation_id=%d",
                $eval_id
            )) ?: []);

            $added_teacher_ids = array_values(array_diff($enseignant_ids, $existing_ids));
            foreach ($added_teacher_ids as $add_id) {
                LOGIEVAL_Database::insert($t['eval_enseignant'], [
                    'evaluation_id' => $eval_id,
                    'enseignant_id' => (int)$add_id,
                ]);
            }
            foreach (array_diff($existing_ids, $enseignant_ids) as $remove_id) {
                $wpdb->delete($t['eval_enseignant'], [
                    'evaluation_id' => $eval_id,
                    'enseignant_id' => (int)$remove_id,
                ]);
            }
            if (!empty($added_teacher_ids)) {
                LOGIEVAL_Mailer::later('notify_assignment', [$eval_id, $added_teacher_ids]);
            }

            wp_send_json_success(['updated'=>true]);
        } catch (Exception $e) {
            error_log('LogiEval update eval settings exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_force_close_finished(): void {
        try {
            global $wpdb;
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);
            if (!$ens_id || !$eval_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }
            $t = LOGIEVAL_Database::tables();
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if ($eval['statut'] !== 'active') { wp_send_json_error(['message'=>"Cette évaluation est déjà clôturée."]); return; }
            if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
                wp_send_json_error(['message'=>"Action réservée au maître de classe."]); return;
            }
            $missing = $this->missing_required_votes($eval_id, $ens_id);
            if (!empty($missing)) {
                wp_send_json_error(['message'=>"Impossible de clôturer : votre propre évaluation n'est pas complète."]);
                return;
            }
            $changed_to_done = (bool) $wpdb->update($t['eval_enseignant'],
                ['statut'=>'termine','date_fin'=>current_time('mysql')],
                ['evaluation_id'=>$eval_id,'enseignant_id'=>$ens_id,'statut'=>'en_cours']
            );
            if ($changed_to_done) {
                LOGIEVAL_Mailer::later('notify_teacher_completed', [$eval_id, $ens_id]);
            }
            $closed = $wpdb->update($t['evaluations'], ['statut'=>'cloturee'], ['id'=>$eval_id, 'statut'=>'active']);
            if ($closed) {
                LOGIEVAL_Calculator::freeze_grid($eval_id);
                LOGIEVAL_Mailer::later('notify_closure', [$eval_id]);
            }
            wp_send_json_success(['forced'=>true]);
        } catch (Exception $e) {
            error_log('LogiEval force close exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_reopen_evaluation(): void {
        try {
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);
            if (!$ens_id || !$eval_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }

            $t = LOGIEVAL_Database::tables();
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
                wp_send_json_error(['message'=>"Action réservée au maître de classe."]); return;
            }
            if ($eval['statut'] !== 'cloturee') {
                wp_send_json_success(['reopened'=>false]);
                return;
            }

            LOGIEVAL_Database::update($t['evaluations'], [
                'statut'=>'active',
                'last_teacher_reminder_sent'=>0,
            ], ['id'=>$eval_id]);
            delete_transient('logieval_class_report_key_'.$eval_id);
            LOGIEVAL_Calculator::unfreeze_grid($eval_id);
            wp_send_json_success(['reopened'=>true]);
        } catch (Exception $e) {
            error_log('LogiEval reopen evaluation exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_send_class_report(): void {
        try {
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);
            if (!$ens_id || !$eval_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }

            $t = LOGIEVAL_Database::tables();
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if ($eval['statut'] !== 'cloturee') {
                wp_send_json_error(['message'=>"Le rapport ne peut être envoyé que lorsque l'évaluation est clôturée."]); return;
            }
            if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
                wp_send_json_error(['message'=>"Action réservée au maître de classe."]); return;
            }

            $report_url = $this->class_report_email_url($eval_id);
            $sent = LOGIEVAL_Mailer::send_class_report($eval_id, $report_url);
            if ($sent <= 0) {
                wp_send_json_error(['message'=>"Aucun enseignant attribué avec une adresse e-mail valide."]); return;
            }
            self::suivi_mark($eval_id, 'mail', $sent . ' enseignant' . ($sent > 1 ? 's' : '')); // 1.56.48
            wp_send_json_success(['sent'=>$sent]);
        } catch (Exception $e) {
            error_log('LogiEval send class report exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_send_pending_reminder(): void {
        try {
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);
            if (!$ens_id || !$eval_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }

            $t = LOGIEVAL_Database::tables();
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if ($eval['statut'] !== 'active') {
                wp_send_json_error(['message'=>"Aucun rappel ne peut être envoyé pour une évaluation clôturée."]); return;
            }
            if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
                wp_send_json_error(['message'=>"Action réservée au maître de classe."]); return;
            }

            $sent = LOGIEVAL_Mailer::notify_pending_completion($eval_id);
            if ($sent <= 0) {
                wp_send_json_error(['message'=>"Aucun autre enseignant n'est actuellement en attente."]); return;
            }
            wp_send_json_success(['sent'=>$sent]);
        } catch (Exception $e) {
            error_log('LogiEval send pending reminder exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function unresolved_arbitrages( int $eval_id, bool $completed_only = false ): array {
        // Since v2.0.47 equal oui/non votes automatically award half-points.
        // No arbitration can block completion or closure anymore.
        return [];
    }

    private function missing_required_votes( int $eval_id, int $ens_id ): array {
        global $wpdb;
        $t = LOGIEVAL_Database::tables();
        $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
        if (!$eval) return ['évaluation introuvable'];

        $is_maitre = LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id']);
        $eleves    = LOGIEVAL_Database::eval_students($eval); // 1.53.1
        $grid_mr     = LOGIEVAL_Calculator::grid($eval_id); // 1.53.19 : même grille que l'écran (grille courte en démonstration)
        $objectifs   = $grid_mr['objectifs'];
        $sous_by_obj = $grid_mr['sous_by_obj'];

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, sous_critere_id, vote
             FROM {$t['reponses']}
             WHERE evaluation_id=%d AND enseignant_id=%d AND vote_set=1",
            $eval_id, $ens_id
        ), ARRAY_A) ?: [];
        $votes = [];
        foreach ($rows as $row) $votes[$row['eleve_id']][$row['sous_critere_id']] = $row['vote'];

        $ne_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, objectif_id FROM {$t['non_evaluables']}
             WHERE evaluation_id=%d AND enseignant_id=%d",
            $eval_id, $ens_id
        ), ARRAY_A) ?: [];
        $non_eval = [];
        foreach ($ne_rows as $row) $non_eval[$row['eleve_id']][$row['objectif_id']] = true;

        $missing = [];
        foreach ($eleves as $eleve) {
            $eleve_id = (int)$eleve['id'];
            $eleve_label = $eleve['nom'].' '.$eleve['prenom'];
            foreach ($objectifs as $obj) {
                $obj_id = (int)$obj['id'];
                if (!empty($obj['maitre_seulement']) && !$is_maitre) continue;
                if (!empty($non_eval[$eleve_id][$obj_id])) continue;
                $scs = $sous_by_obj[$obj_id] ?? [];
                if ($obj['type'] === 'radio') {
                    $has_choice = false;
                    foreach ($scs as $sc) {
                        if (($votes[$eleve_id][$sc['id']] ?? '') === 'oui') { $has_choice = true; break; }
                    }
                    if (!$has_choice) $missing[] = $eleve_label.' / '.$obj['libelle'];
                } else {
                    foreach ($scs as $sc) {
                        if (!isset($votes[$eleve_id][$sc['id']])) {
                            $missing[] = $eleve_label.' / '.$sc['lettre'];
                        }
                    }
                }
            }
        }
        return $missing;
    }

    private function clean_print_filename_part( string $value ): string {
        $value = wp_strip_all_tags($value);
        $value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/[\/\\\\:*?"<>|]+/', '-', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        $value = trim($value, " .-_\t\n\r\0\x0B");
        return $value !== '' ? $value : 'evaluation';
    }

    private function print_student_label( array $eleve ): string {
        $nom = trim((string)($eleve['nom'] ?? ''));
        $prenom = trim((string)($eleve['prenom'] ?? ''));
        $label = trim($nom . ' ' . $prenom);
        if ($label === '') {
            $label = trim($prenom . ' ' . $nom);
        }
        return $label !== '' ? $label : 'Élève';
    }

    private function print_document_basename( array $classe, array $eval, array $eleves, int $only_eleve_id, string $print_mode = '' ): string {
        $base = 'LogiEval_' . ($classe['nom'] ?? 'classe');
        if ($only_eleve_id > 0 && !empty($eleves[0])) {
            $base .= '_' . ($eval['semestre'] ?? 'semestre');
            $base .= '_' . $this->print_student_label($eleves[0]);
        } elseif ($print_mode === 'students') {
            $base .= '_' . ($eval['semestre'] ?? 'semestre');
            $base .= '_tous_les_eleves';
        }
        return $this->clean_print_filename_part($base);
    }

    private function render_print_document( int $eval_id, int $only_eleve_id = 0, string $print_mode = '' ): void {
        global $wpdb;
        nocache_headers();
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
            header('Referrer-Policy: no-referrer');
            header('X-Frame-Options: SAMEORIGIN');
        }
        $t = LOGIEVAL_Database::tables();
        $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
        if (!$eval) wp_die('Évaluation introuvable.');
        $assigned = LOGIEVAL_Database::get_row($t['eval_enseignant'], ['evaluation_id'=>$eval_id, 'enseignant_id'=>$ens_id]);
        $is_maitre = LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id']);
        $report_key_allows_assigned_teacher = $this->valid_report_key($eval_id) && $ens_id && $assigned;
        if (!$is_maitre && !current_user_can( 'lp_eval_admin' ) && !$report_key_allows_assigned_teacher) wp_die('Accès refusé.');
        if ($print_mode === 'students' && $eval['statut'] !== 'cloturee') {
            wp_die('L’impression groupée des fiches élèves est disponible uniquement lorsque l’évaluation est clôturée.');
        }

        $classe = LOGIEVAL_Database::get_row($t['classes'], ['id'=>$eval['classe_id']]);
        $maitre = $wpdb->get_row($wpdb->prepare(
            "SELECT e.prenom, e.nom FROM {$t['enseignants']} e
             INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
             WHERE ce.classe_id=%d AND ce.est_maitre=1
             ORDER BY e.nom, e.prenom LIMIT 1",
            $eval['classe_id']
        ), ARRAY_A);
        $maitre_name = $maitre ? $maitre['prenom'].' '.$maitre['nom'] : 'Maître de classe';
        $eleves = LOGIEVAL_Database::eval_students($eval); // 1.53.1
        if ($only_eleve_id) {
            $eleves = array_values(array_filter($eleves, fn($e) => (int)$e['id'] === $only_eleve_id));
        }
        $print_basename = $this->print_document_basename($classe, $eval, $eleves, $only_eleve_id, $print_mode);
        $grid = LOGIEVAL_Calculator::grid($eval_id); // figée si l'évaluation est clôturée
        $objectifs = $grid['objectifs'];
        $sous_by_obj = $grid['sous_by_obj'];
        $hide_master_only = !$is_maitre;

        $results = LOGIEVAL_Calculator::full_results($eval_id);
        $votes = LOGIEVAL_Calculator::get_votes($eval_id);
        $arbitrages = LOGIEVAL_Calculator::get_arbitrages($eval_id);
        $non_evaluables_by_teacher = LOGIEVAL_Calculator::get_non_evaluables($eval_id);
        $closed_teacher_filter = $eval['statut'] === 'cloturee' ? " AND statut='termine'" : '';
        $closed_teacher_join_filter = $eval['statut'] === 'cloturee' ? " AND ee.statut='termine'" : '';
        $ens_ids_eval = $wpdb->get_col($wpdb->prepare(
            "SELECT enseignant_id FROM {$t['eval_enseignant']} WHERE evaluation_id=%d{$closed_teacher_filter}", $eval_id
        )) ?: [];
        $total_max = (float)$grid['total_max'];
        $pending_teachers = $wpdb->get_col($wpdb->prepare(
            "SELECT CONCAT(e.prenom,' ',e.nom)
             FROM {$t['eval_enseignant']} ee
             INNER JOIN {$t['enseignants']} e ON e.id=ee.enseignant_id
             WHERE ee.evaluation_id=%d AND ee.statut!='termine'
             ORDER BY e.nom, e.prenom",
            $eval_id
        )) ?: [];
        $is_partial_closure = $eval['statut'] === 'cloturee' && !empty($pending_teachers);
        $is_class_print = $only_eleve_id === 0 && $print_mode !== 'students';
        $is_students_batch_print = $only_eleve_id === 0 && $print_mode === 'students';
        $teacher_summary_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT e.prenom, e.nom, ee.statut, ee.date_fin, COALESCE(ce.est_maitre,0) AS est_maitre
             FROM {$t['eval_enseignant']} ee
             INNER JOIN {$t['enseignants']} e ON e.id=ee.enseignant_id
             LEFT JOIN {$t['classe_enseignant']} ce ON ce.classe_id=%d AND ce.enseignant_id=e.id
             WHERE ee.evaluation_id=%d
             ORDER BY ce.est_maitre DESC, e.nom, e.prenom",
            $eval['classe_id'],
            $eval_id
        ), ARRAY_A) ?: [];
        $teacher_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.eleve_id, r.sous_critere_id, r.vote, r.vote_set, r.commentaire,
                    CONCAT(e.prenom,' ',e.nom) AS ens_nom
             FROM {$t['reponses']} r
             INNER JOIN {$t['enseignants']} e ON e.id = r.enseignant_id
             INNER JOIN {$t['eval_enseignant']} ee ON ee.evaluation_id=r.evaluation_id AND ee.enseignant_id=r.enseignant_id
             WHERE r.evaluation_id=%d {$closed_teacher_join_filter}
             ORDER BY e.nom, e.prenom",
            $eval_id
        ), ARRAY_A) ?: [];
        $teacher_details = [];
        foreach ($teacher_rows as $tr) {
            $teacher_details[(int)$tr['eleve_id']][(int)$tr['sous_critere_id']][] = $tr;
        }
        $document_title = 'Evaluation de votre posture professionnelle';
        $title = $print_basename;
        // LogiOne 1.56.26 : même visuel que l'export Word (bandeau anthracite, filet jaune, cadre d'informations,
        // note en grand sur la première page, tableaux à en-tête foncé, mention du maître de classe à la fin).
        // Marges d'impression à 0 : le navigateur n'a plus la place d'imprimer l'adresse de la page ni la date.
        $etablissement = (string) get_option('logieval_etablissement', 'Centre professionnel du Nord vaudois');
        $class_teachers = $wpdb->get_results($wpdb->prepare(
            "SELECT e.prenom, e.nom, ce.est_maitre FROM {$t['enseignants']} e
             INNER JOIN {$t['classe_enseignant']} ce ON ce.enseignant_id=e.id
             WHERE ce.classe_id=%d ORDER BY ce.est_maitre DESC, e.nom, e.prenom", $eval['classe_id']
        ), ARRAY_A) ?: [];
        $class_teacher_names = array_map(fn($e) => $e['prenom'].' '.$e['nom'], $class_teachers);
        $refs = array_column($wpdb->get_results($wpdb->prepare(
            "SELECT eleve_id, note_calculee FROM {$t['notes_ref']} WHERE evaluation_id_dest=%d", $eval_id
        ), ARRAY_A) ?: [], 'note_calculee', 'eleve_id');
        $mode_calcul = (string)($eval['mode_calcul'] ?? 'majoritaire');
        $logo_url = LOGIEVAL_URL . 'assets/logieval-logo-blanc.png';
        $band_sub = trim(($classe['nom'] ?? '') . ' · ' . $eval['semestre'], ' ·');
        $info_base = [
            ['Classe', $classe['nom'] ?? '—'],
            ['Semestre', (string)$eval['semestre']],
            ['Établissement', $etablissement],
            ['Date d’échéance', date_i18n('d.m.Y', strtotime($eval['date_echeance']))],
            ['Maître de classe', $maitre_name],
            ['Total des points', number_format($total_max, 2).' pts'],
        ];
        $closing = 'Rapport d’évaluation géré et édité par ' . $maitre_name . ', maître de classe' . (!empty($classe['nom']) ? ' de la classe ' . $classe['nom'] : '') . ', le ' . date_i18n('d.m.Y') . '.';
        $band = function () use ($logo_url, $document_title, $band_sub) {
            return '<div class="band"><img src="' . esc_url($logo_url) . '" alt="LogiEval"><div class="band-txt"><div class="band-title">' . esc_html($document_title) . '</div><div class="band-sub">' . esc_html($band_sub) . '</div></div></div><div class="band-rule"></div>';
        };
        $info_grid = function (array $pairs, array $teachers) {
            $h = '<div class="info"><div class="info-grid">';
            foreach ($pairs as $p) {
                $h .= '<div class="cell"><div class="k">' . esc_html($p[0]) . '</div><div class="v' . (!empty($p[2]) ? ' hl' : '') . '">' . esc_html($p[1]) . '</div></div>';
            }
            $h .= '</div><div class="cell wide"><div class="k">Enseignants de la classe</div><div class="v">' . esc_html($teachers ? implode(', ', $teachers) : '—') . '</div></div></div>';
            return $h;
        };
        // 1.56.52 : résumé de ce qui n'a pas été observé, en première page.
        $not_observed_html = function (array $data, bool $with_name = false) use ($objectifs, $sous_by_obj, $hide_master_only, $mode_calcul, $total_max) {
            $missing = LOGIEVAL_Exporter::not_observed($objectifs, $sous_by_obj, $data, $mode_calcul, $hide_master_only);
            if (!$missing) return '';
            $h = '<li>' . ($with_name ? '<b>' . esc_html(trim(($data['eleve']['nom'] ?? '') . ' ' . ($data['eleve']['prenom'] ?? ''))) . '</b> <span class="nc-pts">(−' . esc_html(number_format(LOGIEVAL_Exporter::not_counted_pts($data, $total_max), 2)) . ' pts au maximum)</span><br>' : '');
            return $h . implode($with_name ? ' · ' : '</li><li>', array_map('esc_html', $missing)) . '</li>';
        };
        $objective_tables = function (int $eid, array $data) use ($objectifs, $sous_by_obj, $hide_master_only, $mode_calcul, $is_class_print, $teacher_details, $total_max) {
            $h = '';
            $hidden_master_pts = 0.0;
            foreach ($objectifs as $obj) {
                if ($hide_master_only && !empty($obj['maitre_seulement'])) {
                    $hidden_master_pts += (float)($data['details']['radio_'.(int)$obj['id']]['pts'] ?? 0.0);
                    continue;
                }
                $rows = LOGIEVAL_Exporter::objective_rows($obj, $sous_by_obj[(int)$obj['id']] ?? [], $data, $mode_calcul);
                $h .= '<div class="obj"><div class="obj-title' . (!empty($obj['maitre_seulement']) ? ' maitre' : '') . '">' . (!empty($obj['maitre_seulement']) ? '[Maître] ' : '') . esc_html($obj['libelle']) . (LOGIEVAL_Calculator::coef_label($obj) !== '' ? ' <span class="coef">' . esc_html(LOGIEVAL_Calculator::coef_label($obj)) . '</span>' : '') . '</div>';
                $h .= '<table><thead><tr><th>Sous-critère</th><th class="c-pts">Point obtenu</th>' . ($is_class_print ? '<th class="c-det">Détail enseignants</th>' : '') . '</tr></thead><tbody>';
                foreach ($rows as $r) {
                    $cls = $r[2] === 'ne' ? 'ne' : ($r[2] === 'oui' || ($r[4] ?? 0) > 0 ? 'ok' : ($r[2] === 'egalite' ? 'eq' : 'ko'));
                    $h .= '<tr><td>' . esc_html($r[0]) . '</td><td class="c-pts ' . $cls . '">' . esc_html($r[1]) . '</td>';
                    if ($is_class_print) {
                        $h .= '<td class="c-det">';
                        foreach (($teacher_details[$eid][(int)$r[3]] ?? []) as $td) {
                            $vote_label = ((int)$td['vote_set'] === 1) ? ($td['vote'] === 'oui' ? 'Oui' : ($td['vote'] === 'non' ? 'Non' : 'Sans avis')) : 'Non renseigné';
                            $h .= '<div class="td"><b>' . esc_html($td['ens_nom']) . ' :</b> ' . esc_html($vote_label) . (!empty($td['commentaire']) ? ' <i>' . esc_html($td['commentaire']) . '</i>' : '') . '</div>';
                        }
                        $h .= '</td>';
                    }
                    $h .= '</tr>';
                }
                $h .= '</tbody></table></div>';
            }
            if ($hide_master_only && $hidden_master_pts > 0) {
                $h .= '<p class="info-line"><b>Objectifs du maître de classe :</b> ' . esc_html(number_format($hidden_master_pts, 2)) . ' pts (détail visible par le maître de classe)</p>';
            }
            $nc_pts = LOGIEVAL_Exporter::not_counted_pts($data, $total_max);
            if ($nc_pts > 0.001) {
                $h .= '<p class="info-line nc-note"><b>Critères non décomptés :</b> ' . esc_html(number_format($nc_pts, 2)) . ' pts retirés du maximum (' . esc_html(number_format((float)$data['max'], 2)) . ' pts au lieu de ' . esc_html(number_format($total_max, 2)) . '). ' . esc_html(LOGIEVAL_Exporter::NOT_COUNTED_NOTE) . '</p>';
            }
            return $h;
        };
        ?><!doctype html>
        <html lang="fr">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?=esc_html($title)?></title>
            <style>
                @page { size: A4; margin: 0; }
                * { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                html, body { margin: 0; padding: 0; background: #E9ECEF; }
                body { font-family: "Century Gothic", "URW Gothic L", "URW Gothic", "Avant Garde", "Poppins", Arial, sans-serif; font-size: 10pt; color: #313A45; }
                .toolbar { position: sticky; top: 0; z-index: 5; display: flex; align-items: center; gap: 14px; padding: 10px 16px; background: #313A45; color: #fff; font-family: Arial, sans-serif; font-size: 14px; }
                .toolbar a { color: #F5C400; font-weight: 700; text-decoration: none; }
                .toolbar button { padding: 8px 16px; border: 0; border-radius: 999px; background: #F5C400; color: #313A45; font-weight: 700; cursor: pointer; }
                .page { width: 210mm; min-height: 297mm; margin: 14px auto; padding: 14mm 16mm 16mm; -webkit-box-decoration-break: clone; box-decoration-break: clone; background: #fff; box-shadow: 0 4px 18px rgba(0,0,0,.12); break-after: page; page-break-after: always; position: relative; }
                .page:last-of-type { break-after: auto; page-break-after: auto; }
                .band { display: flex; align-items: center; justify-content: space-between; gap: 16px; background: #313A45; color: #fff; padding: 10px 14px; }
                .band img { height: 34px; width: auto; }
                .band-txt { text-align: right; }
                .band-title { font-size: 15pt; font-weight: 700; line-height: 1.2; }
                .band-sub { font-size: 8pt; opacity: .9; margin-top: 3px; }
                .band-rule { height: 4px; background: #F5C400; margin: 0 0 14px; }
                .info { border: 1px solid #C9D2DC; background: #F6F8FA; padding: 8px 10px; margin: 0 0 14px; }
                .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 18px; }
                .cell .k { font-size: 6.5pt; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #5B6673; }
                .cell .v { font-size: 9pt; margin-top: 1px; }
                .cell .v.hl { color: #067030; font-weight: 700; }
                .cell.wide { margin-top: 6px; }
                .section { font-size: 12pt; font-weight: 700; margin: 16px 0 8px; padding-bottom: 4px; border-bottom: 2px solid #F5C400; }
                .grade { display: grid; grid-template-columns: 1fr 34%; border: 1px solid #C9D2DC; }
                .grade .who { padding: 12px 14px; }
                .grade .who .k { font-size: 6.5pt; font-weight: 700; text-transform: uppercase; color: #5B6673; }
                .grade .who .name { font-size: 14pt; font-weight: 700; margin: 4px 0 6px; }
                .grade .who .pts { font-size: 8.5pt; }
                .grade .note { background: #E8F3EC; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 10px; }
                .grade .note .k { font-size: 6.5pt; font-weight: 700; text-transform: uppercase; color: #5B6673; }
                .grade .note .n { font-size: 34pt; font-weight: 700; color: #067030; line-height: 1.1; }
                .grade .note .n small { font-size: 12pt; color: #5B6673; font-weight: 400; }
                .obj { break-inside: avoid; page-break-inside: avoid; margin: 0 0 10px; }
                .obj-title { font-weight: 700; font-size: 9pt; margin: 10px 0 4px; }
                .obj-title.maitre { color: #92400E; }
                .obj-title .coef { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 8px; background: #FFF1C2; color: #6b5100; font-size: 8pt; }
                table { width: 100%; border-collapse: collapse; }
                th { background: #313A45; color: #fff; font-size: 7.5pt; font-weight: 700; text-align: left; padding: 4px 7px; border: 1px solid #313A45; }
                td { font-size: 8pt; line-height: 1.35; padding: 5px 7px; border: 1px solid #C9D2DC; vertical-align: top; }
                tr { break-inside: avoid; page-break-inside: avoid; }
                .c-pts { width: 27%; text-align: center; font-weight: 700; }
                th.c-pts { text-align: center; }
                .c-det { width: 30%; font-weight: 400; text-align: left; }
                .ok { color: #067030; } .ko { color: #B00000; } .eq { color: #B45309; }
                td.ne { color: #6B7280; font-weight: 400; font-style: italic; font-size: 8pt; }
                .nc-note { background: #F3F4F6; border-left: 3px solid #9CA3AF; padding: 5px 8px; }
                .nobs { background: #F3F4F6; border-left: 4px solid #313A45; padding: 8px 12px; font-size: 9pt; }
                .nobs ul { margin: 0 0 6px; padding-left: 16px; } .nobs li { margin: 0 0 4px; }
                .nobs p { margin: 0; font-size: 8.5pt; } .nobs .nc-pts { color: #5B6673; font-size: 8pt; }
                .td { font-size: 7pt; line-height: 1.25; margin: 0 0 2px; } .td i { color: #5B6673; }
                .info-line { font-size: 8pt; margin: 6px 0 0; }
                .closing { margin-top: 22px; padding-top: 8px; border-top: 1px solid #C9D2DC; font-size: 7.5pt; font-style: italic; color: #5B6673; }
                .warn { border: 1px solid #F5C400; background: #FFFBE6; padding: 8px 10px; font-size: 8.5pt; margin: 0 0 12px; }
                .sum td:nth-child(n+2), .sum th:nth-child(n+2) { text-align: center; width: 18%; }
                .avg { font-weight: 700; margin: 6px 0 0; font-size: 9pt; }
                .stud + .stud { break-before: page; page-break-before: always; }
                .student-head { break-after: avoid; page-break-after: avoid; display: flex; justify-content: space-between; align-items: baseline; gap: 12px; background: #F6F8FA; border-left: 6px solid #067030; padding: 8px 12px; margin: 0 0 6px; }
                .student-head b { font-size: 12pt; } .student-head span { font-size: 9pt; font-weight: 700; color: #067030; }
                @media print {
                    html, body { background: #fff; }
                    .toolbar { display: none; }
                    .page { margin: 0; box-shadow: none; width: auto; min-height: 0; }
                }
                @media screen and (max-width: 840px) { .page { width: auto; margin: 10px; padding: 16px; min-height: 0; } }
            </style>
        </head>
        <body>
        <div class="toolbar"><a href="<?=esc_url(self::page_link(['logieval_eval'=>(int)$eval_id]))?>" onclick="if (window.opener) { window.close(); return false; } if (history.length > 1) { history.back(); return false; }">← Retour à l’évaluation</a><button type="button" onclick="window.print()">Imprimer / enregistrer en PDF</button></div>
        <?php if ($is_class_print): ?>
        <section class="page">
            <?=$band()?>
            <?=$info_grid($info_base, $class_teacher_names)?>
            <?php if ($is_partial_closure): ?>
            <div class="warn">Clôture partielle : le maître de classe a finalisé cette évaluation sans attendre <?=esc_html(implode(', ', $pending_teachers))?>.</div>
            <?php endif ?>
            <div class="section">Résultats par élève</div>
            <table class="sum">
                <thead><tr><th>Élève</th><th>Points moy.</th><th>Note /6</th><?php if ($refs): ?><th>S. préc.</th><?php endif ?></tr></thead>
                <tbody>
                <?php $notes_valid = [];
                foreach ($eleves as $summary_eleve):
                    $sid = (int)$summary_eleve['id'];
                    $sres = $results[$sid] ?? null;
                    $snote = $sres['note'] ?? null;
                    if ($snote !== null) $notes_valid[] = (float)$snote;
                ?>
                <tr>
                    <td><?=esc_html($this->print_student_label($summary_eleve))?></td>
                    <td><?= ($sres && $sres['pts'] !== null) ? esc_html(number_format((float)$sres['pts'],2).' / '.number_format((float)($sres['max'] ?? $total_max),2)) : '—' ?></td>
                    <td class="<?= $snote !== null ? ((float)$snote >= 4 ? 'ok' : 'ko') : '' ?>"><b><?= $snote !== null ? esc_html(number_format((float)$snote,1)) : '—' ?></b></td>
                    <?php if ($refs): ?><td><?= isset($refs[$sid]) ? esc_html(number_format((float)$refs[$sid],1)) : '—' ?></td><?php endif ?>
                </tr>
                <?php endforeach ?>
                </tbody>
            </table>
            <?php if ($notes_valid): ?><p class="avg">Moyenne de classe : <?=esc_html(number_format(LOGIEVAL_Calculator::round_half(array_sum($notes_valid) / count($notes_valid)), 1))?> / 6</p><?php endif ?>
            <?php $no_all = ''; foreach ($eleves as $no_el) { $no_res = $results[(int)$no_el['id']] ?? null; if ($no_res) $no_all .= $not_observed_html($no_res, true); }
            if ($no_all !== ''): ?>
            <div class="section">Ce qui n’a pas été observé</div>
            <div class="nobs"><ul><?=$no_all?></ul>
                <p><b>Non décompté :</b> aucun enseignant n’a pu observer ces critères : ils ne comptent ni dans les points obtenus ni dans le maximum de l’élève, et n’ont donc aucun effet sur sa note.</p></div>
            <?php endif ?>
            <div class="section">Enseignants de la classe</div>
            <table>
                <thead><tr><th>Enseignant</th><th style="width:26%">Rôle</th><th style="width:30%">Évaluation terminée le</th></tr></thead>
                <tbody>
                <?php foreach ($teacher_summary_rows as $teacher_row): ?>
                <tr>
                    <td><?=esc_html($teacher_row['prenom'].' '.$teacher_row['nom'])?></td>
                    <td><?=!empty($teacher_row['est_maitre']) ? 'Maître de classe' : 'Enseignant'?></td>
                    <td><?=!empty($teacher_row['date_fin']) ? esc_html(date_i18n('d.m.Y H:i', strtotime($teacher_row['date_fin']))) : '<span class="ko">Pas encore terminé</span>'?></td>
                </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </section>
        <section class="page">
            <?=$band()?>
            <div class="section">Résultats détaillés par objectif</div>
            <?php foreach ($eleves as $eleve):
                $eid = (int)$eleve['id'];
                $res = $results[$eid] ?? null;
            ?>
            <div class="stud"><div class="student-head"><b><?=esc_html($this->print_student_label($eleve))?></b><span><?= ($res && $res['note'] !== null) ? esc_html(number_format((float)$res['note'],1).' / 6 · '.number_format((float)$res['pts'],2).' / '.number_format((float)($res['max'] ?? $total_max),2).' pts') : 'pas encore évalué' ?></span></div>
            <?= $res ? $objective_tables($eid, $res) : '' ?></div>
            <?php endforeach ?>
            <p class="closing"><?=esc_html($closing)?></p>
        </section>
        <?php else: ?>
        <?php foreach ($eleves as $eleve):
            $eid = (int)$eleve['id'];
            $res = $results[$eid] ?? null;
            $student_name = trim(($eleve['prenom'] ?? '').' '.($eleve['nom'] ?? ''));
            $avg_pts = $res ? ($res['avg_pts'] ?? $res['pts'] ?? null) : null;
        ?>
        <section class="page">
            <?=$band()?>
            <?=$info_grid(array_merge([['Élève', $student_name, 'highlight']], $info_base), $class_teacher_names)?>
            <div class="section">Résultat de l’élève</div>
            <div class="grade">
                <div class="who"><div class="k">Élève</div><div class="name"><?=esc_html($student_name)?></div>
                    <div class="pts">Points obtenus : <?= $avg_pts !== null ? esc_html(number_format((float)$avg_pts,2).' / '.number_format((float)($res['max'] ?? $total_max),2).' pts') : 'pas encore évalué' ?></div>
                    <?php if (isset($refs[$eid])): ?><div class="pts">Semestre précédent : <?=esc_html(number_format((float)$refs[$eid],1))?> / 6</div><?php endif ?>
                </div>
                <div class="note"><div class="k">Note</div><div class="n"><?= ($res && $res['note'] !== null) ? esc_html(number_format((float)$res['note'],1)) : '—' ?><small> / 6</small></div></div>
            </div>
            <?php $no = $res ? $not_observed_html($res) : ''; if ($no !== ''): ?>
            <div class="section">Ce qui n’a pas été observé</div>
            <div class="nobs"><ul><?=$no?></ul>
                <p><b>Non décompté :</b> <?=esc_html(number_format(LOGIEVAL_Exporter::not_counted_pts($res, $total_max), 2))?> pts retirés du maximum. Aucun enseignant n’a pu observer ces critères : ils ne comptent ni dans les points obtenus ni dans le maximum, et n’ont donc aucun effet sur la note.</p></div>
            <?php endif ?>
        </section>
        <section class="page">
            <?=$band()?>
            <div class="section">Résultats détaillés par objectif</div>
            <?= $res ? $objective_tables($eid, $res) : '<p>Pas encore évalué.</p>' ?>
            <p class="closing"><?=esc_html($closing)?></p>
        </section>
        <?php endforeach ?>
        <?php endif ?>
        </body>
        </html><?php
        exit;
    }

    private function ajax_mark_undone(): void {
        $ens_id=LOGIEVAL_Auth::current_enseignant_id(); $eval_id=intval($_POST['eval_id'] ?? 0);
        if (!$ens_id || !$eval_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }
        $eval = LOGIEVAL_Database::get_row(LOGIEVAL_Database::t('evaluations'), ['id'=>$eval_id]);
        if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
        if ($eval['statut'] !== 'active') { wp_send_json_error(['message'=>"Une évaluation clôturée doit d'abord être réouverte."]); return; }
        if (!$this->current_teacher_can_access_eval($eval_id, $ens_id)) {
            wp_send_json_error(['message'=>"Vous n'êtes pas attribué à cette évaluation."]); return;
        }
        LOGIEVAL_Database::update(LOGIEVAL_Database::t('eval_enseignant'),['statut'=>'en_cours','date_fin'=>null],['evaluation_id'=>$eval_id,'enseignant_id'=>$ens_id]);
        LOGIEVAL_Database::update(LOGIEVAL_Database::t('evaluations'), ['last_teacher_reminder_sent'=>0], ['id'=>$eval_id]);
        wp_send_json_success();
    }

    private function ajax_master_mark_teacher_undone(): void {
        $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        $eval_id = intval($_POST['eval_id'] ?? 0);
        $teacher_id = intval($_POST['teacher_id'] ?? 0);
        if (!$ens_id || !$eval_id || !$teacher_id) {
            wp_send_json_error(['message'=>"Paramètres manquants."]);
            return;
        }

        $t = LOGIEVAL_Database::tables();
        $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
        if (!$eval) {
            wp_send_json_error(['message'=>"Évaluation introuvable."]);
            return;
        }
        if ($eval['statut'] !== 'active') {
            wp_send_json_error(['message'=>"L'évaluation doit d'abord être réouverte."]);
            return;
        }
        if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
            wp_send_json_error(['message'=>"Action réservée au maître de classe."]);
            return;
        }

        $assignment = LOGIEVAL_Database::get_row($t['eval_enseignant'], [
            'evaluation_id' => $eval_id,
            'enseignant_id' => $teacher_id,
        ]);
        if (!$assignment) {
            wp_send_json_error(['message'=>"Cet enseignant n'est pas attribué à cette évaluation."]);
            return;
        }
        if (($assignment['statut'] ?? '') !== 'termine') {
            wp_send_json_success(['updated'=>false]);
            return;
        }

        LOGIEVAL_Database::update($t['eval_enseignant'], [
            'statut' => 'en_cours',
            'date_fin' => null,
        ], [
            'evaluation_id' => $eval_id,
            'enseignant_id' => $teacher_id,
        ]);
        LOGIEVAL_Database::update($t['evaluations'], ['last_teacher_reminder_sent'=>0], ['id'=>$eval_id]);
        wp_send_json_success(['updated'=>true]);
    }

    private function ajax_save_vote(): void {
        try {
            $ens_id   = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id  = intval($_POST['eval_id']  ?? 0);
            $eleve_id = intval($_POST['eleve_id'] ?? 0);
            $sc_id    = intval($_POST['sc_id']    ?? 0);
            $vote     = sanitize_key(wp_unslash($_POST['vote'] ?? 'abstention'));
            if (!in_array($vote,['oui','non','abstention','clear'],true)) $vote = 'abstention';
            if (!$ens_id||!$eval_id||!$eleve_id||!$sc_id) {
                wp_send_json_error(['message'=>"Paramètres manquants."]); return;
            }
            $t = LOGIEVAL_Database::tables();
            $ctx = $this->validate_teacher_write_context($eval_id, $ens_id, $eleve_id, $sc_id);
            if (empty($ctx['ok'])) { wp_send_json_error(['message'=>$ctx['message']]); return; }
            $obj = $ctx['obj'];
            global $wpdb;
            $tr = LOGIEVAL_Database::t('reponses');
            // « Effacer ma réponse » : le critère redevient non renseigné (le commentaire est gardé).
            if ($vote === 'clear') {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$tr} SET vote='abstention', vote_set=0, updated_at=NOW()
                     WHERE evaluation_id=%d AND enseignant_id=%d AND eleve_id=%d AND sous_critere_id=%d",
                    $eval_id,$ens_id,$eleve_id,$sc_id
                ));
                wp_send_json_success(['saved_at'=>current_time('H:i'), 'cleared'=>true]);
                return;
            }
            // Choix unique : deux clics rapides ne doivent jamais laisser deux choix enregistrés.
            $lock = 'logieval_vote_'.$eval_id.'_'.$ens_id.'_'.$eleve_id.'_'.(int)($obj['id'] ?? 0);
            $locked_ok = (bool) $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, 5)", $lock));
            if ($obj && $obj['type'] === 'radio') {
                $vote = 'oui';
                $sibling_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM {$t['sous_criteres']} WHERE objectif_id=%d AND id!=%d",
                    (int)$obj['id'], $sc_id
                ));
                foreach ($sibling_ids as $sibling_id) {
                    $wpdb->query($wpdb->prepare(
                        "INSERT INTO {$tr} (evaluation_id,enseignant_id,eleve_id,sous_critere_id,vote,vote_set,updated_at)
                         VALUES (%d,%d,%d,%d,'abstention',0,NOW())
                         ON DUPLICATE KEY UPDATE vote='abstention', vote_set=0, updated_at=NOW()",
                        $eval_id,$ens_id,$eleve_id,(int)$sibling_id
                    ));
                }
            }
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$tr} (evaluation_id,enseignant_id,eleve_id,sous_critere_id,vote,vote_set,updated_at)
                 VALUES (%d,%d,%d,%d,%s,1,NOW())
                 ON DUPLICATE KEY UPDATE vote=VALUES(vote), vote_set=1, updated_at=NOW()",
                $eval_id,$ens_id,$eleve_id,$sc_id,$vote
            ));
            if ($obj && $obj['type'] === 'radio') {
                // Garde-fou : un seul choix enregistré pour cet objectif (le dernier).
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$tr} r INNER JOIN {$t['sous_criteres']} sc ON sc.id=r.sous_critere_id
                     SET r.vote='abstention', r.vote_set=0
                     WHERE r.evaluation_id=%d AND r.enseignant_id=%d AND r.eleve_id=%d AND sc.objectif_id=%d AND r.sous_critere_id!=%d",
                    $eval_id,$ens_id,$eleve_id,(int)$obj['id'],$sc_id
                ));
            }
            if ($locked_ok) $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock));
            if ($wpdb->last_error) {
                error_log('LogiEval save vote DB error: ' . $wpdb->last_error);
                wp_send_json_error(['message'=>'Erreur base de données. Réessayez ou contactez l’administrateur.']); return;
            }
            wp_send_json_success(['saved_at'=>current_time('H:i')]);
        } catch (Exception $e) {
            error_log('LogiEval save vote exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    /**
     * « Tout Oui » : met Oui aux sous-critères Oui/Non qui ne sont pas encore renseignés,
     * pour un élève (tous les objectifs ou un seul). Ne remplace jamais une réponse déjà donnée,
     * ignore les objectifs « Non évaluable » et ceux réservés au maître de classe.
     */
    private function ajax_fill_yes(): void {
        try {
            global $wpdb;
            $ens_id   = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id  = intval($_POST['eval_id']  ?? 0);
            $eleve_id = intval($_POST['eleve_id'] ?? 0);
            $obj_id   = intval($_POST['obj_id']   ?? 0);
            if (!$ens_id || !$eval_id || !$eleve_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }
            $ctx = $this->validate_teacher_write_context($eval_id, $ens_id, $eleve_id);
            if (empty($ctx['ok'])) { wp_send_json_error(['message'=>$ctx['message']]); return; }
            $t = LOGIEVAL_Database::tables();
            $sql = "SELECT sc.id FROM {$t['sous_criteres']} sc
                    INNER JOIN {$t['objectifs']} o ON o.id = sc.objectif_id
                    WHERE " . ( LOGIEVAL_Demo::is_demo_eval($ctx['eval']) && LOGIEVAL_Demo::objective_ids_for_eval($ctx['eval']) ? 'o.id IN (' . implode(',', LOGIEVAL_Demo::objective_ids_for_eval($ctx['eval'])) . ')' : 'o.actif = 1' ) . " AND o.type = 'checkbox' AND o.maitre_seulement = 0
                      AND o.id NOT IN (SELECT objectif_id FROM {$t['non_evaluables']} WHERE evaluation_id=%d AND enseignant_id=%d AND eleve_id=%d)
                      AND sc.id NOT IN (SELECT sous_critere_id FROM {$t['reponses']} WHERE evaluation_id=%d AND enseignant_id=%d AND eleve_id=%d AND vote_set=1)";
            $args = [$eval_id, $ens_id, $eleve_id, $eval_id, $ens_id, $eleve_id];
            if ($obj_id) { $sql .= " AND o.id=%d"; $args[] = $obj_id; }
            $sc_ids = array_map('intval', $wpdb->get_col($wpdb->prepare($sql, ...$args)) ?: []);
            foreach ($sc_ids as $sc_id) {
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$t['reponses']} (evaluation_id,enseignant_id,eleve_id,sous_critere_id,vote,vote_set,updated_at)
                     VALUES (%d,%d,%d,%d,'oui',1,NOW())
                     ON DUPLICATE KEY UPDATE vote=IF(vote_set=1, vote, 'oui'), vote_set=1, updated_at=NOW()",
                    $eval_id, $ens_id, $eleve_id, $sc_id
                ));
            }
            if ($wpdb->last_error) {
                error_log('LogiEval fill yes DB error: ' . $wpdb->last_error);
                wp_send_json_error(['message'=>'Erreur base de données. Réessayez ou contactez l’administrateur.']); return;
            }
            wp_send_json_success(['sc_ids'=>$sc_ids, 'saved_at'=>current_time('H:i')]);
        } catch (Exception $e) {
            error_log('LogiEval fill yes exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_save_comment(): void {
        try {
            $ens_id     = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id    = intval($_POST['eval_id']  ?? 0);
            $eleve_id   = intval($_POST['eleve_id'] ?? 0);
            $sc_id      = intval($_POST['sc_id']    ?? 0);
            $commentaire = mb_substr(sanitize_textarea_field(wp_unslash($_POST['commentaire'] ?? '')), 0, 2000);
            if (!$ens_id||!$eval_id||!$eleve_id||!$sc_id) {
                wp_send_json_error(['message'=>"Paramètres manquants."]); return;
            }
            $t = LOGIEVAL_Database::tables();
            $ctx = $this->validate_teacher_write_context($eval_id, $ens_id, $eleve_id, $sc_id);
            if (empty($ctx['ok'])) { wp_send_json_error(['message'=>$ctx['message']]); return; }
            global $wpdb;
            $tr = $t['reponses'];
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$tr} (evaluation_id,enseignant_id,eleve_id,sous_critere_id,vote,vote_set,commentaire,updated_at)
                 VALUES (%d,%d,%d,%d,'abstention',0,%s,NOW())
                 ON DUPLICATE KEY UPDATE commentaire=VALUES(commentaire), updated_at=NOW()",
                $eval_id,$ens_id,$eleve_id,$sc_id,$commentaire
            ));
            if ($wpdb->last_error) {
                error_log('LogiEval save comment DB error: ' . $wpdb->last_error);
                wp_send_json_error(['message'=>'Erreur base de données. Réessayez ou contactez l’administrateur.']); return;
            }
            wp_send_json_success();
        } catch (Exception $e) {
            error_log('LogiEval save comment exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_save_arbitrage(): void {
        try {
            $ens_id   = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id  = intval($_POST['eval_id']  ?? 0);
            $eleve_id = intval($_POST['eleve_id'] ?? 0);
            $sc_id    = intval($_POST['sc_id']    ?? 0);
            $decision = intval($_POST['decision'] ?? 0) ? 1 : 0;
            if (!$ens_id||!$eval_id||!$eleve_id||!$sc_id) {
                wp_send_json_error(['message'=>"Paramètres manquants."]); return;
            }
            $eval = LOGIEVAL_Database::get_row(LOGIEVAL_Database::t('evaluations'),['id'=>$eval_id]);
            if (!$eval) { wp_send_json_error(['message'=>"Évaluation introuvable."]); return; }
            if ($eval['statut'] !== 'active') { wp_send_json_error(['message'=>"Une évaluation clôturée doit d'abord être réouverte."]); return; }
            if (!LOGIEVAL_Auth::is_maitre($ens_id,(int)$eval['classe_id'])) {
                wp_send_json_error(['message'=>"Réservé au maître de classe."]); return;
            }
            $t = LOGIEVAL_Database::tables();
            $eleve = LOGIEVAL_Database::get_row($t['eleves'], ['id'=>$eleve_id]);
            $sc = LOGIEVAL_Database::get_row($t['sous_criteres'], ['id'=>$sc_id]);
            if (!$eleve || (int)$eleve['classe_id'] !== (int)$eval['classe_id'] || !$sc) {
                wp_send_json_error(['message'=>"Données incompatibles avec cette évaluation."]); return;
            }
            global $wpdb;
            $ta = LOGIEVAL_Database::t('arbitrages');
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$ta} (evaluation_id,eleve_id,sous_critere_id,decision,updated_at)
                 VALUES (%d,%d,%d,%d,NOW())
                 ON DUPLICATE KEY UPDATE decision=VALUES(decision),updated_at=NOW()",
                $eval_id,$eleve_id,$sc_id,$decision
            ));
            if ($wpdb->last_error) {
                error_log('LogiEval save arbitrage DB error: ' . $wpdb->last_error);
                wp_send_json_error(['message'=>'Erreur base de données. Réessayez ou contactez l’administrateur.']); return;
            }
            wp_send_json_success(['decision'=>$decision]);
        } catch (Exception $e) {
            error_log('LogiEval save arbitrage exception: ' . $e->getMessage());
            wp_send_json_error(['message'=>'Erreur inattendue. Réessayez ou contactez l’administrateur.']);
        }
    }

    private function ajax_toggle_ne(): void {
        try {
            $ens_id   = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id  = intval($_POST['eval_id']  ?? 0);
            $eleve_id = intval($_POST['eleve_id'] ?? 0);
            $obj_id   = intval($_POST['obj_id']   ?? 0);
            $active   = intval($_POST['active']   ?? 1); // 1=mark NE, 0=remove NE

            if (!$ens_id || !$eval_id || !$eleve_id || !$obj_id) {
                wp_send_json_error(['message' => "Paramètres manquants."]); return;
            }

            // Cannot mark NE on maitre-only objectives
            $t   = LOGIEVAL_Database::tables();
            $obj = LOGIEVAL_Database::get_row($t['objectifs'], ['id' => $obj_id]);
            if (!$obj) { wp_send_json_error(['message' => "Objectif introuvable."]); return; }
            if ($obj['maitre_seulement']) {
                wp_send_json_error(['message' => "Cet objectif est réservé au maître de classe."]); return;
            }

            // Verify teacher is assigned to this evaluation
            $ee = LOGIEVAL_Database::get_row($t['eval_enseignant'],
                ['evaluation_id' => $eval_id, 'enseignant_id' => $ens_id]);
            if (!$ee) { wp_send_json_error(['message' => "Vous n'êtes pas attribué à cette évaluation."]); return; }
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id' => $eval_id]);
            if (!$eval || $eval['statut'] !== 'active') {
                wp_send_json_error(['message' => "Une évaluation clôturée doit d'abord être réouverte."]); return;
            }
            if (($ee['statut'] ?? '') === 'termine') {
                wp_send_json_error(['message' => "Votre évaluation est déjà marquée comme terminée. Réouvrez-la avant de modifier vos réponses."]); return;
            }
            $eleve = LOGIEVAL_Database::get_row($t['eleves'], ['id' => $eleve_id]);
            if (!$eval || !$eleve || (int)$eleve['classe_id'] !== (int)$eval['classe_id']) {
                wp_send_json_error(['message' => "Élève non lié à cette évaluation."]); return;
            }

            $tne = LOGIEVAL_Database::t('non_evaluables');
            global $wpdb;

            if ($active) {
                // Mark as non-evaluable — upsert
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$tne} (evaluation_id, enseignant_id, eleve_id, objectif_id)
                     VALUES (%d,%d,%d,%d)
                     ON DUPLICATE KEY UPDATE created_at=NOW()",
                    $eval_id, $ens_id, $eleve_id, $obj_id
                ));
                // LogiOne 1.28 : les réponses déjà données sont GARDÉES (mises de côté, elles ne comptent pas) ;
                // « Rétablir » les fait revenir. Auparavant elles étaient effacées sans retour possible.
            } else {
                // Remove non-evaluable flag
                $wpdb->delete($tne, [
                    'evaluation_id' => $eval_id,
                    'enseignant_id' => $ens_id,
                    'eleve_id'      => $eleve_id,
                    'objectif_id'   => $obj_id,
                ]);
            }

            if ($wpdb->last_error) {
                error_log('LogiEval toggle NE DB error: ' . $wpdb->last_error);
                wp_send_json_error(['message' => "Erreur base de données. Réessayez ou contactez l’administrateur."]); return;
            }
            wp_send_json_success(['active' => $active]);
        } catch (Exception $e) {
            error_log('LogiEval toggle NE exception: ' . $e->getMessage());
            wp_send_json_error(['message' => "Erreur inattendue. Réessayez ou contactez l’administrateur."]);
        }
    }

    private function ajax_delete_evaluation(): void {
        try {
            $ens_id  = LOGIEVAL_Auth::current_enseignant_id();
            $eval_id = intval($_POST['eval_id'] ?? 0);

            if (!$ens_id) {
                wp_send_json_error(['message' => "Session expirée."]); return;
            }
            if (!$eval_id) {
                wp_send_json_error(['message' => "Identifiant manquant."]); return;
            }

            $t    = LOGIEVAL_Database::tables();
            $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id' => $eval_id]);
            if (!$eval) {
                wp_send_json_error(['message' => "Évaluation introuvable."]); return;
            }

            // Only the maître de classe can delete
            if (!LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id'])) {
                wp_send_json_error(['message' => "Seul le maître de classe peut supprimer une évaluation."]); return;
            }

            global $wpdb;

            // 1.56.39 : archivée dans la corbeille du maître de classe avant d'être retirée.
            if (!class_exists('LOGIEVAL_Trash') || !LOGIEVAL_Trash::archive_and_delete($eval_id, $ens_id)) {
                wp_send_json_error(['message' => "La suppression n'a pas pu être faite (archivage impossible). Rien n'a été effacé."]); return;
            }

            if ($wpdb->last_error) {
                error_log('LogiEval delete evaluation DB error: ' . $wpdb->last_error);
                wp_send_json_error(['message' => "Erreur base de données. Réessayez ou contactez l’administrateur."]); return;
            }

            wp_send_json_success(['deleted' => $eval_id]);

        } catch (Exception $e) {
            error_log('LogiEval delete evaluation exception: ' . $e->getMessage());
            wp_send_json_error(['message' => "Erreur inattendue. Réessayez ou contactez l’administrateur."]);
        }
    }

    private function ajax_get_others_responses(): void {
        $ens_id = LOGIEVAL_Auth::current_enseignant_id();
        $is_site_admin = current_user_can( 'lp_eval_admin' ) && !$ens_id;
        $eval_id = intval($_POST['eval_id'] ?? 0);
        if ((!$ens_id && !$is_site_admin) || !$eval_id) { wp_send_json_error(['message'=>"Paramètres manquants."]); return; }
        if (!$this->current_teacher_can_access_eval($eval_id, $ens_id)) {
            wp_send_json_error(['message'=>"Vous n'êtes pas attribué à cette évaluation."]); return;
        }

        global $wpdb;
        $t = LOGIEVAL_Database::tables();
        $eval = LOGIEVAL_Database::get_row($t['evaluations'], ['id'=>$eval_id]);
        if (!$eval || (!$is_site_admin && !LOGIEVAL_Auth::is_maitre($ens_id, (int)$eval['classe_id']) && !self::admin_observer($ens_id, $eval_id))) {
            wp_send_json_error(['message'=>"Accès réservé au maître de classe."]); return;
        }

        // Get vote tallies and colleague names grouped by (eleve_id, sc_id)
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.eleve_id, r.sous_critere_id AS sc_id, r.enseignant_id, r.vote,
                    CONCAT(e.prenom,' ',e.nom) AS ens_nom
             FROM {$t['reponses']} r
             INNER JOIN {$t['enseignants']} e ON e.id=r.enseignant_id
             WHERE r.evaluation_id=%d AND r.vote_set=1" . self::counted_votes_sql('r') . "
             ORDER BY e.nom, e.prenom",
            $eval_id
        ), ARRAY_A) ?: [];

        $grouped = [];
        foreach ($rows as $row) {
            $key = (int)$row['eleve_id'] . '_' . (int)$row['sc_id'];
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'eleve_id'      => (int)$row['eleve_id'],
                    'sc_id'         => (int)$row['sc_id'],
                    'nb_oui'        => 0,
                    'nb_non'        => 0,
                    'nb_abs'        => 0,
                    'oui_teachers'  => [],
                    'non_teachers'  => [],
                    'abs_teachers'  => [],
                ];
            }
            if ($row['vote'] === 'oui') {
                $grouped[$key]['nb_oui']++;
                if ((int)$row['enseignant_id'] !== $ens_id) $grouped[$key]['oui_teachers'][] = $row['ens_nom'];
            } elseif ($row['vote'] === 'non') {
                $grouped[$key]['nb_non']++;
                if ((int)$row['enseignant_id'] !== $ens_id) $grouped[$key]['non_teachers'][] = $row['ens_nom'];
            } elseif ($row['vote'] === 'abstention') {
                $grouped[$key]['nb_abs']++;
                if ((int)$row['enseignant_id'] !== $ens_id) $grouped[$key]['abs_teachers'][] = $row['ens_nom'];
            }
        }
        wp_send_json_success(array_values($grouped));
    }
}
