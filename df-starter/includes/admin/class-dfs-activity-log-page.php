<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Écran « Journal d'activité » (Defacto Starter › Journal d'activité),
 * réservé aux administrateurs : le rôle Client DF possède manage_options mais
 * n'y a jamais accès (contrôle par rôle ici, en plus du blocage des écrans
 * du starter par DFS_Admin_Cleanup).
 */
class DFS_Activity_Log_Page
{
    const PAGE_SLUG    = 'df-activity-log';
    const PER_PAGE     = 50;
    const EXPORT_LIMIT = 50000;
    const NONCE_ACTION = 'dfs_activity_log';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'add_page'], 20);
        add_action('admin_post_dfs_activity_export', [$this, 'handle_export']);
        add_action('admin_post_dfs_activity_purge', [$this, 'handle_purge']);
        add_action('admin_post_dfs_activity_settings', [$this, 'handle_settings']);
    }

    /**
     * Seuls les vrais administrateurs (et super admins) voient le journal.
     */
    public static function can_view(): bool
    {
        $user    = wp_get_current_user();
        $allowed = is_super_admin() || in_array('administrator', (array) $user->roles, true);

        /**
         * Filtre l'accès au journal d'activité.
         *
         * @param bool    $allowed
         * @param WP_User $user
         */
        return (bool) apply_filters('dfs_activity_log_can_view', $allowed, $user);
    }

    public function add_page(): void
    {
        if (!self::can_view()) {
            return;
        }

        add_submenu_page(
            DFS_Settings_Page::MENU_SLUG,
            __('Journal d\'activité', 'df-starter'),
            __('Journal d\'activité', 'df-starter'),
            'manage_options',
            self::PAGE_SLUG,
            [$this, 'render']
        );
    }

    public function render(): void
    {
        if (!self::can_view()) {
            wp_die(esc_html__('Accès réservé aux administrateurs.', 'df-starter'), 403);
        }
        require DFS_PATH . 'includes/views/activity-log-page.php';
    }

    private function guard(): void
    {
        if (!self::can_view()) {
            wp_die(esc_html__('Accès réservé aux administrateurs.', 'df-starter'), 403);
        }
        check_admin_referer(self::NONCE_ACTION);
    }

    public static function page_url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::PAGE_SLUG], $args), admin_url('admin.php'));
    }

    /* ------------------------------------------------------------------ */
    /* Actions                                                             */
    /* ------------------------------------------------------------------ */

    public function handle_settings(): void
    {
        $this->guard();

        $days = isset($_POST['retention']) ? (int) $_POST['retention'] : DFS_Activity_Log::DEFAULT_RETENTION;
        if (!in_array($days, DFS_Activity_Log::RETENTION_CHOICES, true)) {
            $days = DFS_Activity_Log::DEFAULT_RETENTION;
        }
        update_option(DFS_Activity_Log::OPTION_RETENTION, $days, false);

        // Application immédiate d'une durée raccourcie.
        DFS_Activity_Log::purge();

        wp_safe_redirect(self::page_url(['dfs_msg' => 'settings']));
        exit;
    }

    public function handle_purge(): void
    {
        $this->guard();

        DFS_Activity_Log::truncate();

        wp_safe_redirect(self::page_url(['dfs_msg' => 'purged']));
        exit;
    }

    public function handle_export(): void
    {
        $this->guard();

        $filters = self::filters($_POST);
        $rows    = self::query($filters, self::EXPORT_LIMIT, 0)['rows'];

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="journal-activite-' . gmdate('Y-m-d') . '.csv"');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM pour Excel.
        fputcsv($out, ['Date', 'Utilisateur', 'Action', 'Objet', 'Détails', 'Occurrences', 'IP'], ';');

        foreach ($rows as $row) {
            $d = DFS_Activity_Log::decode($row->d);
            fputcsv($out, [
                wp_date('Y-m-d H:i:s', (int) $row->t),
                self::user_label((int) $row->u, (int) $row->a)['name'],
                self::action_label((int) $row->a),
                wp_strip_all_tags(self::object_html($row, $d, false)),
                wp_strip_all_tags(self::details_html((int) $row->a, $d)),
                (int) $row->n,
                self::ip((string) $row->ip),
            ], ';');
        }

        fclose($out);
        exit;
    }

    /* ------------------------------------------------------------------ */
    /* Requêtes                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Filtres normalisés depuis la requête.
     *
     * @return array{user:?int,cat:string,from:string,to:string,paged:int}
     */
    public static function filters(array $source): array
    {
        $source = wp_unslash($source);

        $user = (isset($source['user']) && $source['user'] !== '') ? max(0, (int) $source['user']) : null;
        $cat  = isset($source['cat']) ? sanitize_key($source['cat']) : '';
        if ($cat !== '' && !isset(DFS_Activity_Log::categories()[$cat])) {
            $cat = '';
        }

        $date = function ($v) {
            $v = is_string($v) ? trim($v) : '';
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
        };

        return [
            'user'  => $user,
            'cat'   => $cat,
            'from'  => $date($source['from'] ?? ''),
            'to'    => $date($source['to'] ?? ''),
            'paged' => max(1, (int) ($source['paged'] ?? 1)),
        ];
    }

    /**
     * @return array{rows:object[],total:int}
     */
    public static function query(array $filters, int $limit, int $offset): array
    {
        global $wpdb;

        $table = DFS_Activity_Log::table();
        $where = ['1=1'];
        $args  = [];

        if ($filters['user'] !== null) {
            $where[] = 'u = %d';
            $args[]  = $filters['user'];
        }

        if ($filters['cat'] !== '') {
            $codes = DFS_Activity_Log::actions_in($filters['cat']);
            if ($codes) {
                $where[] = 'a IN (' . implode(',', array_map('intval', $codes)) . ')';
            }
        }

        $tz = wp_timezone();
        if ($filters['from'] !== '') {
            $where[] = 't >= %d';
            $args[]  = (new DateTimeImmutable($filters['from'] . ' 00:00:00', $tz))->getTimestamp();
        }
        if ($filters['to'] !== '') {
            $where[] = 't <= %d';
            $args[]  = (new DateTimeImmutable($filters['to'] . ' 23:59:59', $tz))->getTimestamp();
        }

        $sql_where = implode(' AND ', $where);

        $suppress = $wpdb->suppress_errors(true);

        $count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$sql_where}";
        $total     = (int) $wpdb->get_var($args ? $wpdb->prepare($count_sql, $args) : $count_sql);

        $rows_sql  = "SELECT id, t, u, a, o, n, ip, d FROM `{$table}` WHERE {$sql_where} ORDER BY t DESC, id DESC LIMIT %d OFFSET %d";
        $rows      = (array) $wpdb->get_results($wpdb->prepare($rows_sql, array_merge($args, [$limit, $offset])));

        $wpdb->suppress_errors($suppress);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Statistiques de stockage : nombre de lignes, taille disque, plus
     * ancienne entrée, format de ligne.
     */
    public static function stats(): array
    {
        global $wpdb;

        $table    = DFS_Activity_Log::table();
        $suppress = $wpdb->suppress_errors(true);

        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $table));
        $count  = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        $oldest = (int) $wpdb->get_var("SELECT MIN(t) FROM `{$table}`");
        $events = (int) $wpdb->get_var("SELECT COALESCE(SUM(n), 0) FROM `{$table}`");

        $wpdb->suppress_errors($suppress);

        return [
            'rows'       => $count,
            'events'     => $events,
            'size'       => $status ? (int) $status->Data_length + (int) $status->Index_length : 0,
            'compressed' => $status && stripos((string) ($status->Row_format ?? ''), 'compressed') !== false,
            'oldest'     => $oldest,
        ];
    }

    /**
     * Auteurs présents dans le journal, pour le filtre.
     *
     * @return array<int,string>
     */
    public static function logged_users(): array
    {
        global $wpdb;

        $table    = DFS_Activity_Log::table();
        $suppress = $wpdb->suppress_errors(true);
        $ids      = array_map('intval', (array) $wpdb->get_col("SELECT DISTINCT u FROM `{$table}`"));
        $wpdb->suppress_errors($suppress);

        $users = [];
        foreach ($ids as $id) {
            $users[$id] = $id === 0 ? __('Visiteur / système', 'df-starter') : self::user_label($id)['name'];
        }
        asort($users, SORT_NATURAL | SORT_FLAG_CASE);

        return $users;
    }

    /* ------------------------------------------------------------------ */
    /* Formatage                                                           */
    /* ------------------------------------------------------------------ */

    public static function ip(string $bin): string
    {
        if ($bin === '') {
            return '';
        }
        $ip = @inet_ntop($bin);
        return $ip === false ? '' : $ip;
    }

    public static function action_label(int $action): string
    {
        return DFS_Activity_Log::actions()[$action][0] ?? sprintf(__('Action #%d', 'df-starter'), $action);
    }

    public static function action_tone(int $action): string
    {
        return DFS_Activity_Log::actions()[$action][3] ?? 'muted';
    }

    /**
     * @return array{name:string,meta:string,url:string}
     */
    public static function user_label(int $user_id, int $action = 0): array
    {
        static $cache = [];

        if ($user_id === 0) {
            $name = in_array($action, [DFS_Activity_Log::LOGIN_FAILED, DFS_Activity_Log::USER_CREATED], true)
                ? __('Visiteur', 'df-starter')
                : __('Système', 'df-starter');
            return ['name' => $name, 'meta' => '', 'url' => ''];
        }

        if (isset($cache[$user_id])) {
            return $cache[$user_id];
        }

        $user = get_userdata($user_id);
        if ($user) {
            $roles = array_map([__CLASS__, 'role_name'], (array) $user->roles);
            return $cache[$user_id] = [
                'name' => $user->display_name ?: $user->user_login,
                'meta' => implode(', ', $roles),
                'url'  => get_edit_user_link($user_id),
            ];
        }

        $deleted = (array) get_option(DFS_Activity_Log::OPTION_DELETED, []);
        $login   = $deleted[$user_id] ?? ('#' . $user_id);

        return $cache[$user_id] = [
            'name' => $login,
            'meta' => __('compte supprimé', 'df-starter'),
            'url'  => '',
        ];
    }

    public static function role_name(string $role): string
    {
        $names = wp_roles()->get_names();
        return isset($names[$role]) ? translate_user_role($names[$role]) : $role;
    }

    private static function field_label(string $field): string
    {
        $labels = [
            'title'     => __('titre', 'df-starter'),
            'content'   => __('contenu', 'df-starter'),
            'excerpt'   => __('extrait', 'df-starter'),
            'slug'      => __('slug', 'df-starter'),
            'parent'    => __('parent', 'df-starter'),
            'order'     => __('ordre', 'df-starter'),
            'password'  => __('mot de passe', 'df-starter'),
            'date'      => __('date', 'df-starter'),
            'author'    => __('auteur', 'df-starter'),
            'meta'      => __('champs personnalisés', 'df-starter'),
            'template'  => __('modèle', 'df-starter'),
            'thumbnail' => __('image mise en avant', 'df-starter'),
            'email'     => __('e-mail', 'df-starter'),
            'name'      => __('nom affiché', 'df-starter'),
            'url'       => __('site web', 'df-starter'),
        ];
        return $labels[$field] ?? $field;
    }

    private static function status_label(string $status): string
    {
        if (in_array($status, ['new', 'auto-draft'], true)) {
            return __('nouveau', 'df-starter');
        }
        $object = get_post_status_object($status);
        return $object ? (string) $object->label : $status;
    }

    public static function option_label(string $option): string
    {
        $labels = [
            'blogname'                   => __('Titre du site', 'df-starter'),
            'blogdescription'            => __('Slogan', 'df-starter'),
            'siteurl'                    => __('Adresse web de WordPress', 'df-starter'),
            'home'                       => __('Adresse web du site', 'df-starter'),
            'admin_email'                => __('E-mail d\'administration', 'df-starter'),
            'new_admin_email'            => __('E-mail d\'administration (en attente)', 'df-starter'),
            'users_can_register'         => __('Inscription ouverte', 'df-starter'),
            'default_role'               => __('Rôle par défaut', 'df-starter'),
            'WPLANG'                     => __('Langue du site', 'df-starter'),
            'timezone_string'            => __('Fuseau horaire', 'df-starter'),
            'gmt_offset'                 => __('Décalage horaire', 'df-starter'),
            'date_format'                => __('Format de date', 'df-starter'),
            'time_format'                => __('Format d\'heure', 'df-starter'),
            'start_of_week'              => __('Premier jour de la semaine', 'df-starter'),
            'permalink_structure'        => __('Structure des permaliens', 'df-starter'),
            'category_base'              => __('Préfixe des catégories', 'df-starter'),
            'tag_base'                   => __('Préfixe des étiquettes', 'df-starter'),
            'show_on_front'              => __('Page d\'accueil affichée', 'df-starter'),
            'page_on_front'              => __('Page d\'accueil', 'df-starter'),
            'page_for_posts'             => __('Page des articles', 'df-starter'),
            'posts_per_page'             => __('Articles par page', 'df-starter'),
            'blog_public'                => __('Visibilité pour les moteurs de recherche', 'df-starter'),
            'default_comment_status'     => __('Commentaires par défaut', 'df-starter'),
            'wp_page_for_privacy_policy' => __('Page de politique de confidentialité', 'df-starter'),
            'site_icon'                  => __('Icône du site', 'df-starter'),
            'sidebars_widgets'           => __('Widgets (emplacements)', 'df-starter'),
            'dfs_client_df_hidden_menus' => __('Accès Client DF (menus masqués)', 'df-starter'),
            'dfs_show_projets'           => __('Defacto Starter : CPT Projets', 'df-starter'),
        ];

        if (isset($labels[$option])) {
            return $labels[$option];
        }
        if (strpos($option, 'widget_') === 0) {
            return sprintf(__('Widget : %s', 'df-starter'), substr($option, 7));
        }
        if (strpos($option, 'theme_mods_') === 0) {
            return sprintf(__('Réglages du thème %s', 'df-starter'), substr($option, 11));
        }
        return $option;
    }

    private static function link(string $label, string $url, bool $html): string
    {
        $label = esc_html($label);
        return ($html && $url) ? '<a href="' . esc_url($url) . '">' . $label . '</a>' : $label;
    }

    /**
     * Objet concerné par l'entrée (lien vers son écran s'il existe encore).
     */
    public static function object_html($row, array $d, bool $html = true): string
    {
        $action = (int) $row->a;
        $object = (int) $row->o;
        $cat    = DFS_Activity_Log::actions()[$action][1] ?? '';
        $label  = (string) ($d['l'] ?? '');
        $type   = (string) ($d['t'] ?? '');
        $muted  = function ($text) use ($html) {
            return $html ? '<span class="dfs-log-muted">' . esc_html($text) . '</span>' : $text;
        };
        $code   = function ($text) use ($html) {
            return $html ? '<code>' . esc_html($text) . '</code>' : '(' . $text . ')';
        };

        switch ($cat) {
            case 'content':
                $pto  = get_post_type_object($type);
                $kind = $pto ? $pto->labels->singular_name : $type;
                $url  = ($action !== DFS_Activity_Log::POST_DELETED && get_post($object)) ? (string) get_edit_post_link($object, 'raw') : '';
                return $muted($kind) . ' ' . self::link($label, $url, $html);

            case 'media':
                $url  = ($action !== DFS_Activity_Log::MEDIA_DELETED && get_post($object)) ? (string) get_edit_post_link($object, 'raw') : '';
                $file = (string) ($d['pl'] ?? '');
                return self::link($label !== '' ? $label : $file, $url, $html) . ($file !== '' && $file !== $label ? ' ' . $code($file) : '');

            case 'taxonomy':
                $tax  = get_taxonomy($type);
                $kind = $tax ? $tax->labels->singular_name : $type;
                $url  = ($action !== DFS_Activity_Log::TERM_DELETED) ? (string) get_edit_term_link($object, $type) : '';
                return $muted($kind) . ' ' . self::link($label, $url, $html);

            case 'menu':
                $url = ($action !== DFS_Activity_Log::MENU_DELETED && wp_get_nav_menu_object($object))
                    ? admin_url('nav-menus.php?action=edit&menu=' . $object) : '';
                return self::link($label !== '' ? $label : sprintf(__('Menu #%d', 'df-starter'), $object), $url, $html);

            case 'option':
                if ($action === DFS_Activity_Log::CUSTOMIZER) {
                    return esc_html($label);
                }
                $friendly = self::option_label($label);
                return esc_html($friendly) . ($friendly !== $label ? ' ' . $code($label) : '');

            case 'extension':
                $version = (string) ($d['v'] ?? '');
                $name    = $label !== '' ? $label : 'WordPress';
                return esc_html($name) . ($version !== '' ? ' ' . $muted('v' . $version) : '');

            case 'user':
                $url = ($action !== DFS_Activity_Log::USER_DELETED && get_userdata($object)) ? (string) get_edit_user_link($object) : '';
                return self::link($label !== '' ? $label : '#' . $object, $url, $html);

            case 'auth':
                if ($action === DFS_Activity_Log::LOGIN_FAILED) {
                    return $muted(__('Identifiant', 'df-starter')) . ' ' . esc_html((string) ($d['lg'] ?? ''));
                }
                return '';

            case 'system':
                return esc_html(sprintf(_n('%s entrée supprimée', '%s entrées supprimées', (int) ($d['c'] ?? 0), 'df-starter'), number_format_i18n((int) ($d['c'] ?? 0))));
        }

        return esc_html($label);
    }

    /**
     * Détail du changement : champs modifiés, statut, ancienne → nouvelle
     * valeur…
     */
    public static function details_html(int $action, array $d): string
    {
        $parts = [];

        if (!empty($d['s']) && is_array($d['s']) && count($d['s']) === 2) {
            $parts[] = esc_html(self::status_label((string) $d['s'][0]) . ' → ' . self::status_label((string) $d['s'][1]));
        }

        if (!empty($d['f']) && is_array($d['f'])) {
            $parts[] = esc_html(implode(', ', array_map([__CLASS__, 'field_label'], array_map('strval', $d['f']))));
        }

        if (!empty($d['k']) && is_array($d['k'])) {
            $parts[] = esc_html(sprintf(__('clés : %s', 'df-starter'), implode(', ', array_map('strval', $d['k']))));
        } elseif (isset($d['c']) && $action === DFS_Activity_Log::OPTION_UPDATED) {
            $parts[] = esc_html(sprintf(_n('%s élément', '%s éléments', (int) $d['c'], 'df-starter'), number_format_i18n((int) $d['c'])));
        }

        if ($action === DFS_Activity_Log::USER_ROLE_CHANGED) {
            $old = array_filter(array_map('trim', explode(',', (string) ($d['ov'] ?? ''))));
            $parts[] = esc_html(implode(', ', array_map([__CLASS__, 'role_name'], $old)) . ' → ' . self::role_name((string) ($d['nv'] ?? '')));
        } elseif ($action === DFS_Activity_Log::THEME_SWITCHED) {
            if (!empty($d['ov'])) {
                $parts[] = esc_html(sprintf(__('ancien thème : %s', 'df-starter'), $d['ov']));
            }
        } elseif (array_key_exists('nv', $d) || array_key_exists('ov', $d)) {
            $old = array_key_exists('ov', $d) ? (string) $d['ov'] : '';
            $new = (string) ($d['nv'] ?? '');
            $parts[] = ($old !== '' ? '<del>' . esc_html($old) . '</del> → ' : '') . '<ins>' . esc_html($new !== '' ? $new : __('(vide)', 'df-starter')) . '</ins>';
        }

        if ($action === DFS_Activity_Log::LOGIN_FAILED && !empty($d['r'])) {
            $reasons = [
                'incorrect_password' => __('mot de passe incorrect', 'df-starter'),
                'invalid_username'   => __('identifiant inconnu', 'df-starter'),
                'invalid_email'      => __('e-mail inconnu', 'df-starter'),
                'empty_password'     => __('mot de passe vide', 'df-starter'),
                'empty_username'     => __('identifiant vide', 'df-starter'),
            ];
            $parts[] = esc_html($reasons[$d['r']] ?? (string) $d['r']);
        }

        if (in_array($action, [DFS_Activity_Log::USER_CREATED, DFS_Activity_Log::USER_DELETED], true) && !empty($d['ro'])) {
            $parts[] = esc_html(implode(', ', array_map([__CLASS__, 'role_name'], (array) $d['ro'])));
        }

        if (!empty($d['mi']) && DFS_Activity_Log::actions()[$action][1] === 'media') {
            $parts[] = esc_html((string) $d['mi']);
        }

        return implode(' · ', $parts);
    }

    /** Libellé de jour pour les séparateurs (« Aujourd'hui », « Hier »…). */
    public static function day_label(int $timestamp): string
    {
        $day   = wp_date('Y-m-d', $timestamp);
        $today = wp_date('Y-m-d');

        if ($day === $today) {
            return __('Aujourd\'hui', 'df-starter');
        }
        if ($day === wp_date('Y-m-d', time() - DAY_IN_SECONDS)) {
            return __('Hier', 'df-starter');
        }
        return wp_date('l j F Y', $timestamp);
    }
}
