<?php
/**
 * Plugin Name: Fastsan Lead Pipeline
 * Description: Lead-capture + statusmaskin. REST POST /wp-json/fastsan/v1/lead → DB → action fastsan_lead_created → e-postnotis till Daniel med signerade ett-tryck-statuslänkar. Daglig cron påminner (3/10/30 dagar, eskalering vid 3:e). REST POST /wp-json/fastsan/v1/lead/<id>/confirm tar emot kundens bokningsbekräftelse (fakturauppgifter). Statusbyte firar fastsan_lead_status_changed (framtida CAPI-krok, inget Meta-anrop i denna version).
 * Version: 0.9.0
 * Author: B (Claude orchestrator), Fastsan AB
 * Requires PHP: 8.0
 *
 * v0.9.0 (2026-12-02, B, agarorder Johan 17:10 "kor", plan claude/Fastsan_F4_Hur_Hittade_Du_Oss_Plan_2026-12-02.md):
 *   fragan "Hur hittade du oss?" i offertformularet. Kolumnerna found_via (webben, ai, meta, rekommendation,
 *   tidigare_kund, annat eller tomt) och found_via_text (kundens egen text vid annat, hogst 200 tecken).
 *   Okanda varden sparas som tomt. Mejlet till Daniel far raden "Hittade oss" under Kalla.
 * v0.8.0 (2026-11-23, B, agarorder Johan 17:16 "kor", QA-planen punkt 6): gallring enligt integritetspolicyn
 *   (/integritetspolicy/, "Hur lange vi sparar uppgifterna"). Den dagliga korningen raderar forfragningar som
 *   inte lett till uppdrag (alla lagen utom booked och won) nar senaste kontakt ar aldre an 2 ar, och
 *   uppdragsrader (booked, won) nar den ar aldre an 7 ar. Senaste kontakt = det senare av created_at och
 *   status_updated_at. Uppringningsloggen (wp_option fastsan_callback_log) rensas pa poster aldre an 2 ar.
 *   Hogst 500 rader per korning. Utfallet sparas i wp_option fastsan_lead_retention_last. Inga mejl.
 * v0.7.0 (2026-11-23, B, agarorder Johan 17:16 "kor", QA-planen punkt 4): robotskydd pa POST /lead utan captcha.
 *   Tre sparrar: ett dolt kontrollfalt som ska vara tomt (fs_kontroll), en tidsstamplad biljett fran
 *   GET /wp-json/fastsan/v1/lead-token som maste vara minst 3 s och hogst 24 h gammal (ft + fs), och hogst
 *   5 godkanda inskick per adress och timme. Avvisade inskick sparas inte och ger inget mejl; de raknas i
 *   wp_option fastsan_lead_guard_stats. Inskick helt utan biljett godtas till 2026-11-24 06:00 (sidor som stod
 *   oppna vid driftsattningen har det gamla skriptet); darefter kravs biljett. Facebook-leads och uppringningsformularet gar via fastsan_lead_insert
 *   och berors inte.
 * v0.6.0 (2026-10-19, A, agarorder Johan 23:26): privatperson anger personnummer i bekraftelsen (kravs).
 *   10 eller 12 siffror, kontrollsiffran (Luhn) provas, sparas som AAAAMMDD-NNNN i kolumn personal_nr.
 *   Forsta raden i Daniels bekraftelsemejl ar Personnummer (som Org-nr for foretag).
 * v0.5.0 (2026-10-19, A): bekraftelsen tar customer_type (private|company). Privatperson: namn + e-post + adress
 *   + postnummer kravs, namn/telefon/e-post uppdateras pa leaden; foretag: org-nr + namn kravs, kontaktperson -> name.
 *   Kolumn customer_type. Bekraftelsemejlet till Daniel visar kundtypen. Utan customer_type: gamla regeln (bakatkompatibelt).
 * v0.4.1 (2026-10-19, A): mejlens HTML-del radbryts med <br> i stallet for white-space:pre-wrap (Outlook slog ihop
 *   allt till ett stycke); telefonnumret blir tel:-lank. Ren-text-delen orord.
 * v0.4.0 (2026-10-19, A, RELA-C-1722 del 1): fastsan_lead_insert(array) delad insertvag for andra kallor
 *   (Facebook-leads via fastsan-meta-leads.php), kolumner fb_leadgen_id (UNIQUE) / fb_form_id / fb_ad_id /
 *   fb_campaign_id, mejl fran Facebook-annons markas [Facebook] i amnet och kallraden. Webbformularets vag orord.
 * v0.3.0 (2026-09-07, B S472, agarord): mejlen skickas som HTML (multipart/alternative) med statuslankarna som
 *   klickbar rubriktext + ren-text-del (AltBody) med fulla URL:er. Samma exp/sig i bada delarna.
 * v0.2.2 (2026-09-07, B S472): confirm skriver bara skickade falt (prov 4b blankade uppgifter).
 * v0.2.1 (2026-09-07, B S472): eskaleringsadress odsater@gmail.com (johan@aibrick.se studsade 554 vid prov; agarbeslut).
 * v0.2.0 (2026-09-07, B S472, RELA-C-1220): statusmaskin new|contacted|quoted|booked|won|lost,
 *   kolumner status_updated_at/reminder_count/org_nr, company, invoice_address/postal/city/email, reference (dbDelta),
 *   HMAC-signerade statuslänkar (?fs_lead_action=1, hemlighet självbootstrappad i wp_option
 *   fastsan_lead_action_secret), daglig cron fastsan_lead_reminders (3/10/30 dagar, max 3,
 *   CC eskalering vid 3:e), REST confirm-endpoint, do_action('fastsan_lead_status_changed').
 *   Tillägg utöver ordern (dokumenterat i leveransen): notismejlet bär även en signerad
 *   bekräftelselänk för kunden (FASTSAN_LEAD_CONFIRM_PAGE, C:s formulärsida) och mottagaren
 *   kan filtreras (fastsan_lead_notify_to) för testkörningar utan att störa Daniel.
 * v0.1.1: minimal lead-capture, CAPI-stub utkommenterad.
 */

if (!defined('ABSPATH')) return;
if (defined('FASTSAN_LEAD_PIPELINE_LOADED')) return;
define('FASTSAN_LEAD_PIPELINE_LOADED', true);
define('FASTSAN_LEAD_TABLE', 'fastsan_leads');
define('FASTSAN_LEAD_PIPELINE_VERSION', '0.9.0');
define('FASTSAN_LEAD_NOTIFY_EMAIL', 'daniel@fastsan.se'); // kanon (agarbeslut 2026-09-05)
define('FASTSAN_LEAD_ESCALATION_EMAIL', 'odsater@gmail.com'); // CC vid 3:e paminnelsen. Agarbeslut 2026-09-07: johan@aibrick.se finns inte (554 No Such User Here)
define('FASTSAN_LEAD_SECRET_OPTION', 'fastsan_lead_action_secret');
define('FASTSAN_LEAD_LINK_TTL', 90 * DAY_IN_SECONDS); // §2: exp = utfardande + 90 dagar
define('FASTSAN_LEAD_CRON_HOOK', 'fastsan_lead_reminders');
define('FASTSAN_LEAD_REMINDER_MAX', 3);
define('FASTSAN_LEAD_TOKEN_MIN_AGE', 3);               // v0.7.0: sekunder fran utfardad biljett till inskick
define('FASTSAN_LEAD_TOKEN_MAX_AGE', DAY_IN_SECONDS);  // v0.7.0: en flik som statt oppen over natten gar fortfarande
// v0.7.0: sidor som redan stod oppna vid driftsattningen har det gamla skriptet och skickar ingen biljett.
// Inskick helt utan biljett slapps darfor igenom fram till denna tid (raknas som utan_biljett); darefter kravs biljett.
if (!defined('FASTSAN_LEAD_TOKEN_REQUIRED_FROM')) define('FASTSAN_LEAD_TOKEN_REQUIRED_FROM', gmmktime(5, 0, 0, 11, 24, 2026)); // 2026-11-24 06:00 svensk tid
define('FASTSAN_LEAD_RETENTION_REQUEST_YEARS', 2);    // v0.8.0: forfragan som inte lett till uppdrag
define('FASTSAN_LEAD_RETENTION_ASSIGNMENT_YEARS', 7); // v0.8.0: uppdragsrelaterad kommunikation (bokforingslagen)
define('FASTSAN_LEAD_RETENTION_BATCH', 500);          // v0.8.0: hogst sa manga rader per regel och korning
define('FASTSAN_LEAD_RATE_MAX', 5);                    // v0.7.0: godkanda inskick per adress ...
define('FASTSAN_LEAD_RATE_WINDOW', HOUR_IN_SECONDS);   // ... och timme
if (!defined('FASTSAN_LEAD_CONFIRM_PAGE')) define('FASTSAN_LEAD_CONFIRM_PAGE', '/bekraftelse/'); // C:s formularsida (§5), byts via filter fastsan_lead_confirm_page_url

/* ---------- STATUSMASKIN (§1) ---------- */
function fastsan_lead_statuses(): array {
    return ['new', 'contacted', 'quoted', 'booked', 'won', 'lost'];
}

/** Statusar som gar att satta via lank (§2). 'new' satts bara av systemet. */
function fastsan_lead_action_statuses(): array {
    return ['contacted', 'quoted', 'booked', 'won', 'lost'];
}

function fastsan_lead_status_label(string $status): string {
    $labels = [
        'new'       => 'Ny',
        'contacted' => 'Kontaktad',
        'quoted'    => 'Offert skickad',
        'booked'    => 'Bokad',
        'won'       => 'Blev kund',
        'lost'      => 'Ingen affär',
    ];
    return $labels[$status] ?? $status;
}

/** Paminnelsetrosklar i dagar per reminder_count (§4). */
function fastsan_lead_reminder_thresholds(): array {
    return [3, 10, 30];
}

/* ---------- DB SCHEMA ---------- */
register_activation_hook(__FILE__, 'fastsan_lead_create_table');

function fastsan_lead_create_table() {
    global $wpdb;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;
    $charset = $wpdb->get_charset_collate();
    // OBS dbDelta: exakt tva blanksteg efter PRIMARY KEY, annars forsoker den lagga till nyckeln igen.
    $sql = "CREATE TABLE $table (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        name VARCHAR(255) NOT NULL DEFAULT '',
        email VARCHAR(255) NOT NULL DEFAULT '',
        phone VARCHAR(64) NOT NULL DEFAULT '',
        contact_preference VARCHAR(16) NOT NULL DEFAULT 'either',
        object_type VARCHAR(32) NOT NULL DEFAULT 'unknown',
        urgency VARCHAR(16) NOT NULL DEFAULT 'normal',
        message TEXT NULL,
        source VARCHAR(64) NOT NULL DEFAULT 'unknown',
        consent_marketing TINYINT(1) NOT NULL DEFAULT 0,
        consent_lab_disclosure TINYINT(1) NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT 'new',
        status_updated_at DATETIME NULL,
        reminder_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
        org_nr VARCHAR(20) NULL,
        company VARCHAR(255) NULL,
        invoice_address VARCHAR(255) NULL,
        invoice_postal VARCHAR(16) NULL,
        invoice_city VARCHAR(64) NULL,
        invoice_email VARCHAR(255) NULL,
        reference VARCHAR(128) NULL,
        customer_type VARCHAR(16) NULL,
        personal_nr VARCHAR(13) NULL,
        ip_address VARCHAR(64) NULL,
        user_agent TEXT NULL,
        referer VARCHAR(512) NULL,
        fb_leadgen_id VARCHAR(32) NULL,
        fb_form_id VARCHAR(32) NULL,
        fb_ad_id VARCHAR(32) NULL,
        fb_campaign_id VARCHAR(32) NULL,
        found_via VARCHAR(32) NULL,
        found_via_text VARCHAR(255) NULL,
        PRIMARY KEY  (id),
        KEY idx_created (created_at),
        KEY idx_status (status),
        KEY idx_email (email),
        UNIQUE KEY uq_fb_leadgen (fb_leadgen_id)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    // Aldre rader utan status_updated_at far created_at sa att cron kan rakna (§1: vid insert = created_at).
    $wpdb->query("UPDATE $table SET status_updated_at = created_at WHERE status_updated_at IS NULL");
    update_option('fastsan_lead_pipeline_db_version', FASTSAN_LEAD_PIPELINE_VERSION);
}

// Self-trigger schema if missing (since this is a mu-plugin, activation hook never fires)
add_action('init', static function () {
    if (get_option('fastsan_lead_pipeline_db_version') !== FASTSAN_LEAD_PIPELINE_VERSION) {
        fastsan_lead_create_table();
    }
}, 1);

/* ---------- HEMLIGHET + SIGNERING (§2) ---------- */
/** Sjalvbootstrap: saknas option genereras 32 hex och sparas. Aldrig i logg/mejl/relatext. */
function fastsan_lead_secret(): string {
    $secret = (string) get_option(FASTSAN_LEAD_SECRET_OPTION, '');
    if (strlen($secret) < 32) {
        try {
            $secret = bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            $secret = bin2hex(wp_generate_password(16, false, false)); // fallback, fortfarande 32 hex
        }
        update_option(FASTSAN_LEAD_SECRET_OPTION, $secret, false);
    }
    return $secret;
}

function fastsan_lead_sign(int $id, string $status, int $exp): string {
    return hash_hmac('sha256', $id . '|' . $status . '|' . $exp, fastsan_lead_secret());
}

/** Signerad ett-tryck-lank for en status (§2). exp = nu + 90 dagar. */
function fastsan_lead_action_url(int $id, string $status): string {
    $exp = time() + FASTSAN_LEAD_LINK_TTL;
    return add_query_arg([
        'fs_lead_action' => '1',
        'id'  => $id,
        's'   => $status,
        'exp' => $exp,
        'sig' => fastsan_lead_sign($id, $status, $exp),
    ], home_url('/'));
}

/** Signerad bekraftelselank till kundens formularsida (§5; sidan bygger C). s=confirm. */
function fastsan_lead_confirm_url(int $id): string {
    $exp = time() + FASTSAN_LEAD_LINK_TTL;
    $base = apply_filters('fastsan_lead_confirm_page_url', home_url(FASTSAN_LEAD_CONFIRM_PAGE), $id);
    return add_query_arg([
        'id'  => $id,
        'exp' => $exp,
        'sig' => fastsan_lead_sign($id, 'confirm', $exp),
    ], $base);
}

/**
 * Verifierar id/status/exp/sig. Returnerar null vid OK, annars [http_status, felkod].
 * Ordning: sig 403 → exp 410 → status 400 (§2).
 */
function fastsan_lead_verify(int $id, string $status, string $exp, string $sig): ?array {
    if ($id <= 0 || !ctype_digit($exp) || !preg_match('/^[0-9a-f]{64}$/', $sig)) {
        return [403, 'sig'];
    }
    $expected = fastsan_lead_sign($id, $status, (int) $exp);
    if (!hash_equals($expected, $sig)) return [403, 'sig'];
    if ((int) $exp < time()) return [410, 'expired'];
    return null;
}

/* ---------- STATUSBYTE ---------- */
function fastsan_lead_get(int $id): ?array {
    global $wpdb;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id), ARRAY_A);
    return is_array($row) ? $row : null;
}

/**
 * Satter status. Idempotent: samma status = ingen skrivning, ingen krok.
 * Nollstaller reminder_count och satter status_updated_at. Firar fastsan_lead_status_changed($id, $old, $new).
 * Returnerar true om raden andrades.
 */
function fastsan_lead_set_status(int $id, string $new_status, string $via = 'link'): bool {
    global $wpdb;
    if (!in_array($new_status, fastsan_lead_statuses(), true)) return false;
    $lead = fastsan_lead_get($id);
    if ($lead === null) return false;
    $old = (string) $lead['status'];
    if ($old === $new_status) return false;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;
    $ok = $wpdb->update($table, [
        'status'            => $new_status,
        'status_updated_at' => current_time('mysql'),
        'reminder_count'    => 0,
    ], ['id' => $id], ['%s', '%s', '%d'], ['%d']);
    if ($ok === false) {
        error_log('[AIB] fastsan-lead-pipeline: status-update misslyckades lead ' . $id . ': ' . $wpdb->last_error);
        return false;
    }
    error_log(sprintf('[AIB] fastsan-lead-pipeline: lead #%d %s -> %s (%s)', $id, $old, $new_status, $via));
    do_action('fastsan_lead_status_changed', $id, $old, $new_status); // framtida CAPI-krok, ingen Meta-kod nu
    return true;
}

/* ---------- ETT-TRYCK-HANDLER (§2) ---------- */
add_action('init', 'fastsan_lead_action_handler', 1);

function fastsan_lead_action_handler() {
    if (!isset($_GET['fs_lead_action']) || $_GET['fs_lead_action'] !== '1') return;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return;
    nocache_headers();

    $id     = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $status = isset($_GET['s']) ? sanitize_key((string) $_GET['s']) : '';
    $exp    = isset($_GET['exp']) ? (string) $_GET['exp'] : '';
    $sig    = isset($_GET['sig']) ? strtolower((string) $_GET['sig']) : '';

    $err = fastsan_lead_verify($id, $status, $exp, $sig);
    if ($err !== null) {
        fastsan_lead_action_page($err[0], $err[0] === 410
            ? 'Länken har gått ut. Be om ett nytt notismejl.'
            : 'Ogiltig länk.');
    }
    if (!in_array($status, fastsan_lead_action_statuses(), true)) {
        fastsan_lead_action_page(400, 'Okänt statusvärde.');
    }
    $lead = fastsan_lead_get($id);
    if ($lead === null) {
        fastsan_lead_action_page(404, sprintf('Förfrågan #%d finns inte.', $id));
    }
    try {
        fastsan_lead_set_status($id, $status, 'link');
    } catch (\Throwable $e) {
        error_log('[AIB] fastsan-lead-pipeline: action-handler fel lead ' . $id . ': ' . $e->getMessage());
        fastsan_lead_action_page(500, 'Tekniskt fel. Statusen kunde inte sparas.');
    }
    fastsan_lead_action_page(200, sprintf('Tack — förfrågan #%d är markerad som %s', $id, fastsan_lead_status_label($status)));
}

/** Minimal HTML-sida, avslutar requesten. */
function fastsan_lead_action_page(int $http, string $message): void {
    status_header($http);
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Fastsan — status</title>'
        . '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;max-width:32rem;margin:12vh auto;padding:0 1.25rem;color:#1a1a1a;line-height:1.5}h1{font-size:1.25rem;font-weight:600}</style></head><body>'
        . '<h1>' . esc_html($message) . '</h1>'
        . ($http === 200 ? '<p>Du kan stänga den här sidan.</p>' : '')
        . '</body></html>';
    exit;
}

/* ---------- REST ENDPOINTS ---------- */
add_action('rest_api_init', static function () {
    register_rest_route('fastsan/v1', '/lead', [
        'methods'  => 'POST',
        'callback' => 'fastsan_lead_handle',
        'permission_callback' => '__return_true',
    ]);
    // v0.7.0: biljett till formularet. Sidan ligger i cache, sa biljetten hamtas for sig och cachas aldrig.
    register_rest_route('fastsan/v1', '/lead-token', [
        'methods'  => 'GET',
        'callback' => 'fastsan_lead_token_handle',
        'permission_callback' => '__return_true',
    ]);
    // §5: kundens bokningsbekraftelse. Oppen route, men sig KRAVS (samma HMAC-schema, s=confirm).
    register_rest_route('fastsan/v1', '/lead/(?P<id>\d+)/confirm', [
        'methods'  => 'POST',
        'callback' => 'fastsan_lead_confirm_handle',
        'permission_callback' => '__return_true',
        'args' => ['id' => ['validate_callback' => static fn($v) => ctype_digit((string) $v)]],
    ]);
});

/* ---------- ROBOTSKYDD (v0.7.0) ---------- */

function fastsan_lead_token_sig(int $ts): string {
    return substr(hash_hmac('sha256', 'form|' . $ts, fastsan_lead_secret()), 0, 32);
}

function fastsan_lead_token_handle(WP_REST_Request $req) {
    $ts = time();
    do_action('litespeed_control_set_nocache', 'fastsan lead-token');
    $res = new WP_REST_Response(['t' => $ts, 's' => fastsan_lead_token_sig($ts)], 200);
    $res->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    return $res;
}

/** Nyckel for raknaren per adress. Adressen sparas inte, bara en signerad kontrollsumma. */
function fastsan_lead_rate_key(): string {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    return 'fs_lead_rl_' . substr(hash_hmac('sha256', 'rate|' . $ip, fastsan_lead_secret()), 0, 24);
}

/** Sekunder kvar tills adressen far skicka igen, 0 om den far skicka nu. */
function fastsan_lead_rate_wait(): int {
    $row = get_transient(fastsan_lead_rate_key());
    if (!is_array($row) || empty($row['start'])) return 0;
    $left = (int) $row['start'] + FASTSAN_LEAD_RATE_WINDOW - time();
    if ($left <= 0) return 0;
    return ((int) ($row['n'] ?? 0) >= FASTSAN_LEAD_RATE_MAX) ? $left : 0;
}

function fastsan_lead_rate_hit(): void {
    $key = fastsan_lead_rate_key();
    $row = get_transient($key);
    $now = time();
    if (!is_array($row) || empty($row['start']) || (int) $row['start'] + FASTSAN_LEAD_RATE_WINDOW <= $now) {
        $row = ['start' => $now, 'n' => 0];
    }
    $row['n'] = (int) $row['n'] + 1;
    set_transient($key, $row, max(1, (int) $row['start'] + FASTSAN_LEAD_RATE_WINDOW - $now));
}

function fastsan_lead_guard_count(string $reason): void {
    $stats = get_option('fastsan_lead_guard_stats', []);
    if (!is_array($stats)) $stats = [];
    $stats[$reason] = (int) ($stats[$reason] ?? 0) + 1;
    $stats['senast'] = current_time('mysql');
    update_option('fastsan_lead_guard_stats', $stats, false);
}

/** null = slapp igenom. Annars ett fardigt felsvar; inget sparas och inget mejl gar. */
function fastsan_lead_guard(WP_REST_Request $req): ?WP_REST_Response {
    $deny = static function (string $reason, int $http, array $extra = []): WP_REST_Response {
        fastsan_lead_guard_count(explode('_', $reason)[0]);
        $res = new WP_REST_Response(array_merge(['status' => 'error', 'reason' => $reason], $extra), $http);
        $res->header('Cache-Control', 'no-store');
        return $res;
    };

    if (trim((string) ($req->get_param('fs_kontroll') ?? '')) !== '') {
        return $deny('kontrollfalt', 400);
    }

    $ts  = (string) ($req->get_param('ft') ?? '');
    $sig = strtolower((string) ($req->get_param('fs') ?? ''));
    if ($ts === '' && $sig === '' && time() < FASTSAN_LEAD_TOKEN_REQUIRED_FROM) {
        fastsan_lead_guard_count('utan');
    } else {
        if ($ts === '' || $sig === '' || !ctype_digit($ts)) return $deny('biljett_saknas', 403);
        if (!hash_equals(fastsan_lead_token_sig((int) $ts), $sig)) return $deny('biljett_ogiltig', 403);
        $age = time() - (int) $ts;
        if ($age < FASTSAN_LEAD_TOKEN_MIN_AGE) return $deny('biljett_for_ny', 403);
        if ($age > FASTSAN_LEAD_TOKEN_MAX_AGE) return $deny('biljett_for_gammal', 403);
    }

    $wait = fastsan_lead_rate_wait();
    if ($wait > 0) {
        $res = $deny('takt', 429, ['retry_after' => $wait]);
        $res->header('Retry-After', (string) $wait);
        return $res;
    }
    return null;
}

function fastsan_lead_handle(WP_REST_Request $req) {
    global $wpdb;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;

    $blocked = fastsan_lead_guard($req);
    if ($blocked !== null) return $blocked;

    $name  = sanitize_text_field($req->get_param('name') ?? '');
    $email = sanitize_email($req->get_param('email') ?? '');
    $phone = sanitize_text_field($req->get_param('phone') ?? '');
    $msg   = sanitize_textarea_field($req->get_param('message') ?? '');

    if ($name === '' || ($email === '' && $phone === '')) {
        return new WP_REST_Response([
            'status' => 'error',
            'reason' => 'name + (email OR phone) required',
        ], 400);
    }

    $allowed_pref = ['phone', 'email', 'either'];
    $pref = strtolower((string) ($req->get_param('contact_preference') ?? 'either'));
    if (!in_array($pref, $allowed_pref, true)) $pref = 'either';

    $allowed_obj = ['villa', 'brf', 'byggprojekt', 'mark', 'kommersiell', 'annat', 'unknown'];
    $obj = strtolower((string) ($req->get_param('object_type') ?? 'unknown'));
    if (!in_array($obj, $allowed_obj, true)) $obj = 'unknown';

    $allowed_urg = ['akut', 'inom_vecka', 'inom_manad', 'planering', 'normal'];
    $urg = strtolower((string) ($req->get_param('urgency') ?? 'normal'));
    if (!in_array($urg, $allowed_urg, true)) $urg = 'normal';

    // v0.9.0: "Hur hittade du oss?" (frivillig). Bara kanda varden; egen text bara vid annat.
    $found = strtolower(trim((string) ($req->get_param('found_via') ?? '')));
    if (!array_key_exists($found, fastsan_lead_found_via_labels())) $found = '';
    $found_text = '';
    if ($found === 'annat') {
        $found_text = sanitize_text_field((string) ($req->get_param('found_via_text') ?? ''));
        $found_text = function_exists('mb_substr') ? mb_substr($found_text, 0, 200) : substr($found_text, 0, 200);
    }

    $now = current_time('mysql');
    $data = [
        'created_at'             => $now,
        'name'                   => $name,
        'email'                  => $email,
        'phone'                  => $phone,
        'contact_preference'     => $pref,
        'object_type'            => $obj,
        'urgency'                => $urg,
        'message'                => $msg,
        'source'                 => sanitize_text_field($req->get_param('source') ?? 'rest'),
        'consent_marketing'      => $req->get_param('consent_marketing') ? 1 : 0,
        'consent_lab_disclosure' => $req->get_param('consent_lab_disclosure') ? 1 : 0,
        'status'                 => 'new',
        'status_updated_at'      => $now, // §1
        'reminder_count'         => 0,
        'ip_address'             => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : '',
        'user_agent'             => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_textarea_field($_SERVER['HTTP_USER_AGENT']) : '',
        'referer'                => isset($_SERVER['HTTP_REFERER']) ? esc_url_raw($_SERVER['HTTP_REFERER']) : '',
        'found_via'              => $found,
        'found_via_text'         => $found_text,
    ];

    $inserted = $wpdb->insert($table, $data);
    if ($inserted === false) {
        return new WP_REST_Response([
            'status'  => 'error',
            'reason'  => 'db_insert_failed',
            'db_err'  => $wpdb->last_error,
        ], 500);
    }

    $lead_id = (int) $wpdb->insert_id;
    $lead = array_merge(['id' => $lead_id], $data);
    fastsan_lead_rate_hit();

    // §6 fail-soft: notisen far aldrig doda svaret till formularet.
    try {
        do_action('fastsan_lead_created', $lead);
    } catch (\Throwable $e) {
        error_log('[AIB] fastsan-lead-pipeline: fastsan_lead_created-krok fel lead ' . $lead_id . ': ' . $e->getMessage());
    }

    return new WP_REST_Response([
        'status'  => 'ok',
        'lead_id' => $lead_id,
    ], 201);
}

/**
 * v0.4.0: delad insertvag for andra kallor an webbformularet (Facebook-leads m.fl.).
 * Tar en rad med pipelinens kolumner, fyller standardvarden, sparar och firar fastsan_lead_created
 * (samma mejl, samma statusknappar, samma paminnelser). Returnerar lead-id, 0 vid fel (t.ex. dubblett).
 */
function fastsan_lead_insert(array $data): int {
    global $wpdb;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;
    $now = current_time('mysql');
    $row = array_merge([
        'created_at' => $now, 'name' => '', 'email' => '', 'phone' => '',
        'contact_preference' => 'either', 'object_type' => 'unknown', 'urgency' => 'normal',
        'message' => '', 'source' => 'unknown', 'consent_marketing' => 0, 'consent_lab_disclosure' => 0,
        'status' => 'new', 'status_updated_at' => $now, 'reminder_count' => 0,
        'ip_address' => '', 'user_agent' => '', 'referer' => '',
    ], $data);
    if ($row['name'] === '' || ($row['email'] === '' && $row['phone'] === '')) return 0;
    if ($wpdb->insert($table, $row) === false) {
        error_log('[AIB] fastsan-lead-pipeline: fastsan_lead_insert misslyckades: ' . $wpdb->last_error);
        return 0;
    }
    $lead_id = (int) $wpdb->insert_id;
    try {
        do_action('fastsan_lead_created', array_merge(['id' => $lead_id], $row));
    } catch (\Throwable $e) {
        error_log('[AIB] fastsan-lead-pipeline: fastsan_lead_created-krok fel lead ' . $lead_id . ': ' . $e->getMessage());
    }
    return $lead_id;
}

/* ---------- BEKRAFTELSE-ENDPOINT (§5) ---------- */

/**
 * v0.6.0: personnummer -> 'AAAAMMDD-NNNN', eller '' om det inte gar att tolka.
 * 10 eller 12 siffror (bindestreck, plus och blanksteg tillats). Kontrollsiffran (Luhn) provas pa de sista tio.
 * Tio siffror far sekel ur dagens ar; '+' (100 ar eller aldre) drar av ett sekel. Samordningsnummer (dag+60) godtas.
 */
function fastsan_lead_normalize_pnr(string $raw): string {
    $raw = trim($raw);
    $plus = strpos($raw, '+') !== false;
    $d = preg_replace('/\D/', '', $raw);
    if (!preg_match('/^(\d{10}|\d{12})$/', $d)) return '';
    $ten = substr($d, -10);
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $n = (int) $ten[$i] * (($i % 2 === 0) ? 2 : 1);
        $sum += ($n > 9) ? $n - 9 : $n;
    }
    if ($sum % 10 !== 0) return '';
    if (strlen($d) === 12) {
        $full = $d;
    } else {
        $yy  = (int) substr($ten, 0, 2);
        $now = (int) gmdate('Y');
        $century = (int) floor($now / 100) * 100;
        $year = $century + $yy;
        if ($year > $now) $year -= 100;
        if ($plus) $year -= 100;
        $full = sprintf('%04d', $year) . substr($ten, 2);
    }
    $mm = (int) substr($full, 4, 2);
    $dd = (int) substr($full, 6, 2);
    if ($dd > 60) $dd -= 60;
    if ($mm < 1 || $mm > 12 || $dd < 1 || $dd > 31) return '';
    return substr($full, 0, 8) . '-' . substr($full, 8, 4);
}

function fastsan_lead_confirm_handle(WP_REST_Request $req) {
    global $wpdb;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;

    $id  = (int) $req->get_param('id');
    $exp = (string) ($req->get_param('exp') ?? '');
    $sig = strtolower((string) ($req->get_param('sig') ?? ''));

    $err = fastsan_lead_verify($id, 'confirm', $exp, $sig);
    if ($err !== null) {
        return new WP_REST_Response(['status' => 'error', 'reason' => $err[1]], $err[0]);
    }
    $lead = fastsan_lead_get($id);
    if ($lead === null) {
        return new WP_REST_Response(['status' => 'error', 'reason' => 'not_found'], 404);
    }

    // v0.5.0: kundtypen styr kraven. Utan customer_type galler gamla regeln (org-nr eller foretagsnamn).
    $type = strtolower((string) ($req->get_param('customer_type') ?? ''));
    $org_raw = preg_replace('/\s+/', '', (string) ($req->get_param('org_nr') ?? ''));
    $org_nr  = str_replace('-', '', $org_raw);
    if (!preg_match('/^\d{10,12}$/', $org_nr)) $org_nr = '';
    $company = sanitize_text_field((string) ($req->get_param('company') ?? ''));
    $fields = [];
    if ($type === 'private') {
        $pname  = sanitize_text_field((string) ($req->get_param('name') ?? ''));
        $paddr  = sanitize_text_field((string) ($req->get_param('invoice_address') ?? ''));
        $ppost  = preg_replace('/\D/', '', (string) ($req->get_param('invoice_postal') ?? ''));
        if ($pname === '' || $paddr === '' || strlen($ppost) !== 5) {
            return new WP_REST_Response(['status' => 'error', 'reason' => 'private_name_address_required'], 400);
        }
        $ppnr = fastsan_lead_normalize_pnr((string) ($req->get_param('personal_nr') ?? ''));
        if ($ppnr === '') {
            return new WP_REST_Response(['status' => 'error', 'reason' => 'personal_nr_required'], 400);
        }
        $fields['customer_type'] = 'private';
        $fields['personal_nr'] = $ppnr;
        $fields['name'] = $pname;
        $pphone = sanitize_text_field((string) ($req->get_param('phone') ?? ''));
        if ($pphone !== '') $fields['phone'] = $pphone;
        $pmail = sanitize_email((string) ($req->get_param('email') ?? ''));
        if ($pmail !== '') { $fields['email'] = $pmail; $fields['invoice_email'] = $pmail; }
    } else {
        if ($org_nr === '' && $company === '') {
            return new WP_REST_Response(['status' => 'error', 'reason' => 'org_nr_or_company_required'], 400);
        }
        if ($type === 'company') {
            $fields['customer_type'] = 'company';
            $cname = sanitize_text_field((string) ($req->get_param('contact_name') ?? ''));
            if ($cname !== '') $fields['name'] = $cname;
        }
        if ($org_nr !== '')  $fields['org_nr']  = $org_nr;
        if ($company !== '') $fields['company'] = $company;
    }
    if ($req->has_param('invoice_address')) $fields['invoice_address'] = sanitize_text_field((string) $req->get_param('invoice_address'));
    if ($req->has_param('invoice_postal'))  $fields['invoice_postal']  = substr(sanitize_text_field((string) $req->get_param('invoice_postal')), 0, 16);
    if ($req->has_param('invoice_city'))    $fields['invoice_city']    = substr(sanitize_text_field((string) $req->get_param('invoice_city')), 0, 64);
    if ($req->has_param('invoice_email'))   $fields['invoice_email']   = sanitize_email((string) $req->get_param('invoice_email'));
    if ($req->has_param('reference'))       $fields['reference']       = substr(sanitize_text_field((string) $req->get_param('reference')), 0, 128);
    $notes = sanitize_textarea_field((string) ($req->get_param('notes') ?? ''));
    if ($notes !== '') {
        $fields['message'] = rtrim((string) $lead['message']) . "\n\n[Bekräftelse] " . $notes;
    }

    $ok = $fields ? $wpdb->update($table, $fields, ['id' => $id]) : 0;
    if ($ok === false) {
        error_log('[AIB] fastsan-lead-pipeline: confirm-update misslyckades lead ' . $id . ': ' . $wpdb->last_error);
        return new WP_REST_Response(['status' => 'error', 'reason' => 'db_update_failed'], 500);
    }

    // status=booked om inte redan won. Kroken firar bara vid faktisk andring (idempotent).
    if ((string) $lead['status'] !== 'won') {
        try {
            fastsan_lead_set_status($id, 'booked', 'confirm');
        } catch (\Throwable $e) {
            error_log('[AIB] fastsan-lead-pipeline: confirm status-byte fel lead ' . $id . ': ' . $e->getMessage());
        }
    }

    // §6 fail-soft: mejlet far aldrig doda svaret.
    try {
        $fresh = fastsan_lead_get($id) ?? array_merge($lead, $fields);
        fastsan_lead_confirm_email($fresh);
    } catch (\Throwable $e) {
        error_log('[AIB] fastsan-lead-pipeline: confirm-mejl fel lead ' . $id . ': ' . $e->getMessage());
    }

    return new WP_REST_Response(['status' => 'ok', 'lead_id' => $id], 200);
}

/* ---------- E-POST ---------- */
add_action('fastsan_lead_created', 'fastsan_lead_notify_email', 10, 1);

/** Mottagare for notiser. Filtret finns for testkorningar (kanon: daniel@fastsan.se). */
function fastsan_lead_notify_to(): string {
    $to = (string) apply_filters('fastsan_lead_notify_to', FASTSAN_LEAD_NOTIFY_EMAIL);
    return is_email($to) ? $to : FASTSAN_LEAD_NOTIFY_EMAIL;
}

/** §3: lankarna utfardas EN gang per mejl och anvands i bade HTML- och textdelen (samma exp/sig). */
function fastsan_lead_links(int $id): array {
    $status = [];
    foreach (fastsan_lead_action_statuses() as $st) {
        $status[$st] = ['label' => fastsan_lead_status_label($st), 'url' => fastsan_lead_action_url($id, $st)];
    }
    return ['status' => $status, 'confirm' => fastsan_lead_confirm_url($id)];
}

/** Ren-text-block (AltBody / klienter utan HTML). */
function fastsan_lead_links_text(array $links): string {
    $b = "\n--- MARKERA STATUS (ett tryck) ---\n";
    foreach ($links['status'] as $l) {
        $b .= sprintf("%-16s%s\n", $l['label'] . ':', $l['url']);
    }
    $b .= "\n--- BEKRÄFTELSE (skicka till kunden efter samtal) ---\n" . $links['confirm'] . "\n";
    return $b;
}

/** HTML-block: rubriken ar sjalva lanken (v0.3.0, agarord). Inline-CSS, stora tryckytor for mobil. */
function fastsan_lead_links_html(array $links): string {
    $btn = 'display:inline-block;margin:4px 6px 4px 0;padding:11px 16px;background:#1f5fbf;color:#ffffff;border-radius:6px;text-decoration:none;font-weight:600;font-size:15px;line-height:1.2';
    $h  = '<p style="margin:22px 0 6px;font-weight:700;font-size:14px;letter-spacing:.02em;color:#333">MARKERA STATUS (ett tryck)</p><p style="margin:0">';
    foreach ($links['status'] as $l) {
        $h .= '<a href="' . esc_url($l['url']) . '" style="' . $btn . '">' . esc_html($l['label']) . '</a>';
    }
    $h .= '</p>';
    $h .= '<p style="margin:22px 0 6px;font-weight:700;font-size:14px;letter-spacing:.02em;color:#333">BEKRÄFTELSE</p>'
        . '<p style="margin:0"><a href="' . esc_url($links['confirm']) . '" style="' . str_replace('#1f5fbf', '#2e7d32', $btn) . '">Bekräftelselänk till kunden</a>'
        . '<br><span style="font-size:12px;color:#666">Skicka den till kunden efter samtalet. Kunden fyller i fakturauppgifter, statusen blir Bokad.</span></p>';
    return $h;
}

/** Ren text -> HTML-stycke (radbrytningar bevaras, allt escapas). */
function fastsan_lead_text_to_html(string $text): string {
    // v0.4.1: Outlook ignorerar white-space:pre-wrap och slog ihop allt till ett stycke.
    // Varje rad blir nu en egen rad (<br>), upprepade blanksteg blir &nbsp; sa kolumnerna star kvar,
    // och telefonnumret blir en ring-lank (ett tryck i mobilen).
    $out = [];
    foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
        $e = esc_html($line);
        $e = preg_replace_callback('/ {2,}/', static function ($m) { return str_repeat('&nbsp;', strlen($m[0])); }, $e);
        if (preg_match('/^Telefon:\s+(\+?[0-9][0-9 ()\-]{5,})\s*$/u', $line, $m)) {
            $num = trim($m[1]);
            $tel = preg_replace('/[^0-9+]/', '', $num);
            $e = str_replace(esc_html($num), '<a href="tel:' . esc_attr($tel) . '" style="color:#1f5fbf;font-weight:700;text-decoration:none">' . esc_html($num) . '</a>', $e);
        }
        $out[] = $e === '' ? '&nbsp;' : $e;
    }
    return '<div style="font-family:Consolas,Menlo,ui-monospace,monospace;font-size:13px;line-height:1.5;color:#222">' . implode("<br>\n", $out) . '</div>';
}

function fastsan_lead_html_wrap(string $inner): string {
    return '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;padding:16px;background:#ffffff"><div style="max-width:640px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#222">'
        . $inner . '</div></body></html>';
}

/**
 * Skickar HTML + ren text (multipart/alternative via PHPMailer AltBody). Fungerar med WP Mail SMTP
 * (phpmailer_init firar dar ocksa). Hooken ar per anrop och tas bort direkt efter.
 */
function fastsan_lead_send_mail(string $to, string $subject, string $text, string $html, array $extra_headers = []): bool {
    $alt = static function ($phpmailer) use ($text) { $phpmailer->AltBody = $text; };
    add_action('phpmailer_init', $alt, 20);
    $headers = array_merge(['Content-Type: text/html; charset=UTF-8'], $extra_headers);
    try {
        $ok = (bool) wp_mail($to, $subject, fastsan_lead_html_wrap($html), $headers);
    } finally {
        remove_action('phpmailer_init', $alt, 20);
    }
    return $ok;
}

/** Detaljtext om leadet (utan lankar). */
/** v0.9.0: svarsalternativen pa "Hur hittade du oss?" (Johans val 2026-12-02 17:05). Nyckeln sparas, texten visas. */
function fastsan_lead_found_via_labels(): array {
    return [
        'webben'         => 'Sökte på webben',
        'ai'             => 'AI-tjänst (t.ex. ChatGPT eller Gemini)',
        'meta'           => 'Facebook eller Instagram',
        'rekommendation' => 'Rekommendation eller tips från någon',
        'tidigare_kund'  => 'Tidigare kund',
        'annat'          => 'Annat',
    ];
}

function fastsan_lead_found_via_text(array $lead): string {
    $k = (string) ($lead['found_via'] ?? '');
    $labels = fastsan_lead_found_via_labels();
    if ($k === '' || !isset($labels[$k])) return '(inget svar)';
    $t = $labels[$k];
    if ($k === 'annat' && !empty($lead['found_via_text'])) $t .= ': ' . $lead['found_via_text'];
    return $t;
}

function fastsan_lead_notify_details(array $lead): string {
    $is_fb = (($lead['source'] ?? '') === 'facebook');
    $body  = $is_fb ? "Ny förfrågan inkommen via Facebook-annons\n\n" : "Ny förfrågan inkommen via fastsan.se\n\n";
    $body .= sprintf("Lead-ID: #%d\n", $lead['id']);
    $body .= sprintf("Inkommen: %s\n", $lead['created_at']);
    $body .= sprintf("Status:   %s\n\n", fastsan_lead_status_label((string) ($lead['status'] ?? 'new')));
    $body .= "─────────────── KUND ───────────────\n";
    $body .= sprintf("Namn:           %s\n", $lead['name']);
    $body .= sprintf("E-post:         %s\n", !empty($lead['email']) ? $lead['email'] : '(ej angiven)');
    $body .= sprintf("Telefon:        %s\n", !empty($lead['phone']) ? $lead['phone'] : '(ej angiven)');
    $body .= sprintf("Föredrar:       %s\n", $lead['contact_preference']);
    $body .= "─────────────── UPPDRAG ────────────\n";
    $body .= sprintf("Objekttyp:      %s\n", $lead['object_type']);
    $body .= sprintf("Brådska:        %s\n", $lead['urgency']);
    $body .= sprintf("Källa:          %s\n", $is_fb ? 'Facebook (kampanj ' . ($lead['fb_campaign_id'] ?? '-') . ', annons ' . ($lead['fb_ad_id'] ?? '-') . ')' : $lead['source']);
    if (!$is_fb) $body .= sprintf("Hittade oss:    %s\n", fastsan_lead_found_via_text($lead));
    if (!empty($lead['message'])) {
        $body .= "\nMeddelande:\n" . $lead['message'] . "\n";
    }
    $body .= "\n─────────────── METADATA ───────────\n";
    $body .= sprintf("IP:             %s\n", (string) ($lead['ip_address'] ?? ''));
    $body .= sprintf("Referrer:       %s\n", !empty($lead['referer']) ? $lead['referer'] : '(direkt)');
    return $body;
}

/** Bakatkompatibel: ren-text-kropp inkl. lankblock (anvands av paminnelsen som textdel). */
function fastsan_lead_notify_body(array $lead, ?array $links = null): string {
    $links = $links ?? fastsan_lead_links((int) $lead['id']);
    return fastsan_lead_notify_details($lead) . fastsan_lead_links_text($links);
}

function fastsan_lead_notify_email($lead) {
    $site_name = get_bloginfo('name');
    $subject = sprintf('%s[%s] Ny förfrågan #%d — %s', (($lead['source'] ?? '') === 'facebook') ? '[Facebook] ' : '', $site_name, $lead['id'], $lead['name']);
    $links   = fastsan_lead_links((int) $lead['id']);
    $details = fastsan_lead_notify_details($lead);
    fastsan_lead_send_mail(
        fastsan_lead_notify_to(), $subject,
        $details . fastsan_lead_links_text($links),
        fastsan_lead_text_to_html($details) . fastsan_lead_links_html($links)
    );
}

/** §5: bekraftelsemejl. FORSTA raden ar Org-nr (Fortnox-appen hamtar namn+adress pa org-nr). */
function fastsan_lead_confirm_email(array $lead): void {
    $id = (int) $lead['id'];
    $priv = (($lead['customer_type'] ?? '') === 'private');
    if ($priv) {
        $subject = sprintf('Bokningsbekräftelse mottagen — #%d %s (privatperson)', $id, (string) ($lead['name'] ?? ''));
        $body  = sprintf("Personnummer:   %s\n", !empty($lead['personal_nr']) ? $lead['personal_nr'] : '(ej angivet)');
        $body .= "Kundtyp:        Privatperson\n";
        $body .= sprintf("Namn:           %s\n", (string) ($lead['name'] ?? ''));
        $body .= sprintf("Telefon:        %s\n", (string) ($lead['phone'] ?? ''));
        $body .= sprintf("E-post:         %s\n", (string) ($lead['email'] ?? ''));
        $body .= sprintf("Adress:         %s\n", (string) ($lead['invoice_address'] ?? ''));
        $body .= sprintf("Postnr/ort:     %s %s\n", (string) ($lead['invoice_postal'] ?? ''), (string) ($lead['invoice_city'] ?? ''));
        $body .= "                (adressen där provet tas och dit fakturan går)\n";
        $body .= sprintf("\nFörfrågan #%d, status nu: %s\n", $id, fastsan_lead_status_label((string) $lead['status']));
        if (!empty($lead['message'])) $body .= "\nMeddelande:\n" . $lead['message'] . "\n";
        $links = fastsan_lead_links($id);
        fastsan_lead_send_mail(fastsan_lead_notify_to(), $subject, $body . fastsan_lead_links_text($links), fastsan_lead_text_to_html($body) . fastsan_lead_links_html($links));
        return;
    }
    $subject = sprintf('Bokningsbekräftelse mottagen — #%d %s', $id, (string) ($lead['company'] ?? ''));
    $body  = (($lead['customer_type'] ?? '') === 'company') ? "Kundtyp:        Företag/förening\n" : '';
    $body .= sprintf("Org-nr: %s\n", !empty($lead['org_nr']) ? $lead['org_nr'] : '(ej angivet)');
    $body .= sprintf("Företag:        %s\n", (string) ($lead['company'] ?? ''));
    $body .= sprintf("Fakturaadress:  %s\n", (string) ($lead['invoice_address'] ?? ''));
    $body .= sprintf("Postnr/ort:     %s %s\n", (string) ($lead['invoice_postal'] ?? ''), (string) ($lead['invoice_city'] ?? ''));
    $body .= sprintf("Faktura-e-post: %s\n", (string) ($lead['invoice_email'] ?? ''));
    $body .= sprintf("Referens:       %s\n", (string) ($lead['reference'] ?? ''));
    $body .= sprintf("\nFörfrågan #%d — %s (%s, %s)\n", $id, (string) $lead['name'], (string) $lead['email'], (string) $lead['phone']);
    $body .= sprintf("Status nu:      %s\n", fastsan_lead_status_label((string) $lead['status']));
    if (!empty($lead['message'])) {
        $body .= "\nMeddelande:\n" . $lead['message'] . "\n";
    }
    $links = fastsan_lead_links($id);
    fastsan_lead_send_mail(
        fastsan_lead_notify_to(), $subject,
        $body . fastsan_lead_links_text($links),
        fastsan_lead_text_to_html($body) . fastsan_lead_links_html($links)
    );
}

/* ---------- CRON-PAMINNELSER (§4) ---------- */
add_action('init', static function () {
    if (!wp_next_scheduled(FASTSAN_LEAD_CRON_HOOK)) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', FASTSAN_LEAD_CRON_HOOK);
    }
}, 20);

add_action(FASTSAN_LEAD_CRON_HOOK, 'fastsan_lead_run_reminders');
add_action(FASTSAN_LEAD_CRON_HOOK, 'fastsan_lead_run_retention_cron', 20);

/* ---------- GALLRING (v0.8.0) ---------- */

/** Lagen som raknas som uppdrag. Alla andra lagen ar forfragningar som inte lett till uppdrag. */
function fastsan_lead_assignment_statuses(): array {
    return ['booked', 'won'];
}

function fastsan_lead_run_retention_cron(): void {
    try {
        fastsan_lead_run_retention();
    } catch (\Throwable $e) {
        error_log('[AIB] fastsan-lead-pipeline: gallringen foll: ' . $e->getMessage());
    }
}

/**
 * Gallrar enligt integritetspolicyn. $dry = true raderar inget och visar bara vilka id som skulle tas bort.
 * $table (hela tabellnamnet) finns for prov mot en kopia; utelamnad = den riktiga tabellen.
 * Returnerar ['requests' => [id...], 'assignments' => [id...], 'callback_log' => antal, 'dry' => bool].
 */
function fastsan_lead_run_retention(bool $dry = false, ?string $table = null): array {
    global $wpdb;
    $live = $wpdb->prefix . FASTSAN_LEAD_TABLE;
    if ($table === null) $table = $live;
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || strpos($table, $live) !== 0) {
        throw new \InvalidArgumentException('otillaten tabell');
    }

    $now   = (int) current_time('timestamp'); // samma klocka som created_at (current_time('mysql'))
    $cut_r = gmdate('Y-m-d H:i:s', strtotime('-' . FASTSAN_LEAD_RETENTION_REQUEST_YEARS . ' years', $now));
    $cut_a = gmdate('Y-m-d H:i:s', strtotime('-' . FASTSAN_LEAD_RETENTION_ASSIGNMENT_YEARS . ' years', $now));
    $in    = "'" . implode("','", array_map('esc_sql', fastsan_lead_assignment_statuses())) . "'";
    $last  = 'GREATEST(created_at, COALESCE(status_updated_at, created_at))';
    $limit = (int) FASTSAN_LEAD_RETENTION_BATCH;

    $out = ['dry' => $dry, 'table' => $table, 'cut_requests' => $cut_r, 'cut_assignments' => $cut_a];
    $rules = [
        'requests'    => $wpdb->prepare("status NOT IN ($in) AND $last < %s", $cut_r),
        'assignments' => $wpdb->prepare("status IN ($in) AND $last < %s", $cut_a),
    ];
    foreach ($rules as $key => $where) {
        $ids = array_map('intval', (array) $wpdb->get_col("SELECT id FROM $table WHERE $where ORDER BY id LIMIT $limit"));
        if (!$dry && $ids) {
            $wpdb->query("DELETE FROM $table WHERE id IN (" . implode(',', $ids) . ") AND $where");
        }
        $out[$key] = $ids;
    }

    // Uppringningsloggen (namn + telefon) i wp_option: poster aldre an 2 ar tas bort. Bara mot den riktiga tabellen.
    $out['callback_log'] = 0;
    if ($table === $live) {
        $log = get_option('fastsan_callback_log', []);
        if (is_array($log) && $log) {
            $keep = array_values(array_filter($log, static function ($row) use ($cut_r) {
                return is_array($row) && isset($row['time']) && (string) $row['time'] >= $cut_r;
            }));
            $out['callback_log'] = count($log) - count($keep);
            if (!$dry && $out['callback_log'] > 0) update_option('fastsan_callback_log', $keep, false);
        }
    }

    if (!$dry && $table === $live) {
        update_option('fastsan_lead_retention_last', [
            'tid' => current_time('mysql'),
            'forfragningar' => count($out['requests']),
            'uppdrag' => count($out['assignments']),
            'uppringningslogg' => $out['callback_log'],
        ], false);
        if ($out['requests'] || $out['assignments'] || $out['callback_log']) {
            error_log(sprintf('[AIB] fastsan-lead-pipeline: gallrat %d forfragningar, %d uppdragsrader, %d loggposter',
                count($out['requests']), count($out['assignments']), $out['callback_log']));
        }
    }
    return $out;
}

/** Korbar aven direkt via do_action(FASTSAN_LEAD_CRON_HOOK). Returnerar antal skickade paminnelser. */
function fastsan_lead_run_reminders(): int {
    global $wpdb;
    $table = $wpdb->prefix . FASTSAN_LEAD_TABLE;
    $thresholds = fastsan_lead_reminder_thresholds();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table WHERE status IN ('new','contacted','quoted','booked') AND reminder_count < %d AND status_updated_at IS NOT NULL ORDER BY id ASC",
        FASTSAN_LEAD_REMINDER_MAX
    ), ARRAY_A);
    if (!is_array($rows)) return 0;

    $now  = current_time('timestamp');
    $sent = 0;
    foreach ($rows as $lead) {
        try {
            $n = (int) $lead['reminder_count'];
            if (!isset($thresholds[$n])) continue;
            $since = strtotime((string) $lead['status_updated_at']);
            if ($since === false) continue;
            $days = (int) floor(($now - $since) / DAY_IN_SECONDS);
            if ($days < $thresholds[$n]) continue;

            $step  = $n + 1;
            $label = fastsan_lead_status_label((string) $lead['status']);
            $subject = sprintf('[Påminnelse %d/%d] Förfrågan #%d — %s står som %s sedan %d dagar',
                $step, FASTSAN_LEAD_REMINDER_MAX, (int) $lead['id'], (string) $lead['name'], $label, $days);
            $headers = [];
            if ($step >= FASTSAN_LEAD_REMINDER_MAX) {
                $headers[] = 'Cc: ' . FASTSAN_LEAD_ESCALATION_EMAIL;
            }
            $intro = sprintf("Påminnelse %d/%d: förfrågan #%d står som %s sedan %d dagar.\nMarkera aktuell status med ett tryck längst ner.\n\n",
                $step, FASTSAN_LEAD_REMINDER_MAX, (int) $lead['id'], $label, $days);
            $links   = fastsan_lead_links((int) $lead['id']);
            $details = $intro . fastsan_lead_notify_details($lead);
            fastsan_lead_send_mail(
                fastsan_lead_notify_to(), $subject,
                $details . fastsan_lead_links_text($links),
                fastsan_lead_text_to_html($details) . fastsan_lead_links_html($links),
                $headers
            );

            $wpdb->update($table, ['reminder_count' => $step], ['id' => (int) $lead['id']], ['%d'], ['%d']);
            $sent++;
            error_log(sprintf('[AIB] fastsan-lead-pipeline: paminnelse %d/%d lead #%d (%s, %d dagar)', $step, FASTSAN_LEAD_REMINDER_MAX, (int) $lead['id'], $lead['status'], $days));
        } catch (\Throwable $e) {
            error_log('[AIB] fastsan-lead-pipeline: paminnelse fel lead ' . (int) ($lead['id'] ?? 0) . ': ' . $e->getMessage());
        }
    }
    return $sent;
}

/* ---------- CAPI (parkerad) ----------
 * Kroken do_action('fastsan_lead_status_changed', $id, $old, $new) ar den framtida
 * Meta CAPI-ingangen. Inget anrop byggs i v0.2 (agarbeslut, RELA-C-1220).
 * Skiss v1.1: add_action('fastsan_lead_status_changed', fn($id,$old,$new) => ...);
 *   POST https://graph.facebook.com/v18.0/{PIXEL_ID}/events, em = sha256(lower(email)),
 *   ph = sha256(E.164), event Lead/Purchase, action_source website/system_generated.
 * ---------- /CAPI ---------- */
