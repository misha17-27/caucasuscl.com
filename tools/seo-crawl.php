<?php
/*
 * Saytın TAM SEO yoxlanışı — sitemap-dakı hər ünvan endirilir və Google-un
 * tələb etdiyi siqnallar çıxarılır.
 *
 *   php tools/seo-crawl.php [https://caucasuscl.com] [--out=fayl.json]
 *
 * `seo-audit.php`-dən fərqi: o, bir neçə NÜMUNƏ səhifəni yoxlayır (38 bənd),
 * bu isə BÜTÜN ünvanları gəzir və təkrarlanan başlıq, çatışmayan təsvir,
 * alt-sız şəkil, hreflang qarşılıqlılığı kimi yalnız korpusda görünən
 * problemləri tapır.
 *
 * Nəticə JSON kimi saxlanılır ki, sonradan təhlil edilə bilsin.
 */
declare(strict_types=1);
set_time_limit(3600);

$base = rtrim($argv[1] ?? 'https://caucasuscl.com', '/');
$out  = __DIR__ . '/../storage/seo-crawl.json';
foreach (array_slice($argv, 1) as $a) if (str_starts_with($a, '--out=')) $out = substr($a, 6);

/* ---------- sitemap ---------- */
function fetch(string $url, int $timeout = 30): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_ENCODING       => '',          // gzip qəbul edilir
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; SEO-audit/1.0; +caucasuscl.com)',
        CURLOPT_HEADER         => true,
    ]);
    $raw  = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hlen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $time = (float)curl_getinfo($ch, CURLINFO_TOTAL_TIME);
    $size = (int)curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
    curl_close($ch);
    return ['code' => $code, 'head' => substr($raw, 0, $hlen), 'body' => substr($raw, $hlen),
            'time' => $time, 'size' => $size];
}

echo "sitemap endirilir...\n";
$sm = fetch($base . '/sitemap.xml');
if ($sm['code'] !== 200) exit("sitemap alınmadı: {$sm['code']}\n");
preg_match_all('~<loc>([^<]+)</loc>~', $sm['body'], $m);
$urls = array_values(array_unique($m[1]));
echo count($urls) . " ünvan tapıldı\n\n";

/* ---------- bir səhifənin təhlili ---------- */
function analyse(string $url, array $r): array {
    $b = $r['body'];
    $o = ['url' => $url, 'code' => $r['code'], 'ms' => (int)round($r['time'] * 1000),
          'bytes' => $r['size']];

    if (preg_match('~^location:\s*(.+)$~mi', $r['head'], $x)) $o['location'] = trim($x[1]);
    if (preg_match('~^content-type:\s*(.+)$~mi', $r['head'], $x)) $o['ctype'] = trim($x[1]);
    $o['gzip'] = (bool)preg_match('~^content-encoding:~mi', $r['head']);

    if ($r['code'] !== 200 || stripos($o['ctype'] ?? '', 'html') === false) return $o;

    $pick = static function (string $re) use ($b) {
        return preg_match($re, $b, $x) ? html_entity_decode(trim($x[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    };

    $o['lang']      = $pick('~<html[^>]*\slang="([^"]*)"~i');
    $o['title']     = $pick('~<title>(.*?)</title>~is');
    $o['desc']      = $pick('~<meta\s+name="description"\s+content="([^"]*)"~i');
    $o['canonical'] = $pick('~<link\s+rel="canonical"\s+href="([^"]*)"~i');
    $o['robots']    = $pick('~<meta\s+name="robots"\s+content="([^"]*)"~i');
    $o['viewport']  = $pick('~<meta\s+name="viewport"\s+content="([^"]*)"~i');
    $o['ogTitle']   = $pick('~<meta\s+property="og:title"\s+content="([^"]*)"~i');
    $o['ogDesc']    = $pick('~<meta\s+property="og:description"\s+content="([^"]*)"~i');
    $o['ogImage']   = $pick('~<meta\s+property="og:image"\s+content="([^"]*)"~i');
    $o['ogType']    = $pick('~<meta\s+property="og:type"\s+content="([^"]*)"~i');
    $o['twCard']    = $pick('~<meta\s+name="twitter:card"\s+content="([^"]*)"~i');

    $o['titleLen'] = mb_strlen($o['title']);
    $o['descLen']  = mb_strlen($o['desc']);

    /* başlıqlar */
    preg_match_all('~<h1[^>]*>(.*?)</h1>~is', $b, $h1);
    $o['h1'] = array_map(static fn($s) => trim(preg_replace('~\s+~u', ' ', strip_tags($s))), $h1[1]);
    foreach ([2, 3, 4] as $lvl) {
        /* `"$lvl[^"` qoşa dırnaqda massiv müraciəti kimi oxunur — ona görə birləşdirmə */
        preg_match_all('~<h' . $lvl . '[^>]*>~i', $b, $hx);
        $o['h' . $lvl] = count($hx[0]);
    }

    /* hreflang */
    preg_match_all('~<link\s+rel="alternate"\s+hreflang="([^"]*)"\s+href="([^"]*)"~i', $b, $hl, PREG_SET_ORDER);
    $o['hreflang'] = [];
    foreach ($hl as $x) $o['hreflang'][$x[1]] = $x[2];

    /* şəkillər */
    preg_match_all('~<img\b[^>]*>~i', $b, $im);
    $o['imgTotal'] = count($im[0]);
    $o['imgNoAlt'] = $o['imgLazy'] = $o['imgNoDim'] = 0;
    $o['imgNoAltSrc'] = [];
    foreach ($im[0] as $tag) {
        if (!preg_match('~\salt="[^"]*"~i', $tag)) {
            $o['imgNoAlt']++;
            if (preg_match('~\ssrc="([^"]*)"~i', $tag, $s) && count($o['imgNoAltSrc']) < 5) $o['imgNoAltSrc'][] = $s[1];
        }
        if (preg_match('~\sloading="lazy"~i', $tag)) $o['imgLazy']++;
        if (!preg_match('~\swidth="~i', $tag) || !preg_match('~\sheight="~i', $tag)) $o['imgNoDim']++;
    }

    /* JSON-LD */
    $o['ld'] = [];
    preg_match_all('~<script type="application/ld\+json">(.*?)</script>~is', $b, $ld);
    foreach ($ld[1] as $json) {
        $d = json_decode($json, true);
        if ($d === null) { $o['ld'][] = 'POZUQ-JSON'; continue; }
        $items = $d['@graph'] ?? (isset($d[0]) ? $d : [$d]);
        foreach ($items as $it) if (!empty($it['@type'])) $o['ld'][] = (string)$it['@type'];
    }

    /* mətn həcmi — yalnız əsas məzmun bloku */
    if (preg_match('~<main\b[^>]*>(.*)</main>~is', $b, $mm)) $txt = $mm[1];
    else $txt = $b;
    $txt = preg_replace('~<(script|style|nav|footer|header)\b.*?</\1>~is', ' ', $txt);
    $txt = trim(preg_replace('~\s+~u', ' ', strip_tags((string)$txt)));
    $o['words'] = count(preg_split('~\s+~u', $txt, -1, PREG_SPLIT_NO_EMPTY));

    /* daxili keçidlər */
    preg_match_all('~<a\b[^>]*\shref="([^"]+)"~i', $b, $as);
    $int = $ext = 0; $empty = 0;
    foreach ($as[1] as $h) {
        if (preg_match('~^(mailto:|tel:|#|javascript:)~i', $h)) continue;
        if (preg_match('~^https?://~i', $h)) {
            if (stripos($h, 'caucasuscl.com') !== false) $int++; else $ext++;
        } else $int++;
    }
    $o['linksInt'] = $int;
    $o['linksExt'] = $ext;

    /* boş anchor mətni olan keçidlər */
    preg_match_all('~<a\b[^>]*>(.*?)</a>~is', $b, $an);
    foreach ($an[1] as $t) if (trim(strip_tags($t)) === '') $empty++;
    $o['linksEmptyText'] = $empty;

    return $o;
}

/* ---------- paralel endirmə ---------- */
$rows = [];
$chunks = array_chunk($urls, 8);
$done = 0;
foreach ($chunks as $chunk) {
    $mh = curl_multi_init();
    $hs = [];
    foreach ($chunk as $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SEO-audit/1.0; +caucasuscl.com)',
            CURLOPT_HEADER => true,
        ]);
        curl_multi_add_handle($mh, $ch);
        $hs[$u] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
    foreach ($hs as $u => $ch) {
        $raw  = (string)curl_multi_getcontent($ch);
        $hlen = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $r = ['code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
              'head' => substr($raw, 0, $hlen), 'body' => substr($raw, $hlen),
              'time' => (float)curl_getinfo($ch, CURLINFO_TOTAL_TIME),
              'size' => (int)curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD)];
        $rows[] = analyse($u, $r);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    $done += count($chunk);
    echo "  ... $done/" . count($urls) . "\n";
}

file_put_contents($out, json_encode(['base' => $base, 'count' => count($rows), 'pages' => $rows],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo "\nyazıldı: $out (" . count($rows) . " səhifə)\n";
