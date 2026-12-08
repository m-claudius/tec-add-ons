<?php
namespace TEC_Addons;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * „Hervorgehobene Veranstaltungen zuerst" – neues Verhalten (ab 1.9.0):
 *
 * Statt die Featured-Events per SQL global nach oben zu ziehen (wodurch sie
 * aus der chronologischen Reihenfolge fielen und nicht mehr an ihrem Termin
 * erschienen), bleibt die TEC-Liste rein chronologisch – Featured-Events
 * werden von TEC dort ohnehin optisch hervorgehoben – und ZUSÄTZLICH wird
 * oberhalb der Liste ein eigener Block „Hervorgehobene Veranstaltungen"
 * (max. 4 kommende) ausgegeben. Ergebnis: am Anfang UND am Datum.
 */
class Featured_First {

    const LIMIT = 4;
    protected static $injected = false;

    public static function init(){
        if ( get_option('tec_addons_enable_featured_first','yes') !== 'yes' ) return;
        add_action('wp_enqueue_scripts', [__CLASS__, 'assets']);
        // Gleiche Einhängepunkte wie die Filterleiste (bewährt auf dieser Site).
        add_filter('tribe_events_before_html', [__CLASS__, 'inject_before_view'], 11, 2);
        add_filter('the_content', [__CLASS__, 'inject_before_shortcode_in_content'], 11);
    }

    public static function assets(){
        // CSS wird inline im Block ausgegeben (einmalig) – kein separates Asset nötig.
    }

    /* ================= Einhängen ================= */
    public static function inject_before_view($before, $view = null){
        if ( is_singular('tribe_events') ) return $before;
        return self::render_block() . $before;
    }
    public static function inject_before_shortcode_in_content($content){
        if ( is_singular('tribe_events') ) return $content;
        if ( false !== stripos($content, '[tribe_events') ) {
            return self::render_block() . $content;
        }
        return $content;
    }

    /* ================= Datenauswahl ================= */
    protected static function get_featured_upcoming(int $limit): array {
        $tz    = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $today = (new \DateTimeImmutable('now', $tz))->setTime(0,0,0)->format('Y-m-d H:i:s');
        $q = new \WP_Query([
            'post_type'      => 'tribe_events',
            'post_status'    => 'publish',
            'posts_per_page' => max(1, $limit),
            'no_found_rows'  => true,
            'ignore_sticky_posts' => true,
            'meta_query'     => [
                'relation' => 'AND',
                'feat'  => [ 'key' => '_tribe_featured',  'value' => '1',    'compare' => '=' ],
                'start' => [ 'key' => '_EventStartDate', 'value' => $today, 'compare' => '>=', 'type' => 'DATETIME' ],
            ],
            'orderby'        => [ 'start' => 'ASC' ],
            'fields'         => 'ids',
        ]);
        return array_map('intval', (array) $q->posts);
    }

    /* ================= Block-Rendering ================= */
    public static function render_block(): string {
        if ( self::$injected ) return '';
        $ids = self::get_featured_upcoming(self::LIMIT);
        if ( empty($ids) ) { self::$injected = true; return ''; }
        self::$injected = true;

        $cards = '';
        foreach ( $ids as $pid ) { $cards .= self::card($pid); }

        $heading = esc_html__('Hervorgehobene Veranstaltungen', 'tec-add-ons');

        return self::css()
            . '<section class="tec-featured-top" aria-label="'.esc_attr($heading).'">'
            . '<h2 class="tec-featured-top__title">'.$heading.'</h2>'
            . '<div class="tec-featured-top__grid">'.$cards.'</div>'
            . '</section>';
    }

    protected static function card(int $post_id): string {
        $url   = get_permalink($post_id);
        $title = get_the_title($post_id);
        $when  = self::date_line($post_id);
        $venue = self::venue_text($post_id);
        $img   = get_the_post_thumbnail_url($post_id, 'medium');

        $img_html = '';
        if ( $img && filter_var($img, FILTER_VALIDATE_URL) ) {
            $img_html = '<span class="tec-featured-top__img" style="background-image:url('.esc_url($img).')"></span>';
        }

        $meta = '';
        if ($when  !== '') $meta .= '<span class="tec-featured-top__date">'.esc_html($when).'</span>';
        if ($venue !== '') $meta .= '<span class="tec-featured-top__venue">'.esc_html($venue).'</span>';

        return '<a class="tec-featured-top__card" href="'.esc_url($url).'">'
            . $img_html
            . '<span class="tec-featured-top__body">'
            . $meta
            . '<span class="tec-featured-top__name">'.esc_html($title).'</span>'
            . '</span></a>';
    }

    protected static function date_line(int $post_id): string {
        $start = get_post_meta($post_id, '_EventStartDate', true);
        if (!$start) return '';
        $ts = mysql2date('U', $start, false);
        if (!$ts) return '';
        $out = date_i18n('D, d.m.Y', $ts);
        if ( get_post_meta($post_id, '_EventAllDay', true) === 'yes' ) {
            return $out.' · '.__('Ganztägig', 'tec-add-ons');
        }
        return $out.' · '.date_i18n('H:i', $ts).' '.__('Uhr', 'tec-add-ons');
    }

    protected static function venue_text(int $post_id): string {
        $venue = function_exists('tribe_get_venue') ? trim((string) tribe_get_venue($post_id)) : '';
        $city  = function_exists('tribe_get_city')  ? trim((string) tribe_get_city($post_id))  : '';
        if ($venue === '') {
            $venue_id = (int) get_post_meta($post_id, '_EventVenueID', true);
            if ($venue_id) {
                $maybe = get_the_title($venue_id);
                if ($maybe) $venue = $maybe;
                if ($city === '') { $mc = get_post_meta($venue_id, '_VenueCity', true); if ($mc) $city = $mc; }
            }
        }
        if ($venue !== '' && $city !== '') return $venue.' – '.$city;
        if ($venue !== '') return $venue;
        if ($city  !== '') return $city;
        return '';
    }

    protected static function css(): string {
        return '<style id="tec-featured-top-css">
.tec-featured-top{margin:0 0 1.5em;}
.tec-featured-top__title{margin:0 0 .6em;font-size:1.3em;}
.tec-featured-top__grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px;}
.tec-featured-top__card{display:flex;flex-direction:column;border:1px solid #e5e5e5;border-radius:8px;overflow:hidden;text-decoration:none;color:inherit;background:#fff;transition:box-shadow .15s;}
.tec-featured-top__card:hover{box-shadow:0 2px 10px rgba(0,0,0,.12);}
.tec-featured-top__img{display:block;width:100%;padding-top:56%;background-size:cover;background-position:center;background-color:#f3f3f3;}
.tec-featured-top__body{display:flex;flex-direction:column;gap:3px;padding:10px 12px 12px;}
.tec-featured-top__date{font-size:.85em;color:#166534;font-weight:700;}
.tec-featured-top__venue{font-size:.85em;color:#555;}
.tec-featured-top__name{font-size:1em;font-weight:700;line-height:1.25;margin-top:2px;}
.tec-featured-top__card:hover .tec-featured-top__name{text-decoration:underline;}
</style>';
    }
}
