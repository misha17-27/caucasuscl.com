<?php
require_once __DIR__ . '/includes/form.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/functions.php';

$slug = isset($_GET['slug']) ? preg_replace('/[^a-z0-9\-]/', '', (string)$_GET['slug']) : '';

/* Dublikat ünvan -> əsl ünvan. $NEWS-dən çıxarıldığı üçün bu yoxlama
   siyahı axtarışından ƏVVƏL olmalıdır, yoxsa 404 verər.
   Bax includes/routes.php → NEWS_DUPLICATES. */
if ($slug !== '' && function_exists('news_duplicate_of')) {
    $__dup = news_duplicate_of($slug);
    if ($__dup !== '') {
        header('Location: ' . abs_url(url('/xeberler/' . $__dup)), true, 301);
        exit;
    }
}

if ($slug === '' || !isset($NEWS[$slug])) {
    /* Başqa dildəki slug ilə gəliblərsə — 404 yerinə 301 */
    if ($slug !== '' && function_exists('cms_find_slug')) {
        $alt = cms_find_slug('news', $slug, LANG);
        if ($alt !== '' && isset($NEWS[$alt])) {
            header('Location: ' . url('/xeberler/' . $alt), true, 301);
            exit;
        }
    }
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

$n = $NEWS[$slug];

define('PAGE_KEY', 'news');
/* Brend quyruğu YOXDUR — bax tools/import-articles.php-dəki şərh. */
$page_title = trim((string)($n['meta_title'] ?? '')) !== '' ? $n['meta_title'] : (string)$n['title'];
$page_desc  = trim((string)($n['meta_desc'] ?? '')) !== '' ? $n['meta_desc'] : excerpt($n['excerpt'], 155);
/* Öz üz qabığı varsa paylaşımda o göstərilir; yoxdursa brendli 1200x630
   kart — bütün xəbərlər üçün ümumi şəkil paylaşımda zəif görünür. */
$__cover = trim((string)($n['image'] ?? ''));
if ($__cover !== '' && is_file(__DIR__ . '/assets/img/' . $__cover)) $page_image = $__cover;
$page_ld = [
    [
        /* Öz izah məqalələrimiz `Article`, Komitənin tarixli xəbər təkrarları
           isə `NewsArticle`. Google ikisi arasında davranış fərqi sənədləşdirmir,
           yəni bu, dəqiqlik məsələsidir, nasazlıq deyil — lakin eyni `is_own`
           bayrağı onsuz da müəllifi ayırır, ona görə növ də onunla gedir. */
        '@type'            => news_is_own($n) ? 'Article' : 'NewsArticle',
        /* Başlıq TAM verilir — H1 ilə eyni.
           25.11.2026-da bura 110 simvolluq kəsmə qoyulmuşdu və mənbə kimi
           Google göstərilmişdi. 06.12.2026-da yoxlanıldı: Google-un cari
           Article sənədində `headline` üçün heç bir simvol həddi YOXDUR —
           o rəqəm AMP dövründən qalıb. Kəsmə altı başlığı cümlənin ortasında
           qırıb nişana «…» yazırdı; nişanda yarımçıq mətn Google-un özünün
           kəsməsindən pisdir, çünki məlumat elə belə saxlanılır. */
        'headline'         => (string)$n['title'],
        'description'      => excerpt((string)$n['excerpt'], 300),
        'datePublished'    => (string)$n['date'],
        /* `dateModified` dərc tarixi ilə eyni yazılırdı — yəni nişan da
           «heç vaxt redaktə olunmayıb» deyirdi. İndi məzmunun dəyişdiyi
           tarix verilir, yoxdursa dərc tarixinə qayıdır. */
        'dateModified'     => trim((string)($n['updated'] ?? '')) !== ''
                                ? (string)$n['updated'] : (string)$n['date'],
        'inLanguage'       => LANG,
        'image'            => [og_image($__cover)['url']],
        /* MÜƏLLİF və NAŞİR eyni olmamalıdır.
           06.12.2026-a qədər hər iki sahə `#org`-a, yəni bizə işarə edirdi —
           189 xəbərin hamısında. Bu, Dövlət Gömrük Komitəsindən TƏKRAR DƏRC
           olunan materialları da bizim yazdığımız kimi göstərirdi, halbuki
           onların müəllifi Komitədir, biz isə yalnız naşiriк.
           `is_own` bayrağı bu fərqi onsuz da saxlayır (bax [[caucasuscl-articles]]),
           ona görə müəllif həmin bayraqdan qurulur. Google: naşirin adını
           müəllif sahəsinə yazma, onun üçün `publisher` var. */
        'author'           => news_is_own($n)
            ? ['@id' => site_origin() . '/#org']
            : ['@type' => 'Organization',
               'name'  => ['az' => 'Azərbaycan Respublikasının Dövlət Gömrük Komitəsi',
                           'ru' => 'Государственный таможенный комитет Азербайджанской Республики',
                           'en' => 'State Customs Committee of the Republic of Azerbaijan'][LANG]
                          ?? 'Azərbaycan Respublikasının Dövlət Gömrük Komitəsi',
               'url'   => 'https://customs.gov.az/'],
        'publisher'        => ['@id' => site_origin() . '/#org'],
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => abs_url(url('/xeberler/' . $slug))],
    ],
    ld_breadcrumbs([
        t('nav.home') => url('/'),
        t('nav.news') => url('/xeberler'),
        excerpt((string)$n['title'], 60) => url('/xeberler/' . $slug),
    ]),
];
/* Videolu xəbərlər üçün VideoObject.
   Belə səhifələrdə mətn azdır (cavab videodadır) — bu nişan sayəsində
   səhifə heç olmasa Google-un video nəticələrində görünə bilir.
   uploadDate kimi xəbərin dərc tarixi götürülür (video onunla birlikdə verilib). */
if (!empty($n['video'])) {
    $vid = (string)$n['video'];
    $page_ld[] = [
        '@type'        => 'VideoObject',
        'name'         => (string)$n['title'],
        /* Təsvir başlığı təkrarlamamalıdır: bu səhifələrdə `question` çox vaxt
           başlığın eynisidir, onda çıxarışa keçirik. */
        'description'  => excerpt((string)(((string)$n['question'] !== '' && $n['question'] !== $n['title'])
                                            ? $n['question'] : $n['excerpt']), 300),
        'thumbnailUrl' => ['https://i.ytimg.com/vi/' . rawurlencode($vid) . '/hqdefault.jpg'],
        'uploadDate'   => (string)$n['date'],
        'embedUrl'     => 'https://www.youtube.com/embed/' . rawurlencode($vid),
        'inLanguage'   => LANG,
        'publisher'    => ['@id' => site_origin() . '/#org'],
    ];
}

/* FAQPage nişanı QƏSDƏN YOXDUR.
 *
 * O, burada 12.11.2026-da «Google genişlənmiş nəticədə sualı göstərə bilər»
 * gözləntisi ilə əlavə edilmişdi. 06.12.2026-da yoxlanıldı və gözlənti artıq
 * yanlışdır: Google FAQ genişlənmiş nəticəsini 07.05.2026-da axtarışdan
 * tamamilə ÇIXARIB, 15.06.2026-da isə sənədini silib — indi
 * developers.google.com/search/docs/appearance/structured-data/faqpage
 * ünvanı 301 ilə dəyişiklik jurnalına yönləndirir. Qadağa yoxdur, sadəcə
 * heç nə vermir, yəni saxlamaq ölü kod deməkdir.
 *
 * Sualın özü səhifədə H1 kimi, cavab isə məqalənin gövdəsi kimi onsuz da var —
 * yəni nişan heç bir ƏLAVƏ məlumat da daşımırdı. Üstəlik `Answer.text` xam
 * mini-formatı (`##`, `**`) verirdi, yəni oxucunun GÖRMƏDİYİ mətni.
 */
require __DIR__ . '/includes/header.php';

$others = array_filter($NEWS, static fn($k) => $k !== $slug, ARRAY_FILTER_USE_KEY);
$others = array_slice($others, 0, 3, true);
?>

<section class="phero">
  <div class="phero-bg" style="background-image:url('<?= e(img_best(news_cover($n))) ?>')"></div>
  <div class="wrap">
    <nav class="crumbs" aria-label="<?= e(t('nav.crumbs')) ?>">
      <a href="<?= e(url('/')) ?>"><?= e(t('nav.home')) ?></a><span>/</span>
      <a href="<?= e(url('/xeberler')) ?>"><?= e(t('nav.news')) ?></a><span>/</span>
      <span><?= e(excerpt($n['title'], 40)) ?></span>
    </nav>
    <h1><?= e($n['title']) ?></h1>
    <p><?= e(az_date($n['date'])) ?> · <?= e(t(news_is_own($n) ? 'news.source.article' : 'news.source')) ?></p>
  </div>
</section>

<section class="sec">
  <div class="wrap layout">
    <article class="prose reveal">
      <?php if (trim((string)$n['question']) !== ''): ?>
        <div class="qbox">
          <b><?= e(t('news.question')) ?></b>
          <p><?= e($n['question']) ?></p>
        </div>
      <?php endif; ?>

      <?php if (!empty($n['video'])): ?><p><?= e(t('news.video')) ?></p><?php endif; ?>

      <?php if (!empty($n['video'])): ?>
        <div class="video">
          <iframe src="https://www.youtube.com/embed/<?= e($n['video']) ?>"
                  title="<?= e($n['title']) ?>"
                  loading="lazy" allowfullscreen
                  allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"></iframe>
        </div>
      <?php endif; ?>

      <?php $__nb = trim((string)($n['body'] ?? '')); ?>
      <?php if ($__nb !== ''): ?>
        <?= cms_body_html($__nb, false) ?>
      <?php elseif (trim((string)$n['excerpt']) !== ''): ?>
        <p><?= e($n['excerpt']) ?></p>
      <?php endif; ?>

      <?php
      /* Mövzuya uyğun xidmət(lər). Dövlət Gömrük Komitəsinin materialında da
         görünür, amma onun mətninə toxunmur — ayrıca başlıq altında, bizim
         adımızdan. Xəritədə olmayan xəbərdə blok ümumiyyətlə çıxmır. */
      $__rel = news_related_services((string)($n['tkey'] ?? ''));
      if ($__rel):
          $__relHead = ['az' => 'Bu mövzu üzrə xidmətimiz',
                        'ru' => 'Наша услуга по этой теме',
                        'en' => 'Our service on this topic'][LANG] ?? 'Bu mövzu üzrə xidmətimiz';
      ?>
        <div class="rel-svc">
          <h2><?= e(t('news.related', $__relHead)) ?></h2>
          <ul>
            <?php foreach ($__rel as $__s): ?>
              <li>
                <a href="<?= e(url('/xidmetler/' . $__s['slug'])) ?>"><?= e($__s['title']) ?></a>
                <?php if ($__s['short'] !== ''): ?><span><?= e($__s['short']) ?></span><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <h2><?= e(t('news.left')) ?></h2>
      <p><?= e(t('news.lefttext')) ?></p>
      <p style="margin-top:22px">
        <a href="<?= e(url('/elaqe')) ?>" class="btn btn-p"><?= e(t('btn.expert')) ?> <?= icon('arrow') ?></a>
        <a href="<?= e(url('/xeberler')) ?>" class="btn btn-d" style="margin-left:8px"><?= icon('back') ?> <?= e(t('btn.allnews')) ?></a>
      </p>
    </article>

    <?php include __DIR__ . '/includes/side.php'; ?>
  </div>
</section>

<?php if ($others): ?>
<section class="sec-sm" style="background:#fff;border-top:1px solid var(--line)">
  <div class="wrap">
    <div class="sec-head reveal" style="margin-bottom:32px">
      <span class="eyebrow"><?= e(t('eyebrow.othernews')) ?></span>
      <h2 style="font-size:clamp(22px,3vw,30px)"><?= e(t('sec.othernews')) ?></h2>
    </div>
    <div class="news-grid">
      <?php foreach ($others as $oslug => $o): ?>
        <article class="news reveal">
          <a class="news-img" href="<?= e(url('/xeberler/' . $oslug)) ?>">
            <?php $__oc = news_cover($o); ?><?= picture($__oc, (string)$o['title'], ['loading' => 'lazy', 'decoding' => 'async']) ?>
          </a>
          <div class="news-body">
            <span class="tag"><?= e(t(news_is_own($o) ? 'news.tag.article' : 'news.tag')) ?></span>
            <h3><a href="<?= e(url('/xeberler/' . $oslug)) ?>"><?= e($o['title']) ?></a></h3>
            <span class="news-date"><?= e(az_date($o['date'])) ?></span>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/includes/contact-section.php'; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
