<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Règles de cache navigateur (Expires / Cache-Control / types MIME) écrites
 * dans le .htaccess de la racine du site, entre les marqueurs
 * « # BEGIN DF Starter » / « # END DF Starter ».
 *
 * Le bloc est (ré)écrit à l'activation du plugin et à chaque changement de
 * version ou de règles (détecté au admin_init via une empreinte stockée en
 * option), ce qui couvre aussi les mises à jour automatiques. Il est retiré à
 * la désactivation. Sans Apache/LiteSpeed ou si le fichier n'est pas
 * accessible en écriture, on ne fait rien et on avertit l'administrateur.
 */
class DFS_Htaccess_Cache
{
    const MARKER      = 'DF Starter';
    const OPTION_HASH = 'dfs_htaccess_cache_hash';

    public function register(): void
    {
        add_action('admin_init', [$this, 'maybe_apply']);
        add_action('admin_notices', [$this, 'unwritable_notice']);
    }

    /** Activation du plugin. */
    public static function on_activation(): void
    {
        self::apply();
    }

    /** Désactivation du plugin : on retire notre bloc. */
    public static function on_deactivation(): void
    {
        self::remove();
        delete_option(self::OPTION_HASH);
    }

    /**
     * Réapplique le bloc si les règles ou la version du plugin ont changé
     * depuis la dernière écriture (mise à jour du plugin, règles filtrées…).
     */
    public function maybe_apply(): void
    {
        if (!current_user_can('activate_plugins') || wp_doing_ajax()) {
            return;
        }

        if (!self::is_enabled()) {
            return;
        }

        if (get_option(self::OPTION_HASH) === self::hash()) {
            return;
        }

        self::apply();
    }

    public static function apply(): bool
    {
        if (!self::is_enabled() || !self::is_apache()) {
            return false;
        }

        $file = self::htaccess_path();
        if (!$file) {
            return false;
        }

        self::load_admin_functions();

        $written = insert_with_markers($file, self::MARKER, self::rules());

        if ($written) {
            update_option(self::OPTION_HASH, self::hash(), false);
            delete_option(self::OPTION_HASH . '_failed');
        } else {
            update_option(self::OPTION_HASH . '_failed', $file, false);
        }

        return (bool) $written;
    }

    public static function remove(): bool
    {
        if (!self::is_apache()) {
            return false;
        }

        $file = self::htaccess_path();
        if (!$file || !file_exists($file) || !is_writable($file)) {
            return false;
        }

        $contents = file_get_contents($file);
        if ($contents === false) {
            return false;
        }

        $pattern = '/\n?# BEGIN ' . preg_quote(self::MARKER, '/') . '.*?# END ' . preg_quote(self::MARKER, '/') . '\n?/s';
        $updated = preg_replace($pattern, "\n", $contents);

        if ($updated === null || $updated === $contents) {
            return false;
        }

        return file_put_contents($file, ltrim($updated, "\n"), LOCK_EX) !== false;
    }

    public function unwritable_notice(): void
    {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $file = get_option(self::OPTION_HASH . '_failed');
        if (!$file) {
            return;
        }
        ?>
        <div class="notice notice-warning dfs-notice">
            <p>
                <strong><?php esc_html_e('Defacto Starter :', 'df-starter'); ?></strong>
                <?php
                printf(
                    /* translators: %s: chemin du fichier .htaccess */
                    esc_html__('impossible d\'écrire les règles de cache navigateur dans %s. Vérifiez les droits du fichier, elles seront réappliquées automatiquement.', 'df-starter'),
                    '<code>' . esc_html($file) . '</code>'
                );
                ?>
            </p>
        </div>
        <?php
    }

    /**
     * Empreinte des règles + version : tout changement déclenche une réécriture.
     */
    private static function hash(): string
    {
        return md5(DFS_VERSION . "\n" . self::rules());
    }

    private static function is_enabled(): bool
    {
        /**
         * Permet de ne pas toucher au .htaccess (hébergement avec son propre
         * cache, règles gérées à la main…).
         *
         * @param bool $enabled
         */
        return (bool) apply_filters('dfs_htaccess_cache_enabled', true);
    }

    private static function is_apache(): bool
    {
        global $is_apache;
        return !empty($is_apache);
    }

    private static function htaccess_path(): ?string
    {
        self::load_admin_functions();

        $home = function_exists('get_home_path') ? get_home_path() : ABSPATH;
        if (!$home) {
            return null;
        }

        return trailingslashit($home) . '.htaccess';
    }

    private static function load_admin_functions(): void
    {
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (!function_exists('insert_with_markers')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
    }

    /**
     * Règles écrites entre les marqueurs.
     */
    public static function rules(): string
    {
        $rules = <<<'HTACCESS'
# ----------------------------------------------------------------------
# Cache navigateur - assets statiques
# ----------------------------------------------------------------------
<IfModule mod_mime.c>
    AddType font/woff  .woff
    AddType font/woff2 .woff2
    AddType font/ttf   .ttf
    AddType font/otf   .otf
    AddType application/vnd.ms-fontobject .eot
    AddType image/svg+xml .svg
    AddType image/webp    .webp
    AddType image/avif    .avif
</IfModule>

<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresDefault "access plus 1 month"

    # HTML : jamais de cache long
    ExpiresByType text/html "access plus 0 seconds"

    # Images
    ExpiresByType image/jpeg    "access plus 1 year"
    ExpiresByType image/png     "access plus 1 year"
    ExpiresByType image/gif     "access plus 1 year"
    ExpiresByType image/webp    "access plus 1 year"
    ExpiresByType image/avif    "access plus 1 year"
    ExpiresByType image/svg+xml "access plus 1 year"
    ExpiresByType image/x-icon  "access plus 1 year"

    # Polices
    ExpiresByType font/woff  "access plus 1 year"
    ExpiresByType font/woff2 "access plus 1 year"
    ExpiresByType font/ttf   "access plus 1 year"
    ExpiresByType font/otf   "access plus 1 year"
    ExpiresByType application/font-woff  "access plus 1 year"
    ExpiresByType application/font-woff2 "access plus 1 year"
    ExpiresByType application/vnd.ms-fontobject "access plus 1 year"

    # CSS / JS
    ExpiresByType text/css                "access plus 1 year"
    ExpiresByType text/javascript         "access plus 1 year"
    ExpiresByType application/javascript  "access plus 1 year"

    # Médias
    ExpiresByType video/mp4  "access plus 1 year"
    ExpiresByType audio/mpeg "access plus 1 year"
    ExpiresByType application/pdf "access plus 1 month"
</IfModule>

<IfModule mod_headers.c>
    <FilesMatch "\.(css|js|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|eot|mp4|mp3)$">
        Header set Cache-Control "public, max-age=31536000, immutable"
        Header unset Pragma
    </FilesMatch>

    <FilesMatch "\.(html|htm|php)$">
        Header set Cache-Control "no-cache, must-revalidate, max-age=0"
        Header unset Pragma
    </FilesMatch>
</IfModule>
HTACCESS;

        /**
         * Permet d'adapter les règles écrites dans le .htaccess.
         *
         * @param string $rules
         */
        return (string) apply_filters('dfs_htaccess_cache_rules', $rules);
    }
}
