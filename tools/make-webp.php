<?php
/*
 * Şəkillərin WebP variantlarını qurur — LCP üçün.
 *
 *   php tools/make-webp.php            — çatışmayanları qurur
 *   php tools/make-webp.php --force    — hamısını yenidən qurur
 *   php tools/make-webp.php --dry      — yalnız nə ediləcəyini göstərir
 *
 * NİYƏ: 06.12.2026 auditində ölçüldü — xidmət şəkilləri 1600×1000 JPEG idi
 * (cəmi 1 731 KiB), halbuki səhifədə 337×211 (mobil) və 466×291 (masaüstü)
 * göstərilir. Hero fonları isə 1920 enində, üçü birlikdə 736 KiB. Yəni fayllar
 * lazım olandan 2-3 dəfə böyük idi və köhnə formatdaydı.
 *
 * NİYƏ QURMA ADDIMI YOX, AYRICA SKRİPT: layihədə build yoxdur (saf PHP),
 * Cloudflare Polish isə Pro plan tələb edir və sönülüdür. Ona görə WebP
 * faylları əvvəlcədən qurulur və `<picture>` ilə verilir — JPEG fallback
 * olaraq qalır, yəni köhnə brauzerlər də işləyir.
 *
 * ORİJİNAL JPEG-LƏR SİLİNMİR: onlar həm fallback, həm də köhnə
 * `/wp-content/uploads/...` keçidlərinin hədəfidir.
 */
declare(strict_types=1);
set_time_limit(1800);

$ROOT = dirname(__DIR__);
$IMG  = $ROOT . '/assets/img';

$force = in_array('--force', $argv, true);
$dry   = in_array('--dry', $argv, true);

/* ---- ffmpeg tapılır ---- */
function find_ffmpeg(): string {
    $candidates = [];
    $local = getenv('LOCALAPPDATA');
    if ($local) {
        foreach (glob($local . '/Microsoft/WinGet/Packages/*/ffmpeg-*/bin/ffmpeg.exe') ?: [] as $p)
            $candidates[] = $p;
    }
    $candidates[] = 'ffmpeg';
    foreach ($candidates as $c) {
        $out = [];
        @exec(escapeshellarg($c) . ' -version 2>&1', $out, $rc);
        if ($rc === 0) return $c;
    }
    exit("ffmpeg tapılmadı. winget ilə quraşdırın: winget install Gyan.FFmpeg\n");
}
$FF = find_ffmpeg();
echo "ffmpeg: $FF\n\n";

/* ---- nə çevrilir ----
   `w` — hədəf en. Səhifədəki real göstərilmə ölçüsünə görə seçilib:
     xidmət kartı  337 CSS px (mobil, DPR 2 => 674) / 466 (masaüstü) -> 800 bəs edir
     hero fonu     bütün eni tutur -> masaüstü üçün 1920, mobil üçün 960
   `q` — WebP keyfiyyəti. 80 fotoda gözlə seçilmir, 72 isə hiss olunur. */
$JOBS = [
    ['glob' => $IMG . '/services/*.jpg',      'w' => 800,  'q' => 80, 'suffix' => ''],
    ['glob' => $IMG . '/news/*.jpg',          'w' => 800,  'q' => 80, 'suffix' => ''],
    /* Köhnə WordPress qovluqları — hero fonları buradadır, tam eni tutur. */
    ['glob' => $IMG . '/2022/*/*.jpg',        'w' => 1920, 'q' => 78, 'suffix' => ''],
    /* Slayder və bölmə fonlarının dar ekran variantı. */
    ['glob' => $IMG . '/2022/08/slider-1.jpg', 'w' => 960, 'q' => 78, 'suffix' => '-960'],
    ['glob' => $IMG . '/2022/07/slide3-*.jpg', 'w' => 960, 'q' => 78, 'suffix' => '-960'],
    /* Kök qovluq: müştəri loqoları və bir neçə köhnə üz qabığı.
       800 seçildi, çünki bunlardan bəziləri kart şəkli kimi də çıxır
       (kartın ən böyük göstərilməsi 466 CSS px / 674 cihaz pikselidir). */
    ['glob' => $IMG . '/*.jpg',               'w' => 800,  'q' => 82, 'suffix' => '',
     'skip' => '~/og-~i'],   // sosial kart TOXUNULMUR: o, 1200×630 olmalıdır
];

$made = $skipped = 0;
$before = $after = 0;

foreach ($JOBS as $job) {
    foreach (glob($job['glob']) ?: [] as $src) {
        if (!empty($job['skip']) && preg_match($job['skip'], str_replace('\\', '/', $src))) continue;
        $dst = preg_replace('~\.jpe?g$~i', $job['suffix'] . '.webp', $src);
        if ($dst === null || $dst === $src) continue;

        $srcSize = (int)filesize($src);
        if (!$force && is_file($dst) && filemtime($dst) >= filemtime($src)) {
            $skipped++;
            $before += $srcSize; $after += (int)filesize($dst);
            continue;
        }
        $rel = str_replace($IMG . '/', '', $src);
        if ($dry) { printf("  [quruldu olardı] %-46s -> %s (en %d)\n", $rel, basename($dst), $job['w']); $made++; continue; }

        /* `scale` yalnız KİÇİLDİR: mənbə daha dardırsa olduğu kimi qalır
           (`min(iw,w)`), yoxsa böyüdülmüş bulanıq şəkil alınardı. */
        $cmd = escapeshellarg($FF) . ' -hide_banner -loglevel error -y'
             . ' -i ' . escapeshellarg($src)
             . ' -vf ' . escapeshellarg('scale=min(iw\,' . $job['w'] . '):-2')
             . ' -c:v libwebp -quality ' . $job['q'] . ' -compression_level 6'
             . ' ' . escapeshellarg($dst) . ' 2>&1';
        $out = []; $rc = 0;
        exec($cmd, $out, $rc);
        if ($rc !== 0 || !is_file($dst)) {
            echo "  XƏTA: $rel\n    " . implode("\n    ", array_slice($out, 0, 3)) . "\n";
            continue;
        }
        $dstSize = (int)filesize($dst);
        $before += $srcSize; $after += $dstSize;
        printf("  %-46s %6d -> %6d KiB  (%+d%%)\n", $rel,
            (int)($srcSize / 1024), (int)($dstSize / 1024),
            (int)round(($dstSize - $srcSize) / $srcSize * 100));
        $made++;
    }
}

printf("\nquruldu: %d, dəyişməyib: %d\n", $made, $skipped);
if ($before > 0) printf("JPEG cəmi %d KiB -> WebP %d KiB (%d%% qənaət)\n",
    (int)($before / 1024), (int)($after / 1024),
    (int)round(($before - $after) / $before * 100));
