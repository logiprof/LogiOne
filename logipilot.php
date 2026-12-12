<?php
/**
 * Plugin Name: LogiOne
 * Description: La suite pédagogique de LogiProf : LogiNotes, LogiProgress, LogiExam et LogiClass réunis, avec permissions par rôle, relevés de progression figés et publication des résultats LogiExam vers LogiNotes.
 * Version: 1.56.46
 * Update URI: https://github.com/logiprof/LogiOne
 * Author: LogiProf
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Text Domain: logipilot
 */

if (!defined('ABSPATH')) {
    exit;
}

define('LOGIPILOT_VERSION', '1.56.46');
define('LOGIPILOT_FILE', __FILE__);
define('LOGIPILOT_DIR', plugin_dir_path(__FILE__));
define('LOGIPILOT_URL', plugin_dir_url(__FILE__));

// 1.56.27 : pendant une mise à jour, WordPress recopie les fichiers un à un. Si l'un d'eux manque encore,
// LogiOne ne se charge pas pour cette seule requête (le site répond normalement) au lieu d'une erreur fatale.
foreach (array(
    'core/class-lp-plugin.php',
    'core/class-lp-permissions.php',
    'core/class-lp-log.php',
    'core/class-lp-spaces.php',
    'core/class-lp-updater.php',
    'integration/class-lp-install.php',
    'integration/class-lp-progress-service.php',
    'integration/class-lp-snapshots.php',
    'integration/class-lp-links.php',
    'integration/class-lp-publisher.php',
    'integration/class-lp-admin.php',
    'integration/class-lp-portal.php',
    'integration/class-lp-layout.php',
    'integration/class-lp-diagnostic.php',
    'integration/class-lp-tutorials.php',
) as $logipilot_core_file) {
    if (!is_readable(LOGIPILOT_DIR . $logipilot_core_file)) {
        return;
    }
    require_once LOGIPILOT_DIR . $logipilot_core_file;
}
unset($logipilot_core_file);

register_activation_hook(__FILE__, array('LogiPilot_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('LogiPilot_Plugin', 'deactivate'));

LogiPilot_Plugin::boot();
LogiPilot_Updater::boot(); // 1.38.0 : mises à jour depuis GitHub (logiprof/LogiOne)

/*
 * 1.56.42 : le lecteur PDF Embedder (et toute page chargée dans un cadre) ne doit pas être renvoyé vers la page
 * d'accueil personnelle de LogiAdmin (« Accueil selon groupe ») : sinon le PDF d'une leçon affiche LogiClass
 * ou l'accueil de l'élève à la place du document. Corrigé aussi dans LogiAdmin 1.0.10.
 */
add_action('template_redirect', function () {
    if (!class_exists('Logiprof_UM_Connected_Home')) {
        return;
    }
    $dest = isset($_SERVER['HTTP_SEC_FETCH_DEST']) ? strtolower(sanitize_text_field(wp_unslash($_SERVER['HTTP_SEC_FETCH_DEST']))) : '';
    $embedded = '' !== $dest && 'document' !== $dest;
    foreach (array_keys((array) $_GET) as $key) { // phpcs:ignore WordPress.Security.NonceVerification
        if (0 === strpos((string) $key, 'pdfemb') || 0 === strpos((string) $key, 'pdf-embedder')) {
            $embedded = true;
        }
    }
    if ($embedded) {
        remove_action('template_redirect', array('Logiprof_UM_Connected_Home', 'redirect_logged_in_front_page'), 1);
    }
}, 0);
