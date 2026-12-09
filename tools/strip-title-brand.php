<?php
/*
 * Başlıqların sonundakı brend quyruğunu atır.
 *
 *   php tools/strip-title-brand.php --dry   — yalnız hesabat
 *   php tools/strip-title-brand.php         — yazır
 *
 * NİYƏ: 06.12.2026 auditində ölçüldü — 228 başlıqdan 148-i 60 simvoldan
 * uzundur, LAKİN 104-ü yalnız quyruğa görə. Yəni mətni yenidən yazmadan,
 * sadəcə « - Caucasuscl» atmaqla onların hamısı sığışır.
 *
 * Google başlıq üçün SİMVOL həddi elan etmir və uzunluq sıralamaya təsir
 * etmir — bu, yalnız nəticənin GÖRÜNÜŞÜ məsələsidir. Lakin kəsilən başlıqda
 * oxucu son sözləri görmür, üstəlik quyruq hər nəticədə təkrarlanıb yer
 * tutur: domen onsuz da nəticənin üstündə yazılır.
 *
 * Brend İTMİR: `og:site_name` və `WebSite.name` onu daşıyır. Əksinə, əvvəl
 * üç müxtəlif yazılış (« - Caucasuscl», « | Caucasuscl», « | Caucasus Customs
 * and Logistics») bir-biri ilə yarışırdı — bu, Google-un sayt adını seçməsini
 * çətinləşdirirdi.
 *
 * Quyruq başlığın ORTASINDA olarsa toxunulmur: məsələn ana səhifənin
 * «Gömrük brokeri Bakıda | Caucasuscl idxal-ixrac dəstəyi» başlığı qalır.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('TITLE_BRAND_STRIP_WEB')) {
    http_response_code(403);
    exit("Bu skript yalnız komanda sətrindən işləyir.\n");
}

$ROOT = dirname(__DIR__);
chdir($ROOT);
require $ROOT . '/includes/compat.php';

$dry = in_array('--dry', $argv ?? [], true) || in_array('-n', $argv ?? [], true);

$db = require $ROOT . '/admin/db.php';
echo 'Baza: ' . $db->getAttribute(PDO::ATTR_DRIVER_NAME) . ($dry ? '   (DRY RUN)' : '') . "\n\n";

/* Uzundan qısaya — « | Caucasus Customs and Logistics» əvvəl yoxlanılmalıdır,
   yoxsa « | Caucasuscl» ona uyğun gəlməz, amma səhv sıra gələcəkdə tələ olar. */
$TAILS = [
    ' | Caucasus Customs and Logistics',
    ' - Caucasus Customs and Logistics',
    ' — Caucasuscl',
    ' | Caucasuscl',
    ' - Caucasuscl',
];

/* cədvəl => sütun */
$TARGETS = [
    ['news',      'meta_title', 'slug'],
    ['services',  'meta_title', 'slug'],
    ['seo_pages', 'title',      'slug'],
];

$total = 0; $changed = 0;
foreach ($TARGETS as [$table, $col, $key]) {
    try {
        $rows = $db->query("SELECT lang, `$key` AS k, `$col` AS v FROM `$table`")->fetchAll();
    } catch (Throwable $e) {
        echo "  (cədvəl oxunmadı: $table — {$e->getMessage()})\n";
        continue;
    }
    $n = 0;
    foreach ($rows as $r) {
        $v = (string)$r['v'];
        if ($v === '') continue;
        $total++;
        $new = $v;
        foreach ($TAILS as $t) {
            if (str_ends_with($new, $t)) { $new = substr($new, 0, -strlen($t)); break; }
        }
        /* `rtrim($s, " |-—–")` İŞLƏDİLMİR — o, BAYT səviyyəsində işləyir.
           Tire «—» E2 80 94 baytlarındandır, kiril «р» isə D1 80 — yəni
           rtrim sonuncu hərfin yarısını kəsib UTF-8-i pozur. 06.12.2026-da
           quru sınaqda məhz bu tutuldu: «…брокер» -> «…броке\xD1». */
        $new = (string)preg_replace('~[\s|\x{2013}\x{2014}-]+$~u', '', $new);
        if ($new === '' || $new === $v) continue;
        if (!mb_check_encoding($new, 'UTF-8')) {
            echo "  ! UTF-8 pozulardı, atlandı: " . (string)$r['k'] . "\n";
            continue;
        }

        if (!$dry) {
            $db->prepare("UPDATE `$table` SET `$col` = ? WHERE `$key` = ? AND lang = ?")
               ->execute([$new, $r['k'], $r['lang']]);
        }
        $n++; $changed++;
        if ($n <= 4) printf("  %-9s %-3s %-42s %d -> %d\n", $table, $r['lang'],
            mb_substr((string)$r['k'], 0, 40), mb_strlen($v), mb_strlen($new));
    }
    printf("  %-9s dəyişdi: %d\n\n", $table, $n);
}

printf("yoxlanıldı %d başlıq, quyruq atıldı: %d\n", $total, $changed);
if ($dry) echo "(DRY RUN — heç nə yazılmadı)\n";
