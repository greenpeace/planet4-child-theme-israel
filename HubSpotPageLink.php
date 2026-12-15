<?php

/**
 * Sends HubSpot the campaign details of the full page link.
 *
 * Gravity Forms saves only the first 200 characters of the page link with an entry, and its HubSpot add-on runs later,
 * in the background, when that shortened copy is all that is left. Ad IDs at the end of the link were lost that way.
 * This keeps the campaign parameters while the visitor's request is still available, and hands them to the add-on
 * through its own filter. It applies to every form with a HubSpot feed, and changes nothing but the page link.
 *
 * Links that fit in 200 characters are left exactly as they are. A longer link keeps its page address and its tracking
 * parameters (Meta, Google, HubSpot, UTM) in their own order. Other parameters are left out: they are not tracking, and
 * could be personal.
 */
class GreenHubSpotPageLink
{
    const META_KEY = 'gp_full_page_link';
    const SAVED_LENGTH = 200; // where Gravity Forms cuts the link
    const MAX_LENGTH = 750; // HubSpot already stores links of up to 766 characters from this site

    // Kept first if a link is ever too long.
    const AD_IDS = ['hsa_ad', 'hsa_grp', 'hsa_cam'];
    const CAMPAIGN = '/^(utm_|hsa_|gad_)[a-z0-9_]+$/i';
    const CLICK = '/^(gclid|gbraid|wbraid|dclid|gclsrc|fbclid|twclid|ttclid|msclkid|li_fat_id|_hsenc|_hsmi)$/i';

    public static function register()
    {
        add_action('gform_entry_created', [self::class, 'remember'], 10, 2);
        add_filter('gform_hubspot_submission_data', [self::class, 'restore'], 10, 3);
    }

    /** While the visitor's request is still here: keep the campaign parameters of the full link with the entry. */
    public static function remember($entry, $form)
    {
        if (empty($entry['id']) || !function_exists('gform_update_meta')) {
            return;
        }
        $link = self::build((string) GFFormsModel::get_current_page_url(), (string) rgar($entry, 'source_url'));
        if ($link !== null) {
            gform_update_meta($entry['id'], self::META_KEY, $link, rgar($form, 'id'));
        }
    }

    /** Just before sending: replace the shortened link. Anything unexpected leaves the submission as it was. */
    public static function restore($submission, $feed, $entry)
    {
        $current = $submission['context']['pageUri'] ?? null;
        // Only the copy that Gravity Forms shortened is replaced.
        if (empty($entry['id']) || !is_string($current) || strlen($current) !== self::SAVED_LENGTH || $current !== rgar($entry, 'source_url')) {
            return $submission;
        }
        $link = gform_get_meta($entry['id'], self::META_KEY);
        if (is_string($link) && $link !== '') {
            $submission['context']['pageUri'] = $link;
        }
        return $submission;
    }

    /** The page address plus its tracking parameters, or null when there is nothing to restore. */
    public static function build(string $full, string $saved): ?string
    {
        if (strlen($full) <= self::SAVED_LENGTH || $saved === '') {
            return null;
        }
        [$page, $query] = array_pad(explode('?', explode('#', $full, 2)[0], 2), 2, '');
        // The visitor's request must be the same page the entry was saved for (not an API or background address).
        $savedPage = explode('?', $saved, 2)[0];
        $samePage = strpos($saved, '?') === false ? strpos($page, $savedPage) === 0 : $page === $savedPage;
        if (!$samePage || $query === '') {
            return null;
        }

        $parts = explode('&', $query);
        $order = []; // position => how early it is kept: ad IDs, then campaign details, then click IDs
        foreach ($parts as $i => $part) {
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            if (self::looksPersonal($value)) {
                continue;
            }
            if (in_array($name, self::AD_IDS, true)) {
                $order[$i] = 0;
            } elseif (preg_match(self::CAMPAIGN, $name)) {
                $order[$i] = 1;
            } elseif (preg_match(self::CLICK, $name)) {
                $order[$i] = 2;
            }
        }
        asort($order); // keeps the original order within each group

        $length = strlen($page);
        $kept = [];
        foreach (array_keys($order) as $i) {
            $part = substr(esc_url_raw('https://x/?' . $parts[$i]), 11); // cleaned the way WordPress does, before measuring
            if ($part !== '' && $length + strlen($part) + 1 <= self::MAX_LENGTH) {
                $length += strlen($part) + 1;
                $kept[$i] = $part;
            }
        }
        ksort($kept);
        return $kept ? esc_url_raw($page . '?' . implode('&', $kept)) : null;
    }

    private static function looksPersonal(string $value): bool
    {
        $value = rawurldecode(rawurldecode($value));
        return strpos($value, '@') !== false || preg_match('/^\+?(972|0)[\s-]?5\d[\s-]?\d{3}[\s-]?\d{4}$/', $value) === 1;
    }
}
