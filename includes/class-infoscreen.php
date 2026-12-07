<?php
namespace TEC_Addons;

if ( ! defined('ABSPATH') ) { exit; }

use TEC_Addons\Infoscreen\Query;
use TEC_Addons\Infoscreen\Renderer;
use TEC_Addons\Infoscreen\Pdf;
use TEC_Addons\Infoscreen\Image;

// Doppeldefinition vermeiden
if (class_exists(__NAMESPACE__.'\\Infoscreen', false)) { return; }

// Helper sind in tec-add-ons.php geladen; defensive Sicherung:
if ( ! class_exists('TEC_Addons\\Infoscreen\\Query', false) ) {
    require_once __DIR__ . '/infoscreen/class-query.php';
    require_once __DIR__ . '/infoscreen/class-renderer.php';
    require_once __DIR__ . '/infoscreen/class-pdf.php';
    require_once __DIR__ . '/infoscreen/class-image.php';
}

/**
 * Info-Screen: tägliches A4-Hochkant-PDF mit den nächsten (max. 4)
 * hervorgehobenen Veranstaltungen. Täglich 01:00 per WP-Cron erzeugt,
 * unter fester, öffentlicher URL abrufbar.
 */
class Infoscreen {

    const CRON_HOOK  = 'tec_addons_infoscreen_daily';
    const REGEN_HOOK = 'tec_addons_infoscreen_regen';
    const FILE_NAME  = 'kulturstiftung-veranstaltungen.pdf';
    const PNG_NAME   = 'kulturstiftung-veranstaltungen.png';
    const QUERY_VAR  = 'tec_infoscreen';

    /* ================= Bootstrap ================= */
    public static function init(): void {
        add_filter('query_vars', [__CLASS__, 'add_query_var']);
        add_action('init',             [__CLASS__, 'register_rewrite']);
        add_action('template_redirect',[__CLASS__, 'maybe_output'], 0);

        add_action(self::CRON_HOOK,  [__CLASS__, 'cron_generate']);
        add_action(self::REGEN_HOOK, [__CLASS__, 'cron_generate']);

        // Bei Event-Änderungen zeitnah neu erzeugen (entprellt ~60s).
        add_action('save_post_tribe_events', [__CLASS__, 'on_event_change'], 10, 1);
        add_action('trashed_post',   [__CLASS__, 'on_event_change'], 10, 1);
        add_action('untrashed_post', [__CLASS__, 'on_event_change'], 10, 1);

        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'settings']);
        add_action('admin_post_tec_addons_infoscreen_generate', [__CLASS__, 'admin_generate']);

        if ( self::enabled() ) {
            self::maybe_schedule_cron();
        } else {
            self::clear_cron();
        }
    }

    public static function enabled(): bool {
        return get_option('tec_addons_infoscreen_enabled', 'yes') === 'yes';
    }

    /* ================= Aktivierung / Deaktivierung ================= */
    public static function activate(): void {
        self::ensure_dir();
        self::register_rewrite();
        flush_rewrite_rules();
        if ( self::enabled() ) self::maybe_schedule_cron();
    }
    public static function deactivate(): void {
        self::clear_cron();
        flush_rewrite_rules();
    }

    /* ================= Cron (täglich 01:00) ================= */
    protected static function tz(): \DateTimeZone {
        if (function_exists('wp_timezone')) { $tz = wp_timezone(); if ($tz instanceof \DateTimeZone) return $tz; }
        return new \DateTimeZone('UTC');
    }
    protected static function next_1am_ts(): int {
        $now  = new \DateTimeImmutable('now', self::tz());
        $cand = $now->setTime(1, 0, 0);
        if ($cand <= $now) $cand = $cand->modify('+1 day');
        return $cand->getTimestamp();
    }
    public static function maybe_schedule_cron(): void {
        if ( ! wp_next_scheduled(self::CRON_HOOK) ) {
            wp_schedule_event(self::next_1am_ts(), 'daily', self::CRON_HOOK);
        }
    }
    public static function clear_cron(): void {
        $ts = wp_next_scheduled(self::CRON_HOOK);
        if ($ts) wp_unschedule_event($ts, self::CRON_HOOK);
        $ts = wp_next_scheduled(self::REGEN_HOOK);
        if ($ts) wp_unschedule_event($ts, self::REGEN_HOOK);
    }
    public static function cron_generate(): void {
        self::generate();
    }

    /* ================= Regeneration bei Event-Änderungen ================= */
    public static function on_event_change($post_id): void {
        $post_id = (int) $post_id;
        if ( function_exists('wp_is_post_revision') && wp_is_post_revision($post_id) ) return;
        if ( function_exists('wp_is_post_autosave') && wp_is_post_autosave($post_id) ) return;
        if ( get_post_type($post_id) !== 'tribe_events' ) return;
        if ( ! self::enabled() ) return;
        self::schedule_regen_soon();
    }
    protected static function schedule_regen_soon(): void {
        // Entprellen: vorhandenen Lauf verwerfen, einen neuen in 60s planen.
        $ts = wp_next_scheduled(self::REGEN_HOOK);
        if ($ts) wp_unschedule_event($ts, self::REGEN_HOOK);
        wp_schedule_single_event(time() + 60, self::REGEN_HOOK);
    }

    /* ================= Pfade / URLs ================= */
    public static function pdf_dir(): string {
        $up = wp_upload_dir();
        return trailingslashit($up['basedir']).'tec-addons';
    }
    /** Zielordner anlegen + .htaccess für „immer frisch ausliefern“ schreiben. */
    public static function ensure_dir(): void {
        $dir = self::pdf_dir();
        if (!is_dir($dir)) { wp_mkdir_p($dir); }
        $ht = $dir.'/.htaccess';
        if (!file_exists($ht)) {
            $rules = "<IfModule mod_headers.c>\n"
                   . "  <FilesMatch \"\\.(pdf|png)$\">\n"
                   . "    Header set Cache-Control \"no-cache, must-revalidate, max-age=0\"\n"
                   . "  </FilesMatch>\n"
                   . "</IfModule>\n";
            @file_put_contents($ht, $rules);
        }
    }
    public static function pdf_path(): string {
        return self::pdf_dir().'/'.self::FILE_NAME;
    }
    public static function png_path(): string {
        return self::pdf_dir().'/'.self::PNG_NAME;
    }
    public static function endpoint_url(): string {
        return home_url('/?'.self::QUERY_VAR.'=1');
    }
    public static function pretty_url(): string {
        return home_url('/'.self::FILE_NAME);
    }
    public static function file_url(): string {
        $up = wp_upload_dir();
        return trailingslashit($up['baseurl']).'tec-addons/'.self::FILE_NAME;
    }
    public static function image_url(): string {
        $up = wp_upload_dir();
        return trailingslashit($up['baseurl']).'tec-addons/'.self::PNG_NAME;
    }

    /* ================= Erzeugung ================= */
    public static function generate(): bool {
        self::ensure_dir();
        $events  = Query::get_featured_upcoming(4);

        $html    = Renderer::build_html($events);
        $pdf_ok  = Pdf::render_to_file($html, self::pdf_path());

        // PNG für Digital-Signage (deren PDF-Encoder scheitert).
        $png_ok  = Image::render_to_file($events, self::png_path());

        if ($pdf_ok || $png_ok) {
            update_option('tec_addons_infoscreen_generated', current_time('mysql'));
        }
        return $pdf_ok || $png_ok;
    }

    protected static function is_stale(string $path): bool {
        if ( ! file_exists($path) ) return true;
        return wp_date('Y-m-d', filemtime($path)) !== wp_date('Y-m-d');
    }

    /* ================= Öffentlicher Endpoint ================= */
    public static function add_query_var($vars) {
        $vars[] = self::QUERY_VAR;
        return $vars;
    }
    public static function register_rewrite(): void {
        add_rewrite_rule('^'.preg_quote(self::FILE_NAME, '/').'$', 'index.php?'.self::QUERY_VAR.'=1', 'top');
    }
    public static function maybe_output(): void {
        $val = get_query_var(self::QUERY_VAR);
        if ($val === '' && isset($_GET[self::QUERY_VAR])) $val = sanitize_text_field(wp_unslash($_GET[self::QUERY_VAR]));
        if (!$val) return;

        $as_png = ($val === 'png');
        $path   = $as_png ? self::png_path() : self::pdf_path();

        if ( self::is_stale($path) ) { self::generate(); }

        if ( ! file_exists($path) ) {
            status_header(503);
            nocache_headers();
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Info-Screen-Datei ist derzeit nicht verfügbar.';
            exit;
        }

        // Jegliche Vorab-Ausgabe verwerfen, damit die Datei byte-genau ausgeliefert wird.
        while ( ob_get_level() ) { ob_end_clean(); }

        nocache_headers();
        if ($as_png) {
            header('Content-Type: image/png');
            header('Content-Disposition: inline; filename="'.self::PNG_NAME.'"');
        } else {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="'.self::FILE_NAME.'"');
        }
        header('Content-Length: '.filesize($path));
        header('Last-Modified: '.gmdate('D, d M Y H:i:s', filemtime($path)).' GMT');
        readfile($path);
        exit;
    }

    /* ================= Admin ================= */
    public static function menu(): void {
        add_submenu_page(
            'tec-add-ons',
            __('Info-Screen', 'tec-add-ons'),
            __('Info-Screen', 'tec-add-ons'),
            'manage_options',
            'tec-add-ons-infoscreen',
            [__CLASS__, 'render_admin']
        );
    }

    public static function settings(): void {
        register_setting('tec_addons_infoscreen', 'tec_addons_infoscreen_enabled');
        register_setting('tec_addons_infoscreen', 'tec_addons_infoscreen_title');
    }

    public static function admin_generate(): void {
        if ( ! current_user_can('manage_options') ) wp_die(__('Nicht erlaubt.', 'tec-add-ons'));
        check_admin_referer('tec_addons_infoscreen_generate', '_tec_is_nonce');
        $ok = self::generate();
        wp_safe_redirect( add_query_arg('tec-is', $ok ? 'ok' : 'err', admin_url('admin.php?page=tec-add-ons-infoscreen')) );
        exit;
    }

    public static function render_admin(): void {
        if ( ! current_user_can('manage_options') ) return;

        $generated = get_option('tec_addons_infoscreen_generated', '');
        $error     = get_option('tec_addons_infoscreen_error', '');
        $title     = get_option('tec_addons_infoscreen_title', 'Veranstaltungen der Kulturstiftung Seevetal');
        if ($title === '') $title = 'Veranstaltungen der Kulturstiftung Seevetal';
        $count     = count( Query::get_featured_upcoming(4) );

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Info-Screen – Tages-PDF', 'tec-add-ons'); ?></h1>

            <?php if ( isset($_GET['tec-is']) && $_GET['tec-is']==='ok' ): ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('PDF neu erzeugt.', 'tec-add-ons'); ?></p></div>
            <?php elseif ( isset($_GET['tec-is']) && $_GET['tec-is']==='err' ): ?>
                <div class="notice notice-error is-dismissible"><p><?php esc_html_e('PDF konnte nicht erzeugt werden – siehe Fehler unten.', 'tec-add-ons'); ?></p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('tec_addons_infoscreen'); ?>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e('Aktiv', 'tec-add-ons'); ?></th>
                        <td><label><input type="checkbox" name="tec_addons_infoscreen_enabled" value="yes" <?php checked( self::enabled() ); ?>> <?php esc_html_e('Tägliche Erzeugung (01:00) aktivieren', 'tec-add-ons'); ?></label></td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Überschrift', 'tec-add-ons'); ?></th>
                        <td><input type="text" class="regular-text" name="tec_addons_infoscreen_title" value="<?php echo esc_attr($title); ?>"></td>
                    </tr>
                </table>
                <?php submit_button( __('Einstellungen speichern', 'tec-add-ons') ); ?>
            </form>

            <hr>
            <h2><?php esc_html_e('Feste Abruf-Adressen', 'tec-add-ons'); ?></h2>
            <p><strong><?php esc_html_e('Für Digital-Signage / Info-Screen – als BILD (PNG) einbinden:', 'tec-add-ons'); ?></strong><br>
                <code><a href="<?php echo esc_url(self::image_url()); ?>" target="_blank"><?php echo esc_html(self::image_url()); ?></a></code></p>
            <p class="description"><?php esc_html_e('Viele Signage-Systeme können externe PDFs nicht verarbeiten – das PNG wird dagegen direkt angezeigt.', 'tec-add-ons'); ?></p>
            <p style="margin-top:1em"><?php esc_html_e('Als PDF (für Dokument-/PDF-Plätze oder Druck):', 'tec-add-ons'); ?><br>
                <code><a href="<?php echo esc_url(self::file_url()); ?>" target="_blank"><?php echo esc_html(self::file_url()); ?></a></code></p>
            <p><?php esc_html_e('Selbstheilend (erzeugt bei Abruf neu, falls veraltet):', 'tec-add-ons'); ?><br>
                <code><?php echo esc_html(self::endpoint_url()); ?></code> <?php esc_html_e('(PDF)', 'tec-add-ons'); ?><br>
                <code><?php echo esc_html(home_url('/?'.self::QUERY_VAR.'=png')); ?></code> <?php esc_html_e('(PNG)', 'tec-add-ons'); ?></p>

            <hr>
            <h2><?php esc_html_e('Status', 'tec-add-ons'); ?></h2>
            <table class="widefat striped" style="max-width:720px">
                <tbody>
                    <tr><td><?php esc_html_e('Zuletzt erzeugt', 'tec-add-ons'); ?></td><td><?php echo $generated ? esc_html($generated) : '<em>'.esc_html__('noch nie', 'tec-add-ons').'</em>'; ?></td></tr>
                    <tr><td><?php esc_html_e('Nächste Veranstaltungen (hervorgehoben)', 'tec-add-ons'); ?></td><td><?php echo (int)$count; ?></td></tr>
                    <?php if ($error): ?>
                        <tr><td><?php esc_html_e('Letzter Fehler', 'tec-add-ons'); ?></td><td style="color:#b32d2e"><?php echo esc_html($error); ?></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <p style="margin-top:1em">
                <a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url('admin-post.php?action=tec_addons_infoscreen_generate'), 'tec_addons_infoscreen_generate', '_tec_is_nonce' ) ); ?>"><?php esc_html_e('PDF jetzt neu erzeugen', 'tec-add-ons'); ?></a>
            </p>
            <p class="description"><?php esc_html_e('Gewählt werden die als „Hervorgehobene Veranstaltung“ markierten Events ab heute, maximal vier, nach Startdatum.', 'tec-add-ons'); ?></p>
        </div>
        <?php
    }
}
