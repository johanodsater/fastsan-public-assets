<?php
/**
 * Plugin Name: Fastsan Lead Confirm (kundens bekräftelseformulär)
 * Description: Renderar kundens bokningsbekräftelse på /bekraftelse/. Läser id/exp/sig ur den signerade länken i Daniels notismejl och POST:ar till /wp-json/fastsan/v1/lead/<id>/confirm (fastsan-lead-pipeline §5). Skapar sidan en gång om den saknas. Alltid noindex, aldrig i sitemap.
 * Version: 2.1.2
 * Author: C (Claude), Fastsan AB
 * Requires PHP: 8.0
 *
 * v2.1.2 (2026-12-03, B, agarorder Johan 01:18): ingressen sager "komma till dig" i stallet for "komma hem till dig".
 * v2.1.1 (2026-12-03, B, agarorder Johan 01:12): tacktexten sager "besoket" i stallet for "hembesoket".
 * v2.1.0 (2026-10-19, A, agarorder Johan 23:26): privatperson anger personnummer (kravs, kontrollsiffran provas);
 *   det gar med i Daniels mejl. Faltet forifylls aldrig (sidan visar inte ett sparat personnummer igen).
 *   Cookierutan visas inte pa sidan och aib-consent-gate hoppar over den. Motpart: pipeline 0.6.0 (personal_nr).
 * v2.0.1 (2026-10-19, A): sidan cachas aldrig (LiteSpeed visade en annan/aldre kunds forifyllda uppgifter -
 *   x-litespeed-cache: hit); kontaktbaren dold pa sidan (tackte falten pa mobilen); sparad adress forifylls.
 * v2.0.0 (2026-10-19, A, agarorder Johan 23:08): val Privatperson / Foretag-forening styr falten; byggt for
 *   mobilens autofyll (form-element, autocomplete-tokens, type/inputmode, 16 px, stora tryckytor); namn, telefon och
 *   e-post forifylls ur forfragan; privatperson anger adress dar provet tas. Motpart: pipeline 0.5.0 (customer_type).
 * v1.0.1 (2026-09-07, C): sidan lyfts ur wp-sitemap. rank_math_robots + wp_robots gav noindex i HTML,
 *   men WP:s inbyggda sitemap läser inte den metan — sidan låg kvar i wp-sitemap-posts-page-1.xml.
 *   Fynd i A:s peer-review RELA-A-1226 (P1-d).
 *
 * Motpart: fastsan-lead-pipeline v0.3.0 (B S472). Signaturschema id|status|exp, status = 'confirm'.
 * Sidan är avsiktligt utan navigering till andra åtgärder: kunden ska fylla i fakturauppgifter, inget annat.
 */

if (!defined('ABSPATH')) return;
if (defined('FASTSAN_LEAD_CONFIRM_LOADED')) return;
define('FASTSAN_LEAD_CONFIRM_LOADED', true);
define('FASTSAN_LEAD_CONFIRM_VERSION', '2.1.0');
define('FASTSAN_LEAD_CONFIRM_SLUG', 'bekraftelse');
define('FASTSAN_LEAD_CONFIRM_PAGE_OPTION', 'fastsan_lead_confirm_page_id');

/* ---------- SIDAN (skapas en gång, idempotent) ---------- */

add_action('init', static function () {
    $stored = (int) get_option(FASTSAN_LEAD_CONFIRM_PAGE_OPTION, 0);
    if ($stored > 0 && get_post_status($stored) === 'publish') return;

    $existing = get_page_by_path(FASTSAN_LEAD_CONFIRM_SLUG);
    if ($existing instanceof WP_Post) {
        update_option(FASTSAN_LEAD_CONFIRM_PAGE_OPTION, (int) $existing->ID, false);
        return;
    }

    $id = wp_insert_post([
        'post_title'     => 'Bekräfta uppdraget',
        'post_name'      => FASTSAN_LEAD_CONFIRM_SLUG,
        'post_status'    => 'publish',
        'post_type'      => 'page',
        'post_content'   => '[fastsan_lead_confirm]',
        'comment_status' => 'closed',
        'ping_status'    => 'closed',
    ], true);

    if (!is_wp_error($id)) {
        update_option(FASTSAN_LEAD_CONFIRM_PAGE_OPTION, (int) $id, false);
        update_post_meta((int) $id, 'rank_math_robots', ['noindex']);
        error_log('[AIB] fastsan-lead-confirm: sida skapad, ID ' . (int) $id);
    }
}, 5);

/** Sidan får aldrig indexeras — URL:en bär en signatur. */
add_filter('wp_robots', static function (array $robots): array {
    if (!fastsan_lead_confirm_is_page()) return $robots;
    $robots['noindex']  = true;
    $robots['nofollow'] = true;
    unset($robots['index'], $robots['follow'], $robots['max-image-preview'], $robots['max-snippet']);
    return $robots;
}, 20);

/**
 * WP:s inbyggda sitemap tittar inte på robots-metan — sidan måste lyftas ur med ett query-filter.
 * Utan detta ligger en transaktionssida med org-nummer kvar i wp-sitemap-posts-page-1.xml.
 */
add_filter('wp_sitemaps_posts_query_args', static function (array $args, string $post_type): array {
    if ($post_type !== 'page') return $args;
    $id = (int) get_option(FASTSAN_LEAD_CONFIRM_PAGE_OPTION, 0);
    if ($id > 0) {
        $existing = isset($args['post__not_in']) ? (array) $args['post__not_in'] : [];
        $args['post__not_in'] = array_values(array_unique(array_merge($existing, [$id])));
    }
    return $args;
}, 10, 2);

function fastsan_lead_confirm_is_page(): bool {
    $stored = (int) get_option(FASTSAN_LEAD_CONFIRM_PAGE_OPTION, 0);
    return ($stored > 0 && is_page($stored)) || is_page(FASTSAN_LEAD_CONFIRM_SLUG);
}

/**
 * v2.0.1: sidan får aldrig cachas. Den visar kundens namn, telefon och e-post ur förfrågan, och
 * LiteSpeed lade den i sidcachen (x-litespeed-cache: hit) så att gamla uppgifter visades.
 */
add_action('template_redirect', static function () {
    if (!fastsan_lead_confirm_is_page()) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    do_action('litespeed_control_set_nocache', 'fastsan-bekraftelse: personuppgifter');
    nocache_headers();
}, 1);

/**
 * Kontaktbaren (Ring / Maila / Bli uppringd) täcker fälten på mobilen och hör inte hemma här.
 * v2.1.0: cookierutan visas inte heller här (ägarorder Johan 23:26) — kunden ska nå valet Privat/Företag direkt.
 * Inget svar = inget samtycke: CookieYes fortsätter blockera spårningsskripten på sidan. aib-consent-gate
 * hoppar över sidan, så ingen scrollspärr ligger kvar.
 */
add_action('wp_head', static function () {
    if (!fastsan_lead_confirm_is_page()) return;
    echo "<style id=\"fs-confirm-nobar\">#fsStickyBar,#fsCbOverlay,.cky-consent-container,.cky-overlay,.cky-btn-revisit-wrapper{display:none!important}html,body{overflow:auto!important}</style>\n";
}, 99);

/* ---------- FORMULÄRET (v2.0.0, A 2026-10-19) ----------
 * Kunden väljer Privatperson eller Företag/förening; valet styr vilka fält som visas och krävs.
 * Byggt för mobilens autofyll: riktigt <form>-element, autocomplete-tokens per fält (name, tel, email,
 * street-address, postal-code, address-level2, organization), rätt type/inputmode (tel, email, numeric),
 * enterkeyhint, 16 px text (iOS zoomar annars in), stora tryckytor. Namn, telefon och e-post förifylls
 * ur förfrågan (länken är signerad, så bara den som har länken ser dem).
 */

add_shortcode('fastsan_lead_confirm', 'fastsan_lead_confirm_render');

function fastsan_lead_confirm_render(): string {
    $id  = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $exp = isset($_GET['exp']) ? preg_replace('/\D/', '', (string) wp_unslash($_GET['exp'])) : '';
    $sig = isset($_GET['sig']) ? strtolower(preg_replace('/[^a-f0-9]/i', '', (string) wp_unslash($_GET['sig']))) : '';

    if ($id <= 0 || $exp === '' || $sig === '') {
        return fastsan_lead_confirm_notice(
            'Länken är ofullständig',
            'Öppna länken direkt ur meddelandet från Fastsan, utan att ändra adressen. Ring oss på 070-142 46 39 om den fortsatt inte fungerar.'
        );
    }

    if (function_exists('fastsan_lead_verify')) {
        $err = fastsan_lead_verify($id, 'confirm', $exp, $sig);
        if ($err !== null) {
            $reason = is_array($err) ? (string) ($err[1] ?? '') : '';
            if ($reason === 'expired') {
                return fastsan_lead_confirm_notice('Länken har gått ut', 'Länken gäller i 90 dagar. Ring oss på 070-142 46 39 så skickar vi en ny.');
            }
            return fastsan_lead_confirm_notice('Länken går inte att verifiera', 'Öppna länken direkt ur meddelandet från Fastsan. Ring oss på 070-142 46 39 om den fortsatt inte fungerar.');
        }
    }

    $lead  = function_exists('fastsan_lead_get') ? (fastsan_lead_get($id) ?? []) : [];
    $pre_name  = (string) ($lead['name'] ?? '');
    if (stripos($pre_name, '(namn saknas)') !== false) $pre_name = '';
    $pre_phone = (string) ($lead['phone'] ?? '');
    $pre_email = (string) ($lead['email'] ?? '');
    $pre_type  = (string) ($lead['customer_type'] ?? '');
    $pre_addr   = (string) ($lead['invoice_address'] ?? '');
    $pre_postal = (string) ($lead['invoice_postal'] ?? '');
    $pre_city   = (string) ($lead['invoice_city'] ?? '');
    if ($pre_type !== 'company') $pre_type = 'private';
    $first = trim((string) strtok($pre_name, ' '));

    $endpoint = esc_url_raw(rest_url('fastsan/v1/lead/' . $id . '/confirm'));

    ob_start();
    ?>
    <div class="fs-confirm" id="fs-confirm">
        <p class="fs-confirm__lead"><?php echo $first !== '' ? 'Hej ' . esc_html($first) . '! ' : ''; ?>Fyll i uppgifterna så att Daniel kan komma till dig och fakturan blir rätt. Det tar under en minut.</p>

        <div class="fs-confirm__msg" id="fs-confirm-msg" role="status" aria-live="polite" hidden></div>

        <form class="fs-confirm__form" id="fs-confirm-form" autocomplete="on" novalidate>
            <fieldset class="fs-confirm__type">
                <legend>Jag beställer som</legend>
                <label class="fs-confirm__choice"><input type="radio" name="customer_type" value="private" <?php checked($pre_type, 'private'); ?>><span>Privatperson</span></label>
                <label class="fs-confirm__choice"><input type="radio" name="customer_type" value="company" <?php checked($pre_type, 'company'); ?>><span>Företag eller förening (t.ex. BRF)</span></label>
            </fieldset>

            <!-- PRIVATPERSON -->
            <div class="fs-confirm__group" data-for="private">
                <p class="fs-confirm__field">
                    <label for="fs-name">För- och efternamn *</label>
                    <input type="text" id="fs-name" name="name" autocomplete="name" autocapitalize="words" enterkeyhint="next" value="<?php echo esc_attr($pre_name); ?>">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-pnr">Personnummer *</label>
                    <input type="text" id="fs-pnr" name="personal_nr" inputmode="numeric" autocomplete="off" placeholder="ÅÅÅÅMMDD-NNNN" maxlength="13" enterkeyhint="next">
                    <span class="fs-confirm__hint">Behövs för fakturan.</span>
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-phone">Mobilnummer</label>
                    <input type="tel" id="fs-phone" name="phone" autocomplete="tel" inputmode="tel" enterkeyhint="next" value="<?php echo esc_attr($pre_phone); ?>">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-pemail">E-post *</label>
                    <input type="email" id="fs-pemail" name="email" autocomplete="email" inputmode="email" autocapitalize="off" spellcheck="false" enterkeyhint="next" value="<?php echo esc_attr($pre_email); ?>">
                    <span class="fs-confirm__hint">Hit skickar vi rapporten och fakturan.</span>
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-paddress">Gatuadress där provet ska tas *</label>
                    <input type="text" id="fs-paddress" name="address" autocomplete="street-address" enterkeyhint="next" value="<?php echo esc_attr($pre_addr); ?>">
                </p>
                <div class="fs-confirm__row">
                    <p class="fs-confirm__field fs-confirm__field--narrow">
                        <label for="fs-ppostal">Postnummer *</label>
                        <input type="text" id="fs-ppostal" name="postal" autocomplete="postal-code" inputmode="numeric" maxlength="6" enterkeyhint="next" value="<?php echo esc_attr($pre_postal); ?>">
                    </p>
                    <p class="fs-confirm__field">
                        <label for="fs-pcity">Ort</label>
                        <input type="text" id="fs-pcity" name="city" autocomplete="address-level2" enterkeyhint="next" value="<?php echo esc_attr($pre_city); ?>">
                    </p>
                </div>
                <p class="fs-confirm__field">
                    <label for="fs-pnotes">Portkod, våning eller annat Daniel behöver veta</label>
                    <textarea id="fs-pnotes" name="notes" rows="3" enterkeyhint="done"></textarea>
                </p>
            </div>

            <!-- FÖRETAG / FÖRENING -->
            <div class="fs-confirm__group" data-for="company" hidden>
                <p class="fs-confirm__field">
                    <label for="fs-company">Företagets eller föreningens namn *</label>
                    <input type="text" id="fs-company" name="organization" autocomplete="organization" enterkeyhint="next">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-org">Organisationsnummer *</label>
                    <input type="text" id="fs-org" name="org_nr" inputmode="numeric" autocomplete="off" placeholder="556677-8899" maxlength="13" enterkeyhint="next">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-cname">Kontaktperson</label>
                    <input type="text" id="fs-cname" name="contact_name" autocomplete="name" autocapitalize="words" enterkeyhint="next" value="<?php echo esc_attr($pre_name); ?>">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-address">Fakturaadress</label>
                    <input type="text" id="fs-address" name="billing_address" autocomplete="billing street-address" enterkeyhint="next" value="<?php echo esc_attr($pre_addr); ?>">
                </p>
                <div class="fs-confirm__row">
                    <p class="fs-confirm__field fs-confirm__field--narrow">
                        <label for="fs-postal">Postnummer</label>
                        <input type="text" id="fs-postal" name="billing_postal" autocomplete="billing postal-code" inputmode="numeric" maxlength="6" enterkeyhint="next" value="<?php echo esc_attr($pre_postal); ?>">
                    </p>
                    <p class="fs-confirm__field">
                        <label for="fs-city">Ort</label>
                        <input type="text" id="fs-city" name="billing_city" autocomplete="billing address-level2" enterkeyhint="next" value="<?php echo esc_attr($pre_city); ?>">
                    </p>
                </div>
                <p class="fs-confirm__field">
                    <label for="fs-email">E-post för faktura</label>
                    <input type="email" id="fs-email" name="billing_email" autocomplete="email" inputmode="email" autocapitalize="off" spellcheck="false" enterkeyhint="next" value="<?php echo esc_attr($pre_email); ?>">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-reference">Er referens</label>
                    <input type="text" id="fs-reference" name="reference" placeholder="Beställarens namn eller märkning" enterkeyhint="next">
                </p>
                <p class="fs-confirm__field">
                    <label for="fs-notes">Adress för provtagningen, portkod eller annat</label>
                    <textarea id="fs-notes" name="company_notes" rows="3" enterkeyhint="done"></textarea>
                </p>
            </div>

            <p class="fs-confirm__actions">
                <button type="submit" class="fs-confirm__btn" id="fs-confirm-submit">Skicka bekräftelse</button>
            </p>
            <p class="fs-confirm__small">Fält med * behövs. Har du frågor? Ring Daniel på <a href="tel:+46701424639">070-142 46 39</a>.</p>
        </form>
    </div>

    <style>
    .fs-confirm{max-width:38rem;font:inherit}
    .fs-confirm__lead{margin:0 0 1.25rem;font-size:1.05rem}
    .fs-confirm__type{border:0;padding:0;margin:0 0 1.4rem;display:grid;gap:.6rem}
    .fs-confirm__type legend{font-weight:700;margin-bottom:.6rem;padding:0}
    .fs-confirm__choice{display:flex;align-items:center;gap:.75rem;min-height:3.25rem;padding:.75rem 1rem;border:2px solid #c9c9c9;border-radius:8px;background:#fff;cursor:pointer;font-weight:600}
    .fs-confirm__choice input{width:1.35rem;height:1.35rem;margin:0;accent-color:#1f5fbf;flex:0 0 auto}
    .fs-confirm__choice:has(input:checked){border-color:#1f5fbf;background:#eef3fb}
    .fs-confirm__field{display:flex;flex-direction:column;margin:0 0 1.1rem}
    .fs-confirm__field--narrow{flex:0 0 9rem}
    .fs-confirm__row{display:flex;gap:1rem;flex-wrap:wrap}
    .fs-confirm__row .fs-confirm__field{flex:1 1 9rem}
    .fs-confirm label{font-weight:600;margin-bottom:.35rem}
    .fs-confirm input[type=text],.fs-confirm input[type=tel],.fs-confirm input[type=email],.fs-confirm textarea{font:inherit;font-size:16px;min-height:3rem;padding:.75rem .85rem;border:1px solid #b9b9b9;border-radius:6px;background:#fff;width:100%;box-sizing:border-box}
    .fs-confirm input:focus,.fs-confirm textarea:focus{outline:2px solid #1f5fbf;outline-offset:1px;border-color:#1f5fbf}
    .fs-confirm [aria-invalid=true]{border-color:#b3261e;background:#fffafa}
    .fs-confirm__hint{font-size:.875rem;opacity:.75;margin-top:.3rem}
    .fs-confirm__btn{font:inherit;font-size:1.05rem;font-weight:700;width:100%;min-height:3.4rem;padding:.9rem 1.6rem;border:0;border-radius:8px;background:#1f5fbf;color:#fff;cursor:pointer}
    .fs-confirm__btn:hover{background:#17498f}
    .fs-confirm__btn[disabled]{opacity:.6;cursor:default}
    .fs-confirm__small{font-size:.9rem;opacity:.8;margin:.75rem 0 0}
    .fs-confirm__msg{padding:1rem 1.15rem;border-radius:6px;margin:0 0 1.5rem;border-left:4px solid #1f5fbf;background:#eef3fb}
    .fs-confirm__msg--ok{border-left-color:#2e7d32;background:#eef6ee}
    .fs-confirm__msg--err{border-left-color:#b3261e;background:#fbeeed}
    .fs-confirm__msg h2{margin:0 0 .4rem;font-size:1.15rem}
    .fs-confirm__msg p{margin:0}
    @media (min-width:40rem){.fs-confirm__btn{width:auto}}
    </style>

    <script>
    (function () {
        var endpoint = <?php echo wp_json_encode($endpoint); ?>;
        var exp = <?php echo wp_json_encode($exp); ?>;
        var sig = <?php echo wp_json_encode($sig); ?>;
        var form = document.getElementById('fs-confirm-form');
        var msg = document.getElementById('fs-confirm-msg');
        var btn = document.getElementById('fs-confirm-submit');
        if (!form || !btn) return;

        function $(id) { return document.getElementById(id); }
        function val(id) { var el = $(id); return el ? el.value.trim() : ''; }
        function type() { var r = form.querySelector('input[name=customer_type]:checked'); return r ? r.value : 'private'; }
        // Personnummer: 10 eller 12 siffror, kontrollsiffran (Luhn) provas pa de sista tio. Samma regel i pipelinen.
        function pnrOk(v) {
            var d = v.replace(/[\s\-+]/g, '');
            if (!/^(\d{10}|\d{12})$/.test(d)) return false;
            d = d.slice(-10);
            var s = 0;
            for (var i = 0; i < 10; i++) { var n = +d[i] * (i % 2 === 0 ? 2 : 1); s += n > 9 ? n - 9 : n; }
            return s % 10 === 0;
        }

        // Valet styr vilken grupp som syns. Dolda fält stängs av så att autofyll och validering bara rör rätt grupp.
        function applyType() {
            var t = type();
            form.querySelectorAll('.fs-confirm__group').forEach(function (g) {
                var on = g.getAttribute('data-for') === t;
                g.hidden = !on;
                g.querySelectorAll('input,textarea').forEach(function (el) { el.disabled = !on; });
            });
        }
        form.querySelectorAll('input[name=customer_type]').forEach(function (r) { r.addEventListener('change', applyType); });
        applyType();

        function show(kind, title, text) {
            msg.className = 'fs-confirm__msg' + (kind ? ' fs-confirm__msg--' + kind : '');
            msg.innerHTML = '';
            var h = document.createElement('h2'); h.textContent = title;
            var p = document.createElement('p'); p.textContent = text;
            msg.appendChild(h); msg.appendChild(p);
            msg.hidden = false;
            msg.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        function bad(id) { var el = $(id); if (el) { el.setAttribute('aria-invalid', 'true'); el.focus(); } }
        form.addEventListener('input', function (e) { if (e.target && e.target.removeAttribute) e.target.removeAttribute('aria-invalid'); });

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var t = type();
            var payload = { exp: exp, sig: sig, customer_type: t };

            if (t === 'private') {
                var name = val('fs-name'), email = val('fs-pemail'), addr = val('fs-paddress'), postal = val('fs-ppostal').replace(/\s/g, '');
                if (!name) { bad('fs-name'); show('err', 'Namn saknas', 'Skriv ditt för- och efternamn.'); return; }
                var pnr = val('fs-pnr');
                if (!pnrOk(pnr)) { bad('fs-pnr'); show('err', 'Kontrollera personnumret', 'Tolv siffror, till exempel 19800101-1234. Tio siffror går också.'); return; }
                if (!email || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { bad('fs-pemail'); show('err', 'Kontrollera e-posten', 'Rapporten och fakturan skickas dit.'); return; }
                if (!addr) { bad('fs-paddress'); show('err', 'Adress saknas', 'Skriv gatuadressen där provet ska tas.'); return; }
                if (!/^\d{5}$/.test(postal)) { bad('fs-ppostal'); show('err', 'Kontrollera postnumret', 'Fem siffror, till exempel 123 45.'); return; }
                payload.name = name; payload.personal_nr = pnr; payload.email = email; payload.phone = val('fs-phone');
                payload.invoice_address = addr; payload.invoice_postal = postal; payload.invoice_city = val('fs-pcity');
                payload.invoice_email = email;
                var pn = val('fs-pnotes'); if (pn) payload.notes = pn;
            } else {
                var org = val('fs-org').replace(/[\s-]/g, ''), company = val('fs-company');
                if (!company) { bad('fs-company'); show('err', 'Namn saknas', 'Skriv företagets eller föreningens namn.'); return; }
                if (!/^\d{10}(\d{2})?$/.test(org)) { bad('fs-org'); show('err', 'Kontrollera organisationsnumret', 'Tio siffror, med eller utan bindestreck.'); return; }
                payload.org_nr = org; payload.company = company;
                var map = { contact_name: 'fs-cname', invoice_address: 'fs-address', invoice_postal: 'fs-postal', invoice_city: 'fs-city', invoice_email: 'fs-email', reference: 'fs-reference', notes: 'fs-notes' };
                Object.keys(map).forEach(function (k) { var v = val(map[k]); if (v) payload[k] = (k === 'invoice_postal') ? v.replace(/\s/g, '') : v; });
            }

            btn.disabled = true;
            btn.textContent = 'Skickar …';

            fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) { return { status: res.status, data: data }; });
            }).then(function (r) {
                if (r.status === 200) {
                    form.hidden = true;
                    var first = t === 'private' ? (payload.name.split(' ')[0] || '') : '';
                    show('ok', 'Tack' + (first ? ', ' + first : '') + '! Vi har fått dina uppgifter',
                        'Daniel hör av sig och bekräftar tiden för besöket. Du behöver inte göra något mer just nu.');
                    return;
                }
                btn.disabled = false;
                btn.textContent = 'Skicka bekräftelse';
                var reason = r.data && r.data.reason ? r.data.reason : '';
                if (r.status === 410 || reason === 'expired') show('err', 'Länken har gått ut', 'Ring oss på 070-142 46 39 så skickar vi en ny.');
                else if (r.status === 403) show('err', 'Länken går inte att verifiera', 'Öppna länken direkt ur meddelandet från Fastsan, utan att ändra adressen.');
                else if (r.status === 400) show('err', 'Uppgifterna räckte inte', 'Kontrollera fälten med * och försök igen.');
                else if (r.status === 404) show('err', 'Förfrågan hittades inte', 'Ring oss på 070-142 46 39 så reder vi ut det.');
                else show('err', 'Något gick fel hos oss', 'Försök igen om en stund, eller ring 070-142 46 39 så tar vi uppgifterna över telefon.');
            }).catch(function () {
                btn.disabled = false;
                btn.textContent = 'Skicka bekräftelse';
                show('err', 'Ingen kontakt med servern', 'Kontrollera uppkopplingen och försök igen.');
            });
        });
    })();
    </script>
    <?php
    return (string) ob_get_clean();
}

function fastsan_lead_confirm_notice(string $title, string $text): string {
    return '<div class="fs-confirm"><div class="fs-confirm__msg fs-confirm__msg--err">'
        . '<h2>' . esc_html($title) . '</h2><p>' . esc_html($text) . '</p></div>'
        . '<style>.fs-confirm__msg{padding:1rem 1.15rem;border-radius:6px;border-left:4px solid #b3261e;background:#fbeeed;max-width:38rem}'
        . '.fs-confirm__msg h2{margin:0 0 .4rem;font-size:1.15rem}.fs-confirm__msg p{margin:0}</style></div>';
}
