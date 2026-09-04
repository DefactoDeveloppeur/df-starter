<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Meta viewport accessible (zoom autorisé) sur le front.
 *
 * Divi injecte un viewport avec « maximum-scale=1.0, user-scalable=0 » qui
 * empêche le zoom. On le remplace par une version zoomable. Si un viewport est
 * déjà géré ailleurs (snippet dans le thème enfant, thème bloc, header.php
 * d'un thème classique), on ne touche à rien.
 */
class DFS_Viewport_Meta
{
    const CONTENT = 'width=device-width, initial-scale=1.0, maximum-scale=5.0, user-scalable=1';

    public function register(): void
    {
        // Priorité 0 : on passe avant le callback de Divi (priorité 10) pour pouvoir le retirer.
        add_action('wp_head', [$this, 'output'], 0);
    }

    public function output(): void
    {
        if (is_admin() || is_feed()) {
            return;
        }

        // Le snippet historique est déjà présent dans le thème enfant : il fait le travail.
        if (function_exists('custom_et_add_viewport_meta')) {
            return;
        }

        // Divi : on retire son viewport non zoomable et on sort le nôtre.
        if (has_action('wp_head', 'et_add_viewport_meta')) {
            remove_action('wp_head', 'et_add_viewport_meta');
            $this->print_meta();
            return;
        }

        // Thème bloc : WordPress gère déjà le viewport.
        if (has_action('wp_head', '_block_template_viewport_meta')) {
            return;
        }

        // Thème classique : header.php déclare généralement le viewport lui-même.
        if ($this->theme_header_has_viewport()) {
            return;
        }

        $this->print_meta();
    }

    private function print_meta(): void
    {
        echo '<meta name="viewport" content="' . esc_attr(self::CONTENT) . '" />' . "\n";
    }

    private function theme_header_has_viewport(): bool
    {
        $candidates = array_unique([
            get_stylesheet_directory() . '/header.php',
            get_template_directory() . '/header.php',
        ]);

        foreach ($candidates as $file) {
            if (!is_readable($file)) {
                continue;
            }
            $contents = file_get_contents($file);
            if ($contents !== false && stripos($contents, 'name="viewport"') !== false) {
                return true;
            }
        }

        return false;
    }
}
