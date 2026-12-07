<?php
namespace TEC_Addons\Infoscreen;

if ( ! defined('ABSPATH') ) { exit; }

if (class_exists(__NAMESPACE__.'\\Query', false)) { return; }

/**
 * Event-Auswahl für den Info-Screen:
 * hervorgehobene (_tribe_featured) Veranstaltungen ab heute, nach Startdatum,
 * begrenzt auf $limit (Standard 4).
 */
class Query {

    public static function get_featured_upcoming(int $limit = 4): array {
        $tz    = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('UTC');
        $today = (new \DateTimeImmutable('now', $tz))->setTime(0, 0, 0)->format('Y-m-d H:i:s');

        $q = new \WP_Query([
            'post_type'      => 'tribe_events',
            'post_status'    => 'publish',
            'posts_per_page' => max(1, $limit),
            'no_found_rows'  => true,
            'ignore_sticky_posts' => true,
            'meta_query'     => [
                'relation' => 'AND',
                'feat'  => [ 'key' => '_tribe_featured',  'value' => '1',     'compare' => '=' ],
                'start' => [ 'key' => '_EventStartDate', 'value' => $today,  'compare' => '>=', 'type' => 'DATETIME' ],
            ],
            'orderby'        => [ 'start' => 'ASC' ],
            'fields'         => 'ids',
        ]);

        return array_map('intval', (array) $q->posts);
    }
}
