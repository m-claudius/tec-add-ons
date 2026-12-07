<?php
namespace TEC_Addons\Infoscreen;

if ( ! defined('ABSPATH') ) { exit; }

if (class_exists(__NAMESPACE__.'\\Image', false)) { return; }

/**
 * Erzeugt ein A4-Hochkant-PNG der nächsten Veranstaltungen – reines GD
 * (kein Ghostscript nötig), mit den gebündelten DejaVu-Fonts.
 *
 * Wird für Digital-Signage benötigt: deren PDF-Encoder scheitert, ein
 * extern gehostetes PNG wird dagegen direkt angezeigt.
 */
class Image {

    // A4 hochkant @ ~150 dpi
    const W = 1240;
    const H = 1754;

    protected static function font(string $which): string {
        $base = defined('TEC_ADDONS_DIR') ? TEC_ADDONS_DIR : dirname(__DIR__, 2).'/';
        $dir  = $base.'vendor/dompdf/dompdf/lib/fonts/';
        return $dir . ($which === 'bold' ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf');
    }

    /* ================= WP-Datenbeschaffung ================= */
    public static function render_to_file(array $post_ids, string $path): bool {
        $title = (string) get_option('tec_addons_infoscreen_title', 'Veranstaltungen der Kulturstiftung Seevetal');
        if ($title === '') $title = 'Veranstaltungen der Kulturstiftung Seevetal';

        $events = [];
        foreach ($post_ids as $pid) {
            $pid = (int) $pid;
            $events[] = [
                'date'  => Renderer_Fields::date($pid),
                'time'  => Renderer_Fields::time($pid),
                'venue' => Renderer_Fields::venue($pid),
                'title' => get_the_title($pid),
                'desc'  => Renderer_Fields::excerpt($pid, 38),
                'image' => Renderer_Fields::image_path($pid),
            ];
        }

        $logo = Renderer_Fields::logo_path();

        return self::draw($events, $logo, $title, $path);
    }

    /* ================= Reine GD-Zeichnung (WP-frei) ================= */
    public static function draw(array $events, ?string $logo_path, string $title, string $path): bool {
        if ( ! function_exists('imagecreatetruecolor') ) return false;

        $W = self::W; $H = self::H; $m = 80;
        $im = imagecreatetruecolor($W, $H);
        imagealphablending($im, true);

        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 17, 17, 17);
        $green = imagecolorallocate($im, 22, 101, 52);
        $yellow= imagecolorallocate($im, 240, 192, 46);
        $grey  = imagecolorallocate($im, 100, 100, 100);
        $hair  = imagecolorallocate($im, 210, 210, 210);
        imagefilledrectangle($im, 0, 0, $W, $H, $white);

        $sans = self::font('sans');
        $bold = self::font('bold');
        $contentW = $W - 2*$m;
        $y = $m;

        // Logo
        if ($logo_path && file_exists($logo_path)) {
            $logo = self::load_image($logo_path);
            if ($logo) {
                $lh = 90;
                $lw = (int) round(imagesx($logo) * ($lh / max(1, imagesy($logo))));
                imagecopyresampled($im, $logo, $m, $y, 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
                imagedestroy($logo);
                $y += $lh + 18;
            }
        }

        // Titel
        $y = self::draw_wrapped($im, $bold, 40, $m, $y, $contentW, $title, $black, 1.18);
        $y += 10;
        imagefilledrectangle($im, $m, $y, $m + $contentW, $y + 6, $yellow);
        $y += 34;

        if (empty($events)) {
            self::text($im, $sans, 26, $m, $y + 30, $grey, 'Zurzeit keine anstehenden Veranstaltungen.');
        } else {
            $footer_reserve = 70;
            $avail  = $H - $m - $footer_reserve - $y;
            $per    = (int) floor($avail / count($events));
            foreach ($events as $ev) {
                $y = self::draw_event($im, $sans, $bold, $m, $y, $contentW, $ev, $per, $black, $green, $grey, $hair);
            }
        }

        // Footer
        $stand = function_exists('date_i18n') ? date_i18n('d.m.Y') : date('d.m.Y');
        self::text($im, $sans, 15, $m, $H - 40, $grey, 'Stand: '.$stand);

        $dir = dirname($path);
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $tmp = $path.'.tmp';
        $ok  = imagepng($im, $tmp, 6);
        imagedestroy($im);
        if ($ok && file_exists($tmp)) { @rename($tmp, $path); return true; }
        return false;
    }

    /* ================= Zeichen-Helfer ================= */

    protected static function draw_event($im, string $sans, string $bold, int $m, int $y, int $contentW, array $ev, int $maxH, $black, $green, $grey, $hair): int {
        $top = $y;
        $gap = 28;
        $imgW = 0;
        $img  = (!empty($ev['image']) && file_exists($ev['image'])) ? self::load_image($ev['image']) : null;
        if ($img) {
            $imgW = 360;
            $ih   = (int) round(imagesy($img) * ($imgW / max(1, imagesx($img))));
            $ih   = min($ih, 280);
            $iw   = (int) round(imagesx($img) * ($ih / max(1, imagesy($img))));
            $ix   = $m + $contentW - $iw;
            imagecopyresampled($im, $img, $ix, $top + 6, 0, 0, $iw, $ih, imagesx($img), imagesy($img));
            imagedestroy($img);
            $imgW = $iw + $gap;
        }

        $textW = $contentW - $imgW;
        $cy = $y;

        // Datum (groß) + Uhrzeit
        $date = (string) $ev['date'];
        $cy = self::draw_wrapped($im, $bold, 30, $m, $cy, $textW, $date, $black, 1.2);
        if (!empty($ev['time'])) {
            self::text($im, $sans, 19, $m, $cy + 32, $grey, (string) $ev['time']);
            $cy += 42;
        }
        $cy += 10;

        // Ort (groß, grün)
        if (!empty($ev['venue'])) {
            $cy = self::draw_wrapped($im, $bold, 26, $m, $cy, $textW, (string) $ev['venue'], $green, 1.2);
            $cy += 6;
        }

        // Titel
        if (!empty($ev['title'])) {
            $cy = self::draw_wrapped($im, $bold, 23, $m, $cy, $textW, (string) $ev['title'], $black, 1.2);
            $cy += 4;
        }

        // Beschreibung (begrenzt auf verfügbare Höhe im Block)
        if (!empty($ev['desc'])) {
            $lines    = self::wrap($sans, 18, $textW, (string) $ev['desc']);
            $lineH    = (int) round(18 * 1.5);
            $blockBot = $top + $maxH - 26;
            foreach ($lines as $i => $ln) {
                if ($cy + $lineH > $blockBot) {
                    // letzte sichtbare Zeile mit … kürzen
                    break;
                }
                $cy += $lineH;
                self::text($im, $sans, 18, $m, $cy, $black, $ln);
            }
        }

        $bottom = max($cy + 10, $top + $maxH - 18);
        imagefilledrectangle($im, $m, $bottom, $m + $contentW, $bottom + 1, $hair);
        return $bottom + 18;
    }

    protected static function text($im, string $font, int $size, int $x, int $baselineY, $color, string $text): void {
        imagettftext($im, $size, 0, $x, $baselineY, $color, $font, $text);
    }

    protected static function text_width(string $font, int $size, string $text): int {
        $bb = imagettfbbox($size, 0, $font, $text);
        return (int) abs($bb[2] - $bb[0]);
    }

    protected static function wrap(string $font, int $size, int $maxW, string $text): array {
        $words = preg_split('/\s+/', trim($text));
        $lines = []; $cur = '';
        foreach ($words as $w) {
            $try = ($cur === '') ? $w : $cur.' '.$w;
            if (self::text_width($font, $size, $try) <= $maxW) {
                $cur = $try;
            } else {
                if ($cur !== '') $lines[] = $cur;
                $cur = $w;
            }
        }
        if ($cur !== '') $lines[] = $cur;
        return $lines;
    }

    /** Zeichnet umbrochenen Text ab Oberkante $y; gibt neue y-Position (unter dem Text) zurück. */
    protected static function draw_wrapped($im, string $font, int $size, int $x, int $y, int $maxW, string $text, $color, float $lh = 1.3): int {
        $lines  = self::wrap($font, $size, $maxW, $text);
        $lineH  = (int) round($size * 1.33 * $lh);
        foreach ($lines as $ln) {
            $y += $lineH;
            self::text($im, $font, $size, $x, $y, $color, $ln);
        }
        return $y;
    }

    protected static function load_image(string $path) {
        $data = @file_get_contents($path);
        if ($data === false || $data === '') return null;
        $img = @imagecreatefromstring($data);
        return $img ?: null;
    }
}

/**
 * Feld-Helfer (WP-abhängig) – getrennt gehalten, damit Image::draw() WP-frei bleibt.
 */
class Renderer_Fields {

    public static function date(int $post_id): string {
        $start = get_post_meta($post_id, '_EventStartDate', true);
        if (!$start) return '';
        $ts = mysql2date('U', $start, false);
        return $ts ? date_i18n('l, j. F Y', $ts) : '';
    }

    public static function time(int $post_id): string {
        if ( get_post_meta($post_id, '_EventAllDay', true) === 'yes' ) return __('Ganztägig', 'tec-add-ons');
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

    public static function venue(int $post_id): string {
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

    public static function excerpt(int $post_id, int $max_words = 38): string {
        $ex = get_the_excerpt($post_id);
        if ($ex && trim($ex) !== '') { $ex = wp_strip_all_tags($ex); }
        else { $ex = wp_strip_all_tags((string) get_post_field('post_content', $post_id)); }
        $ex = trim(preg_replace('/\s+/', ' ', $ex));
        if ($ex === '') return '';
        $words = preg_split('/\s+/', $ex);
        if (count($words) > $max_words) $ex = implode(' ', array_slice($words, 0, $max_words)).'…';
        return $ex;
    }

    public static function image_path(int $post_id): string {
        $thumb_id = get_post_thumbnail_id($post_id);
        if (!$thumb_id) return '';
        return self::attachment_path((int)$thumb_id, 'large');
    }

    public static function logo_path(): string {
        $id = (int) get_option('tec_addons_mail_logo_id', 0);
        return $id ? self::attachment_path($id, 'medium') : '';
    }

    protected static function attachment_path(int $att_id, string $size): string {
        $orig = get_attached_file($att_id);
        if (!$orig || !file_exists($orig)) return '';
        $meta = wp_get_attachment_metadata($att_id);
        if (is_array($meta) && !empty($meta['sizes'][$size]['file'])) {
            $cand = dirname($orig).'/'.$meta['sizes'][$size]['file'];
            if (file_exists($cand)) return $cand;
        }
        return $orig;
    }
}
