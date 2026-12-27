<?php
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Billing.php';
require_once __DIR__ . '/../app/Cache.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Billing;
use App\Cache;
use App\Database;

\App\Consent::requireAcceptance();
$config = include __DIR__ . '/../app/config.php';
$formatPercent = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
$searchText = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$municipalityFilter = is_string($_GET['municipio'] ?? null) ? trim($_GET['municipio']) : '';
$categoryFilter = is_string($_GET['categoria'] ?? null) ? trim($_GET['categoria']) : '';
$businessCategories = $config['business_categories'];
$siteAnnouncements = [];
$hasSearchFilters = $searchText !== '' || $municipalityFilter !== '' || $categoryFilter !== '';
$resultsPerPage = 12;
$currentPage = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]) ?: 1;
$totalMatchingBusinesses = 0;
$publishedBusinesses = [];
$activeCoupons = [];
$directoryStats = [
    'businesses' => 0,
    'municipalities' => 0,
    'reviews' => 0,
    'coupons' => 0,
];
$directoryAvailable = false;
try {
    $connection = Database::getConnection();
    $publicBusinessCondition = "b.is_published = 1 AND b.verification_status = 'aprobado' AND " . Billing::publicSubscriptionCondition('b');
    $directoryStats = Cache::remember('public_directory_stats_v1', 60, static function () use ($connection, $publicBusinessCondition): array {
        $statsQuery = $connection->query("
            SELECT COUNT(*) AS business_count, COUNT(DISTINCT b.municipality) AS municipality_count,
                (SELECT COUNT(*) FROM reviews r
                    INNER JOIN businesses rb ON rb.id = r.business_id
                    WHERE rb.is_published = 1 AND rb.verification_status = 'aprobado'
                        AND " . Billing::publicSubscriptionCondition('rb') . "
                        AND r.moderation_status = 'aprobado') AS review_count,
                (SELECT COUNT(*) FROM coupons c
                    INNER JOIN businesses cb ON cb.id = c.business_id
                    WHERE cb.is_published = 1 AND cb.verification_status = 'aprobado'
                        AND " . Billing::publicSubscriptionCondition('cb') . "
                        AND c.status = 'activo' AND c.valid_from <= NOW() AND c.valid_until >= NOW()) AS coupon_count
            FROM businesses b
            WHERE {$publicBusinessCondition}
        ");
        $stats = $statsQuery->fetch();

        return [
            'businesses' => (int) $stats['business_count'],
            'municipalities' => (int) $stats['municipality_count'],
            'reviews' => (int) $stats['review_count'],
            'coupons' => (int) $stats['coupon_count'],
        ];
    });

    $businessConditions = [
        "b.is_published = 1",
        "b.verification_status = 'aprobado'",
        Billing::publicSubscriptionCondition('b'),
    ];
    $businessParameters = [];
    if ($searchText !== '') {
        $businessConditions[] = '(b.name LIKE :search_name OR b.description LIKE :search_description)';
        $businessParameters['search_name'] = '%' . $searchText . '%';
        $businessParameters['search_description'] = '%' . $searchText . '%';
    }
    if ($municipalityFilter !== '') {
        $businessConditions[] = 'b.municipality LIKE :municipality';
        $businessParameters['municipality'] = '%' . $municipalityFilter . '%';
    }
    if ($categoryFilter !== '') {
        $businessConditions[] = 'b.category = :category';
        $businessParameters['category'] = $categoryFilter;
    }
    if ($hasSearchFilters) {
        $countQuery = $connection->prepare("
            SELECT COUNT(*)
            FROM businesses b
            WHERE " . implode(' AND ', $businessConditions)
        );
        $countQuery->execute($businessParameters);
        $totalMatchingBusinesses = (int) $countQuery->fetchColumn();
        $lastPage = max(1, (int) ceil($totalMatchingBusinesses / $resultsPerPage));
        $currentPage = min($currentPage, $lastPage);
        $offset = ($currentPage - 1) * $resultsPerPage;
        $resultLimit = "LIMIT {$resultsPerPage} OFFSET {$offset}";
    } else {
        $resultLimit = 'LIMIT 6';
    }
    $businessQuery = $connection->prepare("
        SELECT b.id, b.name, b.category, b.municipality, b.description,
            (SELECT p.file_path FROM business_photos p WHERE p.business_id = b.id ORDER BY p.is_cover DESC, p.display_order, p.id LIMIT 1) AS photo_path,
            (SELECT COUNT(*) FROM reviews r WHERE r.business_id = b.id AND r.moderation_status = 'aprobado') AS review_count,
            (SELECT COALESCE(AVG(r.rating), 0) FROM reviews r WHERE r.business_id = b.id AND r.moderation_status = 'aprobado') AS average_rating
        FROM businesses b
        WHERE " . implode(' AND ', $businessConditions) . "
        ORDER BY b.created_at DESC, b.id DESC
        {$resultLimit}
    ");
    $businessQuery->execute($businessParameters);
    $publishedBusinesses = $businessQuery->fetchAll();

    $couponQuery = $connection->query("
        SELECT c.business_id, c.title, c.discount_value, c.valid_until, b.name AS business_name
        FROM coupons c
        INNER JOIN businesses b ON b.id = c.business_id
        WHERE b.is_published = 1 AND b.verification_status = 'aprobado'
            AND " . Billing::publicSubscriptionCondition('b') . "
            AND c.status = 'activo' AND c.valid_from <= NOW() AND c.valid_until >= NOW()
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT 2
    ");
    $activeCoupons = $couponQuery->fetchAll();
    $directoryAvailable = true;
} catch (Throwable $exception) {
    error_log('No fue posible cargar el directorio público: ' . $exception->getMessage());
}
try {
    $categoryQuery = Database::getConnection()->query("SELECT name FROM business_categories WHERE status = 'activo' ORDER BY name");
    $businessCategories = $categoryQuery->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $exception) {
    error_log('No fue posible cargar las categorías públicas: ' . $exception->getMessage());
}
foreach ($businessCategories as $categoryIndex => $categoryName) {
    $categoryCorrections = [
        'Hogar y Construcci??n' => 'Hogar y Construcción',
        'Hogar y Construccion' => 'Hogar y Construcción',
        'Tecnologia y Educacion' => 'Tecnología y Educación',
    ];
    $businessCategories[$categoryIndex] = $categoryCorrections[$categoryName] ?? $categoryName;
}
$businessCategories = array_values(array_unique($businessCategories));
if (!in_array($categoryFilter, $businessCategories, true)) {
    $categoryFilter = '';
}
try {
    $announcementQuery = Database::getConnection()->query("SELECT title, content, media_path, media_type FROM site_announcements
        WHERE status = 'activo' AND starts_at <= NOW() AND ends_at >= NOW()
        ORDER BY starts_at DESC, id DESC
        LIMIT 3");
    $siteAnnouncements = $announcementQuery->fetchAll();
} catch (Throwable $exception) {
    error_log('No fue posible cargar los anuncios públicos: ' . $exception->getMessage());
}
$municipalities = [
    'Acatlán', 'Acaxochitlán', 'Actopan', 'Agua Blanca de Iturbide', 'Ajacuba', 'Alfajayucan', 'Almoloya', 'Apan',
    'Atitalaquia', 'Atlapexco', 'Atotonilco de Tula', 'Atotonilco el Grande', 'Calnali', 'Cardonal', 'Chapantongo',
    'Chapulhuacán', 'Chilcuautla', 'Cuautepec de Hinojosa', 'El Arenal', 'Eloxochitlán', 'Emiliano Zapata', 'Epazoyucan',
    'Francisco I. Madero', 'Huasca de Ocampo', 'Huautla', 'Huazalingo', 'Huehuetla', 'Huejutla de Reyes', 'Huichapan',
    'Ixmiquilpan', 'Jacala de Ledezma', 'Jaltocán', 'Juárez Hidalgo', 'La Misión', 'Lolotla', 'Metepec',
    'San Agustín Metzquititlán', 'Metztitlán', 'Mineral del Chico', 'Mineral del Monte', 'Mineral de la Reforma',
    'Mixquiahuala de Juárez', 'Molango de Escamilla', 'Nicolás Flores', 'Nopala de Villagrán', 'Omitlán de Juárez',
    'Pachuca de Soto', 'Pacula', 'Pisaflores', 'Progreso de Obregón', 'San Agustín Tlaxiaca', 'San Bartolo Tutotepec',
    'San Felipe Orizatlán', 'San Salvador', 'Santiago de Anaya', 'Santiago Tulantepec de Lugo Guerrero', 'Singuilucan',
    'Tasquillo', 'Tecozautla', 'Tenango de Doria', 'Tepeapulco', 'Tepehuacán de Guerrero', 'Tepeji del Río de Ocampo',
    'Tepetitlán', 'Tetepango', 'Tezontepec de Aldama', 'Tianguistengo', 'Tizayuca', 'Tlahuelilpan', 'Tlahuiltepa', 'Tlanalapa',
    'Tlanchinol', 'Tlaxcoapan', 'Tolcayuca', 'Tula de Allende', 'Tulancingo de Bravo', 'Villa de Tezontepec',
    'Xochicoatlán', 'Xochiatipan', 'Yahualica', 'Zacualtipán de Ángeles', 'Zapotlán de Juárez', 'Zempoala', 'Zimapán'
];
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inicio - <?= $config['app_name']; ?></title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --green:#075c3c; --green-dark:#03442c; --orange:#d86b24; --ink:#17352c; --muted:#71817d; --paper:#fff; --lavender:#f7f5ff; --line:#e1e8e4; }
        * { box-sizing:border-box; }
        body { margin:0; color:var(--ink); background:linear-gradient(rgba(4,34,26,.48),rgba(4,34,26,.62)),url('assets/fondo-hidalgo.webp') center / cover fixed; font-family:'DM Sans',sans-serif; font-size:13px; }
        a { color:inherit; text-decoration:none; }
        .container { width:min(1050px,calc(100% - 36px)); margin:0 auto; }
        .topbar { background:#fff; border-bottom:1px solid var(--line); }
        .site-announcements { padding:12px 0 0; }
        .announce-slider { display:flex; overflow-x:auto; scroll-snap-type:x mandatory; scrollbar-width:none; -webkit-overflow-scrolling:touch; border-radius:6px; }
        .announce-slider::-webkit-scrollbar { display:none; }
        .site-announcement { display:flex; align-items:center; gap:12px; flex:0 0 100%; scroll-snap-align:start; padding:12px 16px; border:1px solid #f1cf91; border-left:4px solid var(--orange); border-radius:6px; background:#fff9ed; }
        .announce-thumb { flex:0 0 76px; width:76px; height:76px; border-radius:6px; object-fit:cover; background:#e9dcc3; }
        .announce-body { min-width:0; }
        .announce-excerpt { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
        .announce-open { margin-top:8px; padding:7px 12px; border:0; border-radius:4px; color:#fff; background:var(--orange); font:inherit; font-size:.62rem; font-weight:800; cursor:pointer; }
        .announce-modal { position:fixed; inset:0; z-index:100; display:grid; place-items:center; padding:16px; background:#000000b3; }
        .announce-modal[hidden] { display:none; }
        .announce-modal-card { position:relative; width:min(640px,100%); max-height:92vh; overflow-y:auto; padding:18px; border-radius:8px; background:#fff; }
        .announce-modal-card img,.announce-modal-card video { display:block; width:100%; max-height:58vh; margin-bottom:12px; border-radius:6px; object-fit:contain; background:#111; }
        .announce-modal-card h2 { margin:0 28px 8px 0; color:#75400d; font-size:1rem; }
        .announce-modal-card p { margin:0; color:#3f3a33; font-size:.8rem; line-height:1.6; white-space:pre-line; }
        .announce-close { position:absolute; top:8px; right:10px; z-index:1; width:30px; height:30px; border:0; border-radius:50%; color:#fff; background:#000000a6; font-size:1.2rem; line-height:1; cursor:pointer; }
        .announce-dots { display:flex; justify-content:center; gap:6px; padding-top:8px; }
        .announce-dots button { width:8px; height:8px; padding:0; border:0; border-radius:50%; background:#e3cfa8; cursor:pointer; }
        .announce-dots button.on { background:var(--orange); }
        .site-announcement h2 { margin:0 0 4px; color:#75400d; font-size:.76rem; }
        .site-announcement p { margin:0; color:#594a37; font-size:.65rem; line-height:1.5; white-space:pre-line; }
        .nav { display:flex; align-items:center; gap:24px; min-height:62px; }
        .brand { margin-right:auto; color:var(--green); font-family:'Playfair Display',serif; font-size:1rem; line-height:.85; }
        .brand small { display:block; color:var(--muted); font-family:'DM Sans',sans-serif; font-size:.48rem; font-weight:800; letter-spacing:.2em; text-transform:uppercase; }
        .site-search { width:250px; padding:9px 14px; border-radius:18px; color:#8b9894; background:#f1f4f3; font-size:.7rem; }
        .nav-links { display:flex; align-items:center; gap:18px; font-size:.72rem; font-weight:700; }
        .nav-links a:last-child { padding:9px 12px; border-radius:5px; color:#5277c2; background:#eef2ff; }
        .avatar { display:grid; place-items:center; width:29px; height:29px; border-radius:50%; color:#fff; background:var(--green); font-size:.65rem; }
        .hero { padding:42px 0 34px; text-align:center; }
        .eyebrow { display:inline-block; padding:5px 10px; border-radius:12px; color:var(--green); background:#dff4e8; font-size:.62rem; font-weight:800; }
        .hero h1 { max-width:760px; margin:12px auto 8px; color:var(--green-dark); font-size:clamp(2.2rem,4.4vw,3.5rem); line-height:1.03; letter-spacing:-.05em; }
        .hero p { max-width:760px; margin:0 auto 20px; color:#fff; text-shadow:0 1px 5px rgba(0,0,0,.7); font-size:.8rem; line-height:1.7; text-align:center; text-wrap:balance; }
        .search-panel { display:grid; grid-template-columns:1.35fr 1fr 1fr auto; gap:7px; max-width:790px; margin:auto; padding:8px; border:1px solid var(--line); border-radius:7px; background:#fff; box-shadow:0 8px 20px rgba(23,53,44,.1); }
        .search-panel input,.search-panel select { min-width:0; padding:10px; border:1px solid #dce5e0; border-radius:4px; color:var(--ink); background:#fff; font:inherit; font-size:.68rem; }
        .search-panel button,.button { padding:10px 14px; border:0; border-radius:4px; color:#fff; background:var(--orange); font:inherit; font-size:.68rem; font-weight:800; cursor:pointer; }
        .search-actions { display:flex; gap:7px; min-width:0; }
        .search-actions button { flex:1; min-width:0; }
        .search-actions .search-clear { display:flex; align-items:center; justify-content:center; padding:10px 12px; border:1px solid #dce5e0; border-radius:4px; color:var(--ink); background:#f5f7f6; font-size:.68rem; font-weight:700; white-space:nowrap; }
        .stats { display:grid; grid-template-columns:repeat(4,1fr); gap:8px; max-width:790px; margin:25px auto 0; }
        .stat { padding:10px; border:1px solid var(--line); border-radius:5px; background:#fff; text-align:left; }
        .stat strong { display:block; color:var(--green); font-size:1.05rem; }
        .stat span { color:var(--muted); font-size:.57rem; }
        .section { margin-bottom:14px; padding:17px; border:1px solid var(--line); border-radius:7px; background:#fff; }
        .section-head { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:13px; }
        .section h2 { margin:0; color:var(--green-dark); font-size:1.03rem; letter-spacing:-.025em; }
        .section-head p { max-width:340px; margin:0; color:var(--muted); font-size:.62rem; line-height:1.4; }
        .section-head a { color:var(--orange); font-size:.62rem; font-weight:800; }
        .trust-grid { display:grid; grid-template-columns:repeat(4,1fr); gap:8px; }
        .trust-card { min-height:116px; padding:12px; border:1px solid var(--line); border-radius:5px; background:#fbfcfb; }
        .trust-card:last-child { color:#fff; background:var(--green); }
        .trust-number { display:grid; place-items:center; width:24px; height:24px; margin-bottom:10px; border-radius:4px; color:#fff; background:var(--green); font-size:.6rem; font-weight:800; }
        .trust-card:last-child .trust-number { color:var(--green); background:#fff; }
        .trust-card h3 { margin:0 0 5px; font-size:.7rem; }
        .trust-card p { margin:0; color:var(--muted); font-size:.58rem; line-height:1.45; }
        .trust-card:last-child p { color:#cce7db; }
        .trust-toggle { flex:0 0 auto; padding:6px 9px; border:1px solid var(--line); border-radius:4px; color:var(--green); background:#fff; font:inherit; font-size:.55rem; font-weight:700; white-space:nowrap; cursor:pointer; }
        .trust-hidden-state { display:flex; align-items:center; justify-content:space-between; gap:10px; color:var(--muted); font-size:.62rem; }
        .trust-details[hidden],.trust-hidden-state[hidden] { display:none; }
        #resultados { scroll-margin-top:16px; }
        .directory-layout { display:grid; grid-template-columns:minmax(0,2fr) minmax(220px,1fr); gap:14px; }
        .featured-listing { display:grid; grid-template-columns:minmax(0,2fr) minmax(220px,1fr); gap:14px; }
        .business-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
        .search-pagination { display:flex; align-items:center; justify-content:center; gap:16px; margin-top:18px; font-size:.7rem; }
        .search-pagination a { padding:8px 12px; border:1px solid var(--line); border-radius:6px; color:var(--green); font-weight:700; }
        .search-pagination span { color:var(--muted); }
        .business-card { overflow:hidden; border:1px solid var(--line); border-radius:5px; background:#fff; }
        .business-card > img { display:block; width:100%; height:100px; min-height:100px; object-fit:cover; }
        .business-placeholder { display:grid; place-items:center; min-height:100px; padding:12px; color:#fff; background:var(--green-dark); font-size:.68rem; font-weight:800; text-align:center; }
        .business-body { padding:10px; }
        .tag { display:inline-block; padding:3px 6px; border-radius:10px; color:var(--green); background:#e8f5ee; font-size:.54rem; font-weight:800; }
        .business-body h3 { margin:7px 0 4px; font-size:.7rem; }
        .business-body p { margin:0; color:var(--muted); font-size:.57rem; }
        .business-body .description { margin-top:7px; line-height:1.4; }
        .info-empty { color:var(--muted); font-size:.7rem; line-height:1.5; }
        .promotions { display:grid; align-content:start; gap:9px; }
        .mini-promo { display:block; padding:11px; border-radius:5px; color:#fff; background:var(--green); }
        .mini-promo:nth-child(2) { background:#a54b04; }
        .mini-promo h3 { margin:0 0 5px; font-size:.72rem; }
        .mini-promo strong { display:block; margin-bottom:6px; font-size:1.25rem; }
        .mini-promo p { margin:0 0 8px; color:#d7efe3; font-size:.57rem; line-height:1.4; }
        .cta { display:flex; align-items:center; justify-content:space-between; gap:22px; padding:24px 28px; color:#fff; background:var(--green-dark); }
        .cta h2 { margin:0 0 6px; color:#fff; font-size:1.18rem; }
        .cta p { margin:0; color:#cce7db; font-size:.65rem; line-height:1.5; }
        .cta .button { white-space:nowrap; }
        .guarantee { display:flex; align-items:center; gap:12px; padding:14px; color:var(--muted); font-size:.6rem; }
        .guarantee b { color:var(--green); }
        footer { padding:12px 0 28px; color:var(--muted); text-align:center; font-size:.58rem; }
        footer a { margin-left:12px; color:inherit; text-decoration:underline; }
        @media (max-width:760px) { .site-search { display:none; } .nav-links { gap:10px; } .search-panel { grid-template-columns:1fr 1fr; } .search-panel input { grid-column:1 / 3; } .trust-grid { grid-template-columns:1fr 1fr; } .directory-layout,.featured-listing { grid-template-columns:1fr; } }
        @media (max-width:480px) { .container { width:min(100% - 20px,1050px); } .nav { gap:10px; } .nav-links { gap:8px; font-size:.66rem; } .nav-links a:last-child { padding:7px 8px; } .hero { padding-top:28px; } .hero h1 { font-size:clamp(2.35rem,9vw,2.8rem); } .search-panel { grid-template-columns:1fr; } .search-panel input { grid-column:auto; } .stats { grid-template-columns:1fr 1fr; } .trust-grid,.business-grid { grid-template-columns:1fr; } .cta { align-items:flex-start; flex-direction:column; padding:20px; } }
        .stat,.trust-card,.business-card,.mini-promo,.section,.guarantee,.search-panel,.cta { transition:transform .25s ease,box-shadow .25s ease,border-color .25s ease,background-color .25s ease; }
        .stat:hover,.trust-card:hover,.business-card:hover,.mini-promo:hover { transform:translateY(-5px); box-shadow:0 14px 28px rgba(23,53,44,.2); border-color:var(--orange); }
        .section:hover,.guarantee:hover { box-shadow:0 12px 30px rgba(23,53,44,.15); }
        .search-panel:hover,.search-panel:focus-within { transform:translateY(-2px); box-shadow:0 14px 30px rgba(23,53,44,.22); }
        .stat:hover strong { color:var(--orange); transform:scale(1.08); transform-origin:left; }
        .stat strong { transition:transform .25s ease,color .25s ease; }
        .trust-number { transition:transform .3s ease,background-color .3s ease; }
        .trust-card:hover .trust-number { transform:rotate(-8deg) scale(1.15); background:var(--orange); color:#fff; }
        .business-card > img { transition:transform .5s ease; }
        .business-card { cursor:pointer; }
        .business-card:hover > img { transform:scale(1.08); }
        .business-card { isolation:isolate; }
        .search-panel button,.button { transition:transform .2s ease,box-shadow .2s ease,filter .2s ease; }
        .search-panel button:hover,.button:hover { transform:translateY(-2px) scale(1.04); box-shadow:0 8px 18px rgba(214,106,22,.45); filter:brightness(1.08); }
        .search-panel button:active,.button:active { transform:scale(.97); }
        .search-panel input:hover,.search-panel select:hover { border-color:var(--orange); }
        .search-panel input:focus,.search-panel select:focus { outline:0; border-color:var(--orange); box-shadow:0 0 0 3px rgba(214,106,22,.2); }
        .nav-links a { transition:color .2s ease,transform .2s ease; }
        .nav-links a:hover { transform:translateY(-2px); color:var(--orange); }
        .guarantee:hover .avatar,.guarantee:hover > :first-child { transform:scale(1.12) rotate(8deg); }
        .guarantee > :first-child { transition:transform .3s ease; }
        .cta:hover { transform:translateY(-3px); box-shadow:0 16px 34px rgba(0,0,0,.35); }
        @media (prefers-reduced-motion:reduce) { *,*::before,*::after { transition:none !important; animation:none !important; transform:none !important; } }
    </style>
</head>
<body>
    <header class="topbar"><div class="container nav">
        <a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a>
        <div class="site-search">⌕ &nbsp; Busca lugares, ciudades...</div>
        <nav class="nav-links"><a href="index.php">Inicio</a><a href="login.php">Acceso</a></nav>
        <span class="avatar">●</span>
    </div></header>
    <?php if ($siteAnnouncements): ?><section class="container site-announcements" aria-label="Anuncios importantes">
        <div class="announce-slider" id="announceSlider">
        <?php foreach ($siteAnnouncements as $announcementIndex => $announcement):
            $announcementMedia = $announcement['media_path'] ? htmlspecialchars($announcement['media_path'], ENT_QUOTES, 'UTF-8') : '';
        ?>
            <article class="site-announcement">
                <?php if ($announcementMedia && $announcement['media_type'] === 'imagen'): ?><img class="announce-thumb" src="<?= $announcementMedia; ?>" alt="" loading="lazy"><?php elseif ($announcementMedia): ?><video class="announce-thumb" src="<?= $announcementMedia; ?>#t=0.1" preload="metadata" muted playsinline></video><?php endif; ?>
                <div class="announce-body"><h2><?= htmlspecialchars($announcement['title'], ENT_QUOTES, 'UTF-8'); ?></h2><p class="announce-excerpt"><?= htmlspecialchars($announcement['content'], ENT_QUOTES, 'UTF-8'); ?></p><button type="button" class="announce-open" data-index="<?= $announcementIndex; ?>">Ver anuncio</button></div>
            </article>
        <?php endforeach; ?>
        </div>
        <?php if (count($siteAnnouncements) > 1): ?><div class="announce-dots" id="announceDots"><?php foreach ($siteAnnouncements as $dotIndex => $unused): ?><button type="button" class="<?= $dotIndex === 0 ? 'on' : ''; ?>" aria-label="Anuncio <?= $dotIndex + 1; ?>"></button><?php endforeach; ?></div><?php endif; ?>
    </section>
    <div class="announce-modal" id="announceModal" role="dialog" aria-modal="true" aria-labelledby="announceModalTitle" hidden>
        <div class="announce-modal-card">
            <button type="button" class="announce-close" id="announceClose" aria-label="Cerrar anuncio">×</button>
            <div id="announceModalMedia"></div>
            <h2 id="announceModalTitle"></h2>
            <p id="announceModalText"></p>
        </div>
    </div>
    <script>
        (() => {
            const items = <?= json_encode(array_map(static fn ($item) => ['title' => $item['title'], 'content' => $item['content'], 'media' => $item['media_path'], 'type' => $item['media_type']], $siteAnnouncements), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
            const slider = document.getElementById('announceSlider');
            const dots = document.querySelectorAll('#announceDots button');
            slider.addEventListener('scroll', () => {
                const index = Math.round(slider.scrollLeft / slider.clientWidth);
                dots.forEach((dot, i) => dot.classList.toggle('on', i === index));
            }, { passive: true });
            dots.forEach((dot, i) => dot.addEventListener('click', () => slider.scrollTo({ left: i * slider.clientWidth, behavior: 'smooth' })));

            const modal = document.getElementById('announceModal');
            const mediaBox = document.getElementById('announceModalMedia');
            const close = () => { modal.hidden = true; mediaBox.replaceChildren(); document.body.style.overflow = ''; };
            document.querySelectorAll('.announce-open').forEach((button) => button.addEventListener('click', () => {
                const item = items[Number(button.dataset.index)];
                document.getElementById('announceModalTitle').textContent = item.title;
                document.getElementById('announceModalText').textContent = item.content;
                mediaBox.replaceChildren();
                if (item.media) {
                    const el = document.createElement(item.type === 'video' ? 'video' : 'img');
                    el.src = item.media;
                    if (item.type === 'video') { el.controls = true; el.autoplay = true; el.playsInline = true; } else { el.alt = item.title; }
                    mediaBox.appendChild(el);
                }
                modal.hidden = false;
                document.body.style.overflow = 'hidden';
                document.getElementById('announceClose').focus();
            }));
            document.getElementById('announceClose').addEventListener('click', close);
            modal.addEventListener('click', (event) => { if (event.target === modal) close(); });
            document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !modal.hidden) close(); });
        })();
    </script><?php endif; ?>
    <main>
        <section class="hero">
            <div class="container">
                <span class="eyebrow">✦ Negocios locales verificados</span>
                <h1>CONOCE HIDALGO</h1>
                <p>Hidalgo es una tierra diversa de contrastes deslumbrantes: desde sus majestuosas montañas, cañones y aguas termales, hasta las extensas llanuras del valle y sus pintorescos pueblos llenos de historia. Un estado rico en tradiciones, naturaleza y una gastronomía inolvidable que enamora a cualquier visitante.</p>
                <form class="search-panel" action="index.php#resultados" method="GET">
                    <input type="search" name="q" value="<?= htmlspecialchars($searchText, ENT_QUOTES, 'UTF-8'); ?>" placeholder="¿Qué estás buscando?" aria-label="Buscar negocio">
                    <select name="municipio" aria-label="Municipio">
                        <option value="">Todos los municipios</option>
                        <?php foreach ($municipalities as $municipality): ?>
                            <option value="<?= htmlspecialchars($municipality, ENT_QUOTES, 'UTF-8'); ?>" <?= $municipalityFilter === $municipality ? 'selected' : ''; ?>><?= htmlspecialchars($municipality, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select name="categoria" aria-label="Categoría">
                        <option value="">Todas las categorías</option>
                        <?php foreach ($businessCategories as $category): ?>
                            <option value="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8'); ?>" <?= $categoryFilter === $category ? 'selected' : ''; ?>><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="search-actions">
                        <button type="submit">Buscar negocios</button>
                        <button class="search-clear" id="clear-search" type="button">Limpiar</button>
                    </div>
                </form>
                <div class="stats">
                    <div class="stat"><strong>100%</strong><span>negocios verificados</span></div>
                    <div class="stat"><strong><?= $directoryAvailable ? number_format($directoryStats['businesses']) : '—'; ?></strong><span>locales verificados</span></div>
                    <div class="stat"><strong><?= $directoryAvailable ? number_format($directoryStats['municipalities']) : '—'; ?></strong><span>municipios cubiertos</span></div>
                    <div class="stat"><strong><?= $directoryAvailable ? number_format($directoryStats['reviews']) : '—'; ?></strong><span>reseñas publicadas</span></div>
                </div>
            </div>
        </section>
        <div class="container">
            <section class="section" aria-label="Estándar de confianza">
                <div class="trust-details" id="trust-details">
                    <div class="section-head">
                        <div><h2>Estándar de confianza Conoce Hidalgo</h2></div>
                        <p>La diferencia está en los detalles: negocios reales, información comprobada y reseñas útiles.</p>
                        <button class="trust-toggle" id="hide-trust" type="button" aria-controls="trust-details" aria-expanded="true" hidden>Ocultar</button>
                    </div>
                    <div class="trust-grid">
                        <article class="trust-card"><div class="trust-number">01</div><h3>Solicitud verificada</h3><p>Revisamos los datos antes de iniciar el proceso.</p></article>
                        <article class="trust-card"><div class="trust-number">02</div><h3>Visita presencial</h3><p>Confirmamos que el negocio existe y está activo.</p></article>
                        <article class="trust-card"><div class="trust-number">03</div><h3>Calidad y claridad</h3><p>Publicamos información útil y actualizada.</p></article>
                        <article class="trust-card"><div class="trust-number">04</div><h3>Estás en buenas manos</h3><p>Una guía local pensada para ayudarte a elegir.</p></article>
                    </div>
                </div>
                <div class="trust-hidden-state" id="trust-hidden-state" hidden>
                    <span>Estándar de confianza oculto</span>
                    <button class="trust-toggle" id="show-trust" type="button" aria-controls="trust-details" aria-expanded="false">Mostrar sección</button>
                </div>
            </section>
            <section class="section" id="resultados"><div class="section-head"><h2><?= $hasSearchFilters ? 'Resultados de búsqueda' : 'Comercios destacados con verificación vigente'; ?></h2><?php if ($directoryAvailable && $hasSearchFilters): ?><p><?= number_format($totalMatchingBusinesses); ?> negocio<?= $totalMatchingBusinesses === 1 ? '' : 's'; ?> encontrado<?= $totalMatchingBusinesses === 1 ? '' : 's'; ?> con los filtros seleccionados.</p><?php elseif ($directoryAvailable): ?><p><?= number_format($directoryStats['businesses']); ?> negocios publicados y verificados.</p><?php endif; ?></div>
                <div class="featured-listing"><div>
                <?php if (!$directoryAvailable): ?>
                    <p class="info-empty" role="status">No fue posible cargar los negocios en este momento. Inténtalo de nuevo más tarde.</p>
                <?php elseif ($publishedBusinesses): ?>
                    <div class="business-grid">
                        <?php foreach ($publishedBusinesses as $publishedBusiness): ?>
                            <a class="business-card" href="negocio.php?id=<?= (int) $publishedBusiness['id']; ?>">
                                <?php if ($publishedBusiness['photo_path']): ?>
                                    <img src="<?= htmlspecialchars($publishedBusiness['photo_path'], ENT_QUOTES, 'UTF-8'); ?>" alt="Fotografía de <?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy">
                                <?php else: ?>
                                    <div class="business-placeholder"><?= htmlspecialchars($publishedBusiness['category'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php endif; ?>
                                <div class="business-body">
                                    <span class="tag"><?= htmlspecialchars($publishedBusiness['category'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <h3><?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                    <p>📍 <?= htmlspecialchars($publishedBusiness['municipality'], ENT_QUOTES, 'UTF-8'); ?><?php if ((int) $publishedBusiness['review_count'] > 0): ?> · ★ <?= number_format((float) $publishedBusiness['average_rating'], 1); ?> (<?= number_format((int) $publishedBusiness['review_count']); ?>)<?php endif; ?></p>
                                    <?php if (trim((string) ($publishedBusiness['description'] ?? '')) !== ''): ?><p class="description"><?= htmlspecialchars((string) $publishedBusiness['description'], ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="info-empty"><?= $hasSearchFilters ? 'No encontramos negocios publicados que coincidan con estos filtros. Prueba con otra categoría o municipio.' : 'Aún no hay negocios publicados. Cuando se aprueben y publiquen los primeros registros, aparecerán aquí.'; ?></p>
                <?php endif; ?>
                <?php if ($directoryAvailable && $hasSearchFilters && $totalMatchingBusinesses > $resultsPerPage): ?>
                    <?php
                    $lastPage = (int) ceil($totalMatchingBusinesses / $resultsPerPage);
                    $searchParameters = array_filter([
                        'q' => $searchText,
                        'municipio' => $municipalityFilter,
                        'categoria' => $categoryFilter,
                    ], static fn (string $value): bool => $value !== '');
                    ?>
                    <nav class="search-pagination" aria-label="Páginas de resultados">
                        <?php if ($currentPage > 1): ?>
                            <a href="index.php?<?= htmlspecialchars(http_build_query($searchParameters + ['pagina' => $currentPage - 1]), ENT_QUOTES, 'UTF-8'); ?>">Anterior</a>
                        <?php endif; ?>
                        <span>Página <?= $currentPage; ?> de <?= $lastPage; ?></span>
                        <?php if ($currentPage < $lastPage): ?>
                            <a href="index.php?<?= htmlspecialchars(http_build_query($searchParameters + ['pagina' => $currentPage + 1]), ENT_QUOTES, 'UTF-8'); ?>">Siguiente</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
                </div><aside class="promotions">
                    <?php if ($activeCoupons): ?>
                        <?php foreach ($activeCoupons as $coupon): ?>
                            <a class="mini-promo" href="negocio.php?id=<?= (int) $coupon['business_id']; ?>#cupones">
                                <h3><?= htmlspecialchars($coupon['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                <strong><?= htmlspecialchars($coupon['business_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                <p><?= $formatPercent($coupon['discount_value']); ?>% de descuento · Válida hasta <?= htmlspecialchars(date('d/m/Y', strtotime($coupon['valid_until'])), ENT_QUOTES, 'UTF-8'); ?></p>
                            </a>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="mini-promo"><h3>Promociones</h3><p><?= $directoryAvailable ? 'Cuando haya promociones activas, aparecerán aquí.' : 'Las promociones no están disponibles en este momento.'; ?></p></div>
                    <?php endif; ?>
                </aside></div>
            </section>
            <section class="section cta"><div><h2>¿Tienes un negocio en Hidalgo?</h2><p>Obtén visibilidad, verificación presencial y conecta con nuevos clientes.</p></div><a class="button" href="registro.php">Registrar mi negocio</a></section>
            <section class="section guarantee"><span class="avatar">✓</span><span><b>Garantía Conoce Hidalgo</b><br>Información revisada y negocios visitados presencialmente.</span></section>
        </div>
    </main>
    <footer>Conoce Hidalgo · Directorio local verificado <a href="aviso-legal.php">Aviso legal</a><a href="terminos-negocios.php">Términos para negocios</a><a href="sanciones.php">Moderación y sanciones</a><a href="politica-cookies.php">Política de cookies</a></footer>
    <script>
        const trustDetails = document.querySelector('#trust-details');
        const trustHiddenState = document.querySelector('#trust-hidden-state');
        const hideTrustButton = document.querySelector('#hide-trust');
        const showTrustButton = document.querySelector('#show-trust');
        const trustVisibilityKey = 'conoce-hidalgo-trust-section-hidden';
        const setTrustVisible = (isVisible, persist = true) => {
            trustDetails.hidden = !isVisible;
            trustHiddenState.hidden = isVisible;
            hideTrustButton.setAttribute('aria-expanded', String(isVisible));
            showTrustButton.setAttribute('aria-expanded', String(isVisible));
            if (persist) {
                try {
                    localStorage.setItem(trustVisibilityKey, isVisible ? '0' : '1');
                } catch (error) {
                    console.warn('No fue posible guardar la preferencia de visibilidad del estándar de confianza.', error);
                }
            }
        };

        let trustIsVisible = true;
        try {
            trustIsVisible = localStorage.getItem(trustVisibilityKey) !== '1';
        } catch (error) {
            console.warn('No fue posible leer la preferencia de visibilidad del estándar de confianza.', error);
        }
        setTrustVisible(trustIsVisible, false);
        hideTrustButton.hidden = false;
        hideTrustButton.addEventListener('click', () => setTrustVisible(false));
        showTrustButton.addEventListener('click', () => setTrustVisible(true));
        document.querySelector('#clear-search').addEventListener('click', () => {
            window.location.assign('index.php');
        });
    </script>
</body>
</html>
