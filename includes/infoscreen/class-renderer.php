<?php
namespace TEC_Addons\Infoscreen;

if ( ! defined('ABSPATH') ) { exit; }

if (class_exists(__NAMESPACE__.'\\Renderer', false)) { return; }

/**
 * Baut das A4-Hochkant-HTML für den Info-Screen (wird von Dompdf gerendert).
 * Datum und Ort groß/fett, übrige Angaben im TEC-Stil, Bild als Data-URI.
 */
class Renderer {

    public static function build_html(array $post_ids): string {
        $title = (string) get_option('tec_addons_infoscreen_title', 'Veranstaltungen der Kulturstiftung Seevetal');
        if ($title === '') $title = 'Veranstaltungen der Kulturstiftung Seevetal';

        $generated = date_i18n('d.m.Y');

        $blocks = '';
        if (empty($post_ids)) {
            $blocks = '<div class="empty">'.esc_html__('Zurzeit keine anstehenden Veranstaltungen.', 'tec-add-ons').'</div>';
        } else {
            foreach ($post_ids as $pid) {
                $blocks .= self::render_event_block((int)$pid);
            }
        }

        $logo = self::logo_data_uri();
        $logo_html = $logo ? '<img class="logo" src="'.$logo.'" alt="">' : '';

        $css = self::css();

        return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">'
            . '<style>'.$css.'</style></head><body>'
            . '<header class="page-head">'.$logo_html
            . '<h1>'.esc_html($title).'</h1>'
            . '</header>'
            . '<main>'.$blocks.'</main>'
            . '<footer class="page-foot">'.esc_html(sprintf(__('Stand: %s','tec-add-ons'), $generated)).'</footer>'
            . '</body></html>';
    }

    protected static function render_event_block(int $post_id): string {
        $title  = get_the_title($post_id);
        $date   = self::format_date($post_id);
        $time   = self::format_time($post_id);
        $venue  = self::venue_text($post_id);
        $excerpt= self::excerpt($post_id);
        $img    = self::image_data_uri($post_id);

        $img_html = $img ? '<div class="ev-img"><img src="'.$img.'" alt=""></div>' : '';

        $meta = '<div class="ev-date">'.esc_html($date).( $time!=='' ? ' <span class="ev-time">'.esc_html($time).'</span>' : '' ).'</div>';
        if ($venue !== '') $meta .= '<div class="ev-venue">'.esc_html($venue).'</div>';

        $body  = '<div class="ev-title">'.esc_html($title).'</div>';
        if ($excerpt !== '') $body .= '<div class="ev-desc">'.esc_html($excerpt).'</div>';

        return '<article class="ev">'
            . $img_html
            . '<div class="ev-text">'.$meta.$body.'</div>'
            . '</article>';
    }

    /* ================= Feld-Helfer ================= */

    protected static function format_date(int $post_id): string {
        $start = get_post_meta($post_id, '_EventStartDate', true);
        if (!$start) return '';
        $ts = mysql2date('U', $start, false);
        if (!$ts) return '';
        return date_i18n('l, j. F Y', $ts);
    }

    protected static function format_time(int $post_id): string {
        if ( get_post_meta($post_id, '_EventAllDay', true) === 'yes' ) {
            return __('Ganztägig', 'tec-add-ons');
        }
        $start = get_post_meta($post_id, '_EventStartDate', true);
        $end   = get_post_meta($post_id, '_EventEndDate', true);
        $sts = $start ? mysql2date('U', $start, false) : 0;
        if (!$sts) return '';
        $out = date_i18n('H:i', $sts);
        $ets = $end ? mysql2date('U', $end, false) : 0;
        if ($ets && date_i18n('H:i', $ets) !== $out && date_i18n('Y-m-d', $ets) === date_i18n('Y-m-d', $sts)) {
            $out .= ' – '.date_i18n('H:i', $ets);
        }
        return $out.' '.__('Uhr', 'tec-add-ons');
    }

    protected static function venue_text(int $post_id): string {
        $venue = function_exists('tribe_get_venue') ? trim((string) tribe_get_venue($post_id)) : '';
        $city  = function_exists('tribe_get_city')  ? trim((string) tribe_get_city($post_id))  : '';
        if ($venue === '') {
            $venue_id = (int) get_post_meta($post_id, '_EventVenueID', true);
            if ($venue_id) {
                $maybe = get_the_title($venue_id);
                if ($maybe) $venue = $maybe;
                $meta_city = get_post_meta($venue_id, '_VenueCity', true);
                if ($city === '' && $meta_city) $city = $meta_city;
            }
        }
        if ($venue !== '' && $city !== '') return $venue.' – '.$city;
        if ($venue !== '') return $venue;
        if ($city  !== '') return $city;
        return '';
    }

    protected static function excerpt(int $post_id, int $max_words = 45): string {
        $ex = get_the_excerpt($post_id);
        if ($ex && trim($ex) !== '') {
            $ex = wp_strip_all_tags($ex);
        } else {
            $ex = wp_strip_all_tags((string) get_post_field('post_content', $post_id));
        }
        $ex = trim(preg_replace('/\s+/', ' ', $ex));
        if ($ex === '') return '';
        $words = preg_split('/\s+/', $ex);
        if (count($words) > $max_words) $ex = implode(' ', array_slice($words, 0, $max_words)).'…';
        return $ex;
    }

    /* ================= Bilder als Data-URI ================= */

    protected static function image_data_uri(int $post_id): string {
        $thumb_id = get_post_thumbnail_id($post_id);
        if (!$thumb_id) return '';
        return self::attachment_data_uri((int)$thumb_id, 'large');
    }

    protected static function logo_data_uri(): string {
        $id = (int) get_option('tec_addons_mail_logo_id', 0);
        if ($id) {
            $uri = self::attachment_data_uri($id, 'medium');
            if ($uri !== '') return $uri;
        }
        return '';
    }

    protected static function attachment_data_uri(int $att_id, string $size = 'large'): string {
        // Dompdf benötigt GD zum Einbetten von Raster-Bildern; fehlt es,
        // wird das Bild weggelassen (PDF wird trotzdem erzeugt).
        if ( ! extension_loaded('gd') ) return '';

        $orig = get_attached_file($att_id);
        if (!$orig || !file_exists($orig)) return '';

        $path = $orig;
        $meta = wp_get_attachment_metadata($att_id);
        if (is_array($meta) && !empty($meta['sizes'][$size]['file'])) {
            $candidate = dirname($orig).'/'.$meta['sizes'][$size]['file'];
            if (file_exists($candidate)) $path = $candidate;
        }

        $data = @file_get_contents($path);
        if ($data === false || $data === '') return '';

        $type = wp_check_filetype($path);
        $mime = !empty($type['type']) ? $type['type'] : 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode($data);
    }

    /* ================= A4-Layout ================= */

    protected static function css(): string {
        return <<<CSS
@page { size: A4 portrait; margin: 14mm 14mm 10mm 14mm; }
* { box-sizing: border-box; }
body { font-family: "DejaVu Sans", sans-serif; color: #111; margin: 0; }
.page-head { border-bottom: 4px solid #f0c02e; padding-bottom: 8px; margin-bottom: 14px; }
.page-head .logo { max-height: 48px; width: auto; display: block; margin-bottom: 8px; }
.page-head h1 { font-size: 24pt; font-weight: 700; margin: 0; line-height: 1.15; }
main { width: 100%; }
.ev { width: 100%; border-bottom: 1px solid #ddd; padding: 12px 0; }
.ev:last-child { border-bottom: 0; }
.ev-img { width: 100%; margin-bottom: 8px; }
.ev-img img { width: 180px; height: auto; float: right; margin: 0 0 6px 14px; border: 1px solid #eee; }
.ev-date { font-size: 17pt; font-weight: 700; color: #111; }
.ev-date .ev-time { font-size: 12pt; font-weight: 400; color: #444; }
.ev-venue { font-size: 15pt; font-weight: 700; color: #166534; margin-top: 2px; }
.ev-title { font-size: 14pt; font-weight: 700; margin-top: 8px; }
.ev-desc { font-size: 11pt; color: #222; margin-top: 4px; line-height: 1.4; }
.empty { font-size: 14pt; color: #555; padding: 20px 0; }
.page-foot { margin-top: 14px; padding-top: 6px; border-top: 1px solid #eee; font-size: 9pt; color: #777; }
CSS;
    }
}
