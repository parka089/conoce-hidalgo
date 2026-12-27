<?php
require_once __DIR__ . '/../app/Consent.php';
\App\Consent::requireAcceptance();

$searchParameters = [];
foreach (['q', 'municipio', 'categoria'] as $parameter) {
    $value = $_GET[$parameter] ?? '';
    if (is_string($value) && trim($value) !== '') {
        $searchParameters[$parameter] = trim($value);
    }
}
$queryString = http_build_query($searchParameters);
header('Location: index.php' . ($queryString !== '' ? '?' . $queryString : ''));
exit;

require_once __DIR__ . '/../app/Database.php';

use App\Database;

$config = include __DIR__ . '/../app/config.php';
$query = trim($_GET['q'] ?? '');
$state = trim($_GET['estado'] ?? '');
$municipality = trim($_GET['municipio'] ?? '');
$isHidalgo = $state === 'Hidalgo';
$mapUrl = $isHidalgo
    ? 'https://www.google.com/maps?q=Hidalgo%2C%20Mexico&z=8&output=embed'
    : ($config['google_maps']['embed_url'] ?? 'https://www.google.com/maps?q=Pachuca%20Hidalgo&z=11&output=embed');
$registeredBusinesses = [];

try {
    $connection = Database::getConnection();
    $businessQuery = $connection->query("SELECT id, name, category, municipality, description FROM businesses WHERE is_published = 1 AND verification_status = 'aprobado' ORDER BY name ASC");
    $registeredBusinesses = $businessQuery->fetchAll();
} catch (Throwable $exception) {
    $registeredBusinesses = [];
}
$placeCount = 3 + count($registeredBusinesses);
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isHidalgo ? 'Hidalgo' : 'Buscar negocios'; ?> - <?= $config['app_name']; ?></title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            background: #f8fafc;
            color: #0f172a;
        }
        .container {
            max-width: 1180px;
            margin: 0 auto;
            padding: 24px 16px 32px;
        }
        .topbar {
            background: #fffdf8;
            border-bottom: 1px solid #dce5e5;
        }
        .topbar-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            max-width: 1180px;
            margin: 0 auto;
            padding: 18px 16px;
        }
        .brand {
            color: #192b3a;
            font-family: Georgia, serif;
            font-size: 1.45rem;
            font-weight: 700;
            text-decoration: none;
        }
        .brand span {
            display: block;
            font-family: Arial, sans-serif;
            font-size: .55rem;
            letter-spacing: .25em;
            text-transform: uppercase;
        }
        .back-link {
            color: #287e79;
            font-weight: 700;
            text-decoration: none;
        }
        .intro {
            padding: 42px 0 20px;
        }
        .intro h1 {
            margin-bottom: 8px;
            font-size: clamp(2rem, 4vw, 3.4rem);
        }
        .intro p { color: #647381; }
        .search-box {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            padding: 20px;
            margin-bottom: 24px;
        }
        .filters {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 16px;
        }
        .filters input, .filters select, .filters button {
            width: 100%;
            padding: 14px 14px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            font-size: 1rem;
            min-height: 48px;
        }
        .filters button {
            background: #0f766e;
            color: white;
            border: none;
            font-weight: 700;
        }
        .results-note {
            color: #647381;
            margin: 0 0 18px;
        }
        @media (max-width: 480px) {
            body {
                font-size: 15px;
            }
            h1 {
                font-size: 1.8rem;
                line-height: 1.2;
            }
            .search-box {
                padding: 14px;
            }
            .filters {
                grid-template-columns: 1fr;
            }
            .map-shell iframe {
                min-height: 240px;
            }
        }
        .map-shell {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            overflow: hidden;
            margin-bottom: 24px;
            box-shadow: 0 12px 32px rgba(15, 23, 42, 0.06);
        }
        .map-shell iframe {
            display: block;
            width: 100%;
            min-height: 320px;
            border: 0;
        }
        .card-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 20px;
        }
        .card {
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            padding: 16px;
        }
        .tag {
            display: inline-block;
            background: #ecfdf5;
            color: #065f46;
            border-radius: 999px;
            padding: 6px 10px;
            font-size: 0.8rem;
            font-weight: bold;
        }
        :root { --ink:#182b38; --muted:#687780; --teal:#71c6bf; --line:#e4e9e8; }
        * { box-sizing: border-box; }
        body { font-family:'DM Sans',sans-serif; color:var(--ink); background:#fff; }
        .container { width:min(1020px,calc(100% - 32px)); max-width:none; }
        .topbar { position:sticky; top:0; z-index:5; background:rgba(255,255,255,.92); backdrop-filter:blur(12px); }
        .topbar-inner { min-height:76px; gap:26px; padding:0; }
        .brand { margin-right:auto; font-family:'Playfair Display',serif; font-size:1.15rem; line-height:.9; }
        .site-search { width:min(335px,34vw); padding:10px 16px; border-radius:24px; background:#f1f4f3; color:#849096; font-size:.82rem; }
        .site-search::before { content:'⌕'; margin-right:8px; font-size:1.2rem; }
        .nav-links { display:flex; align-items:center; gap:22px; font-size:.86rem; font-weight:700; }
        .nav-links a:last-child { padding:11px 14px; border-radius:6px; color:#4f70bc; background:#eef2ff; }
        .user-badge { display:grid; place-items:center; width:34px; height:34px; border-radius:50%; color:#fff; background:var(--teal); }
        .hero-region { display:grid; align-items:center; min-height:228px; color:#fff; background:linear-gradient(90deg,rgba(10,20,24,.82),rgba(10,20,24,.35)),url('https://images.unsplash.com/photo-1518105779142-d975f22f1b0a?auto=format&fit=crop&w=1800&q=85') center 42%/cover; }
        .hero-region h1 { margin:0 0 8px; font-size:clamp(2.2rem,4vw,3.3rem); }
        .hero-region p { max-width:600px; margin:0; color:rgba(255,255,255,.84); }
        .toolbar { display:flex; align-items:center; gap:10px; padding:16px 0; border-bottom:1px solid var(--line); }
        .toolbar select { min-width:180px; padding:9px 12px; border:1px solid #d7dedd; border-radius:6px; background:#fff; color:var(--ink); }
        .toolbar-note { margin-left:auto; color:var(--muted); font-size:.82rem; }
        .map-toggle { margin-left:18px; color:var(--ink); font-weight:700; }
        .map-toggle-button { display:inline-flex; align-items:center; border:0; padding:0; color:inherit; background:transparent; font:inherit; cursor:pointer; }
        .switch { display:inline-block; position:relative; width:31px; height:18px; margin-left:7px; border-radius:10px; background:var(--teal); vertical-align:middle; }
        .switch::after { content:''; position:absolute; top:2px; right:3px; width:13px; height:13px; border-radius:50%; background:#fff; }
        .content-grid { display:grid; grid-template-columns:minmax(0,540px) minmax(360px,1fr); gap:24px; align-items:start; padding:24px 0 60px; }
        .content-grid .map-shell { position:sticky; top:100px; margin:0; border-radius:12px; }
        .content-grid .map-shell iframe { min-height:440px; }
        .content-grid.map-hidden { grid-template-columns:1fr; }
        .map-shell.is-hidden { display:none; }
        .content-grid .card-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; }
        .content-grid .card { overflow:hidden; padding:0; border-radius:12px; box-shadow:0 7px 22px rgba(24,43,56,.06); }
        .card-link { display:block; }
        .card-image { display:grid; place-items:center; min-height:150px; padding:22px; color:#fff; background:#151515; text-align:center; font-family:'Playfair Display',serif; }
        .card-body { padding:15px; }
        .content-grid .card h3 { margin:12px 0 8px; font-size:1rem; }
        .content-grid .card p { margin:6px 0; font-size:.8rem; line-height:1.5; }
        .status { color:#ee6b4d !important; font-weight:700; }
        @media (max-width:760px) { .site-search { display:none; } .nav-links { gap:10px; font-size:.78rem; } .content-grid { grid-template-columns:1fr; } .content-grid .map-shell { position:static; grid-row:1; } }
        @media (max-width:480px) { .container { width:min(100% - 20px,1120px); } .toolbar { flex-wrap:wrap; } .toolbar-note { width:100%; margin-left:0; } .content-grid .card-grid { grid-template-columns:1fr; } }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a>
            <div class="site-search">Busca lugares, ciudades...</div>
            <nav class="nav-links">
                <a href="index.php">Inicio</a>
                <a href="buscar.php">Categorías</a>
                <a href="buscar.php?estado=Hidalgo">Ubicaciones</a>
            </nav>
            <span class="user-badge">●</span>
        </div>
    </header>
    <?php if ($isHidalgo): ?>
        <section class="hero-region"><div class="container"><h1>Hidalgo</h1><p>Pachuca de Soto, capital de Hidalgo, es conocida como «La Bella Airosa» por sus fuertes vientos.</p></div></section>
    <?php endif; ?>
    <div class="container">
        <div class="intro">
            <h1>Explora negocios en Hidalgo</h1>
            <p>Busca por estado, municipio, categoría o nombre de negocio.</p>
        </div>
        <div class="search-box">
            <form class="filters" method="GET" action="buscar.php">
                <input type="search" name="q" value="<?= htmlspecialchars($query, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Nombre del negocio">
                <select>
                    <option>Categoría</option>
                    <option>Fondas</option>
                    <option>Talleres</option>
                    <option>Hospedajes</option>
                    <option>Estéticas</option>
                    <option>Refaccionarias</option>
                    <option>Cafeterías</option>
                </select>
                <select name="municipio">
                    <option value="">Municipio</option>
                    <option value="Pachuca" <?= $municipality === 'Pachuca' ? 'selected' : ''; ?>>Pachuca</option>
                    <option value="Mineral de la Reforma" <?= $municipality === 'Mineral de la Reforma' ? 'selected' : ''; ?>>Mineral de la Reforma</option>
                    <option value="Tulancingo" <?= $municipality === 'Tulancingo' ? 'selected' : ''; ?>>Tulancingo</option>
                    <option value="Ixmiquilpan" <?= $municipality === 'Ixmiquilpan' ? 'selected' : ''; ?>>Ixmiquilpan</option>
                    <option value="Tizayuca" <?= $municipality === 'Tizayuca' ? 'selected' : ''; ?>>Tizayuca</option>
                </select>
                <select>
                    <option>Valoración</option>
                    <option>4.5+</option>
                    <option>4.0+</option>
                    <option>3.5+</option>
                </select>
                <button type="submit">Buscar negocios</button>
                <?php if ($isHidalgo): ?><input type="hidden" name="estado" value="Hidalgo"><?php endif; ?>
            </form>
        </div>

        <?php if ($isHidalgo): ?>
            <div class="toolbar"><span class="toolbar-note"><?= number_format($placeCount); ?> lugares <button class="map-toggle-button" id="map-toggle" type="button" aria-controls="business-map" aria-pressed="true"><span class="map-toggle">Mapa</span><span class="switch"></span></button></span></div>
        <?php endif; ?>
        <p class="results-note">
            <?= $municipality !== '' ? 'Resultados para ' . htmlspecialchars($municipality, ENT_QUOTES, 'UTF-8') . ', Hidalgo.' : 'Negocios destacados en Hidalgo.'; ?>
        </p>

        <div class="content-grid" id="business-content">
        <div class="card-grid">
            <a class="card-link" href="negocio.php?id=1"><article class="card"><div class="card-image">La Cabaña<br>de Hidalgo</div><div class="card-body"><span class="tag">Fonda</span><h3>La Cabaña de Hidalgo</h3><p class="status">● Abierto</p><p>📍 Pachuca</p><p>Comida tradicional hidalguense y ambiente familiar.</p></div></article></a>
            <a class="card-link" href="negocio.php?id=2"><article class="card"><div class="card-image">Casa del<br>Café</div><div class="card-body"><span class="tag">Cafetería</span><h3>Casa del Café</h3><p class="status">● Abierto</p><p>📍 Tulancingo</p><p>Café local, repostería y espacios para compartir.</p></div></article></a>
            <a class="card-link" href="negocio.php?id=3"><article class="card"><div class="card-image">AutoCare<br>Plus</div><div class="card-body"><span class="tag">Servicios</span><h3>AutoCare Plus</h3><p>📍 Mineral de la Reforma</p><p>Servicio confiable para tu automóvil.</p></div></article></a>
            <?php foreach ($registeredBusinesses as $registeredBusiness): ?>
                <a class="card-link" href="negocio.php?id=<?= (int) $registeredBusiness['id']; ?>"><article class="card"><div class="card-image"><?= htmlspecialchars($registeredBusiness['name'], ENT_QUOTES, 'UTF-8'); ?></div><div class="card-body"><span class="tag"><?= htmlspecialchars($registeredBusiness['category'], ENT_QUOTES, 'UTF-8'); ?></span><h3><?= htmlspecialchars($registeredBusiness['name'], ENT_QUOTES, 'UTF-8'); ?></h3><p class="status">● Verificado</p><p>📍 <?= htmlspecialchars($registeredBusiness['municipality'], ENT_QUOTES, 'UTF-8'); ?></p><p><?= htmlspecialchars($registeredBusiness['description'] ?? 'Negocio local verificado de Hidalgo.', ENT_QUOTES, 'UTF-8'); ?></p></div></article></a>
            <?php endforeach; ?>
        </div>
        <div class="map-shell" id="business-map">
            <iframe
                title="Mapa de negocios en Hidalgo"
                loading="lazy"
                referrerpolicy="no-referrer-when-downgrade"
                src="<?= htmlspecialchars($mapUrl, ENT_QUOTES, 'UTF-8'); ?>">
            </iframe>
        </div>
        </div>
    </div>
    <?php if ($isHidalgo): ?>
    <script>
        const mapToggle = document.querySelector('#map-toggle');
        const mapPanel = document.querySelector('#business-map');
        const businessContent = document.querySelector('#business-content');

        mapToggle.addEventListener('click', () => {
            const mapIsVisible = mapToggle.getAttribute('aria-pressed') === 'true';
            mapToggle.setAttribute('aria-pressed', String(!mapIsVisible));
            mapPanel.classList.toggle('is-hidden', mapIsVisible);
            businessContent.classList.toggle('map-hidden', mapIsVisible);
        });
    </script>
    <?php endif; ?>
</body>
</html>
