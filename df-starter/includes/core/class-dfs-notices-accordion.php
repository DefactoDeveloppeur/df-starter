<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Regroupe les notices d'admin des extensions tierces dans un accordéon replié
 * (avec le nombre de notices en attente dans l'en-tête).
 *
 * Le regroupement se fait côté JS, après que common.js de WordPress a déplacé
 * les notices sous le H1 de la page : c'est le seul moment où l'on connaît
 * leur position définitive, quel que soit le hook qui les a émises.
 *
 * Sont laissées visibles (jamais repliées) :
 *  - les notices de ce plugin (classe « dfs-notice » ou attribut data-dfs-keep) ;
 *  - les retours d'action contextuels (#message, .settings-error, .notice-success) ;
 *  - les notices « inline » ou masquées, qui ne sont pas des bandeaux de page.
 */
class DFS_Notices_Accordion
{
    /** Classe à poser sur une notice pour qu'elle échappe à l'accordéon. */
    const KEEP_CLASS = 'dfs-notice';

    public function register(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    public function enqueue(): void
    {
        /**
         * Permet de désactiver l'accordéon (globalement ou selon l'écran).
         *
         * @param bool $enabled
         */
        if (!apply_filters('dfs_notices_accordion_enabled', true)) {
            return;
        }

        wp_enqueue_script(
            'dfs-notices-accordion',
            DFS_URL . 'assets/js/notices-accordion.js',
            ['jquery', 'common'],
            DFS_Assets::asset_version('assets/js/notices-accordion.js'),
            true
        );

        /**
         * Sélecteurs CSS des notices à laisser hors de l'accordéon.
         *
         * @param string[] $selectors
         */
        $keep = apply_filters('dfs_notices_accordion_keep_selectors', [
            '.' . self::KEEP_CLASS,
            '[data-dfs-keep]',
            '#message',
            '.settings-error',
            '.notice-success',
            '.inline',
            '.below-h2',
            '.hidden',
            '.update-nag',
        ]);

        wp_localize_script('dfs-notices-accordion', 'dfsNoticesAccordion', [
            'keepSelectors' => array_values(array_filter(array_map('strval', (array) $keep))),
            // Paires [singulier, pluriel] : le JS choisit selon le nombre.
            'i18n'          => [
                'title'    => __('Notifications des extensions', 'df-starter'),
                'pending'  => [__('%d en attente', 'df-starter'), __('%d en attente', 'df-starter')],
                'errors'   => [__('%d erreur', 'df-starter'), __('%d erreurs', 'df-starter')],
                'warnings' => [__('%d avertissement', 'df-starter'), __('%d avertissements', 'df-starter')],
                'infos'    => [__('%d information', 'df-starter'), __('%d informations', 'df-starter')],
                'show'     => __('Afficher les notifications', 'df-starter'),
                'hide'     => __('Masquer les notifications', 'df-starter'),
            ],
        ]);
    }
}
