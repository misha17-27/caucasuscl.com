<?php
/*
 * Daxili keçid qrafı: hansı səhifə NEÇƏ daxili keçid ALIR.
 *
 *   php tools/seo-linkgraph.php [https://caucasuscl.com]
 *
 * Niyə lazımdır: sitemap-da olmaq kifayət deyil — Google səhifənin
 * əhəmiyyətini ona gələn daxili keçidlərlə də ölçür. Heç bir keçid almayan
 * səhifə («orfan») praktiki olaraq saytın kənarında qalır.
 *
 * Menyu, altlıq və yan paneldəki keçidlər HƏR səhifədə təkrarlandığı üçün
 * ayrıca sayılır: onlar əsl mövzu keçidi deyil.
 */
declare(strict_types=1);
set_time_limit(3600);

$base = rtrim($argv[1] ?? 'https://caucasuscl.com', '/');

function get(string $u): string {
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SEO-audit/1.0)']);
    $s = (string)curl_exec($ch); curl_close($ch); return $s;
}

$sm = get($base . '/sitemap.xml');
preg_match_all('~<loc>([^<]+)</loc>~', $sm, $m);
$urls = array_values(array_unique($m[1]));
echo count($urls) . " ünvan\n";

$norm = static fn(string $u): string => rtrim(strtok($u, '#?'), '/');
$set  = array_flip(array_map($norm, $urls));

$in = array_fill_keys(array_keys($set), 0);          // ümumi
$inBody = array_fill_keys(array_keys($set), 0);      // yalnız əsas məzmundan
$out = [];

$done = 0;
foreach (array_chunk($urls, 8) as $chunk) {
    $mh = curl_multi_init(); $hs = [];
    foreach ($chunk as $u) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SEO-audit/1.0)']);
        curl_multi_add_handle($mh, $ch); $hs[$u] = $ch;
    }
    do { curl_multi_exec($mh, $r); curl_multi_select($mh, 0.2); } while ($r > 0);
    foreach ($hs as $u => $ch) {
        $b = (string)curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch); curl_close($ch);

        /* təkrarlanan naviqasiyanı kəsirik: yalnız <main> daxili sayılır */
        $body = preg_match('~<main\b[^>]*>(.*)</main>~is', $b, $mm) ? $mm[1] : $b;
        $body = preg_replace('~<(nav|footer|header|aside)\b.*?</\1>~is', ' ', (string)$body);

        foreach ([[$b, 'in'], [$body, 'inBody']] as [$src, $kind]) {
            preg_match_all('~<a\b[^>]*\shref="([^"]+)"~i', (string)$src, $as);
            $seen = [];
            foreach ($as[1] as $h) {
                if (preg_match('~^(mailto:|tel:|#|javascript:)~i', $h)) continue;
                $abs = preg_match('~^https?://~i', $h) ? $h : $base . '/' . ltrim($h, '/');
                if (stripos($abs, 'caucasuscl.com') === false) continue;
                $t = $norm($abs);
                if (!isset($set[$t]) || $t === $norm($u)) continue;
                if (isset($seen[$t])) continue;      // eyni səhifədən təkrar keçid bir dəfə
                $seen[$t] = 1;
                if ($kind === 'in') $in[$t]++; else $inBody[$t]++;
            }
            if ($kind === 'inBody') $out[$norm($u)] = count($seen);
        }
    }
    curl_multi_close($mh);
    $done += count($chunk);
    if ($done % 40 === 0) echo "  ... $done\n";
}

$p = static fn(string $u): string => str_replace($base, '', $u) ?: '/';

echo "\n=== ƏSAS MƏZMUNDAN heç bir keçid ALMAYAN səhifələr (orfan) ===\n";
$orph = array_filter($inBody, static fn($n) => $n === 0);
echo count($orph) . " ədəd\n";
$i = 0;
foreach (array_keys($orph) as $u) { if ($i++ < 25) echo '  ' . $p($u) . "\n"; }
if (count($orph) > 25) echo '  … və ' . (count($orph) - 25) . " daha\n";

echo "\n=== ƏN AZ keçid alanlar (menyu daxil) ===\n";
asort($in);
$i = 0;
foreach ($in as $u => $n) { if ($i++ >= 10) break; printf("  %3d  %s\n", $n, $p($u)); }

echo "\n=== ƏN ÇOX keçid alanlar ===\n";
arsort($in);
$i = 0;
foreach ($in as $u => $n) { if ($i++ >= 8) break; printf("  %3d  %s\n", $n, $p($u)); }

echo "\n=== ƏSAS MƏZMUNDAN heç yerə keçid VERMƏYƏN səhifələr ===\n";
$dead = array_filter($out, static fn($n) => $n === 0);
echo count($dead) . " ədəd\n";
$i = 0;
foreach (array_keys($dead) as $u) { if ($i++ < 12) echo '  ' . $p($u) . "\n"; }

$vals = array_values($inBody);
sort($vals);
printf("\nəsas məzmundan gələn keçid: min %d, median %d, maks %d\n",
    $vals[0], $vals[intdiv(count($vals), 2)], $vals[count($vals) - 1]);
