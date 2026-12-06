<?php
header('Location: index.php');
exit;

require_once __DIR__ . '/../app/Database.php';

use App\Database;

$config = include __DIR__ . '/../app/config.php';
$registeredPlaces = 0;

try {
    $connection = Database::getConnection();
    $countQuery = $connection->query("SELECT COUNT(*) FROM businesses WHERE is_published = 1 AND verification_status = 'aprobado'");
    $registeredPlaces = (int) $countQuery->fetchColumn();
} catch (Throwable $exception) {
    $registeredPlaces = 0;
}
$placeCount = 3 + $registeredPlaces;
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ubicaciones destacadas - <?= $config['app_name']; ?></title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --ink:#182b38; --muted:#687780; --teal:#71c6bf; --line:#e4e9e8; }
        * { box-sizing:border-box; }
        body { margin:0; color:var(--ink); background:#fff; font-family:'DM Sans',sans-serif; }
        a { color:inherit; text-decoration:none; }
        .container { width:min(1020px,calc(100% - 32px)); margin:0 auto; }
        .topbar { position:sticky; top:0; z-index:5; background:rgba(255,255,255,.92); border-bottom:1px solid rgba(24,43,56,.08); backdrop-filter:blur(12px); }
        .nav { display:flex; align-items:center; gap:26px; min-height:76px; }
        .brand { margin-right:auto; font-family:'Playfair Display',serif; font-size:1.15rem; font-weight:800; line-height:.9; }
        .brand span { display:block; font-family:'DM Sans',sans-serif; font-size:.52rem; letter-spacing:.24em; text-transform:uppercase; }
        .site-search { width:min(335px,34vw); padding:10px 16px; border-radius:24px; background:#f1f4f3; color:#849096; font-size:.82rem; }
        .site-search::before { content:'⌕'; margin-right:8px; color:var(--ink); font-size:1.2rem; }
        .nav-links { display:flex; align-items:center; gap:22px; font-size:.86rem; font-weight:700; }
        .nav-links a:last-child { padding:11px 14px; border-radius:6px; color:#4f70bc; background:#eef2ff; }
        .user-badge { display:grid; place-items:center; width:34px; height:34px; border-radius:50%; color:#fff; background:var(--teal); }
        .hero { display:grid; place-items:center; min-height:228px; color:#fff; text-align:center; background:linear-gradient(90deg,rgba(10,20,24,.76),rgba(10,20,24,.42)),url('https://images.unsplash.com/photo-1518105779142-d975f22f1b0a?auto=format&fit=crop&w=1800&q=85') center/cover; }
        .hero h1 { margin:0 0 10px; font-size:clamp(2.2rem,4vw,3.3rem); letter-spacing:-.04em; }
        .hero p { margin:0; color:rgba(255,255,255,.84); }
        .locations { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:22px; padding:40px 0 110px; }
        .location-card { overflow:hidden; border-radius:12px; border:1px solid var(--line); background:#fff; box-shadow:0 9px 28px rgba(24,43,56,.08); transition:transform .2s ease,box-shadow .2s ease; }
        .location-card:hover { transform:translateY(-4px); box-shadow:0 14px 32px rgba(24,43,56,.14); }
        .location-card img { display:block; width:100%; aspect-ratio:1/1.12; object-fit:cover; }
        .location-info { padding:14px 16px 18px; }
        .location-info h2 { margin:0 0 4px; font-size:1.08rem; }
        .location-info p { margin:0; color:var(--muted); font-size:.82rem; }
        .empty-state { padding:70px 20px 120px; color:var(--muted); text-align:center; }
        @media (max-width:760px) { .site-search { display:none; } .nav-links { gap:10px; font-size:.78rem; } .locations { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media (max-width:480px) { .container { width:min(100% - 20px,1120px); } .nav { min-height:64px; gap:10px; } .nav-links a:nth-child(1),.nav-links a:nth-child(2) { display:none; } .locations { grid-template-columns:1fr; padding-top:24px; } }
    </style>
</head>
<body>
    <header class="topbar"><div class="container nav">
        <a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a>
        <div class="site-search">Busca lugares, ciudades...</div>
        <nav class="nav-links"><a href="index.php">Inicio</a><a href="buscar.php">Categorías</a><a href="ubicaciones.php">Ubicaciones</a></nav>
        <span class="user-badge">●</span>
    </div></header>
    <section class="hero"><div><h1>Ubicaciones destacadas</h1><p>Explora la plataforma por zona geográfica.</p></div></section>
    <main class="container">
        <section class="locations">
            <a class="location-card" href="buscar.php?estado=Hidalgo">
                <img src="https://images.unsplash.com/photo-1518105779142-d975f22f1b0a?auto=format&fit=crop&w=700&q=85" alt="Vista nocturna de Hidalgo">
                    <div class="location-info"><h2>Hidalgo</h2><p><?= number_format($placeCount); ?> lugares</p></div>
            </a>
        </section>
    </main>
</body>
</html>
