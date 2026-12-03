<?php
/**
 * LogiOne 1.56.25 : page LogiEval en mode application.
 * La page qui contient [logieval_login] s'affiche sans l'en-tête, le menu, le titre ni le pied de page du thème :
 * LogiEval occupe tout l'écran, sans défilement gauche-droite, sur ordinateur comme sur téléphone.
 * Installée sur l'écran d'accueil (manifeste), elle s'ouvre sans les barres du navigateur.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#313A45">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="LogiEval">
<link rel="manifest" href="<?php echo esc_url( LOGIEVAL_Public::manifest_url() ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( LOGIEVAL_URL . 'assets/logieval-app-icon.png' ); ?>">
<?php wp_head(); ?>
<style>
html, body.lge-app-mode { margin: 0 !important; padding: 0 !important; max-width: 100%; overflow-x: hidden; background: #EEF0EB; }
body.lge-app-mode { min-height: 100vh; min-height: 100dvh; }
body.lge-app-mode .lge-app-main { width: 100%; max-width: 100%; margin: 0; padding: 0 0 env(safe-area-inset-bottom); }
body.lge-app-mode .lge-app-main > * { max-width: 100%; }
/* Hors du thème : plus besoin de sortir de la colonne du contenu. */
body.lge-app-mode .logieval-app { left: 0 !important; width: 100% !important; max-width: 100% !important; margin: 0 !important; min-height: 100vh; min-height: 100dvh; }
body.lge-app-mode .lge-hero { padding-top: env(safe-area-inset-top); }
.lge-fs-btn { display: inline-flex; align-items: center; gap: 6px; background: transparent; color: inherit; border: 1px solid rgba(255,255,255,.45); border-radius: 999px; padding: 5px 12px; font: inherit; font-weight: 600; cursor: pointer; }
.lge-fs-btn:hover { background: rgba(255,255,255,.12); }
</style>
</head>
<body <?php body_class( 'lge-app-mode' ); ?>>
<?php if ( function_exists( 'wp_body_open' ) ) { wp_body_open(); } ?>
<main class="lge-app-main">
<?php
while ( have_posts() ) {
	the_post();
	the_content();
}
?>
</main>
<script>
(function () {
	// Bouton « Plein écran » (ordinateur, Android) : le navigateur n'autorise le plein écran qu'après un clic.
	var d = document, el = d.documentElement;
	var req = el.requestFullscreen || el.webkitRequestFullscreen;
	var standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
	if (!req || standalone) { return; }
	function inFs() { return d.fullscreenElement || d.webkitFullscreenElement; }
	function add() {
		var bar = d.querySelector('.lge-user');
		if (!bar || bar.querySelector('.lge-fs-btn')) { return; }
		var b = d.createElement('button');
		b.type = 'button';
		b.className = 'lge-fs-btn';
		function label() { b.textContent = inFs() ? '⤡ Quitter le plein écran' : '⛶ Plein écran'; }
		label();
		b.addEventListener('click', function () {
			if (inFs()) { (d.exitFullscreen || d.webkitExitFullscreen).call(d); } else { req.call(el); }
		});
		d.addEventListener('fullscreenchange', label);
		d.addEventListener('webkitfullscreenchange', label);
		bar.insertBefore(b, bar.firstChild);
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', add); } else { add(); }
}());
</script>
<?php wp_footer(); ?>
</body>
</html>
