<?php
if (!defined('ABSPATH')) {
    exit;
}

$filters = DFS_Activity_Log_Page::filters($_GET);
$per     = DFS_Activity_Log_Page::PER_PAGE;
$result  = DFS_Activity_Log_Page::query($filters, $per, ($filters['paged'] - 1) * $per);
$rows    = $result['rows'];
$total   = $result['total'];
$pages   = (int) ceil($total / $per);
$stats   = DFS_Activity_Log_Page::stats();
$users   = DFS_Activity_Log_Page::logged_users();
$msg     = isset($_GET['dfs_msg']) ? sanitize_key(wp_unslash($_GET['dfs_msg'])) : '';
$active  = $filters['user'] !== null || $filters['cat'] !== '' || $filters['from'] !== '' || $filters['to'] !== '';

$filter_args = array_filter([
    'user' => $filters['user'],
    'cat'  => $filters['cat'],
    'from' => $filters['from'],
    'to'   => $filters['to'],
], function ($v) { return $v !== null && $v !== ''; });
?>
<div class="wrap">
    <div class="df_wp-admin-container">
        <div class="df_plugin-header">
            <h2><?php esc_html_e('Journal d\'activité', 'df-starter'); ?></h2>
            <div class="subtitle">
                <?php esc_html_e('Connexions et modifications faites par les utilisateurs du site (contenus, médias, menus, réglages, extensions, comptes). Visible uniquement par les administrateurs.', 'df-starter'); ?>
            </div>
        </div>

        <?php if ($msg === 'purged') : ?>
            <div class="notice notice-success is-dismissible dfs-notice"><p><?php esc_html_e('Journal vidé.', 'df-starter'); ?></p></div>
        <?php elseif ($msg === 'settings') : ?>
            <div class="notice notice-success is-dismissible dfs-notice"><p><?php esc_html_e('Durée de conservation enregistrée.', 'df-starter'); ?></p></div>
        <?php endif; ?>

        <div class="dfs-log-stats">
            <div class="dfs-log-stat">
                <span class="dfs-log-stat-value"><?php echo esc_html(number_format_i18n($stats['rows'])); ?></span>
                <span class="dfs-log-stat-label"><?php esc_html_e('entrées', 'df-starter'); ?></span>
            </div>
            <div class="dfs-log-stat">
                <span class="dfs-log-stat-value"><?php echo esc_html(number_format_i18n($stats['events'])); ?></span>
                <span class="dfs-log-stat-label"><?php esc_html_e('événements (répétitions fusionnées)', 'df-starter'); ?></span>
            </div>
            <div class="dfs-log-stat">
                <span class="dfs-log-stat-value"><?php echo esc_html(size_format($stats['size'], 1) ?: '0 o'); ?></span>
                <span class="dfs-log-stat-label">
                    <?php echo $stats['compressed']
                        ? esc_html__('sur le disque · table compressée', 'df-starter')
                        : esc_html__('sur le disque', 'df-starter'); ?>
                </span>
            </div>
            <div class="dfs-log-stat">
                <span class="dfs-log-stat-value"><?php echo esc_html(DFS_Activity_Log::retention_label(DFS_Activity_Log::retention_days())); ?></span>
                <span class="dfs-log-stat-label">
                    <?php echo $stats['oldest']
                        ? esc_html(sprintf(__('conservation · entrées depuis le %s', 'df-starter'), wp_date(get_option('date_format'), $stats['oldest'])))
                        : esc_html__('conservation', 'df-starter'); ?>
                </span>
            </div>
        </div>

        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="dfs-log-filters">
            <input type="hidden" name="page" value="<?php echo esc_attr(DFS_Activity_Log_Page::PAGE_SLUG); ?>" />

            <label>
                <span><?php esc_html_e('Utilisateur', 'df-starter'); ?></span>
                <select name="user">
                    <option value=""><?php esc_html_e('Tous', 'df-starter'); ?></option>
                    <?php foreach ($users as $id => $name) : ?>
                        <option value="<?php echo (int) $id; ?>" <?php selected($filters['user'], $id); ?>><?php echo esc_html($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                <span><?php esc_html_e('Type', 'df-starter'); ?></span>
                <select name="cat">
                    <option value=""><?php esc_html_e('Tous', 'df-starter'); ?></option>
                    <?php foreach (DFS_Activity_Log::categories() as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($filters['cat'], $key); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>
                <span><?php esc_html_e('Du', 'df-starter'); ?></span>
                <input type="date" name="from" value="<?php echo esc_attr($filters['from']); ?>" />
            </label>

            <label>
                <span><?php esc_html_e('Au', 'df-starter'); ?></span>
                <input type="date" name="to" value="<?php echo esc_attr($filters['to']); ?>" />
            </label>

            <div class="dfs-log-filter-actions">
                <button type="submit" class="df_btn df_btn-primary"><?php esc_html_e('Filtrer', 'df-starter'); ?></button>
                <?php if ($active) : ?>
                    <a class="df_btn df_btn-secondary" href="<?php echo esc_url(DFS_Activity_Log_Page::page_url()); ?>"><?php esc_html_e('Réinitialiser', 'df-starter'); ?></a>
                <?php endif; ?>
            </div>
        </form>

        <div class="dfs-cap-group dfs-log-card">
            <h3 class="dfs-cap-group-title">
                <?php echo $active ? esc_html__('Résultats', 'df-starter') : esc_html__('Activité récente', 'df-starter'); ?>
                <span class="dfs-cap-count"><?php echo esc_html(number_format_i18n($total)); ?></span>

                <?php if ($total > 0) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="dfs-log-export">
                        <?php wp_nonce_field(DFS_Activity_Log_Page::NONCE_ACTION); ?>
                        <input type="hidden" name="action" value="dfs_activity_export" />
                        <?php foreach ($filter_args as $key => $value) : ?>
                            <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr((string) $value); ?>" />
                        <?php endforeach; ?>
                        <button type="submit" class="dfs-log-export-btn">
                            <span class="dashicons dashicons-download" aria-hidden="true"></span>
                            <?php esc_html_e('Exporter en CSV', 'df-starter'); ?>
                        </button>
                    </form>
                <?php endif; ?>
            </h3>

            <?php if (!$rows) : ?>
                <div class="dfs-log-empty">
                    <?php echo $active
                        ? esc_html__('Aucune entrée ne correspond à ces filtres.', 'df-starter')
                        : esc_html__('Aucune activité enregistrée pour le moment.', 'df-starter'); ?>
                </div>
            <?php else : ?>
                <table class="wp-list-table widefat dfs-cap-table dfs-log-table">
                    <thead>
                        <tr>
                            <th scope="col" class="dfs-log-col-time"><?php esc_html_e('Heure', 'df-starter'); ?></th>
                            <th scope="col" class="dfs-log-col-user"><?php esc_html_e('Utilisateur', 'df-starter'); ?></th>
                            <th scope="col" class="dfs-log-col-action"><?php esc_html_e('Action', 'df-starter'); ?></th>
                            <th scope="col"><?php esc_html_e('Objet', 'df-starter'); ?></th>
                            <th scope="col"><?php esc_html_e('Détails', 'df-starter'); ?></th>
                            <th scope="col" class="dfs-log-col-ip"><?php esc_html_e('IP', 'df-starter'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $current_day = '';
                        foreach ($rows as $row) :
                            $t    = (int) $row->t;
                            $a    = (int) $row->a;
                            $d    = DFS_Activity_Log::decode($row->d);
                            $user = DFS_Activity_Log_Page::user_label((int) $row->u, $a);
                            $day  = wp_date('Y-m-d', $t);

                            if ($day !== $current_day) :
                                $current_day = $day; ?>
                                <tr class="dfs-log-day">
                                    <td colspan="6"><?php echo esc_html(DFS_Activity_Log_Page::day_label($t)); ?></td>
                                </tr>
                            <?php endif; ?>
                            <tr>
                                <td class="dfs-log-col-time">
                                    <time datetime="<?php echo esc_attr(wp_date('c', $t)); ?>"
                                          title="<?php echo esc_attr(wp_date(get_option('date_format') . ' H:i:s', $t) . ' · ' . sprintf(__('il y a %s', 'df-starter'), human_time_diff($t))); ?>">
                                        <?php echo esc_html(wp_date('H:i', $t)); ?>
                                    </time>
                                </td>
                                <td class="dfs-log-col-user">
                                    <?php if ($user['url']) : ?>
                                        <a href="<?php echo esc_url($user['url']); ?>"><?php echo esc_html($user['name']); ?></a>
                                    <?php else : ?>
                                        <?php echo esc_html($user['name']); ?>
                                    <?php endif; ?>
                                    <?php if ($user['meta']) : ?>
                                        <span class="dfs-log-muted"><?php echo esc_html($user['meta']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="dfs-log-col-action">
                                    <span class="dfs-log-badge dfs-log-badge--<?php echo esc_attr(DFS_Activity_Log_Page::action_tone($a)); ?>">
                                        <?php echo esc_html(DFS_Activity_Log_Page::action_label($a)); ?>
                                    </span>
                                    <?php if ((int) $row->n > 1) : ?>
                                        <span class="dfs-log-repeat" title="<?php esc_attr_e('Répétitions rapprochées fusionnées en une seule entrée (heure de la dernière)', 'df-starter'); ?>">
                                            ×<?php echo (int) $row->n; ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo DFS_Activity_Log_Page::object_html($row, $d); // phpcs:ignore WordPress.Security.EscapeOutput -- échappé dans object_html ?></td>
                                <td class="dfs-log-details"><?php echo DFS_Activity_Log_Page::details_html($a, $d); // phpcs:ignore WordPress.Security.EscapeOutput -- échappé dans details_html ?></td>
                                <td class="dfs-log-col-ip"><code><?php echo esc_html(DFS_Activity_Log_Page::ip((string) $row->ip)); ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <?php if ($pages > 1) : ?>
                    <div class="dfs-log-pagination">
                        <?php echo paginate_links([ // phpcs:ignore WordPress.Security.EscapeOutput
                            'base'      => add_query_arg('paged', '%#%', DFS_Activity_Log_Page::page_url($filter_args)),
                            'format'    => '',
                            'current'   => $filters['paged'],
                            'total'     => $pages,
                            'prev_text' => '‹',
                            'next_text' => '›',
                        ]); ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="dfs-log-settings">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="dfs-log-settings-form">
                <?php wp_nonce_field(DFS_Activity_Log_Page::NONCE_ACTION); ?>
                <input type="hidden" name="action" value="dfs_activity_settings" />
                <label for="dfs-log-retention"><strong><?php esc_html_e('Conserver les entrées pendant', 'df-starter'); ?></strong></label>
                <select id="dfs-log-retention" name="retention">
                    <?php foreach (DFS_Activity_Log::RETENTION_CHOICES as $days) : ?>
                        <option value="<?php echo (int) $days; ?>" <?php selected(DFS_Activity_Log::retention_days(), $days); ?>>
                            <?php echo esc_html(DFS_Activity_Log::retention_label($days)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="df_btn df_btn-secondary"><?php esc_html_e('Enregistrer', 'df-starter'); ?></button>
                <p class="description">
                    <?php echo esc_html(sprintf(
                        __('Purge automatique chaque jour des entrées plus anciennes que la durée choisie. Garde-fou : au plus %s entrées conservées, même en illimité. Les actions répétées en moins de %d minutes sont regroupées.', 'df-starter'),
                        number_format_i18n((int) apply_filters('dfs_activity_log_max_rows', DFS_Activity_Log::MAX_ROWS)),
                        (int) (DFS_Activity_Log::MERGE_WINDOW / 60)
                    )); ?>
                </p>
            </form>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                  onsubmit="return confirm('<?php echo esc_js(__('Vider définitivement tout le journal d\'activité ?', 'df-starter')); ?>');">
                <?php wp_nonce_field(DFS_Activity_Log_Page::NONCE_ACTION); ?>
                <input type="hidden" name="action" value="dfs_activity_purge" />
                <button type="submit" class="df_btn df_btn-danger"><?php esc_html_e('Vider le journal', 'df-starter'); ?></button>
            </form>
        </div>
    </div>
</div>
