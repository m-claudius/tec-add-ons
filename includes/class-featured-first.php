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

        $heading = (string) get_option('tec_addons_featured_block_title', 'Unsere Veranstaltungen');
        if ($heading === '') $heading = 'Unsere Veranstaltungen';
        $heading = esc_html($heading);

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
        $img   = self::image_url($post_id);

        $img_html = '';
        if ( $img !== '' ) {
            $img_html = '<img class="tec-featured-top__img" src="'.esc_url($img).'" alt="" loading="lazy">';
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

    protected static function image_url(int $post_id): string {
        $thumb_id = (int) get_post_thumbnail_id($post_id);
        if ( ! $thumb_id ) return '';
        foreach ( ['medium_large', 'medium', 'large', 'full'] as $size ) {
            $u = wp_get_attachment_image_url($thumb_id, $size);
            if ( $u ) return $u;
        }
        return '';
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
.tec-featured-top{clear:both;margin:0 0 2rem;padding-bottom:1.4rem;border-bottom:2px solid #ececec;}
.tec-featured-top__title{margin:0 0 2rem !important;font-size:1.8rem;line-height:1.2;font-weight:800 !important;}
.tec-featured-top__grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:18px;align-items:stretch;margin-top:1rem;}
.tec-featured-top__card{display:flex;flex-direction:column;height:100%;border:1px solid #e0e0e0;border-radius:10px;overflow:hidden;text-decoration:none;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.06);transition:box-shadow .15s;}
.tec-featured-top__card:hover{box-shadow:0 3px 14px rgba(0,0,0,.14);}
.tec-featured-top__img{display:block !important;width:100% !important;height:180px !important;object-fit:cover !important;background:#f3f3f3;margin:0 !important;border-radius:0 !important;max-width:none !important;}
.tec-featured-top__body{display:flex;flex-direction:column;gap:5px;padding:14px 16px 16px;}
.tec-featured-top__date{font-size:1rem;color:#166534;font-weight:700;}
.tec-featured-top__venue{font-size:.95rem;color:#333;font-weight:700;}
.tec-featured-top__name{font-size:1.2rem;font-weight:700;line-height:1.3;margin-top:3px;color:var(--tec-color-text-events-title,#dd9933);}
.tec-featured-top__card:hover .tec-featured-top__name{text-decoration:underline;}
/* TEC-Suchfeld: ein klarer Rahmen am Control, Input randlos, etwas flacher */
.tribe-events-c-search__input-control{background:#fff !important;border:1px solid #c3c3c3 !important;border-radius:6px !important;box-shadow:inset 0 1px 2px rgba(0,0,0,.06) !important;}
.tribe-events-c-search__input{background:transparent !important;border:0 !important;box-shadow:none !important;padding-top:.5rem !important;padding-bottom:.5rem !important;}
/* Suchleiste neben der (float:left) Filterleiste halten statt darüber */
.tribe-events-header__events-bar{display:flow-root;}
</style>';
    }
}
