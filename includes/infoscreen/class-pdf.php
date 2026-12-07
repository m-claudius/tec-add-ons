<?php
namespace TEC_Addons\Infoscreen;

if ( ! defined('ABSPATH') ) { exit; }

if (class_exists(__NAMESPACE__.'\\Pdf', false)) { return; }

/**
 * Dünne Hülle um Dompdf: HTML → PDF-Datei.
 */
class Pdf {

    protected static function ensure_dompdf(): bool {
        if (class_exists('\\Dompdf\\Dompdf')) return true;
        $autoload = TEC_ADDONS_DIR . 'vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        }
        return class_exists('\\Dompdf\\Dompdf');
    }

    /**
     * Rendert $html nach $path (A4 Hochkant). Gibt true bei Erfolg.
     */
    public static function render_to_file(string $html, string $path): bool {
        if (!self::ensure_dompdf()) {
            update_option('tec_addons_infoscreen_error', 'Dompdf nicht gefunden (vendor/autoload.php fehlt?)');
            return false;
        }

        try {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);     // wir betten Bilder als Data-URI ein
            $options->set('isHtml5ParserEnabled', true);
            $options->set('defaultFont', 'DejaVu Sans');  // Umlaute/Unicode

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->render();

            $out = $dompdf->output();
            if ($out === null || $out === '') {
                update_option('tec_addons_infoscreen_error', 'Dompdf lieferte leere Ausgabe.');
                return false;
            }

            $dir = dirname($path);
            if (!is_dir($dir)) { wp_mkdir_p($dir); }

            $tmp = $path.'.tmp';
            if (file_put_contents($tmp, $out) === false) {
                update_option('tec_addons_infoscreen_error', 'Konnte PDF nicht schreiben: '.$tmp);
                return false;
            }
            @rename($tmp, $path);

            delete_option('tec_addons_infoscreen_error');
            return true;
        } catch (\Throwable $e) {
            update_option('tec_addons_infoscreen_error', 'PDF-Fehler: '.$e->getMessage());
            return false;
        }
    }
}
