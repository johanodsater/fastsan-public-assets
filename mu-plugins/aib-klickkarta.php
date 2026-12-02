<?php
/**
 * Plugin Name: AIB Klickkarta (Fastsans egen klickkarta)
 * Description: Sparar klick och hur långt besökaren rullade i en egen tabell i sajtens databas, och ritar dem ovanpå sidan i Verktyg → Klickkarta. Inga kakor, inget besökar-id, inget sparat i webbläsaren och ingen IP-adress sparas. Mäter alla besökare utan samtycke (Johans beslut B1 A, 2026-11-26). Klick från Johans och kontorets adresser (samma som IP-regeln i Taggstyrning) sparas inte; adressen används bara i jämförelsen. Gallring efter 24 månader. Spärr: skriptet laddas bara när wp_option aib_klickkarta_live är 1, eller med provnyckeln i adressen (?aib_klickprov=<nyckel>, visas i Verktyg → Klickkarta). Provklick märks prov=1 och gallras efter 30 dagar. Stängs av med konstanten AIB_KLICKKARTA_AV eller genom att filen tas bort; tabellen ligger kvar.
 * Version: 1.1.0
 *
 * v1.1.0 (B, 2026-12-02, ägarorder Johan 16:41 "kör", plan claude/Fastsan_Samtycke_Rakning_Plan_2026-12-02.md, besluten
 *   B1 inbyggt, B2 nej, B3 ja): räknar valen i kakrutan utan kakor. Typ v = rutan visad (en gång per sidvisning utan sparat
 *   val). Typ c = ett val: elem = knapp (acceptera-alla, avvisa-alla, spara-val), text = kategorierna med ja utom nödvändiga,
 *   sektion = forsta-ruta, forsta-installningar eller andring. Samma spärrar som klicken. Rutan "Samtycke i kakrutan" i
 *   Verktyg → Klickkarta. Kartan och listorna läser bara typ k och r och påverkas inte.
 * v1.0.2 (B, 2026-11-26, ägarorder Johan 12:09 "kör 1.0.2", efter skärmbilden av visningen 12:04): större prickar på kartan,
 *   och klick som ligger inom 16 px från varandra ritas som en prick med antalet. En länk utan id och klass namnges efter
 *   adressen ("a → /tjanster/") i stället för bara "a".
 * v1.0.1 (B, 2026-11-26, provkörningen 4d): klick i kakrutan sparas inte (rutan ligger över sidan, så punkten hamnade på fel
 *   ställe; 18 av 18 provklick träffade rutan eller dess spärr). Klick på fasta delar (position fixed eller sticky, till exempel
 *   kontaktraden) märks fast=1 och räknas i listorna men ritas inte på kartan, eftersom deras läge på sidan beror på rullningen.
 * v1.0.0 (B, 2026-11-26, ägarorder Johan 11:07 "kör 4"): mätplanen P4 (claude/Fastsan_Matning_Plan_2026-11-25.md),
 *   besluten B1 A (alla besökare), B2 A (visning i WP-admin), B3 24 månader, B4 nej.
 * Author: Ai Brick AB
 */

if (!defined('ABSPATH')) return;
if (defined('AIB_KLICKKARTA_LOADED')) return;
define('AIB_KLICKKARTA_LOADED', '1.1.0');

const AIB_KLICKKARTA_TABELL = 'aib_klick';
const AIB_KLICKKARTA_DB = '2';
const AIB_KLICKKARTA_MANADER = 24;
const AIB_KLICKKARTA_PROV_DAGAR = 30;
const AIB_KLICKKARTA_CRON = 'aib_klickkarta_gallra';
const AIB_KLICKKARTA_TAK_PER_MINUT = 3000;

function aib_klickkarta_av() {
    return defined('AIB_KLICKKARTA_AV') && AIB_KLICKKARTA_AV;
}

function aib_klickkarta_tabell() {
    global $wpdb;
    return $wpdb->prefix . AIB_KLICKKARTA_TABELL;
}

function aib_klickkarta_live() {
    return (string) get_option('aib_klickkarta_live', '0') === '1';
}

/** Provnyckeln: 32 tecken ur HMAC-SHA256(aib_deployer_secret, "fs-klickkarta"). Tom utan hemlighet = provläget av. */
function aib_klickkarta_provnyckel() {
    $s = (string) get_option('aib_deployer_secret', '');
    return strlen($s) >= 32 ? substr(hash_hmac('sha256', 'fs-klickkarta', $s), 0, 32) : '';
}

function aib_klickkarta_ar_prov($nyckel) {
    $n = aib_klickkarta_provnyckel();
    return $n !== '' && is_string($nyckel) && hash_equals($n, $nyckel);
}

/** Samma adresser som IP-regeln "Johan och DT" i Taggstyrning (version 2, 2026-11-26). */
function aib_klickkarta_interna_natverk() {
    return (array) apply_filters('aib_klickkarta_interna_natverk', [
        '176.10.159.49/32',
        '217.31.160.174/32',
        '2001:9b1:4012:9401::/64',
    ]);
}

function aib_klickkarta_ip_i_natet($ip, $cidr) {
    $delar = explode('/', (string) $cidr, 2);
    $a = @inet_pton((string) $ip);
    $b = @inet_pton($delar[0]);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bitar = isset($delar[1]) ? max(0, min(strlen($a) * 8, (int) $delar[1])) : strlen($a) * 8;
    $hela = intdiv($bitar, 8);
    $rest = $bitar % 8;
    if ($hela > 0 && substr($a, 0, $hela) !== substr($b, 0, $hela)) return false;
    if ($rest > 0) {
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        if ((ord($a[$hela]) & $mask) !== (ord($b[$hela]) & $mask)) return false;
    }
    return true;
}

function aib_klickkarta_ar_intern($ip) {
    foreach (aib_klickkarta_interna_natverk() as $n) {
        if (aib_klickkarta_ip_i_natet($ip, $n)) return true;
    }
    return false;
}

/* ---------- Tabellen ---------- */

function aib_klickkarta_skapa_tabell() {
    global $wpdb;
    $t = aib_klickkarta_tabell();
    $charset = $wpdb->get_charset_collate();
    // dbDelta: exakt två blanksteg efter PRIMARY KEY.
    $sql = "CREATE TABLE $t (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        tid DATETIME NOT NULL,
        typ CHAR(1) NOT NULL DEFAULT 'k',
        sida VARCHAR(191) NOT NULL DEFAULT '/',
        bredd SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        x SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        y INT UNSIGNED NOT NULL DEFAULT 0,
        yf SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        sidhojd INT UNSIGNED NOT NULL DEFAULT 0,
        elem VARCHAR(100) NOT NULL DEFAULT '',
        text VARCHAR(100) NOT NULL DEFAULT '',
        sektion VARCHAR(40) NOT NULL DEFAULT '',
        dod TINYINT(1) NOT NULL DEFAULT 0,
        fast TINYINT(1) NOT NULL DEFAULT 0,
        prov TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY  (id),
        KEY sida_tid (sida, tid),
        KEY tid (tid)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('aib_klickkarta_db', AIB_KLICKKARTA_DB, true);
}

add_action('init', static function () {
    if (aib_klickkarta_av()) return;
    if ((string) get_option('aib_klickkarta_db', '') !== AIB_KLICKKARTA_DB) aib_klickkarta_skapa_tabell();
    if (!wp_next_scheduled(AIB_KLICKKARTA_CRON)) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', AIB_KLICKKARTA_CRON);
}, 5);

/* ---------- Gallring ---------- */

add_action(AIB_KLICKKARTA_CRON, static function () {
    global $wpdb;
    $t = aib_klickkarta_tabell();
    $a = (int) $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE tid < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d MONTH)", AIB_KLICKKARTA_MANADER));
    $b = (int) $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE prov = 1 AND tid < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)", AIB_KLICKKARTA_PROV_DAGAR));
    if ($a + $b > 0) error_log('[AIB] klickkarta gallring: ' . $a . ' gamla, ' . $b . ' prov');
});

/* ---------- Mottagaren: POST /?aib_klick=1 ---------- */

function aib_klickkarta_svara($kod, $data = null) {
    status_header($kod);
    nocache_headers();
    if ($data !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo wp_json_encode($data);
    }
    exit;
}

function aib_klickkarta_samma_vard() {
    $hem = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
    $hem = preg_replace('/^www\./', '', $hem);
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        if (empty($_SERVER[$h])) continue;
        $v = strtolower((string) wp_parse_url(wp_unslash($_SERVER[$h]), PHP_URL_HOST));
        return preg_replace('/^www\./', '', $v) === $hem;
    }
    return false;
}

function aib_klickkarta_str($v, $max) {
    $v = is_scalar($v) ? (string) $v : '';
    $v = sanitize_text_field($v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
}

function aib_klickkarta_int($v, $min, $max) {
    $v = is_numeric($v) ? (int) round((float) $v) : $min;
    return max($min, min($max, $v));
}

add_action('init', static function () {
    if (!isset($_GET['aib_klick'])) return;
    if (aib_klickkarta_av()) aib_klickkarta_svara(204);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') aib_klickkarta_svara(405);
    if (!aib_klickkarta_samma_vard()) aib_klickkarta_svara(403);
    $ra = file_get_contents('php://input', false, null, 0, 16385);
    if (!is_string($ra) || $ra === '' || strlen($ra) > 16384) aib_klickkarta_svara(413);
    $d = json_decode($ra, true);
    if (!is_array($d) || (int) ($d['v'] ?? 0) !== 1) aib_klickkarta_svara(400);

    $prov = aib_klickkarta_ar_prov($d['p'] ?? '');
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $intern = aib_klickkarta_ar_intern($ip);
    if (!$prov && (!aib_klickkarta_live() || $intern)) aib_klickkarta_svara(204);

    $nyckel = 'aib_klick_min_' . gmdate('YmdHi');
    $antal = (int) get_transient($nyckel);
    if ($antal > AIB_KLICKKARTA_TAK_PER_MINUT) aib_klickkarta_svara(429);

    $sida = (string) wp_parse_url('/' . ltrim(aib_klickkarta_str($d['s'] ?? '/', 191), '/'), PHP_URL_PATH);
    if ($sida === '') $sida = '/';
    $bredd = aib_klickkarta_int($d['w'] ?? 0, 0, 10000);
    $sidhojd = aib_klickkarta_int($d['dh'] ?? 0, 0, 1000000);
    $tid = gmdate('Y-m-d H:i:s');
    $rader = [];

    $klick = isset($d['k']) && is_array($d['k']) ? array_slice($d['k'], 0, 50) : [];
    foreach ($klick as $k) {
        if (!is_array($k) || count($k) < 7) continue;
        $rader[] = ['k', aib_klickkarta_int($k[0], 0, 10000), aib_klickkarta_int($k[1], 0, 1000000), aib_klickkarta_int($k[2], 0, 10000),
            aib_klickkarta_str($k[3], 100), aib_klickkarta_str($k[4], 100), aib_klickkarta_str($k[5], 40), empty($k[6]) ? 0 : 1, empty($k[7]) ? 0 : 1];
    }
    if (isset($d['r'])) {
        $rf = aib_klickkarta_int($d['r'], 0, 10000);
        $rader[] = ['r', 0, (int) round($rf / 10000 * $sidhojd), $rf, '', '', '', 0, 0];
    }
    if (!empty($d['sv'])) {
        $rader[] = ['v', 0, 0, 0, '', '', '', 0, 0];
    }
    if (isset($d['sc']) && is_array($d['sc']) && count($d['sc']) >= 3) {
        $knapp = is_scalar($d['sc'][0]) ? (string) $d['sc'][0] : '';
        $del = is_scalar($d['sc'][2]) ? (string) $d['sc'][2] : '';
        $kat = array_values(array_intersect(['functional', 'analytics', 'performance', 'advertisement'], explode(',', is_scalar($d['sc'][1]) ? (string) $d['sc'][1] : '')));
        if (in_array($knapp, ['acceptera-alla', 'avvisa-alla', 'spara-val'], true) && in_array($del, ['forsta-ruta', 'forsta-installningar', 'andring'], true)) {
            $rader[] = ['c', 0, 0, 0, $knapp, implode(',', $kat), $del, 0, 0];
        }
    }
    if (!$rader) aib_klickkarta_svara($prov ? 200 : 204, $prov ? ['ok' => true, 'sparade' => 0, 'intern' => $intern] : null);

    global $wpdb;
    $t = aib_klickkarta_tabell();
    $varden = [];
    $plats = [];
    foreach ($rader as $r) {
        $plats[] = '(%s,%s,%s,%d,%d,%d,%d,%d,%s,%s,%s,%d,%d,%d)';
        array_push($varden, $tid, $r[0], $sida, $bredd, $r[1], $r[2], $r[3], $sidhojd, $r[4], $r[5], $r[6], $r[7], $r[8], $prov ? 1 : 0);
    }
    $sql = "INSERT INTO $t (tid,typ,sida,bredd,x,y,yf,sidhojd,elem,text,sektion,dod,fast,prov) VALUES " . implode(',', $plats);
    $ok = $wpdb->query($wpdb->prepare($sql, $varden));
    set_transient($nyckel, $antal + count($rader), 120);
    if ($prov) aib_klickkarta_svara(200, ['ok' => $ok !== false, 'sparade' => (int) $ok, 'intern' => $intern]);
    aib_klickkarta_svara(204);
}, 1);

/* ---------- Skriptet i sidan ---------- */

add_action('wp_footer', static function () {
    if (aib_klickkarta_av()) return;
    if (is_admin() || is_user_logged_in() || is_feed() || is_preview()) return;
    $prov = isset($_GET['aib_klickprov']) && aib_klickkarta_ar_prov(wp_unslash($_GET['aib_klickprov']));
    if (!$prov && !aib_klickkarta_live()) return;
    $p = $prov ? aib_klickkarta_provnyckel() : '';
    ?>
<!-- AIB Klickkarta 1.1.0 / inga kakor, inget besökar-id -->
<script>
(function(){
var U=<?php echo wp_json_encode(home_url('/?aib_klick=1')); ?>,P=<?php echo wp_json_encode($p); ?>,q=[],maxr=0,klar=false;
function rensa(s){return String(s||'').replace(/\s+/g,' ').replace(/[^\s@]+@[^\s@]+\.[a-z]{2,}/gi,'[e-post]').replace(/\+?\d[\d\s().-]{5,}\d/g,'[nummer]').trim().slice(0,60);}
function klass(el){return (el.getAttribute&&el.getAttribute('class'))||'';}
function del(el){
if(el.closest('#fsStickyBar'))return 'kontaktrad';
if(el.closest('.fs-cb-overlay'))return 'uppringning';
if(el.closest('.fs-akut-strip'))return 'akutrad';
if(el.closest('header,.fs-header'))return 'sidhuvud';
if(el.closest('footer'))return 'sidfot';
var h=el.closest('.fs-hem');if(h){var m=klass(h).match(/fs-hem-([a-z0-9]+)/);if(m)return 'hem-'+m[1];}
var huvud=el.closest('main')||document.body,c=el;
while(c.parentElement&&c.parentElement!==huvud&&!/(^|\s)(entry-content|wp-block-post-content)(\s|$)/.test(klass(c.parentElement)))c=c.parentElement;
if(c.id)return c.id.slice(0,40);
var i=1,s=c;while((s=s.previousElementSibling))i++;
return 'block-'+i;
}
function adress(h){try{var u=new URL(h,location.href);return u.host===location.host?u.pathname+u.hash:u.host+u.pathname;}catch(e){return '';}}
function besk(el){var t=el.tagName.toLowerCase();if(el.id)return (t+'#'+el.id).slice(0,100);var c=klass(el).trim().split(/\s+/).filter(function(x){return x&&!/^(is-|has-|wp-container|wp-elements)/.test(x);})[0];if(c)return (t+'.'+c).slice(0,100);var h=t==='a'?el.getAttribute('href')||'':'';if(h&&!/^(tel|mailto):/i.test(h))return ('a \u2192 '+adress(h)).slice(0,100);return t;}
function mal(el){return el.closest('a[href],button,input,select,textarea,label,summary,[role="button"],[role="link"],[onclick],[tabindex]:not([tabindex="-1"])');}
function fast(el){for(var i=0;el&&el!==document.body&&i<12;i++,el=el.parentElement){var p=getComputedStyle(el).position;if(p==='fixed'||p==='sticky')return 1;}return 0;}
function dok(){var d=document.documentElement,b=document.body;return {w:Math.max(d.scrollWidth,b?b.scrollWidth:0,1),h:Math.max(d.scrollHeight,b?b.scrollHeight:0,1)};}
function skicka(slut){
var m=dok(),data={v:1,s:location.pathname.slice(0,191),w:window.innerWidth,dh:m.h,p:P,k:q.splice(0,50)};
if(slut&&!klar){data.r=Math.min(10000,Math.round(maxr/m.h*10000));klar=true;}
if(!data.k.length&&data.r===undefined)return;
var b=JSON.stringify(data),ok=false;
try{ok=!!(navigator.sendBeacon&&navigator.sendBeacon(U,new Blob([b],{type:'text/plain'})));}catch(e){}
if(!ok){try{fetch(U,{method:'POST',body:b,keepalive:true,credentials:'same-origin',headers:{'Content-Type':'text/plain'}});}catch(e){}}
if(q.length)skicka(false);
}
function rull(){var r=(window.scrollY||window.pageYOffset||0)+window.innerHeight;if(r>maxr)maxr=r;}
rull();addEventListener('scroll',rull,{passive:true});
document.addEventListener('click',function(e){
var t=e.target;if(!t||!t.closest||t.closest('#wpadminbar,[class^="cky-"],[class*=" cky-"]'))return;
if(e.detail===0&&e.clientX===0&&e.clientY===0)return;
var m=dok(),el=mal(t),vis=el||t;
var x=Math.round(e.pageX/m.w*10000);if(!(x>=0))return;
var txt=/^(INPUT|TEXTAREA|SELECT)$/.test(vis.tagName)||(!el&&vis.children.length)?'':rensa(vis.innerText||vis.textContent);
q.push([Math.min(10000,x),Math.round(e.pageY),Math.min(10000,Math.round(e.pageY/m.h*10000)),besk(vis),txt,del(vis),el?0:1,fast(vis)]);
if(q.length>=20)skicka(false);
},true);
function skickaS(x){var m=dok(),data={v:1,s:location.pathname.slice(0,191),w:window.innerWidth,dh:m.h,p:P};for(var k in x)data[k]=x[k];var b=JSON.stringify(data),ok=false;try{ok=!!(navigator.sendBeacon&&navigator.sendBeacon(U,new Blob([b],{type:'text/plain'})));}catch(e){}if(!ok){try{fetch(U,{method:'POST',body:b,keepalive:true,credentials:'same-origin',headers:{'Content-Type':'text/plain'}});}catch(e){}}}
var visad=false,valt=false,senast=null;
document.addEventListener('click',function(e){var b=e.target&&e.target.closest?e.target.closest('.cky-btn'):null;if(!b)return;var c=String(b.className||'');var kn=/cky-btn-accept/.test(c)?'acceptera-alla':/cky-btn-reject/.test(c)?'avvisa-alla':/cky-btn-preferences/.test(c)?'spara-val':'';if(kn)senast={k:kn,d:b.closest('.cky-modal')?'installningar':'ruta',t:Date.now()};},true);
document.addEventListener('cookieyes_consent_update',function(e){if(!senast||Date.now()-senast.t>5000)return;var a=(e.detail&&e.detail.accepted)||[];var del=(visad&&!valt)?'forsta-'+senast.d:'andring';valt=true;skickaS({sc:[senast.k,a.filter(function(x){return x!=='necessary';}).join(','),del]});senast=null;});
(function vis(n){var c=document.querySelector('.cky-consent-container');if(c&&!c.classList.contains('cky-hide')){visad=true;skickaS({sv:1});return;}if(n<20)setTimeout(function(){vis(n+1);},300);})(0);
addEventListener('pagehide',function(){skicka(true);});
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')skicka(true);});
})();
</script>
    <?php
}, 30);

/* ---------- Visningen: Verktyg → Klickkarta ---------- */

add_action('init', static function () {
    if (isset($_GET['aib_klickvy']) && is_user_logged_in()) add_filter('show_admin_bar', '__return_false');
}, 20);

add_action('admin_menu', static function () {
    if (aib_klickkarta_av()) return;
    add_management_page('Klickkarta', 'Klickkarta', 'manage_options', 'aib-klickkarta', 'aib_klickkarta_visning');
});

add_action('admin_post_aib_klickkarta_tom_prov', static function () {
    if (!current_user_can('manage_options')) wp_die('Nekad', 403);
    check_admin_referer('aib_klickkarta_tom_prov');
    global $wpdb;
    $n = (int) $wpdb->query('DELETE FROM ' . aib_klickkarta_tabell() . ' WHERE prov = 1');
    wp_safe_redirect(add_query_arg(['page' => 'aib-klickkarta', 'tomt' => $n], admin_url('tools.php')));
    exit;
});

function aib_klickkarta_klasser() {
    return [
        'mobil' => ['Mobil (under 768 px)', 0, 767, 390],
        'surfplatta' => ['Surfplatta (768–1199 px)', 768, 1199, 820],
        'dator' => ['Dator (1200 px och bredare)', 1200, 10000, 1400],
    ];
}

function aib_klickkarta_visning() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $t = aib_klickkarta_tabell();
    $klasser = aib_klickkarta_klasser();
    $klass = isset($_GET['klass'], $klasser[$_GET['klass']]) ? sanitize_key($_GET['klass']) : 'dator';
    $dagar = isset($_GET['dagar']) ? max(1, min(730, (int) $_GET['dagar'])) : 30;
    $medprov = !empty($_GET['prov']);
    $provvillkor = $medprov ? '1=1' : 'prov = 0';
    [$knamn, $bmin, $bmax, $vybredd] = $klasser[$klass];

    $sidor = $wpdb->get_results($wpdb->prepare(
        "SELECT sida, SUM(typ='k') AS klick, SUM(typ='r') AS visningar FROM $t WHERE tid >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) AND $provvillkor GROUP BY sida ORDER BY klick DESC LIMIT 100",
        $dagar), ARRAY_A);
    $sida = isset($_GET['sida']) ? (string) wp_unslash($_GET['sida']) : ($sidor[0]['sida'] ?? '/');
    $sida = '/' . ltrim(sanitize_text_field($sida), '/');

    $bas = $wpdb->prepare("FROM $t WHERE sida = %s AND bredd BETWEEN %d AND %d AND tid >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) AND $provvillkor",
        $sida, $bmin, $bmax, $dagar);
    $klick = $wpdb->get_results("SELECT x, yf, dod $bas AND typ = 'k' AND fast = 0 ORDER BY id DESC LIMIT 5000", ARRAY_N);
    $fasta = (int) $wpdb->get_var("SELECT COUNT(*) $bas AND typ = 'k' AND fast = 1");
    $element = $wpdb->get_results("SELECT elem, text, sektion, COUNT(*) AS n, SUM(dod) AS doda $bas AND typ = 'k' GROUP BY elem, text, sektion ORDER BY n DESC LIMIT 25", ARRAY_A);
    $sektioner = $wpdb->get_results("SELECT sektion, COUNT(*) AS n, SUM(dod) AS doda $bas AND typ = 'k' GROUP BY sektion ORDER BY n DESC LIMIT 25", ARRAY_A);
    $rull = $wpdb->get_col("SELECT yf $bas AND typ = 'r' LIMIT 20000");
    $visningar = count($rull);
    $totalt = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t");
    $provnyckel = aib_klickkarta_provnyckel();
    $samtycke = (array) $wpdb->get_row($wpdb->prepare(
        "SELECT SUM(typ='v') AS visad, SUM(typ='c' AND sektion LIKE 'forsta%%') AS forsta, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='acceptera-alla') AS acc, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='avvisa-alla') AS avv, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='spara-val') AS eget, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='spara-val' AND FIND_IN_SET('analytics', text) > 0) AS eget_analys, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='spara-val' AND FIND_IN_SET('advertisement', text) > 0) AS eget_mark, SUM(typ='c' AND sektion LIKE 'forsta%%' AND FIND_IN_SET('analytics', text) > 0) AS analys_ja, SUM(typ='c' AND sektion LIKE 'forsta%%' AND FIND_IN_SET('advertisement', text) > 0) AS mark_ja, SUM(typ='c' AND sektion = 'andring') AS andring FROM $t WHERE typ IN ('v','c') AND tid >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) AND $provvillkor",
        $dagar), ARRAY_A);
    $samtycke = array_map('intval', $samtycke);
    foreach (['visad', 'forsta', 'acc', 'avv', 'eget', 'eget_analys', 'eget_mark', 'analys_ja', 'mark_ja', 'andring'] as $f) {
        if (!isset($samtycke[$f])) $samtycke[$f] = 0;
    }
    $lamnade = max(0, $samtycke['visad'] - $samtycke['forsta']);
    $veckor = $wpdb->get_results($wpdb->prepare(
        "SELECT YEARWEEK(tid, 3) AS vecka, MIN(DATE(tid)) AS fran, SUM(typ='v') AS visad, SUM(typ='c' AND sektion LIKE 'forsta%%') AS forsta, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='acceptera-alla') AS acc, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='avvisa-alla') AS avv, SUM(typ='c' AND sektion LIKE 'forsta%%' AND elem='spara-val') AS eget, SUM(typ='c' AND sektion LIKE 'forsta%%' AND FIND_IN_SET('analytics', text) > 0) AS analys_ja FROM $t WHERE typ IN ('v','c') AND tid >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY) AND $provvillkor GROUP BY vecka ORDER BY vecka DESC LIMIT 12",
        $dagar), ARRAY_A);

    $djup = [];
    foreach ([25, 50, 75, 100] as $p) {
        $n = 0;
        foreach ($rull as $r) if ((int) $r >= $p * 100 - 50) $n++;
        $djup[$p] = $visningar ? round($n / $visningar * 100) : 0;
    }

    $url = function ($andra) use ($klass, $dagar, $medprov, $sida) {
        return esc_url(add_query_arg(array_merge(['page' => 'aib-klickkarta', 'klass' => $klass, 'dagar' => $dagar, 'prov' => $medprov ? 1 : null, 'sida' => $sida], $andra), admin_url('tools.php')));
    };
    ?>
    <div class="wrap aib-kk">
      <h1>Klickkarta</h1>
      <p>
        Läge: <strong><?php echo aib_klickkarta_live() ? 'live – alla besökare mäts' : 'spärr – bara provklick'; ?></strong>.
        Inga kakor, inget besökar-id och ingen IP-adress sparas. Klick från Johans och kontorets adresser sparas inte.
        Klicken gallras efter <?php echo (int) AIB_KLICKKARTA_MANADER; ?> månader, provklick efter <?php echo (int) AIB_KLICKKARTA_PROV_DAGAR; ?> dagar.
        Rader i tabellen: <?php echo (int) $totalt; ?>.
        <?php if (isset($_GET['tomt'])) echo ' Provklick borttagna: ' . (int) $_GET['tomt'] . '.'; ?>
      </p>
      <form method="get" class="aib-kk-val">
        <input type="hidden" name="page" value="aib-klickkarta">
        <label>Sida <select name="sida">
          <?php if (!$sidor) echo '<option value="/">/ (inga klick än)</option>'; foreach ($sidor as $s): ?>
            <option value="<?php echo esc_attr($s['sida']); ?>" <?php selected($s['sida'], $sida); ?>><?php echo esc_html($s['sida'] . ' – ' . (int) $s['klick'] . ' klick, ' . (int) $s['visningar'] . ' visningar'); ?></option>
          <?php endforeach; ?>
        </select></label>
        <label>Bredd <select name="klass">
          <?php foreach ($klasser as $k => $v): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($k, $klass); ?>><?php echo esc_html($v[0]); ?></option><?php endforeach; ?>
        </select></label>
        <label>Period <select name="dagar">
          <?php foreach ([7 => '7 dagar', 30 => '30 dagar', 90 => '90 dagar', 365 => '12 månader', 730 => '24 månader'] as $k => $v): ?><option value="<?php echo (int) $k; ?>" <?php selected($k, $dagar); ?>><?php echo esc_html($v); ?></option><?php endforeach; ?>
        </select></label>
        <label><input type="checkbox" name="prov" value="1" <?php checked($medprov); ?>> Visa provklick</label>
        <button class="button button-primary">Visa</button>
      </form>

      <h2>Samtycke i kakrutan</h2>
      <p class="description">Räknas utan kakor och utan besökar-id, med samma spärrar som klicken. Rutan visad = sidvisningar där rutan visades utan sparat val. Valen är det första valet i den sidvisningen. Lämnade utan val = rutan visad minus första val; spärren gör att sidan inte går att använda utan val. Sökrobotar som kör sidans skript kan räknas som visad och hamna där. Ändrade val senare, via knappen som öppnar valet igen: <?php echo (int) $samtycke['andring']; ?>.</p>
      <div class="aib-kk-siffror">
        <div>Rutan visad: <b><?php echo (int) $samtycke['visad']; ?></b></div>
        <div>Acceptera alla: <b><?php echo (int) $samtycke['acc']; ?></b></div>
        <div>Avvisa alla: <b><?php echo (int) $samtycke['avv']; ?></b></div>
        <div>Eget val: <b><?php echo (int) $samtycke['eget']; ?></b> (Analys ja <?php echo (int) $samtycke['eget_analys']; ?>, Marknadsföring ja <?php echo (int) $samtycke['eget_mark']; ?>)</div>
        <div>Lämnade utan val: <b><?php echo (int) $lamnade; ?></b></div>
        <div>Ja till Analys: <b><?php echo (int) $samtycke['analys_ja']; ?></b> av <?php echo (int) $samtycke['visad']; ?></div>
        <div>Ja till Marknadsföring: <b><?php echo (int) $samtycke['mark_ja']; ?></b> av <?php echo (int) $samtycke['visad']; ?></div>
      </div>
      <?php if ($veckor): ?>
      <table class="widefat striped aib-kk-veckor"><thead><tr><th>Vecka</th><th>Från</th><th>Visad</th><th>Acceptera alla</th><th>Avvisa alla</th><th>Eget val</th><th>Lämnade utan val</th><th>Ja till Analys</th></tr></thead><tbody>
      <?php foreach ($veckor as $v): ?>
        <tr><td><?php echo esc_html(substr((string) $v['vecka'], 4)); ?></td><td><?php echo esc_html($v['fran']); ?></td><td><?php echo (int) $v['visad']; ?></td><td><?php echo (int) $v['acc']; ?></td><td><?php echo (int) $v['avv']; ?></td><td><?php echo (int) $v['eget']; ?></td><td><?php echo max(0, (int) $v['visad'] - (int) $v['forsta']); ?></td><td><?php echo (int) $v['analys_ja']; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
      <h2>Klick och rullning</h2>
      <div class="aib-kk-siffror">
        <div><b><?php echo count($klick); ?></b> klick på kartan</div>
        <div><b><?php echo (int) $fasta; ?></b> klick på fasta delar</div>
        <div><b><?php echo (int) $visningar; ?></b> sidvisningar</div>
        <div>Når 25 %: <b><?php echo (int) $djup[25]; ?> %</b></div>
        <div>Når 50 %: <b><?php echo (int) $djup[50]; ?> %</b></div>
        <div>Når 75 %: <b><?php echo (int) $djup[75]; ?> %</b></div>
        <div>Når botten: <b><?php echo (int) $djup[100]; ?> %</b></div>
      </div>

      <div class="aib-kk-rad">
        <div class="aib-kk-karta">
          <p class="description">Blå prick = klick på något klickbart. Röd prick = mest döda klick (på något som inte går att klicka på). Siffran i pricken = antal klick på samma ställe (inom 16 px). Linjerna visar hur stor del av sidvisningarna som når sektionen. Klick på fasta delar (sidhuvudet när det följer med, kontaktraden) står i listorna men ritas inte, eftersom deras läge beror på hur långt besökaren rullat. Klick i kakrutan sparas inte.</p>
          <div id="aibKkRam" style="--vb:<?php echo (int) $vybredd; ?>px">
            <div id="aibKkInre">
              <iframe id="aibKkSida" src="<?php echo esc_url(add_query_arg('aib_klickvy', '1', home_url($sida))); ?>" width="<?php echo (int) $vybredd; ?>" height="900" title="Sidan <?php echo esc_attr($sida); ?>"></iframe>
              <canvas id="aibKkDuk"></canvas>
            </div>
          </div>
        </div>
        <div class="aib-kk-listor">
          <h2>Mest klickat</h2>
          <table class="widefat striped"><thead><tr><th>Element</th><th>Text</th><th>Sektion</th><th>Klick</th><th>Döda</th></tr></thead><tbody>
          <?php if (!$element) echo '<tr><td colspan="5">Inga klick i urvalet.</td></tr>'; foreach ($element as $e): ?>
            <tr><td><code><?php echo esc_html($e['elem']); ?></code></td><td><?php echo esc_html($e['text']); ?></td><td><?php echo esc_html($e['sektion']); ?></td><td><?php echo (int) $e['n']; ?></td><td><?php echo (int) $e['doda']; ?></td></tr>
          <?php endforeach; ?>
          </tbody></table>
          <h2>Per sektion</h2>
          <table class="widefat striped"><thead><tr><th>Sektion</th><th>Klick</th><th>Döda</th></tr></thead><tbody>
          <?php if (!$sektioner) echo '<tr><td colspan="3">Inga klick i urvalet.</td></tr>'; foreach ($sektioner as $s): ?>
            <tr><td><?php echo esc_html($s['sektion']); ?></td><td><?php echo (int) $s['n']; ?></td><td><?php echo (int) $s['doda']; ?></td></tr>
          <?php endforeach; ?>
          </tbody></table>
          <?php if ($provnyckel !== ''): ?>
          <h2>Prov</h2>
          <p>Med spärren på sparas bara klick från en adress med provnyckeln:<br><code><?php echo esc_html(add_query_arg('aib_klickprov', $provnyckel, home_url($sida))); ?></code></p>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="aib_klickkarta_tom_prov"><?php wp_nonce_field('aib_klickkarta_tom_prov'); ?>
            <button class="button">Ta bort alla provklick</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <style>
      .aib-kk-val{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin:12px 0}
      .aib-kk-val label{display:flex;gap:6px;align-items:center}
      .aib-kk-siffror{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0 16px}
      .aib-kk-siffror div{background:#fff;border:1px solid #dcdcde;padding:8px 12px}
      .aib-kk-rad{display:flex;flex-wrap:wrap;gap:24px;align-items:flex-start}
      .aib-kk-karta{flex:1 1 560px;min-width:320px}
      .aib-kk-listor{flex:1 1 360px;min-width:320px}
      #aibKkRam{position:relative;overflow:hidden;border:1px solid #dcdcde;background:#fff;width:100%}
      #aibKkInre{position:relative;transform-origin:0 0;width:var(--vb)}
      #aibKkSida{display:block;border:0;pointer-events:none}
      #aibKkDuk{position:absolute;left:0;top:0;pointer-events:none}
    </style>
    <script>
    (function(){
      var K=<?php echo wp_json_encode(array_map(static function ($r) { return [(int) $r[0], (int) $r[1], (int) $r[2]]; }, $klick)); ?>;
      var R=<?php echo wp_json_encode(array_map('intval', $rull)); ?>;
      var ram=document.getElementById('aibKkRam'),inre=document.getElementById('aibKkInre'),f=document.getElementById('aibKkSida'),duk=document.getElementById('aibKkDuk');
      function rita(){
        var d;try{d=f.contentDocument;}catch(e){return;}if(!d||!d.documentElement)return;
        var w=Math.max(d.documentElement.scrollWidth,1),h=Math.max(d.documentElement.scrollHeight,d.body?d.body.scrollHeight:0,1);
        f.style.height=h+'px';f.height=h;duk.width=w;duk.height=h;duk.style.width=w+'px';duk.style.height=h+'px';
        var s=Math.min(1,ram.clientWidth/w);inre.style.transform='scale('+s+')';ram.style.height=Math.ceil(h*s)+'px';
        var c=duk.getContext('2d');c.clearRect(0,0,w,h);
        var G={},S=16;
        K.forEach(function(k){var x=k[0]/10000*w,y=k[1]/10000*h,n=Math.round(x/S)+','+Math.round(y/S);var g=G[n]||(G[n]={x:0,y:0,n:0,d:0});g.x+=x;g.y+=y;g.n++;g.d+=k[2];});
        Object.keys(G).forEach(function(n){var g=G[n],x=g.x/g.n,y=g.y/g.n,rad=14+Math.min(16,Math.sqrt(g.n)*4);
          c.beginPath();c.arc(x,y,rad,0,6.2832);c.fillStyle=g.d*2>g.n?'rgba(200,30,30,.6)':'rgba(20,90,200,.55)';c.fill();c.lineWidth=3;c.strokeStyle='#fff';c.stroke();
          if(g.n>1){c.font='bold 20px sans-serif';c.textAlign='center';c.textBaseline='middle';c.fillStyle='#fff';c.fillText(String(g.n),x,y+1);c.textAlign='start';c.textBaseline='alphabetic';}});
        var huvud=d.querySelector('main')||d.body,delar=[];
        [].slice.call(d.querySelectorAll('.fs-hem, main > *, .wp-block-post-content > *, footer')).forEach(function(el){if(el.closest('.fs-hem')&&!el.classList.contains('fs-hem'))return;var r=el.getBoundingClientRect();if(r.height<80)return;delar.push(r.top+(d.defaultView.scrollY||0));});
        delar=delar.filter(function(y,i,a){return a.indexOf(y)===i;}).sort(function(a,b){return a-b;});
        c.font='bold 22px sans-serif';
        delar.forEach(function(y){var fr=y/h*10000,n=R.filter(function(r){return r>=fr;}).length,p=R.length?Math.round(n/R.length*100):0;
          c.fillStyle='rgba(0,0,0,.55)';c.fillRect(0,y,w,2);var txt=p+' % av '+R.length+' visningar når hit';var tw=c.measureText(txt).width;c.fillRect(8,y+4,tw+16,30);c.fillStyle='#fff';c.fillText(txt,16,y+26);});
      }
      f.addEventListener('load',function(){rita();setTimeout(rita,1500);});
      addEventListener('resize',rita);
    })();
    </script>
    <?php
}
