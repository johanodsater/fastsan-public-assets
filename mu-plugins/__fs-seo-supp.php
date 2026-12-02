<?php
/**
 * Plugin Name: FS SEO Supplement
 * Description: Renders <title>, <meta description>, OG/Twitter cards (inkl. og:image + twitter:image från Rank Math) och Schema.org JSON-LD från rank_math_* postmeta.
 * Version: 1.9.2
 * Author: AIB / C (S153-C)
 *
 * v1.9.2 (2026-12-03, B): Offer-namn och beskrivning för asbestprovet enligt Johans text 00:57-00:58 ("Platsbesök", utbildning i Asbest – Full kompetens, expressanalys samma dag mot tillägg). Ägarorder "kör + namn".
 * v1.9.1 (2026-12-03, B): Offer-beskrivningen för asbestprovet utan "certifierad" (CMF-certifieringen pågår) och med akut express samma dag. Ägarorder Johan 2026-12-03 00:29 "kör schema-rättelse".
 * v1.9.0 (2026-11-20, B): makesOffer även på startsidan och dess utkast, men bara när sidans eget innehåll visar priset "2 495 kr". Schemat påstår aldrig ett pris som besökaren inte ser. Ägarorder 2026-11-20.
 * v1.8.0 (2026-10-19, C): makesOffer (Offer 2495 SEK asbestprov inkl. ett prov, Offer 650 SEK extra prov) pa asbestsidan och dess utkast (_aib_utkast_for). Agarbeslut pris 2026-10-19, rela B->C tillagg 1. priceRange oforandrad sajtvid.
 * v1.7.0 (2026-09-22, C): ProfessionalService får image (loggan), geo (OSM building 429741114, 59.18139/18.16310) och openingHoursSpecification mån–fre 08–17 (ägarlämnade tider, samma som Google-profilen). Tar Rich Results-varningarna för Lokala företag.
 * v1.6.0 (2026-09-07, C): Oautentiserad ?fs_force-handler (init:1, exit med JSON) borttagen — död kod (rensade bara _v1-flaggor; injektorn kör tier v5) och ett öppet endpoint. Auth för fs_force ligger nu i aib-fs-force-guard (init:0, aib-deployer-HMAC). RELA-A-1179 p2, ägarbeslut 2026-09-07.
 * v1.5.0 (2026-09-06, C): knowsAbout rättad efter av.se — gränsvärdet 0,01 fiber/cm³ bärs av AFS 2023:14 (ändrad genom AFS 2025:5), hantering av AFS 2023:13 (ändrad genom AFS 2025:6 + 2025:8). Alla fem listade. Deploy via aib-deployer.
 * v1.4.0 (2026-09-05, C): sameAs → FB-användarnamn (fastsanab) + LinkedIn-företagssida (fastsan-ab); foundingDate 2008 (ägarbeslut: verksamhetsstart); legalName, vatID, logo tillagda. Deploy via github-pull (bridge write timeout >7 KB).
 * v1.3.1 (2026-08-21, C S392): sameAs utökad med Facebook-sidan (ägarlämnad URL).
 * v1.3.0 (2026-08-21, C S392): founder utökad till full Person-nod med @id, email och telefon (C391-4, ägarorder: endast Daniel på sidan). sameAs ifylld med allabolag.se (C391-5). Angelica: 0 förekomster mätt i DB och schema — inget att ta bort.
 * v1.2.1 (2026-08-21, C S391): Organization-schemats 'email' ensad till daniel@fastsan.se per ägarbeslut (C391-2). Tidigare daniel.stalbrand@fastsan.se.
 * v1.2.0 (2026-05-14): Added og:image, og:image:secure_url, og:image:width/height, twitter:image rendering from per-page rank_math_facebook_image (or global default). Upgraded twitter:card to summary_large_image when image present.
 * v1.1.0 (2026-05-13): Added Schema.org ProfessionalService JSON-LD (site-wide, anchor on home).
 */

if (!defined('ABSPATH')) return;
if (defined('__FS_SEO_SUPP_LOADED')) return;
define('__FS_SEO_SUPP_LOADED', true);

add_filter('pre_get_document_title', function($title) {
    if (!is_singular() && !is_front_page()) return $title;
    $pid = is_front_page() ? get_option('page_on_front') : get_the_ID();
    if (!$pid) return $title;
    $custom = get_post_meta($pid, 'rank_math_title', true);
    return !empty($custom) ? $custom : $title;
}, 1000);

add_action('wp_head', function() {
    if (!is_singular() && !is_front_page()) return;
    $pid = is_front_page() ? get_option('page_on_front') : get_the_ID();
    if (!$pid) return;

    $desc = get_post_meta($pid, 'rank_math_description', true);
    $title = get_post_meta($pid, 'rank_math_title', true);
    $url = get_permalink($pid);

    $og_image = '';
    $og_image_id = 0;
    $pm_id = (int) get_post_meta($pid, 'rank_math_facebook_image_id', true);
    if ($pm_id) {
        $og_image_id = $pm_id;
        $og_image = wp_get_attachment_image_url($pm_id, 'full');
    }
    if (!$og_image) {
        $pm_url = get_post_meta($pid, 'rank_math_facebook_image', true);
        if (!empty($pm_url)) $og_image = $pm_url;
    }
    if (!$og_image) {
        $titles = get_option('rank-math-options-titles', []);
        $og_image_id = (int) ($titles['open_graph_image_id'] ?? 0);
        $og_image = $titles['open_graph_image'] ?? '';
    }

    if (!empty($desc)) {
        echo '<meta name="description" content="' . esc_attr($desc) . '" />' . "\n";
        echo '<meta property="og:description" content="' . esc_attr($desc) . '" />' . "\n";
        echo '<meta name="twitter:description" content="' . esc_attr($desc) . '" />' . "\n";
    }
    if (!empty($title)) {
        echo '<meta property="og:title" content="' . esc_attr($title) . '" />' . "\n";
        echo '<meta name="twitter:title" content="' . esc_attr($title) . '" />' . "\n";
    }
    if ($url) {
        echo '<meta property="og:url" content="' . esc_url($url) . '" />' . "\n";
        echo '<meta property="og:type" content="website" />' . "\n";
        echo '<meta property="og:site_name" content="Fastsan AB" />' . "\n";
        echo '<meta property="og:locale" content="sv_SE" />' . "\n";
    }

    if ($og_image) {
        echo '<meta property="og:image" content="' . esc_url($og_image) . '" />' . "\n";
        echo '<meta property="og:image:secure_url" content="' . esc_url($og_image) . '" />' . "\n";
        if ($og_image_id) {
            $meta = wp_get_attachment_metadata($og_image_id);
            if (!empty($meta['width'])) {
                echo '<meta property="og:image:width" content="' . (int) $meta['width'] . '" />' . "\n";
            }
            if (!empty($meta['height'])) {
                echo '<meta property="og:image:height" content="' . (int) $meta['height'] . '" />' . "\n";
            }
        }
        echo '<meta name="twitter:image" content="' . esc_url($og_image) . '" />' . "\n";
        echo '<meta name="twitter:card" content="summary_large_image" />' . "\n";
    } elseif ($url) {
        echo '<meta name="twitter:card" content="summary" />' . "\n";
    }
}, 1);

add_action('wp_head', function() {
    $home = home_url('/');
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'ProfessionalService',
        '@id' => $home . '#organization',
        'name' => 'Fastsan AB',
        'legalName' => 'Fastsan aktiebolag',
        'url' => $home,
        'logo' => $home . 'wp-content/themes/fastsan/assets/logo-fastsanab.png',
        'telephone' => '+46701424639',
        'email' => 'daniel@fastsan.se',
        'foundingDate' => '2008',
        'vatID' => 'SE556714471101',
        'description' => 'Oberoende miljökonsult i Stockholm. Miljöinventering, provtagning och utredning för fastighet och boendemiljö — utan kommersiella låsningar till sanering eller specifika laboratorier.',
        'founder' => [
            '@type' => 'Person',
            '@id' => $home . '#daniel',
            'name' => 'Daniel Stålbrand',
            'jobTitle' => 'Grundare och konsult',
            'email' => 'daniel@fastsan.se',
            'telephone' => '+46701424639',
            'worksFor' => ['@id' => $home . '#organization'],
        ],
        'address' => [
            '@type' => 'PostalAddress',
            'streetAddress' => 'Myrmalmsringen 26',
            'postalCode' => '136 65',
            'addressLocality' => 'Söderby',
            'addressRegion' => 'Stockholms län',
            'addressCountry' => 'SE',
        ],
        'areaServed' => [
            ['@type' => 'AdministrativeArea', 'name' => 'Stockholm'],
            ['@type' => 'AdministrativeArea', 'name' => 'Mälardalen'],
        ],
        'serviceType' => [
            'Miljöinventering',
            'Provtagning byggnadsmaterial',
            'Asbestprovtagning',
            'PCB-inventering',
            'Miljöteknisk markundersökning',
            'Fukt- och mögelprov',
            'Radonmätning',
        ],
        'knowsAbout' => [
            'AFS 2023:13', 'AFS 2023:14', 'AFS 2025:5', 'AFS 2025:6', 'AFS 2025:8', 'Plan- och bygglagen',
            'Naturvårdsverket rapport 6884', 'SFS 2007:19', 'SFS 2010:963',
        ],
        'priceRange' => 'Pris efter offert',
        'image' => $home . 'wp-content/themes/fastsan/assets/logo-fastsanab.png',
        'geo' => [
            '@type' => 'GeoCoordinates',
            'latitude' => 59.18139,
            'longitude' => 18.16310,
        ],
        'openingHoursSpecification' => [
            [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
                'opens' => '08:00',
                'closes' => '17:00',
            ],
        ],
        'sameAs' => [
            'https://www.allabolag.se/5567144711',
            'https://www.facebook.com/fastsanab',
            'https://www.linkedin.com/company/fastsan-ab',
        ],
    ];
    // v1.8.0 — pris pa asbestsidan (och dess utkast) som Offer, sa AI-sok och Google kan citera siffran.
    if (is_singular('page')) {
        $pid = get_queried_object_id();
        $live = (int) get_post_meta($pid, '_aib_utkast_for', true) ?: $pid;
        $on_asbest = ('asbest' === get_post_field('post_name', $live));
        // v1.9.0 — startsidan (och dess utkast) bär samma erbjudande när dess eget innehåll visar priset.
        $on_home = ((int) get_option('page_on_front') === (int) $live)
            && false !== strpos((string) get_post_field('post_content', $pid), '2 495 kr');
        if ($on_asbest || $on_home) {
            $asbest_url = $on_asbest ? get_permalink($live) : $home . 'provtagning/asbest/';
            $schema['makesOffer'] = [
                [
                    '@type' => 'Offer',
                    'name' => 'Asbestprov med platsbesök – ett prov ingår',
                    'description' => 'Platsbesök och provtagning utförs av personal med dokumenterad utbildning i Asbest – Full kompetens. Proverna analyseras av ett oberoende laboratorium och resultatet sammanställs i en skriftlig rapport. Svar lämnas normalt inom tre dagar, med möjlighet till expressanalys samma dag mot tillägg.',
                    'price' => '2495',
                    'priceCurrency' => 'SEK',
                    'availability' => 'https://schema.org/InStock',
                    'areaServed' => ['@type' => 'AdministrativeArea', 'name' => 'Stockholm'],
                    'url' => $asbest_url,
                    'itemOffered' => ['@type' => 'Service', 'name' => 'Asbestprovtagning', 'serviceType' => 'Asbestprovtagning', 'provider' => ['@id' => $home . '#organization']],
                ],
                [
                    '@type' => 'Offer',
                    'name' => 'Extra asbestprov vid samma besök',
                    'price' => '650',
                    'priceCurrency' => 'SEK',
                    'availability' => 'https://schema.org/InStock',
                    'url' => $asbest_url,
                    'itemOffered' => ['@type' => 'Service', 'name' => 'Asbestprovtagning – extra prov', 'provider' => ['@id' => $home . '#organization']],
                ],
            ];
        }
    }
    echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>' . "\n";
}, 2);
