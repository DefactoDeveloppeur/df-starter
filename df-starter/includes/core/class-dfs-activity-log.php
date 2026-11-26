<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Journal d'activité : connexions et modifications faites par les
 * utilisateurs (contenus, médias, taxonomies, menus, réglages, extensions,
 * thèmes, comptes). Consultable uniquement par les administrateurs
 * (DFS_Activity_Log_Page).
 *
 * Stockage pensé pour prendre le moins de place possible :
 * - table dédiée à colonnes numériques (horodatage, utilisateur, code
 *   d'action et ID d'objet sur 4 octets ou moins, IP binaire) ;
 * - détails en JSON à clés courtes, compressés en DEFLATE avec un
 *   dictionnaire prédéfini (très efficace sur les petits textes) ;
 * - table en ROW_FORMAT=COMPRESSED quand le serveur le permet ;
 * - les événements répétés (même utilisateur, même action, même objet, même
 *   IP en moins de MERGE_WINDOW secondes) sont fusionnés en une seule ligne
 *   avec un compteur d'occurrences ;
 * - purge quotidienne selon la durée de conservation + plafond de lignes.
 *
 * Les événements sont mis en tampon pendant la requête et écrits au shutdown,
 * ce qui permet de dédoublonner les sauvegardes multiples et de rattacher les
 * changements de champs personnalisés (ACF…) à la modification du contenu.
 */
class DFS_Activity_Log
{
    const DB_VERSION        = '1';
    const OPTION_DB         = 'dfs_activity_log_db';
    const OPTION_RETENTION  = 'dfs_activity_log_retention';
    const OPTION_DELETED    = 'dfs_activity_log_deleted_users';
    const CRON_HOOK         = 'dfs_activity_log_purge';
    /** Durées de conservation proposées, en jours (0 = illimité). */
    const RETENTION_CHOICES = [365, 730, 1095, 0];
    const DEFAULT_RETENTION = 365;
    /** Garde-fou contre l'emballement (ex. attaque par force brute). */
    const MAX_ROWS          = 1000000;
    const MERGE_WINDOW      = 900;

    // Connexions.
    const LOGIN           = 1;
    const LOGIN_FAILED    = 2;
    const LOGOUT          = 3;
    // Contenus (articles, pages, CPT).
    const POST_CREATED     = 10;
    const POST_UPDATED     = 11;
    const POST_PUBLISHED   = 12;
    const POST_UNPUBLISHED = 13;
    const POST_TRASHED     = 14;
    const POST_RESTORED    = 15;
    const POST_DELETED     = 16;
    const POST_STATUS      = 17;
    // Médias.
    const MEDIA_UPLOADED = 20;
    const MEDIA_UPDATED  = 21;
    const MEDIA_DELETED  = 22;
    // Taxonomies.
    const TERM_CREATED = 30;
    const TERM_UPDATED = 31;
    const TERM_DELETED = 32;
    // Menus.
    const MENU_CREATED = 40;
    const MENU_UPDATED = 41;
    const MENU_DELETED = 42;
    // Réglages.
    const OPTION_UPDATED = 50;
    const CUSTOMIZER     = 51;
    // Extensions, thèmes, coeur.
    const PLUGIN_ACTIVATED   = 60;
    const PLUGIN_DEACTIVATED = 61;
    const PLUGIN_INSTALLED   = 62;
    const PLUGIN_UPDATED     = 63;
    const PLUGIN_DELETED     = 64;
    const THEME_SWITCHED     = 65;
    const THEME_INSTALLED    = 66;
    const THEME_UPDATED      = 67;
    const THEME_DELETED      = 68;
    const CORE_UPDATED       = 69;
    // Utilisateurs.
    const USER_CREATED      = 70;
    const USER_UPDATED      = 71;
    const USER_DELETED      = 72;
    const USER_ROLE_CHANGED = 73;
    // Journal lui-même.
    const LOG_PURGED = 80;

    /**
     * Dictionnaire DEFLATE : chaînes fréquentes dans les détails. Les données
     * déjà stockées en dépendent : ne JAMAIS le modifier, en ajouter un
     * nouveau sous un autre préfixe si besoin.
     */
    const DEFLATE_DICT = 'seo-by-rank-math/rank-math.php contact-form-7/wp-contact-form-7.php advanced-custom-fields-pro/acf.php woocommerce/woocommerce.php updraftplus/updraftplus.php wp-optimize/wp-optimize.php secupress/secupress.php elementor/elementor.php df-starter/df-starter.php "t":"product" "t":"project" "t":"et_pb_layout" "t":"wpcf7_contact_form" "t":"category" "t":"post_tag" "t":"product_cat" "l":"blogname" "l":"blogdescription" "l":"admin_email" "l":"siteurl" "l":"home" "l":"permalink_structure" "l":"sidebars_widgets" "l":"widget_ "l":"theme_mods_ "l":"page_on_front" "l":"show_on_front" "l":"blog_public" "l":"posts_per_page" "l":"dfs_client_df_hidden_menus" "l":"timezone_string" "l":"date_format" "ro":["administrator"] "ro":["editor"] "ro":["subscriber"] "ro":["customer"] "ro":["client_df"] "r":"invalid_email" "r":"invalid_username" "r":"incorrect_password" "mi":"application/pdf" "mi":"image/svg+xml" "mi":"image/webp" "mi":"image/png" "mi":"image/jpeg" .pdf" .svg" .webp" .png" .jpeg" .jpg" "pl":"IMG_ "v":"1. "v":"2. "v":"6. Accueil Contact Mentions légales Politique de confidentialité Actualités Nos services Qui sommes-nous ? (sans titre)  de la  des  les  et  à  du  en  pour  sur  au "k":[" "c": "ov":" "nv":" "s":["draft","publish"]} "s":["publish","draft"]} "s":["auto-draft","draft"]} "s":["auto-draft","publish"]} "s":["publish","trash"]} "s":["trash","draft"]} "s":["pending" "s":["private" "s":["future" "f":["password"]} "f":["email"]} "f":["name"]} "f":["meta"]} "f":["title"]} "f":["content","meta"]} "f":["title","content"]} "f":["content"]} "lg":"admin" "lg":" "t":"post" "t":"page" "t":"post","f":["content"]} "t":"page","f":["content"]} "t":"page","f":["meta"]} {"l":"';

    /** Préfixes des blobs de détails. */
    const BLOB_DICT    = "\x02";
    const BLOB_DEFLATE = "\x01";

    /** @var array<string,array> Événements en attente d'écriture. */
    private static $buffer = [];

    /** @var array<int,array> Modifications de contenu sans changement de champ natif (attente d'un meta). */
    private static $candidates = [];

    /** @var array<string,string> Noms d'extensions capturés avant suppression. */
    private static $deleting_plugins = [];

    /** @var bool|null */
    private static $installed = null;

    public function register(): void
    {
        /**
         * Permet de désactiver complètement le journal d'activité.
         *
         * @param bool $enabled
         */
        if (!apply_filters('dfs_activity_log_enabled', true)) {
            return;
        }

        add_action('shutdown', [__CLASS__, 'flush'], 1);
        add_action(self::CRON_HOOK, [__CLASS__, 'purge']);
        add_action('admin_init', [__CLASS__, 'schedule']);

        // Connexions.
        add_action('wp_login', [$this, 'on_login'], 10, 2);
        add_action('wp_login_failed', [$this, 'on_login_failed'], 10, 2);
        add_action('wp_logout', [$this, 'on_logout']);

        // Contenus.
        add_action('transition_post_status', [$this, 'on_transition_post_status'], 10, 3);
        add_action('post_updated', [$this, 'on_post_updated'], 10, 3);
        add_action('delete_post', [$this, 'on_delete_post'], 10, 2);
        add_action('added_post_meta', [$this, 'on_post_meta'], 10, 3);
        add_action('updated_post_meta', [$this, 'on_post_meta'], 10, 3);
        add_action('deleted_post_meta', [$this, 'on_post_meta'], 10, 3);

        // Médias.
        add_action('add_attachment', [$this, 'on_add_attachment']);
        add_action('edit_attachment', [$this, 'on_edit_attachment']);
        add_action('delete_attachment', [$this, 'on_delete_attachment'], 10, 2);

        // Taxonomies.
        add_action('created_term', [$this, 'on_created_term'], 10, 3);
        add_action('edited_term', [$this, 'on_edited_term'], 10, 3);
        add_action('pre_delete_term', [$this, 'on_pre_delete_term'], 10, 2);

        // Menus.
        add_action('wp_create_nav_menu', [$this, 'on_create_nav_menu']);
        add_action('wp_update_nav_menu', [$this, 'on_update_nav_menu']);
        add_action('wp_delete_nav_menu', [$this, 'on_delete_nav_menu']);

        // Réglages.
        add_action('updated_option', [$this, 'on_updated_option'], 10, 3);
        add_action('added_option', [$this, 'on_added_option'], 10, 2);
        add_action('customize_save_after', [$this, 'on_customize_save']);

        // Extensions, thèmes, coeur.
        add_action('activated_plugin', [$this, 'on_activated_plugin']);
        add_action('deactivated_plugin', [$this, 'on_deactivated_plugin']);
        add_action('delete_plugin', [$this, 'on_delete_plugin']);
        add_action('deleted_plugin', [$this, 'on_deleted_plugin'], 10, 2);
        add_action('upgrader_process_complete', [$this, 'on_upgrader_complete'], 10, 2);
        add_action('switch_theme', [$this, 'on_switch_theme'], 10, 3);
        add_action('deleted_theme', [$this, 'on_deleted_theme'], 10, 2);
        add_action('_core_updated_successfully', [$this, 'on_core_updated']);

        // Utilisateurs.
        add_action('user_register', [$this, 'on_user_register']);
        add_action('profile_update', [$this, 'on_profile_update'], 10, 2);
        add_action('delete_user', [$this, 'on_delete_user'], 10, 3);
        add_action('set_user_role', [$this, 'on_set_user_role'], 10, 3);
    }

    /* ------------------------------------------------------------------ */
    /* Catalogue                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string,string> [ clé de catégorie => libellé ]
     */
    public static function categories(): array
    {
        return [
            'auth'      => __('Connexions', 'df-starter'),
            'content'   => __('Contenus', 'df-starter'),
            'media'     => __('Médias', 'df-starter'),
            'taxonomy'  => __('Catégories & étiquettes', 'df-starter'),
            'menu'      => __('Menus', 'df-starter'),
            'option'    => __('Réglages', 'df-starter'),
            'extension' => __('Extensions & thèmes', 'df-starter'),
            'user'      => __('Utilisateurs', 'df-starter'),
            'system'    => __('Journal', 'df-starter'),
        ];
    }

    /**
     * Actions connues : code => [libellé, catégorie, fusionnable, ton].
     * Le ton sert à la pastille de couleur dans le journal.
     *
     * @return array<int,array{0:string,1:string,2:bool,3:string}>
     */
    public static function actions(): array
    {
        return [
            self::LOGIN              => [__('Connexion', 'df-starter'), 'auth', true, 'success'],
            self::LOGIN_FAILED       => [__('Échec de connexion', 'df-starter'), 'auth', true, 'danger'],
            self::LOGOUT             => [__('Déconnexion', 'df-starter'), 'auth', true, 'muted'],
            self::POST_CREATED       => [__('Création', 'df-starter'), 'content', false, 'success'],
            self::POST_UPDATED       => [__('Modification', 'df-starter'), 'content', true, 'info'],
            self::POST_PUBLISHED     => [__('Publication', 'df-starter'), 'content', false, 'success'],
            self::POST_UNPUBLISHED   => [__('Dépublication', 'df-starter'), 'content', false, 'warning'],
            self::POST_TRASHED       => [__('Mise à la corbeille', 'df-starter'), 'content', false, 'danger'],
            self::POST_RESTORED      => [__('Restauration', 'df-starter'), 'content', false, 'success'],
            self::POST_DELETED       => [__('Suppression définitive', 'df-starter'), 'content', false, 'danger'],
            self::POST_STATUS        => [__('Changement de statut', 'df-starter'), 'content', false, 'warning'],
            self::MEDIA_UPLOADED     => [__('Import de média', 'df-starter'), 'media', false, 'success'],
            self::MEDIA_UPDATED      => [__('Modification de média', 'df-starter'), 'media', true, 'info'],
            self::MEDIA_DELETED      => [__('Suppression de média', 'df-starter'), 'media', false, 'danger'],
            self::TERM_CREATED       => [__('Création de terme', 'df-starter'), 'taxonomy', false, 'success'],
            self::TERM_UPDATED       => [__('Modification de terme', 'df-starter'), 'taxonomy', true, 'info'],
            self::TERM_DELETED       => [__('Suppression de terme', 'df-starter'), 'taxonomy', false, 'danger'],
            self::MENU_CREATED       => [__('Création de menu', 'df-starter'), 'menu', false, 'success'],
            self::MENU_UPDATED       => [__('Modification de menu', 'df-starter'), 'menu', true, 'info'],
            self::MENU_DELETED       => [__('Suppression de menu', 'df-starter'), 'menu', false, 'danger'],
            self::OPTION_UPDATED     => [__('Réglage modifié', 'df-starter'), 'option', true, 'info'],
            self::CUSTOMIZER         => [__('Personnalisation du thème', 'df-starter'), 'option', true, 'info'],
            self::PLUGIN_ACTIVATED   => [__('Extension activée', 'df-starter'), 'extension', false, 'success'],
            self::PLUGIN_DEACTIVATED => [__('Extension désactivée', 'df-starter'), 'extension', false, 'warning'],
            self::PLUGIN_INSTALLED   => [__('Extension installée', 'df-starter'), 'extension', false, 'success'],
            self::PLUGIN_UPDATED     => [__('Extension mise à jour', 'df-starter'), 'extension', false, 'info'],
            self::PLUGIN_DELETED     => [__('Extension supprimée', 'df-starter'), 'extension', false, 'danger'],
            self::THEME_SWITCHED     => [__('Thème changé', 'df-starter'), 'extension', false, 'warning'],
            self::THEME_INSTALLED    => [__('Thème installé', 'df-starter'), 'extension', false, 'success'],
            self::THEME_UPDATED      => [__('Thème mis à jour', 'df-starter'), 'extension', false, 'info'],
            self::THEME_DELETED      => [__('Thème supprimé', 'df-starter'), 'extension', false, 'danger'],
            self::CORE_UPDATED       => [__('WordPress mis à jour', 'df-starter'), 'extension', false, 'info'],
            self::USER_CREATED       => [__('Compte créé', 'df-starter'), 'user', false, 'success'],
            self::USER_UPDATED       => [__('Profil modifié', 'df-starter'), 'user', true, 'info'],
            self::USER_DELETED       => [__('Compte supprimé', 'df-starter'), 'user', false, 'danger'],
            self::USER_ROLE_CHANGED  => [__('Rôle modifié', 'df-starter'), 'user', false, 'warning'],
            self::LOG_PURGED         => [__('Journal vidé', 'df-starter'), 'system', false, 'danger'],
        ];
    }

    /**
     * @return int[] Codes d'action d'une catégorie.
     */
    public static function actions_in(string $category): array
    {
        $codes = [];
        foreach (self::actions() as $code => $def) {
            if ($def[1] === $category) {
                $codes[] = $code;
            }
        }
        return $codes;
    }

    /* ------------------------------------------------------------------ */
    /* Stockage                                                            */
    /* ------------------------------------------------------------------ */

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'dfs_activity_log';
    }

    /** Activation du plugin. */
    public static function on_activation(): void
    {
        self::install();
        self::schedule();
    }

    /** Désactivation : on garde les données, on retire juste la tâche cron. */
    public static function on_deactivation(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public static function schedule(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    /**
     * Crée la table si besoin. Tente d'abord ROW_FORMAT=COMPRESSED (InnoDB
     * Barracuda), puis se replie sur le format par défaut si le serveur le
     * refuse.
     */
    public static function install(): bool
    {
        global $wpdb;

        $table = self::table();

        $suppress = $wpdb->suppress_errors(true);

        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;

        if (!$exists) {
            $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                t INT UNSIGNED NOT NULL,
                u INT UNSIGNED NOT NULL DEFAULT 0,
                a TINYINT UNSIGNED NOT NULL,
                o INT UNSIGNED NOT NULL DEFAULT 0,
                n SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                ip VARBINARY(16) NULL,
                d BLOB NULL,
                PRIMARY KEY (id),
                KEY t (t),
                KEY u (u, t)
            ) ENGINE=InnoDB";

            $wpdb->query($sql . ' ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=4');
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;

            if (!$exists) {
                $wpdb->query($sql);
                $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
            }
        }

        $wpdb->suppress_errors($suppress);

        if ($exists) {
            update_option(self::OPTION_DB, self::DB_VERSION, true);
            if (get_option(self::OPTION_RETENTION) === false) {
                add_option(self::OPTION_RETENTION, self::DEFAULT_RETENTION, '', false);
            }
        }

        self::$installed = $exists;

        return $exists;
    }

    private static function ensure_installed(): bool
    {
        if (self::$installed === null) {
            self::$installed = get_option(self::OPTION_DB) === self::DB_VERSION || self::install();
        }
        return self::$installed;
    }

    /** Durée de conservation en jours, 0 = illimitée. */
    public static function retention_days(): int
    {
        $days = (int) get_option(self::OPTION_RETENTION, self::DEFAULT_RETENTION);
        return in_array($days, self::RETENTION_CHOICES, true) ? $days : self::DEFAULT_RETENTION;
    }

    public static function retention_label(int $days): string
    {
        if ($days <= 0) {
            return __('Illimitée', 'df-starter');
        }
        $years = (int) round($days / 365);
        return sprintf(_n('%d an', '%d ans', $years, 'df-starter'), $years);
    }

    /**
     * Encode les détails : JSON à clés courtes, compressé si ça fait gagner
     * de la place. Retourne null si rien à stocker.
     */
    public static function encode(array $details): ?string
    {
        $details = array_filter($details, function ($v) {
            return $v !== null && $v !== '' && $v !== [];
        });
        if (!$details) {
            return null;
        }

        $json = wp_json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || $json === '') {
            return null;
        }

        $best = $json;

        if (function_exists('deflate_init')) {
            $ctx = @deflate_init(ZLIB_ENCODING_RAW, ['level' => 9, 'dictionary' => self::DEFLATE_DICT]);
            if ($ctx) {
                $z = deflate_add($ctx, $json, ZLIB_FINISH);
                if (is_string($z) && strlen($z) + 1 < strlen($best)) {
                    $best = self::BLOB_DICT . $z;
                }
            }
        } elseif (function_exists('gzdeflate')) {
            $z = gzdeflate($json, 9);
            if (is_string($z) && strlen($z) + 1 < strlen($best)) {
                $best = self::BLOB_DEFLATE . $z;
            }
        }

        return $best;
    }

    public static function decode(?string $blob): array
    {
        if ($blob === null || $blob === '') {
            return [];
        }

        $flag = $blob[0];
        $json = $blob;

        if ($flag === self::BLOB_DICT && function_exists('inflate_init')) {
            $ctx  = @inflate_init(ZLIB_ENCODING_RAW, ['dictionary' => self::DEFLATE_DICT]);
            $json = $ctx ? @inflate_add($ctx, substr($blob, 1), ZLIB_FINISH) : false;
        } elseif ($flag === self::BLOB_DEFLATE && function_exists('gzinflate')) {
            $json = @gzinflate(substr($blob, 1));
        }

        $data = is_string($json) ? json_decode($json, true) : null;
        return is_array($data) ? $data : [];
    }

    /**
     * Ajoute un événement au tampon de la requête. Deux événements identiques
     * (action, objet, auteur) dans la même requête n'en font qu'un.
     *
     * @param int|null $user_id Auteur de l'action (utilisateur courant par défaut).
     */
    public static function record(int $action, int $object_id = 0, array $details = [], ?int $user_id = null): void
    {
        if (!isset(self::actions()[$action])) {
            return;
        }

        $user_id = $user_id ?? get_current_user_id();
        $object  = max(0, min($object_id, 4294967295));
        $key     = $action . ':' . $object . ':' . $user_id;

        if (isset(self::$buffer[$key])) {
            self::$buffer[$key]['d'] = self::merge_details(self::$buffer[$key]['d'], $details);
            return;
        }

        self::$buffer[$key] = [
            'a' => $action,
            'o' => $object,
            'u' => max(0, $user_id),
            'd' => $details,
        ];
    }

    /**
     * Fusionne les détails d'un même événement répété : on garde l'ancienne
     * valeur et le statut de départ du premier, le reste du dernier, et
     * l'union des champs modifiés.
     */
    private static function merge_details(array $old, array $new): array
    {
        $merged = array_merge($old, $new);

        foreach (['f', 'k'] as $list) {
            if (!empty($old[$list]) || !empty($new[$list])) {
                $merged[$list] = array_values(array_unique(array_merge((array) ($old[$list] ?? []), (array) ($new[$list] ?? []))));
                $merged[$list] = array_slice($merged[$list], 0, 12);
            }
        }

        if (array_key_exists('ov', $old)) {
            $merged['ov'] = $old['ov'];
        }
        if (!empty($old['s'][0]) && !empty($new['s'][1])) {
            $merged['s'] = [$old['s'][0], $new['s'][1]];
        }

        return $merged;
    }

    /** Écrit les événements en attente (hook shutdown). */
    public static function flush(): void
    {
        if (!self::$buffer) {
            return;
        }

        $events       = self::$buffer;
        self::$buffer = [];

        if (!self::ensure_installed()) {
            return;
        }

        $ip = self::client_ip();
        foreach ($events as $event) {
            self::write($event['a'], $event['o'], $event['u'], $event['d'], $ip);
        }
    }

    private static function write(int $action, int $object, int $user, array $details, ?string $ip): void
    {
        global $wpdb;

        $table = self::table();
        $now   = time();
        $def   = self::actions()[$action];

        $suppress = $wpdb->suppress_errors(true);

        // Événement répété récemment : on incrémente au lieu d'ajouter une ligne.
        // Pour un utilisateur connecté, seulement si c'est sa toute dernière
        // action (sinon « Modification ×4 » masquerait une mise à la corbeille
        // faite entre deux). Pour les visiteurs (échecs de connexion), on
        // regroupe par identifiant tenté + IP, même entrelacés.
        if ($def[2]) {
            if ($user > 0) {
                $row = $wpdb->get_row($wpdb->prepare(
                    "SELECT id, a, o, ip, d FROM `{$table}` WHERE u = %d AND t >= %d ORDER BY id DESC LIMIT 1",
                    $user, $now - self::MERGE_WINDOW
                ));
            } else {
                $row = $wpdb->get_row($wpdb->prepare(
                    "SELECT id, a, o, ip, d FROM `{$table}` WHERE u = 0 AND a = %d AND o = %d AND ip <=> " . self::sql_binary($ip) . ' AND t >= %d ORDER BY id DESC LIMIT 1',
                    $action, $object, $now - self::MERGE_WINDOW
                ));
            }

            if ($row && (int) $row->a === $action && (int) $row->o === $object && (string) $row->ip === (string) $ip) {
                $merged = self::merge_details(self::decode($row->d), $details);
                $wpdb->query($wpdb->prepare(
                    "UPDATE `{$table}` SET t = %d, n = LEAST(n + 1, 65535), d = " . self::sql_binary(self::encode($merged)) . ' WHERE id = %d',
                    $now, (int) $row->id
                ));
                $wpdb->suppress_errors($suppress);
                return;
            }
        }

        $wpdb->query($wpdb->prepare(
            "INSERT INTO `{$table}` (t, u, a, o, n, ip, d) VALUES (%d, %d, %d, %d, 1, "
                . self::sql_binary($ip) . ', ' . self::sql_binary(self::encode($details)) . ')',
            $now, $user, $action, $object
        ));

        $wpdb->suppress_errors($suppress);
    }

    /**
     * Littéral SQL pour une valeur binaire. On passe par UNHEX() : wpdb
     * rejette les requêtes contenant des octets non UTF-8 (« invalid data »).
     */
    private static function sql_binary(?string $bin): string
    {
        return ($bin === null || $bin === '') ? 'NULL' : "UNHEX('" . bin2hex($bin) . "')";
    }

    /** IP du client en binaire (4 octets en IPv4, 16 en IPv6). */
    private static function client_ip(): ?string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

        /**
         * Permet de fournir l'IP réelle derrière un proxy de confiance
         * (Cloudflare, load balancer…). Ne pas se fier aveuglément aux
         * en-têtes X-Forwarded-For, falsifiables.
         *
         * @param string $ip
         */
        $ip = (string) apply_filters('dfs_activity_log_ip', $ip);

        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        $bin = @inet_pton($ip);
        return $bin === false ? null : $bin;
    }

    /**
     * Purge quotidienne : entrées plus vieilles que la durée de conservation,
     * puis plafond de lignes (les plus anciennes partent en premier).
     */
    public static function purge(): void
    {
        global $wpdb;

        if (!self::ensure_installed()) {
            return;
        }

        $table = self::table();
        $days  = self::retention_days();

        // Par lots pour ne pas verrouiller la table longtemps. Conservation
        // illimitée : seul le plafond de lignes s'applique.
        if ($days > 0) {
            $cutoff = time() - $days * DAY_IN_SECONDS;
            do {
                $deleted = (int) $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE t < %d LIMIT 5000", $cutoff));
            } while ($deleted === 5000);
        }

        $max = (int) apply_filters('dfs_activity_log_max_rows', self::MAX_ROWS);
        if ($max > 0) {
            $threshold = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM `{$table}` ORDER BY id DESC LIMIT 1 OFFSET %d",
                $max
            ));
            if ($threshold) {
                $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE id <= %d", (int) $threshold));
            }
        }
    }

    /** Vide entièrement le journal (en gardant une trace de l'opération). */
    public static function truncate(): void
    {
        global $wpdb;

        if (!self::ensure_installed()) {
            return;
        }

        $table = self::table();
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        $wpdb->query("TRUNCATE TABLE `{$table}`");

        self::record(self::LOG_PURGED, 0, ['c' => $count]);
        self::flush();
    }

    /* ------------------------------------------------------------------ */
    /* Utilitaires de capture                                              */
    /* ------------------------------------------------------------------ */

    /** Tronque une chaîne pour les détails. */
    private static function short($value, int $max = 80): string
    {
        $value = trim(wp_strip_all_tags((string) $value));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 1) . '…' : $value;
    }

    /** Un utilisateur connecté du back-office est-il à l'origine de la requête ? */
    private function by_editor(): bool
    {
        return get_current_user_id() > 0 && current_user_can('edit_posts') && !wp_doing_cron();
    }

    private function is_tracked_post($post): bool
    {
        if (!$post instanceof WP_Post) {
            return false;
        }

        $excluded = [
            'revision', 'nav_menu_item', 'attachment', 'customize_changeset',
            'oembed_cache', 'user_request', 'custom_css', 'acf-field',
            'wp_global_styles', 'wp_template', 'wp_template_part',
            'wp_font_face', 'wp_font_family', 'wp_navigation',
            'scheduled-action', 'shop_order_placehold',
        ];

        if (in_array($post->post_type, $excluded, true)) {
            return false;
        }
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return false;
        }

        $object  = get_post_type_object($post->post_type);
        $tracked = $object && $object->show_ui;

        /**
         * Permet d'inclure ou d'exclure un type de contenu du journal.
         *
         * @param bool    $tracked
         * @param WP_Post $post
         */
        return (bool) apply_filters('dfs_activity_log_track_post', $tracked, $post);
    }

    private function post_details(WP_Post $post): array
    {
        $title = $post->post_title !== '' ? $post->post_title : __('(sans titre)', 'df-starter');
        return ['l' => self::short($title), 't' => $post->post_type];
    }

    /* ------------------------------------------------------------------ */
    /* Connexions                                                          */
    /* ------------------------------------------------------------------ */

    public function on_login($user_login, $user = null): void
    {
        if ($user instanceof WP_User) {
            self::record(self::LOGIN, $user->ID, [], $user->ID);
        }
    }

    public function on_login_failed($username, $error = null): void
    {
        $username = (string) $username;
        $known    = $username !== '' && (username_exists($username) || (is_email($username) && email_exists($username)));

        // Un identifiant inconnu est parfois un mot de passe tapé dans le
        // mauvais champ : on ne le garde en clair que s'il ressemble à un
        // identifiant.
        $shown = $username;
        if (!$known && (sanitize_user($username, true) !== $username || strlen($username) > 40)) {
            $shown = mb_substr($username, 0, 2) . '•••';
        }

        $code = ($error instanceof WP_Error) ? (string) $error->get_error_code() : '';

        self::record(self::LOGIN_FAILED, crc32(strtolower($username)), [
            'lg' => self::short($shown, 60),
            'r'  => $code,
        ], 0);
    }

    public function on_logout($user_id = 0): void
    {
        $user_id = (int) $user_id;
        if ($user_id > 0) {
            self::record(self::LOGOUT, $user_id, [], $user_id);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Contenus                                                            */
    /* ------------------------------------------------------------------ */

    public function on_transition_post_status($new, $old, $post): void
    {
        if ($new === $old || in_array($new, ['auto-draft', 'inherit', 'new'], true)) {
            return;
        }
        if (!$this->by_editor() || !$this->is_tracked_post($post)) {
            return;
        }

        if (in_array($old, ['new', 'auto-draft'], true)) {
            $action = self::POST_CREATED;
        } elseif ($new === 'trash') {
            $action = self::POST_TRASHED;
        } elseif ($old === 'trash') {
            $action = self::POST_RESTORED;
        } elseif ($new === 'publish') {
            $action = self::POST_PUBLISHED;
        } elseif ($old === 'publish') {
            $action = self::POST_UNPUBLISHED;
        } else {
            $action = self::POST_STATUS;
        }

        self::record($action, $post->ID, $this->post_details($post) + ['s' => [$old, $new]]);
    }

    public function on_post_updated($post_id, $after, $before): void
    {
        if (!$this->by_editor() || !$this->is_tracked_post($after) || !$before instanceof WP_Post) {
            return;
        }

        // Création (auto-draft → …) et passage par la corbeille : déjà
        // journalisés par la transition de statut.
        if (in_array($before->post_status, ['auto-draft', 'new'], true)
            || $before->post_status === 'trash' || $after->post_status === 'trash') {
            return;
        }

        $map = [
            'post_title'    => 'title',
            'post_content'  => 'content',
            'post_excerpt'  => 'excerpt',
            'post_name'     => 'slug',
            'post_parent'   => 'parent',
            'menu_order'    => 'order',
            'post_password' => 'password',
            'post_date'     => 'date',
            'post_author'   => 'author',
        ];

        $fields = [];
        foreach ($map as $prop => $short) {
            if ((string) $before->$prop !== (string) $after->$prop) {
                $fields[] = $short;
            }
        }

        $details = $this->post_details($after);

        if (!$fields) {
            // Aucun champ natif changé : on attend un éventuel changement de
            // champ personnalisé (ACF, SEO…) pour décider.
            self::$candidates[(int) $post_id] = $details;
            return;
        }

        self::record(self::POST_UPDATED, (int) $post_id, $details + ['f' => $fields]);
    }

    public function on_post_meta($meta_id, $object_id, $meta_key): void
    {
        $object_id = (int) $object_id;
        $meta_key  = (string) $meta_key;

        $known = [
            '_wp_page_template' => 'template',
            '_thumbnail_id'     => 'thumbnail',
            '_elementor_data'   => 'content',
        ];

        if (isset($known[$meta_key])) {
            $field = $known[$meta_key];
        } elseif ($meta_key === '' || $meta_key[0] === '_') {
            return;
        } else {
            $field = 'meta';
        }

        $key = self::POST_UPDATED . ':' . $object_id . ':' . get_current_user_id();

        if (isset(self::$buffer[$key])) {
            self::$buffer[$key]['d']['f'] = array_values(array_unique(array_merge(
                (array) (self::$buffer[$key]['d']['f'] ?? []),
                [$field]
            )));
            return;
        }

        if (isset(self::$candidates[$object_id])) {
            self::record(self::POST_UPDATED, $object_id, self::$candidates[$object_id] + ['f' => [$field]]);
            unset(self::$candidates[$object_id]);
        }
    }

    public function on_delete_post($post_id, $post = null): void
    {
        $post = $post instanceof WP_Post ? $post : get_post($post_id);
        if (!$this->by_editor() || !$this->is_tracked_post($post) || $post->post_status === 'auto-draft') {
            return;
        }

        self::record(self::POST_DELETED, (int) $post->ID, $this->post_details($post));
    }

    /* ------------------------------------------------------------------ */
    /* Médias                                                              */
    /* ------------------------------------------------------------------ */

    private function media_details(int $post_id): array
    {
        $post = get_post($post_id);
        $file = (string) get_post_meta($post_id, '_wp_attached_file', true);

        return [
            'l'  => self::short($post ? $post->post_title : ''),
            'pl' => self::short(wp_basename($file), 80),
            'mi' => $post ? (string) $post->post_mime_type : '',
        ];
    }

    public function on_add_attachment($post_id): void
    {
        if (get_current_user_id() > 0) {
            self::record(self::MEDIA_UPLOADED, (int) $post_id, $this->media_details((int) $post_id));
        }
    }

    public function on_edit_attachment($post_id): void
    {
        $key = self::MEDIA_UPLOADED . ':' . (int) $post_id . ':' . get_current_user_id();
        if (get_current_user_id() > 0 && !isset(self::$buffer[$key])) {
            self::record(self::MEDIA_UPDATED, (int) $post_id, $this->media_details((int) $post_id));
        }
    }

    public function on_delete_attachment($post_id, $post = null): void
    {
        if (get_current_user_id() > 0) {
            self::record(self::MEDIA_DELETED, (int) $post_id, $this->media_details((int) $post_id));
        }
    }

    /* ------------------------------------------------------------------ */
    /* Taxonomies                                                          */
    /* ------------------------------------------------------------------ */

    private function is_tracked_taxonomy($taxonomy): bool
    {
        if (in_array($taxonomy, ['nav_menu', 'link_category', 'post_format', 'wp_theme', 'wp_template_part_area'], true)) {
            return false;
        }
        $object = get_taxonomy($taxonomy);
        return $object && $object->show_ui;
    }

    public function on_created_term($term_id, $tt_id, $taxonomy): void
    {
        $this->record_term(self::TERM_CREATED, (int) $term_id, (string) $taxonomy);
    }

    public function on_edited_term($term_id, $tt_id, $taxonomy): void
    {
        $this->record_term(self::TERM_UPDATED, (int) $term_id, (string) $taxonomy);
    }

    public function on_pre_delete_term($term_id, $taxonomy): void
    {
        $this->record_term(self::TERM_DELETED, (int) $term_id, (string) $taxonomy);
    }

    private function record_term(int $action, int $term_id, string $taxonomy): void
    {
        if (!$this->by_editor() || !$this->is_tracked_taxonomy($taxonomy)) {
            return;
        }

        $term = get_term($term_id, $taxonomy);
        $name = ($term instanceof WP_Term) ? $term->name : '';

        self::record($action, $term_id, ['l' => self::short($name), 't' => $taxonomy]);
    }

    /* ------------------------------------------------------------------ */
    /* Menus                                                               */
    /* ------------------------------------------------------------------ */

    private function menu_details(int $menu_id): array
    {
        $menu = wp_get_nav_menu_object($menu_id);
        return ['l' => self::short($menu ? $menu->name : '')];
    }

    public function on_create_nav_menu($menu_id): void
    {
        if ($this->by_editor()) {
            self::record(self::MENU_CREATED, (int) $menu_id, $this->menu_details((int) $menu_id));
        }
    }

    public function on_update_nav_menu($menu_id): void
    {
        if (!$this->by_editor()) {
            return;
        }

        // Menu créé dans la même requête : on met juste son nom à jour.
        $created = self::MENU_CREATED . ':' . (int) $menu_id . ':' . get_current_user_id();
        if (isset(self::$buffer[$created])) {
            self::$buffer[$created]['d'] = $this->menu_details((int) $menu_id);
            return;
        }

        self::record(self::MENU_UPDATED, (int) $menu_id, $this->menu_details((int) $menu_id));
    }

    public function on_delete_nav_menu($menu_id): void
    {
        // Le menu est déjà supprimé : pas de nom disponible.
        if ($this->by_editor()) {
            self::record(self::MENU_DELETED, (int) $menu_id);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Réglages                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Options jamais journalisées : état interne de WordPress ou des
     * extensions, mis à jour automatiquement.
     */
    private function is_ignored_option(string $option): bool
    {
        if ($option === '' || $option[0] === '_') {
            return true;
        }

        $exact = [
            'cron', 'rewrite_rules', 'active_plugins', 'recently_activated',
            'uninstall_plugins', 'auto_updater.lock', 'core_updater.lock',
            'db_upgraded', 'db_version', 'can_compress_scripts', 'recovery_keys',
            'recovery_mode_email_last_sent', 'fresh_site', 'auto_plugin_theme_update_emails',
            'finished_splitting_shared_terms', 'theme_switched', 'current_theme',
            'template', 'stylesheet', 'nav_menu_options', 'user_count',
            'admin_email_lifespan', 'wp_force_deactivated_plugins',
            'https_detection_errors', 'site_icon_sizes', 'theme_switched_via_customizer',
            'dashboard_widget_options', 'auto_update_plugins_last_checked',
            'wp_attachment_pages_enabled', 'cron_lock',
        ];
        if (in_array($option, $exact, true)) {
            return true;
        }

        $prefixes = [
            'dfs_activity_log', 'dfs_htaccess_cache', 'action_scheduler',
            'auto_core_update_', 'jetpack_sync', 'wc_admin_', 'woocommerce_admin_',
            'rank_math_analytics_', 'updraft_last', 'wpo_cache', 'wp_optimize_',
        ];
        foreach ($prefixes as $prefix) {
            if (strpos($option, $prefix) === 0) {
                return true;
            }
        }

        // Caches de hiérarchie de taxonomies (« category_children »…).
        if (substr($option, -9) === '_children') {
            return true;
        }

        /**
         * Permet d'exclure des options du journal.
         *
         * @param bool   $ignored
         * @param string $option
         */
        return (bool) apply_filters('dfs_activity_log_ignore_option', false, $option);
    }

    /**
     * Une option n'est journalisée que si elle change suite à une action
     * d'un utilisateur connecté (formulaire envoyé : POST), jamais lors d'un
     * simple affichage de page, d'une tâche cron ou du heartbeat.
     */
    private function should_log_option(string $option): bool
    {
        if (get_current_user_id() <= 0 || wp_doing_cron()) {
            return false;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return false;
        }
        if (wp_doing_ajax() && (($_POST['action'] ?? '') === 'heartbeat')) {
            return false;
        }
        // Le personnaliseur est journalisé globalement.
        if (did_action('customize_save')) {
            return false;
        }
        // WordPress réenregistre l'e-mail « en attente » à chaque sauvegarde
        // des réglages généraux : seul un e-mail réellement différent compte.
        if ($option === 'new_admin_email' && get_option('new_admin_email') === get_option('admin_email')) {
            return false;
        }
        return !$this->is_ignored_option($option);
    }

    public function on_updated_option($option, $old_value, $value): void
    {
        $option = (string) $option;
        if (!$this->should_log_option($option)) {
            return;
        }

        self::record(self::OPTION_UPDATED, crc32($option), ['l' => $option] + $this->option_diff($option, $old_value, $value));
    }

    public function on_added_option($option, $value): void
    {
        $option = (string) $option;
        if (!$this->should_log_option($option)) {
            return;
        }

        // Option créée vide à la première sauvegarde d'un formulaire de
        // réglages (« WPLANG » vide = anglais…) : rien n'a vraiment changé.
        if ($value === '' || $value === null || $value === false || $value === []) {
            return;
        }

        self::record(self::OPTION_UPDATED, crc32($option), ['l' => $option] + $this->option_diff($option, null, $value));
    }

    /**
     * Résumé compact d'un changement d'option : ancienne → nouvelle valeur
     * pour les scalaires (masquées si l'option ressemble à un secret), liste
     * des clés modifiées pour les tableaux.
     */
    private function option_diff(string $option, $old, $new): array
    {
        $old = maybe_unserialize($old);
        $new = maybe_unserialize($new);

        $secret = (bool) preg_match('/pass|secret|token|key|api|licen[cs]e|auth|salt|nonce|credential/i', $option);

        if (is_array($old) || is_array($new) || is_object($old) || is_object($new)) {
            $old = (array) $old;
            $new = (array) $new;

            $changed = [];
            foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $k) {
                if (!array_key_exists($k, $old) || !array_key_exists($k, $new) || maybe_serialize($old[$k]) !== maybe_serialize($new[$k])) {
                    $changed[] = self::short((string) $k, 40);
                }
                if (count($changed) >= 12) {
                    break;
                }
            }
            // Liste indexée (0, 1, 2…) : les clés n'apportent rien.
            if ($changed && array_keys($new) === range(0, count($new) - 1)) {
                return ['k' => [], 'c' => count($new)];
            }
            return ['k' => $changed];
        }

        if ($secret) {
            return ['ov' => $old === null ? null : '••••', 'nv' => '••••'];
        }

        return [
            'ov' => $old === null ? null : self::short(is_bool($old) ? (int) $old : $old, 60),
            'nv' => self::short(is_bool($new) ? (int) $new : $new, 60),
        ];
    }

    public function on_customize_save($manager = null): void
    {
        if (get_current_user_id() > 0) {
            self::record(self::CUSTOMIZER, 0, ['l' => self::short(wp_get_theme()->get('Name'))]);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Extensions, thèmes, coeur                                           */
    /* ------------------------------------------------------------------ */

    private function plugin_details(string $plugin): array
    {
        $name    = $plugin;
        $version = '';
        $path    = WP_PLUGIN_DIR . '/' . $plugin;

        if (is_readable($path)) {
            if (!function_exists('get_plugin_data')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $data    = get_plugin_data($path, false, false);
            $name    = $data['Name'] ?: $plugin;
            $version = (string) ($data['Version'] ?? '');
        }

        return ['l' => self::short($name), 'pl' => $plugin, 'v' => $version];
    }

    public function on_activated_plugin($plugin): void
    {
        self::record(self::PLUGIN_ACTIVATED, crc32((string) $plugin), $this->plugin_details((string) $plugin));
    }

    public function on_deactivated_plugin($plugin): void
    {
        self::record(self::PLUGIN_DEACTIVATED, crc32((string) $plugin), $this->plugin_details((string) $plugin));
    }

    public function on_delete_plugin($plugin): void
    {
        self::$deleting_plugins[(string) $plugin] = $this->plugin_details((string) $plugin);
    }

    public function on_deleted_plugin($plugin, $deleted): void
    {
        if ($deleted) {
            $details = self::$deleting_plugins[(string) $plugin] ?? ['l' => (string) $plugin, 'pl' => (string) $plugin];
            self::record(self::PLUGIN_DELETED, crc32((string) $plugin), $details);
        }
    }

    public function on_upgrader_complete($upgrader, $extra): void
    {
        $extra  = (array) $extra;
        $type   = $extra['type'] ?? '';
        $action = $extra['action'] ?? '';

        if ($type === 'plugin') {
            if ($action === 'install' && is_object($upgrader) && method_exists($upgrader, 'plugin_info')) {
                $plugin = (string) $upgrader->plugin_info();
                if ($plugin !== '') {
                    self::record(self::PLUGIN_INSTALLED, crc32($plugin), $this->plugin_details($plugin));
                }
            } elseif ($action === 'update') {
                $plugins = !empty($extra['plugins']) ? (array) $extra['plugins'] : (isset($extra['plugin']) ? [$extra['plugin']] : []);
                foreach ($plugins as $plugin) {
                    self::record(self::PLUGIN_UPDATED, crc32((string) $plugin), $this->plugin_details((string) $plugin));
                }
            }
        } elseif ($type === 'theme') {
            if ($action === 'install' && is_object($upgrader) && method_exists($upgrader, 'theme_info')) {
                $theme = $upgrader->theme_info();
                if ($theme instanceof WP_Theme) {
                    self::record(self::THEME_INSTALLED, crc32($theme->get_stylesheet()), [
                        'l' => self::short($theme->get('Name')),
                        'v' => (string) $theme->get('Version'),
                    ]);
                }
            } elseif ($action === 'update') {
                $themes = !empty($extra['themes']) ? (array) $extra['themes'] : (isset($extra['theme']) ? [$extra['theme']] : []);
                foreach ($themes as $stylesheet) {
                    $theme = wp_get_theme((string) $stylesheet);
                    self::record(self::THEME_UPDATED, crc32((string) $stylesheet), [
                        'l' => self::short($theme->exists() ? $theme->get('Name') : $stylesheet),
                        'v' => (string) $theme->get('Version'),
                    ]);
                }
            }
        }
    }

    public function on_switch_theme($new_name, $new_theme = null, $old_theme = null): void
    {
        self::record(self::THEME_SWITCHED, 0, [
            'l'  => self::short($new_name),
            'ov' => ($old_theme instanceof WP_Theme) ? self::short($old_theme->get('Name')) : null,
        ]);
    }

    public function on_deleted_theme($stylesheet, $deleted): void
    {
        if ($deleted) {
            self::record(self::THEME_DELETED, crc32((string) $stylesheet), ['l' => self::short($stylesheet)]);
        }
    }

    public function on_core_updated($wp_version): void
    {
        self::record(self::CORE_UPDATED, 0, ['v' => (string) $wp_version]);
    }

    /* ------------------------------------------------------------------ */
    /* Utilisateurs                                                        */
    /* ------------------------------------------------------------------ */

    private function user_details($user): array
    {
        if (!$user instanceof WP_User) {
            $user = get_userdata((int) $user);
        }
        if (!$user) {
            return [];
        }
        return ['l' => self::short($user->user_login, 60), 'ro' => array_values((array) $user->roles)];
    }

    public function on_user_register($user_id): void
    {
        self::record(self::USER_CREATED, (int) $user_id, $this->user_details((int) $user_id));
    }

    public function on_profile_update($user_id, $old_user = null): void
    {
        $new = get_userdata((int) $user_id);
        if (!$new) {
            return;
        }

        $fields = [];
        if ($old_user instanceof WP_User || is_object($old_user)) {
            $map = [
                'user_email'   => 'email',
                'display_name' => 'name',
                'user_url'     => 'url',
                'user_pass'    => 'password',
                'user_nicename' => 'slug',
            ];
            foreach ($map as $prop => $short) {
                if (isset($old_user->$prop) && (string) $old_user->$prop !== (string) $new->$prop) {
                    $fields[] = $short;
                }
            }
        }

        // Sans utilisateur connecté, seule la réinitialisation du mot de passe
        // (lien « mot de passe oublié ») nous intéresse : son auteur est le
        // compte lui-même.
        $actor = get_current_user_id();
        if ($actor <= 0) {
            if (!in_array('password', $fields, true)) {
                return;
            }
            $actor = (int) $user_id;
        }

        self::record(self::USER_UPDATED, (int) $user_id, $this->user_details($new) + ['f' => $fields], $actor);
    }

    public function on_delete_user($user_id, $reassign = null, $user = null): void
    {
        $user = $user instanceof WP_User ? $user : get_userdata((int) $user_id);
        if (!$user) {
            return;
        }

        // On garde l'identifiant des comptes supprimés pour que leurs
        // anciennes entrées restent lisibles.
        $deleted = (array) get_option(self::OPTION_DELETED, []);
        $deleted[(int) $user_id] = self::short($user->user_login, 60);
        update_option(self::OPTION_DELETED, $deleted, false);

        self::record(self::USER_DELETED, (int) $user_id, $this->user_details($user));
    }

    public function on_set_user_role($user_id, $role, $old_roles = []): void
    {
        // Rôle initial d'un nouveau compte : déjà couvert par USER_CREATED.
        if (empty($old_roles)) {
            return;
        }

        $user = get_userdata((int) $user_id);
        self::record(self::USER_ROLE_CHANGED, (int) $user_id, [
            'l'  => $user ? self::short($user->user_login, 60) : '',
            'ov' => implode(', ', (array) $old_roles),
            'nv' => (string) $role,
        ]);
    }
}
