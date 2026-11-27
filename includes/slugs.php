<?php
/*
 * Ünvan (slug) tarixçəsi.
 * Admin-də kateqoriya / məhsul / səhifə / məqalənin ünvanı dəyişəndə köhnəsi slug_redirects-ə yazılır:
 *   - köhnə URL 301 ilə yenisinə gedir (AZ və /ru/, sorğu sətri saxlanılır) — Google mövqeləri itmir;
 *   - mətnlərdəki daxili linklər (təsvirlər, səhifələr, bloq, mətnlər) yeni ünvana dəyişdirilir;
 *   - kodda sabit yazılmış ünvanlar (məs. menyudakı OSB) cat_slug() ilə cari ünvana çevrilir.
 * Yönləndirmə hədəfin id-sinə bağlıdır, ona görə A → B → C dəyişəndə də zəncir yaranmır: A və B birbaşa C-yə.
 */
declare(strict_types=1);

const SLUG_KINDS = [             // növ => [cədvəl, URL prefiksi]
    'category' => ['categories', 'product-category/'],
    'product'  => ['products', 'product/'],
    'page'     => ['pages', ''],
    'post'     => ['posts', 'blog/'],
];
const SLUGS_SCHEMA_V = '1';

/** Kodda istifadə olunan ünvanın əvvəlki adları (tarixçə yaranmazdan əvvəl paneldə dəyişdirilib) */
const SLUG_ALIASES = [
    'category' => ['osb' => ['kronospan-osb-lovh-l-ri']],
];

/** Cədvəl yoxdursa yaradılır; paneldə tarixçəsiz dəyişdirilmiş ünvanlar üçün bir dəfəlik yönləndirmə. Hər sorğuda bir dəfə. */
function slugs_ensure(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('slugs_v') === SLUGS_SCHEMA_V) return;
    $d = db();
    if (!$d) return;
    try {
        require_once ROOT_DIR . '/admin/schema.php';
        cms_create_tables($d);                                   // CREATE TABLE IF NOT EXISTS
        /* 2026-11: OSB kateqoriyası paneldə «kronospan-osb-lovh-l-ri» → «osb» edilib (tarixçə hələ yox idi) */
        foreach (SLUG_ALIASES as $kind => $map) foreach ($map as $now => $olds) foreach ($olds as $old) {
            $id = slug_id($d, $kind, $now);
            if ($id && !slug_exists($d, $kind, $old)) slug_record($d, $kind, $id, $old, slug_of($d, $kind, $id));
        }
        slug_flag($d, 'slugs_v', SLUGS_SCHEMA_V);
    } catch (Throwable $e) {
        error_log('slugs_ensure: ' . $e->getMessage());
    }
}

function slug_flag(PDO $d, string $k, string $v): void {
    try { $d->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v]); }
    catch (PDOException $e) { $d->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([$v, $k]); }   // artıq var
}

function slug_exists(PDO $d, string $kind, string $slug): bool {
    $st = $d->prepare('SELECT 1 FROM `' . SLUG_KINDS[$kind][0] . '` WHERE slug = ? LIMIT 1');
    $st->execute([$slug]);
    return (bool)$st->fetchColumn();
}
function slug_of(PDO $d, string $kind, int $id): string {
    $st = $d->prepare('SELECT slug FROM `' . SLUG_KINDS[$kind][0] . '` WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    return (string)$st->fetchColumn();
}

/** Ünvanlardan birincisi mövcud olanın id-si; yoxdursa köhnə ünvanların tarixçəsi üzrə. 0 — tapılmadı. */
function slug_id(PDO $d, string $kind, string ...$slugs): int {
    $all = [];
    foreach ($slugs as $s) { $all[] = $s; foreach (SLUG_ALIASES[$kind][$s] ?? [] as $a) $all[] = $a; }
    $t = SLUG_KINDS[$kind][0];
    foreach ($all as $s) {
        $st = $d->prepare("SELECT id FROM `$t` WHERE slug = ? LIMIT 1"); $st->execute([$s]);
        if ($id = (int)$st->fetchColumn()) return $id;
    }
    try {
        foreach ($all as $s) {
            $st = $d->prepare("SELECT r.target_id FROM slug_redirects r JOIN `$t` t ON t.id = r.target_id WHERE r.kind = ? AND r.old_slug = ? LIMIT 1");
            $st->execute([$kind, $s]);
            if ($id = (int)$st->fetchColumn()) return $id;
        }
    } catch (Throwable $e) {}
    return 0;
}

/** Köhnə ünvan → hədəfin cari ünvanı (yalnız saytda görünən hədəf üçün); yönləndirmə yoxdursa null */
function slug_target(string $kind, string $old): ?string {
    $d = db();
    if (!$d || !isset(SLUG_KINDS[$kind])) return null;
    slugs_ensure();
    try {
        $st = $d->prepare('SELECT t.slug FROM slug_redirects r JOIN `' . SLUG_KINDS[$kind][0] . '` t ON t.id = r.target_id
            WHERE r.kind = ? AND r.old_slug = ? AND t.visible = 1 LIMIT 1');
        $st->execute([$kind, $old]);
        $s = $st->fetchColumn();
        return ($s !== false && $s !== $old) ? (string)$s : null;
    } catch (Throwable $e) { return null; }
}

/** Kateqoriyanın cari ünvanı: kodda yazılmış ünvan (və ya onun köhnə adları) dəyişsə də düzgün link */
function cat_slug(string $slug): string {
    static $memo = [];
    if (isset($memo[$slug])) return $memo[$slug];
    if (category_by_slug($slug)) return $memo[$slug] = $slug;
    $d = db();
    if ($d && ($id = slug_id($d, 'category', $slug))) {
        $cur = slug_of($d, 'category', $id);
        if ($cur !== '') return $memo[$slug] = $cur;
    }
    return $memo[$slug] = $slug;
}
function cat_url(string $slug, ?string $lng = null): string { return url('product-category/' . cat_slug($slug), $lng); }

/**
 * Admin saxlayanda çağırılır: yeni ünvan "tutulur" (ona aid köhnə yönləndirmə silinir),
 * ünvan dəyişibsə köhnəsi yönləndirməyə yazılır və mətnlərdəki linklər yenilənir.
 */
function slug_saved(PDO $d, string $kind, int $id, string $old, string $new): void {
    if (!isset(SLUG_KINDS[$kind]) || $id <= 0 || $new === '') return;
    slugs_ensure();
    try {
        $d->prepare('DELETE FROM slug_redirects WHERE kind = ? AND old_slug = ?')->execute([$kind, $new]);
        if ($old !== '' && $old !== $new) slug_record($d, $kind, $id, $old, $new);
    } catch (Throwable $e) {
        error_log('slug_saved: ' . $e->getMessage());
    }
}

function slug_record(PDO $d, string $kind, int $id, string $old, string $new): void {
    if ($old === '' || $new === '' || $old === $new) return;
    $d->prepare('DELETE FROM slug_redirects WHERE kind = ? AND old_slug = ?')->execute([$kind, $old]);
    try {
        $d->prepare('INSERT INTO slug_redirects (kind, old_slug, target_id, created_at) VALUES (?,?,?,?)')->execute([$kind, $old, $id, date('Y-m-d H:i')]);
    } catch (PDOException $e) {}                                 // paralel sorğu eyni sətri artıq yazıb
    slug_fix_links($d, $kind, $old, $new);
}

/** Mətnlərdəki daxili linklər: …/product-category/köhnə/ → …/product-category/yeni/ (AZ, /ru/, tam ünvanlı) */
function slug_fix_links(PDO $d, string $kind, string $old, string $new): int {
    $prefix = SLUG_KINDS[$kind][1];
    // saytın öz domenləri (tam ünvanlı linklər də dəyişsin); başqa saytlara aparan linklərə toxunulmur
    $hosts  = array_unique(array_merge(ALLOWED_HOSTS, (array)site_cfg('allowed_hosts', []), [(string)parse_url(site_origin(), PHP_URL_HOST)]));
    $hostRe = implode('|', array_map(function ($h) { return preg_quote((string)$h, '~'); }, array_filter($hosts)));
    $re = '~(["\'(\s>]|^)((?:https?://(?:' . $hostRe . ')(?::\d+)?)?' . preg_quote(base_url(), '~') . '(?:/ru)?/)'
        . preg_quote($prefix . $old, '~') . '(?=[/"\'?#)\s<]|$)~mu';
    $cols = [
        ['product_i18n', 'body', ['product_id', 'lang']], ['product_i18n', 'short', ['product_id', 'lang']],
        ['category_i18n', 'descr', ['category_id', 'lang']], ['page_i18n', 'body', ['page_id', 'lang']], ['page_i18n', 'lead', ['page_id', 'lang']],
        ['post_i18n', 'body', ['post_id', 'lang']], ['post_i18n', 'lead', ['post_id', 'lang']], ['texts', 'v', ['lang', 'k']],
    ];
    $n = 0;
    /* Bloq məqaləsinin altındakı məhsullar ünvanla saxlanılır (posts.products JSON) */
    if ($kind === 'product') {
        try {
            $st = $d->prepare('SELECT id, products FROM posts WHERE products LIKE ?');
            $st->execute(['%"' . $old . '"%']);
            foreach ($st->fetchAll() as $r) {
                $list = array_map(function ($s) use ($old, $new) { return $s === $old ? $new : $s; }, (array)json_decode((string)$r['products'], true));
                $d->prepare('UPDATE posts SET products = ? WHERE id = ?')->execute([json_encode(array_values(array_unique($list))), $r['id']]);
                $n++;
            }
        } catch (Throwable $e) {}
    }
    foreach ($cols as [$t, $c, $keys]) {
        try {
            $st = $d->prepare("SELECT `" . implode('`, `', $keys) . "`, `$c` AS v FROM `$t` WHERE `$c` LIKE ?");
            $st->execute(['%' . $prefix . $old . '%']);
            foreach ($st->fetchAll() as $r) {
                $v = preg_replace($re, '${1}${2}' . $prefix . $new, (string)$r['v']);
                if ($v === null || $v === $r['v']) continue;
                $d->prepare("UPDATE `$t` SET `$c` = ? WHERE `" . implode('` = ? AND `', $keys) . '` = ?')
                  ->execute(array_merge([$v], array_map(function ($k) use ($r) { return $r[$k]; }, $keys)));
                $n++;
            }
        } catch (Throwable $e) {}                                // cədvəl hələ yoxdursa (məs. bloq)
    }
    return $n;
}

/** Ünvan dəyişikliyi yönləndirmələri (admin → SEO) */
function slug_redirect_list(PDO $d): array {
    slugs_ensure();
    $rows = [];
    try {
        foreach ($d->query('SELECT * FROM slug_redirects ORDER BY id DESC')->fetchAll() as $r) {
            if (!isset(SLUG_KINDS[$r['kind']])) continue;
            $r['current'] = slug_of($d, $r['kind'], (int)$r['target_id']);
            $r['prefix'] = SLUG_KINDS[$r['kind']][1];
            $rows[] = $r;
        }
    } catch (Throwable $e) {}
    return $rows;
}
