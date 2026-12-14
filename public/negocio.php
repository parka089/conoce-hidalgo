<?php
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Billing.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Auth;
use App\Billing;
use App\Database;

\App\Consent::requireAcceptance();
$config = include __DIR__ . '/../app/config.php';
$formatPercent = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
Auth::startSession();
$reviewCsrfToken = $_SESSION['public_review_csrf'] ??= bin2hex(random_bytes(32));
$reviewVoterCookieName = 'public_review_voter';
$reviewVoterToken = $_COOKIE[$reviewVoterCookieName] ?? '';
if (!is_string($reviewVoterToken) || !preg_match('/\A[a-f0-9]{64}\z/', $reviewVoterToken)) {
    $reviewVoterToken = bin2hex(random_bytes(32));
    setcookie($reviewVoterCookieName, $reviewVoterToken, [
        'expires' => time() + 31536000,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[$reviewVoterCookieName] = $reviewVoterToken;
}
$reviewVoterHash = hash('sha256', $reviewVoterToken);
$reviewNotice = $_SESSION['public_review_notice'] ?? '';
$showReviewForm = false;
unset($_SESSION['public_review_notice']);
$containsProfanity = static function (string $comment): bool {
    $normalizedComment = mb_strtolower($comment, 'UTF-8');
    $normalizedComment = strtr($normalizedComment, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'ü' => 'u', 'ñ' => 'n',
    ]);
    $prohibitedWords = [
        'cabron', 'cabrona', 'cabrones', 'cabronas',
        'chingar', 'chingada', 'chingado', 'chingados', 'chingadas', 'chinguen',
        'culero', 'culera', 'culeros', 'culeras',
        'mamon', 'mamona', 'mamones', 'mamada', 'mamadas',
        'mierda', 'mierdas',
        'pendejo', 'pendeja', 'pendejos', 'pendejas', 'pendejada', 'pendejadas',
        'pinche', 'pinches',
        'puta', 'putas', 'puto', 'putos',
        'verga', 'vergas',
    ];
    foreach ($prohibitedWords as $word) {
        $characters = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
        $pattern = '/(?<![\p{L}\p{N}])' . implode('[^\p{L}\p{N}]*', $characters) . '(?![\p{L}\p{N}])/u';
        if (preg_match($pattern, $normalizedComment) === 1) {
            return true;
        }
    }

    return false;
};
$businessId = (int) ($_GET['id'] ?? 0);
$publishedBusiness = null;
$publicCoupons = [];
$publicAnnouncements = [];
$publicMenuPdfPath = null;
$publicLogoPath = null;
$publicReviews = [];
$publicPhotos = [];
$publicRating = 0;
$publicReviewCount = 0;
if ($businessId > 0) {
    try {
        $connection = Database::getConnection();
        $logoColumnCheck = $connection->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'logo_path'");
        $logoColumnCheck->execute();
        $logoColumnReady = (bool) $logoColumnCheck->fetchColumn();
        $logoColumn = $logoColumnReady ? ', logo_path' : '';
        $tiktokColumnCheck = $connection->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'tiktok_url'");
        $tiktokColumnCheck->execute();
        $tiktokColumn = $tiktokColumnCheck->fetchColumn() ? ', tiktok_url' : '';
        $publishedQuery = $connection->prepare("SELECT id, name, category, municipality, address, phone, description, video_path, business_hours, facebook_url, instagram_url, whatsapp_phone, comments_enabled{$logoColumn}{$tiktokColumn} FROM businesses b WHERE b.id = :business_id AND b.is_published = 1 AND b.verification_status = 'aprobado' AND " . Billing::publicSubscriptionCondition('b') . " LIMIT 1");
        $publishedQuery->execute(['business_id' => $businessId]);
        $publishedBusiness = $publishedQuery->fetch() ?: null;
        if ($publishedBusiness) {
            if (is_string($publishedBusiness['logo_path']) && preg_match('/\Auploads\/businesses\/[a-f0-9]{32}\.(png|jpe?g)\z/', $publishedBusiness['logo_path'])
                && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $publishedBusiness['logo_path']))) {
                $publicLogoPath = $publishedBusiness['logo_path'];
            }
            $photoQuery = $connection->prepare('SELECT file_path, is_cover FROM business_photos WHERE business_id = :business_id ORDER BY display_order, id');
            $photoQuery->execute(['business_id' => $businessId]);
            $publicPhotos = $photoQuery->fetchAll();
            $couponQuery = $connection->prepare("SELECT id, title, description, discount_value, redemption_limit, valid_from, valid_until FROM coupons WHERE business_id = :business_id AND status = 'activo' AND valid_from <= NOW() AND valid_until >= NOW() ORDER BY created_at DESC");
            $couponQuery->execute(['business_id' => $businessId]);
            $publicCoupons = $couponQuery->fetchAll();
            $announcementQuery = $connection->prepare("SELECT title, content, ends_at FROM business_announcements WHERE business_id = :business_id AND status = 'activo' AND starts_at <= NOW() AND ends_at >= NOW() ORDER BY created_at DESC");
            $announcementQuery->execute(['business_id' => $businessId]);
            $publicAnnouncements = $announcementQuery->fetchAll();
            $menuPdfColumnCheck = $connection->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'menu_pdf_path'");
            $menuPdfColumnCheck->execute();
            if ($menuPdfColumnCheck->fetchColumn()) {
                $menuPdfQuery = $connection->prepare('SELECT menu_pdf_path FROM businesses WHERE id = :business_id');
                $menuPdfQuery->execute(['business_id' => $businessId]);
                $menuPdfPath = $menuPdfQuery->fetchColumn();
                if (is_string($menuPdfPath) && preg_match('/\Auploads\/businesses\/[a-f0-9]{32}\.pdf\z/', $menuPdfPath)
                    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $menuPdfPath))) {
                    $publicMenuPdfPath = $menuPdfPath;
                }
            }
            $reviewSummaryQuery = $connection->prepare("SELECT COUNT(*) AS review_count, COALESCE(AVG(rating), 0) AS average_rating FROM reviews WHERE business_id = :business_id AND moderation_status = 'aprobado'");
            $reviewSummaryQuery->execute(['business_id' => $businessId]);
            $reviewSummary = $reviewSummaryQuery->fetch();
            $publicReviewCount = (int) $reviewSummary['review_count'];
            $publicRating = (float) $reviewSummary['average_rating'];
            $publicReviewQuery = $connection->prepare("SELECT r.id, r.rating, r.comment, r.business_reply, r.business_replied_at, r.created_at, COALESCE(r.reviewer_name, u.name, 'Visitante') AS reviewer_name, (SELECT COUNT(*) FROM review_likes rl WHERE rl.review_id = r.id) AS like_count, EXISTS(SELECT 1 FROM review_likes rl WHERE rl.review_id = r.id AND rl.voter_token_hash = :voter_token_hash) AS has_liked FROM reviews r LEFT JOIN users u ON u.id = r.user_id WHERE r.business_id = :business_id AND r.moderation_status = 'aprobado' ORDER BY like_count DESC, r.created_at DESC, r.id DESC LIMIT 10");
            $publicReviewQuery->execute([
                'business_id' => $businessId,
                'voter_token_hash' => $reviewVoterHash,
            ]);
            $publicReviews = $publicReviewQuery->fetchAll();
        }
    } catch (Throwable $exception) {
        error_log('No fue posible cargar la ficha pública del negocio ' . $businessId . ': ' . $exception->getMessage());
        http_response_code(500);
        exit('No fue posible cargar esta ficha en este momento. Inténtalo más tarde.');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $publishedBusiness) {
        $postedToken = $_POST['csrf_token'] ?? '';
        if (!is_string($postedToken) || !hash_equals($reviewCsrfToken, $postedToken)) {
            http_response_code(403);
            exit('Solicitud no válida.');
        }

        $action = $_POST['action'] ?? 'create_review';
        if ($action === 'like_review') {
            $reviewId = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT);
            if ($reviewId === false || $reviewId < 1) {
                $reviewNotice = 'No se encontró el comentario seleccionado.';
            } else {
                $reviewExists = Database::getConnection()->prepare("SELECT id FROM reviews WHERE id = :review_id AND business_id = :business_id AND moderation_status = 'aprobado' AND comment IS NOT NULL AND comment <> '' LIMIT 1");
                $reviewExists->execute(['review_id' => $reviewId, 'business_id' => $businessId]);
                if (!$reviewExists->fetchColumn()) {
                    $reviewNotice = 'No se encontró un comentario público con ese identificador.';
                } else {
                    $addLike = Database::getConnection()->prepare("INSERT IGNORE INTO review_likes (review_id, voter_token_hash) VALUES (:review_id, :voter_token_hash)");
                    $addLike->execute([
                        'review_id' => $reviewId,
                        'voter_token_hash' => $reviewVoterHash,
                    ]);
                    $_SESSION['public_review_notice'] = $addLike->rowCount() === 1
                        ? 'Gracias por apoyar este comentario.'
                        : 'Ya habías dado corazón a este comentario.';
                    header('Location: negocio.php?id=' . $businessId . '#review-' . $reviewId);
                    exit;
                }
            }
        } elseif (!(bool) $publishedBusiness['comments_enabled']) {
            $reviewNotice = 'Este negocio desactivó temporalmente la publicación de nuevos comentarios.';
        } else {
            $reviewerNameInput = $_POST['reviewer_name'] ?? '';
            $reviewCommentInput = $_POST['comment'] ?? '';
            $reviewerName = is_string($reviewerNameInput) ? trim($reviewerNameInput) : '';
            $reviewComment = is_string($reviewCommentInput) ? trim($reviewCommentInput) : '';
            $rating = filter_var($_POST['rating'] ?? null, FILTER_VALIDATE_INT);
            $honeypot = $_POST['website'] ?? '';
            if (!is_string($honeypot) || trim($honeypot) !== '') {
                http_response_code(400);
                exit('No fue posible enviar el comentario.');
            }
            if ($reviewerName === '' || mb_strlen($reviewerName, 'UTF-8') > 120 || $reviewComment === '' || mb_strlen($reviewComment, 'UTF-8') > 2000 || $rating === false || $rating < 1 || $rating > 5) {
                $reviewNotice = 'Escribe tu nombre, selecciona una calificación y deja un comentario de hasta 2,000 caracteres.';
            } elseif ($containsProfanity($reviewComment)) {
                $reviewNotice = 'Tu comentario contiene palabras no permitidas. Por favor, edítalo e inténtalo de nuevo.';
            } else {
                $insertReview = Database::getConnection()->prepare("INSERT INTO reviews (business_id, user_id, reviewer_name, rating, comment, moderation_status) SELECT b.id, NULL, :reviewer_name, :rating, :comment, 'aprobado' FROM businesses b WHERE b.id = :business_id AND b.comments_enabled = 1 AND b.is_published = 1 AND b.verification_status = 'aprobado' AND " . Billing::publicSubscriptionCondition('b'));
                $insertReview->execute([
                    'business_id' => $businessId,
                    'reviewer_name' => $reviewerName,
                    'rating' => $rating,
                    'comment' => $reviewComment,
                ]);
                if ($insertReview->rowCount() === 1) {
                    $_SESSION['public_review_notice'] = 'Gracias por compartir tu experiencia. Tu comentario ya está publicado.';
                    header('Location: negocio.php?id=' . $businessId . '#resenas');
                    exit;
                }
                $reviewNotice = 'Este negocio desactivó temporalmente la publicación de nuevos comentarios.';
            }
        }
    }
}
session_write_close();
$publishedHours = [];
if ($publishedBusiness) {
    $decodedHours = json_decode((string) ($publishedBusiness['business_hours'] ?? ''), true);
    if (is_array($decodedHours)) {
        $publishedHours = $decodedHours;
    }
}
$formatBusinessTime = static function (mixed $time): string {
    if (!is_string($time) || !preg_match('/\A([01]\d|2[0-3]):([0-5]\d)\z/', $time, $matches)) {
        return is_string($time) ? $time : '';
    }
    $hour = (int) $matches[1];
    return sprintf('%02d:%s %s', $hour % 12 ?: 12, $matches[2], $hour < 12 ? 'AM' : 'PM');
};
$businesses = [
    1 => [
        'name' => 'La Cabaña de Hidalgo', 'category' => 'Fonda', 'municipality' => 'Pachuca',
        'rating' => '4.8', 'reviews' => '120', 'description' => 'Fonda tradicional con servicio familiar, comida casera y ambiente cercano. Especialista en platillos locales y atención de calidad.',
        'address' => 'Calle Hidalgo 215, Centro, Pachuca', 'phone' => '771 123 4567', 'schedule' => 'Lunes a Domingo: 9:00 a 21:00', 'coupon' => '15% de descuento', 'initials' => 'LH',
        'cover' => 'https://images.unsplash.com/photo-1547592180-85f173990554?auto=format&fit=crop&w=1200&q=85',
        'gallery' => ['https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&w=700&q=85', 'https://images.unsplash.com/photo-1552566626-52f8b828add9?auto=format&fit=crop&w=700&q=85', 'https://images.unsplash.com/photo-1515003197210-e0cd71810b5f?auto=format&fit=crop&w=700&q=85'],
    ],
    2 => [
        'name' => 'Casa del Café', 'category' => 'Cafetería', 'municipality' => 'Tulancingo',
        'rating' => '4.9', 'reviews' => '245', 'description' => 'Café local, repostería artesanal y espacios tranquilos para compartir o trabajar.',
        'address' => 'Avenida Juárez 84, Centro, Tulancingo', 'phone' => '775 123 4567', 'schedule' => 'Lunes a Sábado: 8:00 a 20:00', 'coupon' => 'Café del día al 2x1', 'initials' => 'CC',
        'cover' => 'https://images.unsplash.com/photo-1495474472287-4d71bcdd2085?auto=format&fit=crop&w=1200&q=85',
        'gallery' => ['https://images.unsplash.com/photo-1509042239860-f550ce710b93?auto=format&fit=crop&w=700&q=85', 'https://images.unsplash.com/photo-1445116572660-236099ec97a0?auto=format&fit=crop&w=700&q=85', 'https://images.unsplash.com/photo-1459755486867-b55449bb39ff?auto=format&fit=crop&w=700&q=85'],
    ],
    3 => [
        'name' => 'AutoCare Plus', 'category' => 'Servicios', 'municipality' => 'Mineral de la Reforma',
        'rating' => '4.7', 'reviews' => '92', 'description' => 'Servicio confiable para tu automóvil, con diagnóstico y mantenimiento preventivo.',
        'address' => 'Blvd. Luis Donaldo Colosio 410, Mineral de la Reforma', 'phone' => '771 987 6543', 'schedule' => 'Lunes a Viernes: 9:00 a 19:00', 'coupon' => '10% en servicio preventivo', 'initials' => 'AP',
        'cover' => 'https://images.unsplash.com/photo-1486006920555-c77dcf18193c?auto=format&fit=crop&w=1200&q=85',
        'gallery' => ['https://images.unsplash.com/photo-1487754180451-c456f719a1fc?auto=format&fit=crop&w=700&q=85', 'https://images.unsplash.com/photo-1492144534655-ae79c964c9d7?auto=format&fit=crop&w=700&q=85', 'https://images.unsplash.com/photo-1504222490345-c075b6008014?auto=format&fit=crop&w=700&q=85'],
    ],
];
$business = $businesses[(int) ($_GET['id'] ?? 1)] ?? $businesses[1];
if ($businessId > 0 && !$publishedBusiness) {
    $connection = Database::getConnection();
    $privateBusinessQuery = $connection->prepare('SELECT id FROM businesses WHERE id = :business_id LIMIT 1');
    $privateBusinessQuery->execute(['business_id' => $businessId]);
    if ($privateBusinessQuery->fetchColumn()) {
        http_response_code(404);
        exit('Esta ficha aún no está publicada.');
    }
}
$mapsAddress = $publishedBusiness
    ? $publishedBusiness['address'] . ', ' . $publishedBusiness['municipality'] . ', Hidalgo'
    : $business['address'] . ', Hidalgo';
$mapsUrl = 'https://www.google.com/maps?q=' . rawurlencode($mapsAddress) . '&z=16&output=embed';
$mapsLink = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($mapsAddress);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($publishedBusiness['name'] ?? $business['name'], ENT_QUOTES, 'UTF-8'); ?> - <?= $config['app_name']; ?></title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=3">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --green:#075c3c; --green-dark:#03442c; --orange:#d86b24; --ink:#17352c; --muted:#71817d; --paper:#fff; --lavender:#f7f5ff; --line:#e8ece9; }
        * { box-sizing:border-box; }
        body { min-height:100vh; margin:0; color:var(--ink); background:linear-gradient(rgba(4,34,26,.48),rgba(4,34,26,.62)),url('assets/fondo-hidalgo.png') center / cover fixed !important; font-family:'DM Sans',sans-serif; }
        a { color:inherit; text-decoration:none; }
        .container { width:min(1040px,calc(100% - 40px)); margin:0 auto; }
        .topbar { background:#fff; border-bottom:1px solid var(--line); }
        .nav { display:flex; align-items:center; gap:24px; min-height:66px; }
        .brand { margin-right:auto; color:var(--green); font-family:'Playfair Display',serif; font-size:1rem; line-height:.85; }
        .brand small { display:block; color:var(--muted); font-family:'DM Sans',sans-serif; font-size:.5rem; font-weight:800; letter-spacing:.2em; text-transform:uppercase; }
        .site-search { width:260px; padding:10px 15px; border-radius:20px; color:#8b9894; background:#f1f4f3; font-size:.75rem; }
        .nav-links { display:flex; gap:19px; align-items:center; font-size:.78rem; font-weight:700; }
        .nav-links a:last-child { padding:10px 13px; border-radius:5px; color:#5277c2; background:#eef2ff; }
        .avatar { display:grid; place-items:center; width:30px; height:30px; border-radius:50%; color:#fff; background:var(--green); font-size:.7rem; }
        .verification { display:flex; align-items:center; justify-content:space-between; gap:16px; margin-top:22px; padding:12px 16px; border-radius:7px; color:#fff; background:var(--green-dark); font-size:.73rem; }
        .verification strong { display:block; margin-bottom:3px; font-size:.8rem; }
        .verification span { color:#bce3d0; }
        .verified-button { padding:7px 10px; border:1px solid rgba(255,255,255,.5); border-radius:5px; color:#fff; background:transparent; font:inherit; font-size:.65rem; }
        .heading { display:grid; grid-template-columns:1fr auto; gap:20px; align-items:end; padding:20px 0 14px; }
        .business-heading-info { display:flex; align-items:center; gap:14px; min-width:0; }
        .business-heading-copy { min-width:0; }
        .business-logo { flex:0 0 64px; width:64px; height:64px; border:1px solid var(--line); border-radius:6px; background:#fff; object-fit:contain; }
        .crumbs { color:var(--muted); font-size:.68rem; }
        .heading h1 { margin:8px 0 7px; font-size:clamp(1.8rem,4vw,2.8rem); line-height:1; letter-spacing:-.04em; }
        .heading p { margin:0; color:var(--muted); font-size:.78rem; }
        .rating { text-align:right; }
        .rating strong { display:block; color:var(--orange); font-size:1.5rem; }
        .rating span { color:var(--muted); font-size:.7rem; }
        .action-row { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:15px; }
        .action-row a,.action-row button { padding:8px 11px; border:1px solid #d7e1dc; border-radius:5px; color:var(--green); background:#fff; font:inherit; font-size:.68rem; font-weight:700; cursor:pointer; }
        .action-row .primary { border-color:var(--orange); color:#fff; background:var(--orange); }
        .gallery { display:grid; grid-template-columns:2fr 1fr 1fr; grid-template-rows:100px 100px; gap:6px; overflow:hidden; border-radius:7px; }
        .gallery img { width:100%; height:100%; display:block; object-fit:cover; }
        .gallery .cover { grid-row:1 / 3; }
        .gallery .gallery-more { position:relative; }
        .gallery-more span { position:absolute; right:8px; bottom:7px; padding:5px 7px; border-radius:4px; color:#fff; background:rgba(0,0,0,.65); font-size:.6rem; }
        .tabs { display:flex; gap:25px; margin-top:12px; padding:9px 0; border-bottom:1px solid var(--line); color:var(--muted); font-size:.67rem; font-weight:700; }
        .tabs a:first-child { color:var(--green); }
        .page-grid { display:grid; grid-template-columns:minmax(0,2fr) minmax(250px,1fr); gap:16px; padding:18px 0 60px; }
        .section { margin-bottom:16px; padding:18px; border:1px solid var(--line); border-radius:8px; background:#fff; }
        .section h2 { margin:0 0 14px; font-size:1.05rem; letter-spacing:-.02em; }
        .section-head { display:flex; align-items:center; justify-content:space-between; gap:10px; }
        .section-head a { color:var(--orange); font-size:.68rem; font-weight:800; }
        .coupon { display:grid; grid-template-columns:88px 1fr auto; gap:13px; align-items:center; margin-top:10px; padding:10px; border-radius:6px; color:#fff; background:var(--green); }
        .coupon:nth-child(3) { background:#a54b04; }
        .coupon-value { font-size:1.3rem; font-weight:800; text-align:center; }
        .coupon-value small { display:block; font-size:.55rem; font-weight:500; }
        .coupon h3 { margin:0 0 4px; font-size:.78rem; }
        .coupon p { margin:0; color:#d7efe3; font-size:.63rem; line-height:1.4; }
        .coupon button { padding:7px 9px; border:0; border-radius:4px; color:#fff; background:var(--orange); font:inherit; font-size:.6rem; font-weight:800; }
        .coupon-dialog { position:fixed; width:min(440px,calc(100% - 28px)); max-height:calc(100% - 28px); margin:auto; padding:26px; overflow:auto; border:0; border-radius:9px; color:var(--ink); box-shadow:0 18px 55px rgba(0,0,0,.28); }
        .coupon-dialog::backdrop { background:rgba(3,35,26,.72); }
        .coupon-dialog h3 { margin:8px 0; font-size:1.2rem; }
        .coupon-dialog > p { color:var(--muted); font-size:.8rem; line-height:1.5; }
        .coupon-dialog-label { color:var(--green); font-size:.65rem; font-weight:800; letter-spacing:.12em; }
        .coupon-dialog-value { display:block; color:var(--orange); font-size:1.1rem; }
        .coupon-dialog-dates,.coupon-dialog-limit { color:var(--muted); }
        .coupon-dialog-instructions { margin:18px 0 0; padding:12px; border-radius:5px; color:var(--green-dark); background:#e7f3ec; font-weight:700; }
        .coupon-dialog .coupon-dialog-close { position:absolute; top:9px; right:10px; padding:3px 9px; border:0; border-radius:4px; color:var(--ink); background:#eef2ef; font-size:1.2rem; cursor:pointer; }
        .menu-pdf-link { display:inline-block; padding:9px 12px; border-radius:5px; color:#fff; background:var(--orange); font-size:.7rem; font-weight:800; }
        .schedule-grid { display:grid; grid-template-columns:repeat(2,1fr); gap:8px; }
        .schedule-day { display:flex; justify-content:space-between; padding:10px 12px; border-radius:5px; background:#f5faf7; color:var(--muted); font-size:.65rem; }
        .schedule-day strong { color:var(--green); }
        .policy { display:flex; gap:10px; padding:11px 12px; border-radius:5px; color:var(--muted); background:#f8f9fc; font-size:.65rem; line-height:1.4; }
        .info-list { display:grid; gap:11px; margin:0; }
        .info-row { display:flex; gap:10px; color:var(--muted); font-size:.68rem; line-height:1.4; }
        .info-row b { color:var(--ink); }
        .map { width:100%; height:150px; margin-top:12px; border:0; border-radius:5px; }
        .review-summary { display:grid; grid-template-columns:105px 1fr; gap:16px; align-items:center; }
        .review-score { text-align:center; }
        .review-score strong { display:block; font-size:2rem; color:var(--green); }
        .stars { color:#ef941e; letter-spacing:2px; font-size:.8rem; }
        .bar { display:grid; grid-template-columns:35px 1fr 28px; gap:7px; align-items:center; color:var(--muted); font-size:.6rem; }
        .bar i { display:block; height:5px; border-radius:8px; background:#d5ecdf; }
        .bar i::after { content:''; display:block; width:80%; height:100%; border-radius:8px; background:var(--green); }
        .announcement-card { margin-top:9px; padding:12px; border-left:3px solid var(--orange); border-radius:4px; background:#fff8f2; }
        .announcement-card h3 { margin:0 0 5px; font-size:.78rem; }
        .announcement-card p { margin:0; color:var(--muted); font-size:.66rem; line-height:1.5; }
        .announcement-card small,.public-review small { display:block; margin-top:5px; color:var(--muted); font-size:.57rem; }
        .public-review { padding:10px 0; border-bottom:1px solid var(--line); }
        .public-review:last-child { border-bottom:0; }
        .public-review strong { font-size:.7rem; }
        .public-review p { margin:5px 0 0; font-size:.66rem; line-height:1.5; }
        .review-like-form { margin-top:7px; }
        .review-like-form button { padding:5px 8px; border:1px solid #f1d4d7; border-radius:12px; color:#a83248; background:#fff7f8; font:inherit; font-size:.58rem; cursor:pointer; }
        .review-like-form button:disabled { color:#a83248; background:#fdecef; cursor:default; }
        .review-heading { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:10px; }
        .review-heading h2 { margin:0 !important; }
        .review-actions { display:flex; align-items:center; gap:7px; }
        .review-count { color:var(--muted); font-size:.65rem; font-weight:500; }
        .review-cta { flex:0 0 auto; padding:8px 11px; border:0; border-radius:5px; color:#fff; background:var(--green); font:inherit; font-size:.66rem; font-weight:800; cursor:pointer; }
        .review-list-toggle { border:1px solid var(--line); color:var(--green); background:#fff; }
        .review-list-toggle:hover { background:#f5faf7; }
        .public-review-list[hidden] { display:none; }
        .review-prompt { margin:0 0 9px; color:var(--muted); font-size:.65rem; line-height:1.45; }
        .business-media { display:grid; grid-template-columns:repeat(auto-fill,minmax(145px,1fr)); gap:9px; }
        .business-media img,.business-media video { display:block; width:100%; max-height:230px; border-radius:5px; background:#eef2ef; object-fit:cover; }
        .business-media button { padding:0; border:0; border-radius:5px; background:transparent; cursor:zoom-in; }
        .review-form { display:grid; gap:9px; margin-bottom:14px; padding:13px; border:1px solid var(--line); border-radius:6px; background:#f8faf9; }
        .review-form[hidden] { display:none; }
        .review-form label { display:grid; gap:5px; color:var(--ink); font-size:.66rem; font-weight:700; }
        .review-form input,.review-form select,.review-form textarea { width:100%; padding:9px; border:1px solid #d7e1dc; border-radius:4px; color:var(--ink); background:#fff; font:inherit; font-size:.68rem; }
        .review-form textarea { min-height:80px; resize:vertical; }
        .review-form button { justify-self:start; padding:8px 11px; border:0; border-radius:4px; color:#fff; background:var(--green); font:inherit; font-size:.66rem; font-weight:800; cursor:pointer; }
        .website-field { position:absolute; left:-10000px; width:1px; height:1px; overflow:hidden; }
        .review-notice { margin:0; padding:9px 10px; border-radius:4px; color:var(--green-dark); background:#e7f3ec; font-size:.65rem; }
        .social-links { display:flex; flex-wrap:wrap; gap:8px; margin-top:13px; }
        .social-links a { display:grid; place-items:center; width:40px; height:40px; border:1px solid #d7e1dc; border-radius:50%; color:var(--green); background:#fff; transition:transform .15s ease,box-shadow .15s ease; }
        .social-links a:hover { transform:translateY(-2px); box-shadow:0 3px 9px rgba(20,49,39,.16); }
        .social-links svg { display:block; width:20px; height:20px; }
        .social-links .facebook-link { color:#1877f2; }
        .social-links .instagram-link { color:#c13584; }
        .social-links .tiktok-link { color:#111; }
        .social-links .whatsapp-link { color:#25d366; }
        .photo-viewer { position:fixed; width:min(95vw,1200px); max-height:95vh; padding:42px 48px 38px; overflow:hidden; border:0; border-radius:8px; background:#10251e; }
        .photo-viewer::backdrop { background:rgba(0,0,0,.82); }
        .photo-viewer img { display:block; max-width:100%; max-height:calc(95vh - 94px); margin:auto; object-fit:contain; touch-action:pan-y; user-select:none; }
        .photo-close { position:absolute; top:8px; right:10px; padding:4px 10px; border:0; border-radius:4px; color:#fff; background:#28483a; font-size:1.2rem; cursor:pointer; }
        .photo-navigation { position:absolute; top:50%; display:grid; width:36px; height:44px; place-items:center; transform:translateY(-50%); border:0; border-radius:5px; color:#fff; background:rgba(40,72,58,.9); font-size:1.5rem; cursor:pointer; }
        .photo-navigation:disabled { opacity:.4; cursor:default; }
        .photo-previous { left:8px; }
        .photo-next { right:8px; }
        .photo-position { position:absolute; bottom:10px; left:50%; color:#fff; font-size:.75rem; transform:translateX(-50%); }
        .public-business-page { background:linear-gradient(rgba(4,34,26,.48),rgba(4,34,26,.62)),url('assets/fondo-hidalgo.png') center / cover fixed !important; }
        .public-business-page .nav { min-height:58px; }
        .public-business-page .brand-logo { width:56px; height:54px; }
        .public-business-page .verification { margin-top:12px; }
        .public-business-page .heading { margin-top:8px; padding:15px 17px; border:1px solid var(--line); border-radius:7px; background:#fff; }
        .public-business-page .heading h1 { font-size:clamp(1.55rem,3.4vw,2.2rem); }
        .public-business-page .action-row { margin-top:10px; }
        .public-business-page .tabs { margin-top:8px; }
        .public-business-page .page-grid { grid-template-columns:minmax(0,1.7fr) minmax(250px,1fr); gap:14px; padding-top:14px; }
        .public-business-page .section { padding:16px; box-shadow:0 2px 8px rgba(20,49,39,.035); }
        .public-business-page .section h2 { margin-bottom:11px; font-size:.98rem; }
        .gallery-section { padding:12px !important; }
        .gallery-heading { display:flex; align-items:center; justify-content:space-between; gap:10px; margin:0 2px 10px; }
        .gallery-heading h2 { margin:0 !important; }
        .gallery-heading span { color:var(--muted); font-size:.65rem; }
        .business-gallery { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); grid-auto-rows:120px; gap:6px; overflow:hidden; border-radius:6px; }
        .business-gallery:not(.expanded) button:nth-child(n+6) { display:none; }
        .business-gallery button { position:relative; min-width:0; padding:0; overflow:hidden; border:0; border-radius:5px; background:#e6eeea; cursor:zoom-in; }
        .business-gallery button[data-cover="1"] { grid-column:span 2; grid-row:span 2; }
        .business-gallery button:first-child:not([data-cover="0"]) { grid-column:span 2; grid-row:span 2; }
        .business-gallery button[data-cover="1"]::after { position:absolute; bottom:7px; left:7px; padding:4px 7px; border-radius:3px; color:#fff; background:rgba(7,60,42,.88); content:"Portada"; font-size:.55rem; font-weight:800; }
        .business-gallery img { display:block; width:100%; height:100%; object-fit:cover; }
        .business-gallery[data-count="1"] { grid-template-columns:1fr; grid-auto-rows:240px; }
        .business-gallery[data-count="1"] button { grid-column:auto; grid-row:auto; }
        .business-gallery[data-count="2"] { grid-template-columns:repeat(2,minmax(0,1fr)); grid-auto-rows:180px; }
        .business-gallery[data-count="2"] button { grid-column:auto; grid-row:auto; }
        .gallery-more-button { display:block; margin:10px auto 0; padding:8px 13px; border:1px solid var(--line); border-radius:5px; color:var(--green); background:#fff; font:inherit; font-size:.65rem; font-weight:800; cursor:pointer; }
        .business-video { display:block; width:100%; max-height:360px; margin-top:7px; border-radius:5px; background:#10251e; }
        .public-business-page .coupon { grid-template-columns:76px 1fr auto; }
        .public-business-page .info-row { font-size:.7rem; }
        .public-business-page .map { height:190px; }
        .location-address { margin:10px 0 0; color:var(--muted); font-size:.68rem; line-height:1.45; }
        .contact-actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:12px; }
        .contact-actions a { padding:8px 10px; border:1px solid #d7e1dc; border-radius:5px; color:var(--green); background:#fff; font-size:.66rem; font-weight:700; }
        .contact-actions a:first-child { border-color:var(--green); color:#fff; background:var(--green); }
        @media (max-width:760px) { .public-business-page .page-grid { grid-template-columns:1fr; } .business-gallery { grid-auto-rows:100px; } .business-gallery[data-count="1"] { grid-auto-rows:200px; } }
        @media (max-width:480px) { .public-business-page .heading { padding:13px; } .business-heading-info { align-items:flex-start; gap:10px; } .business-logo { flex-basis:52px; width:52px; height:52px; } .business-gallery { grid-auto-rows:82px; } .business-gallery[data-count="1"] { grid-auto-rows:170px; } .business-gallery[data-count="2"] { grid-auto-rows:130px; } .public-business-page .coupon { grid-template-columns:62px 1fr; } .review-heading { align-items:flex-start; flex-direction:column; } .review-actions { flex-wrap:wrap; } }
        @media (max-width:760px) { .site-search { display:none; } .nav-links { gap:10px; } .heading { grid-template-columns:1fr; } .rating { text-align:left; } .page-grid { grid-template-columns:1fr; } .gallery { grid-template-rows:120px 80px; } }
        @media (max-width:480px) { .container { width:min(100% - 20px,1040px); } .nav-links a:nth-child(1),.nav-links a:nth-child(2) { display:none; } .verification { align-items:flex-start; flex-direction:column; } .gallery { grid-template-columns:1fr 1fr; grid-template-rows:180px 100px; } .gallery .cover { grid-column:1 / 3; grid-row:auto; } .coupon { grid-template-columns:65px 1fr; } .coupon button { grid-column:2; justify-self:start; } .tabs { gap:13px; overflow:auto; white-space:nowrap; } }
    </style>
</head>
<body class="<?= $publishedBusiness ? 'public-business-page' : ''; ?>">
<?php if ($publishedBusiness): ?>
    <header class="topbar"><div class="container nav"><a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a><nav class="nav-links"><a href="index.php">Inicio</a><a href="login.php">Acceso</a></nav></div></header>
    <main class="container">
        <section class="verification"><div><strong>✓ ESTABLECIMIENTO VERIFICADO PRESENCIALMENTE</strong><span>Este negocio fue revisado por el equipo de Conoce Hidalgo.</span></div><span class="verified-button">Verificado</span></section>
        <section class="heading"><div class="business-heading-info"><?php if ($publicLogoPath !== null): ?><img class="business-logo" src="<?= htmlspecialchars($publicLogoPath, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo de <?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?><div class="business-heading-copy"><div class="crumbs"><a href="index.php">Inicio</a> / <?= htmlspecialchars($publishedBusiness['municipality'], ENT_QUOTES, 'UTF-8'); ?> / <?= htmlspecialchars($publishedBusiness['category'], ENT_QUOTES, 'UTF-8'); ?></div><h1><?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?></h1><p>● <?= htmlspecialchars($publishedBusiness['category'], ENT_QUOTES, 'UTF-8'); ?> · <?= htmlspecialchars($publishedBusiness['municipality'], ENT_QUOTES, 'UTF-8'); ?> · Verificado</p></div></div><div class="rating"><strong><?= number_format($publicRating, 1); ?></strong><span>★★★★★ &nbsp; <?= number_format($publicReviewCount); ?> reseñas</span></div></section>
        <div class="action-row"><a class="primary" href="#anuncios">Anuncios</a><a href="#cupones">Cupones</a><a href="<?= htmlspecialchars($mapsLink, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Cómo llegar</a><a href="index.php">Volver al inicio</a></div>
        <?php if ($publicPhotos || $publishedBusiness['video_path']): ?><section class="section gallery-section" id="galeria"><div class="gallery-heading"><h2>Galería fotográfica del establecimiento</h2><?php if ($publicPhotos): ?><span><?= count($publicPhotos); ?> fotos</span><?php endif; ?></div><?php if ($publicPhotos): ?><div class="business-gallery" data-count="<?= count($publicPhotos); ?>"><?php foreach ($publicPhotos as $photo): ?><button type="button" data-photo="<?= htmlspecialchars($photo['file_path'], ENT_QUOTES, 'UTF-8'); ?>" data-cover="<?= (int) $photo['is_cover']; ?>" aria-label="<?= $photo['is_cover'] ? 'Foto de portada' : 'Ampliar foto'; ?> de <?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?>"><img src="<?= htmlspecialchars($photo['file_path'], ENT_QUOTES, 'UTF-8'); ?>" alt="Foto de <?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy"></button><?php endforeach; ?></div><?php if (count($publicPhotos) > 5): ?><button class="gallery-more-button" type="button" aria-expanded="false">Ver más fotos (<?= count($publicPhotos) - 5; ?>)</button><?php endif; ?><?php endif; ?><?php if ($publishedBusiness['video_path']): ?><video class="business-video" controls preload="metadata" playsinline><source src="<?= htmlspecialchars($publishedBusiness['video_path'], ENT_QUOTES, 'UTF-8'); ?>">Tu navegador no puede reproducir este video.</video><?php endif; ?></section><?php endif; ?>
        <nav class="tabs"><a href="#sobre">Información</a><a href="#anuncios">Anuncios</a><a href="#cupones">Cupones y promociones</a><?php if ($publicMenuPdfPath): ?><a href="#menu">Menú PDF</a><?php endif; ?><a href="#ubicacion">Ubicación</a><a href="#resenas">Reseñas</a></nav>
        <div class="page-grid"><div>
            <section class="section" id="sobre"><h2>Sobre el negocio</h2><p><?= nl2br(htmlspecialchars($publishedBusiness['description'] ?: 'Conoce este establecimiento local de Hidalgo.', ENT_QUOTES, 'UTF-8')); ?></p></section>
            <section class="section" id="cupones"><h2>Cupones y promociones</h2><?php if ($publicCoupons): foreach ($publicCoupons as $coupon): $couponDialogId = 'coupon-dialog-' . (int) $coupon['id']; ?><article class="coupon"><div class="coupon-value"><?= $formatPercent($coupon['discount_value']); ?>%<small>DE DESCUENTO</small></div><div><h3><?= htmlspecialchars($coupon['title'], ENT_QUOTES, 'UTF-8'); ?></h3><p><?= htmlspecialchars($coupon['description'], ENT_QUOTES, 'UTF-8'); ?></p></div><button type="button" aria-haspopup="dialog" aria-controls="<?= $couponDialogId; ?>">Usar cupón</button><dialog class="coupon-dialog" id="<?= $couponDialogId; ?>"><button class="coupon-dialog-close" type="button" aria-label="Cerrar cupón">×</button><span class="coupon-dialog-label">PROMOCIÓN</span><h3><?= htmlspecialchars($coupon['title'], ENT_QUOTES, 'UTF-8'); ?></h3><strong class="coupon-dialog-value"><?= $formatPercent($coupon['discount_value']); ?>% de descuento</strong><p><?= nl2br(htmlspecialchars($coupon['description'], ENT_QUOTES, 'UTF-8')); ?></p><p class="coupon-dialog-dates">Válido del <?= htmlspecialchars(date('d/m/Y', strtotime($coupon['valid_from'])), ENT_QUOTES, 'UTF-8'); ?> al <?= htmlspecialchars(date('d/m/Y', strtotime($coupon['valid_until'])), ENT_QUOTES, 'UTF-8'); ?>.</p><?php if ((int) $coupon['redemption_limit'] > 0): ?><p class="coupon-dialog-limit">Límite anunciado: <?= number_format((int) $coupon['redemption_limit']); ?> canjes. Los canjes no se contabilizan en línea.</p><?php else: ?><p class="coupon-dialog-limit">Sin límite anunciado de canjes.</p><?php endif; ?><p class="coupon-dialog-instructions">Presenta esta pantalla en el negocio para solicitar la promoción.</p></dialog></article><?php endforeach; else: ?><p class="info-row">No hay promociones activas en este momento.</p><?php endif; ?></section>
            <?php if ($publicMenuPdfPath): ?><section class="section" id="menu"><h2>Menú del negocio</h2><p><a class="menu-pdf-link" href="<?= htmlspecialchars($publicMenuPdfPath, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Abrir menú en PDF</a></p></section><?php endif; ?>
            <section class="section" id="resenas">
                <div class="review-heading">
                    <h2>Comentarios de clientes <span class="review-count">(<?= number_format($publicReviewCount); ?>)</span></h2>
                    <div class="review-actions">
                        <?php if ($publicReviews): ?><button class="review-cta review-list-toggle" type="button" aria-expanded="true" aria-controls="comentarios-publicos">Ocultar comentarios</button><?php endif; ?>
                        <?php if ($publishedBusiness['comments_enabled']): ?><button class="review-cta" type="button" aria-expanded="<?= $showReviewForm ? 'true' : 'false'; ?>" aria-controls="dejar-comentario"><?= $showReviewForm ? 'Cerrar formulario' : 'Escribir comentario'; ?></button><?php endif; ?>
                    </div>
                </div>
                <?php if ($reviewNotice !== ''): ?><p class="review-notice" role="status"><?= htmlspecialchars($reviewNotice, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
                <?php if (!$publishedBusiness['comments_enabled']): ?><p class="review-notice" role="status">Este negocio desactivó temporalmente la publicación de nuevos comentarios.</p><?php endif; ?>
                <div class="public-review-list" id="comentarios-publicos">
                <?php if ($publicReviews): ?>
                    <?php foreach ($publicReviews as $review): $reviewHasComment = $review['comment'] !== null && $review['comment'] !== ''; ?>
                        <article class="public-review" id="review-<?= (int) $review['id']; ?>">
                            <strong><?= htmlspecialchars($review['reviewer_name'], ENT_QUOTES, 'UTF-8'); ?> · <span class="stars"><?= number_format((int) $review['rating']); ?>/5</span></strong>
                            <p><?= nl2br(htmlspecialchars($reviewHasComment ? $review['comment'] : 'Sin comentario escrito.', ENT_QUOTES, 'UTF-8')); ?></p>
                            <small><?= htmlspecialchars(date('d/m/Y', strtotime($review['created_at'])), ENT_QUOTES, 'UTF-8'); ?></small>
                            <?php if ($reviewHasComment): ?><form class="review-like-form" method="POST">
                                <input type="hidden" name="action" value="like_review">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($reviewCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="review_id" value="<?= (int) $review['id']; ?>">
                                <button type="submit" aria-label="<?= $review['has_liked'] ? 'Ya diste corazón' : 'Dar corazón'; ?>" <?= $review['has_liked'] ? 'disabled' : ''; ?>>♥ <?= $review['has_liked'] ? 'Te gusta' : 'Me gusta'; ?> (<?= number_format((int) $review['like_count']); ?>)</button>
                            </form><?php endif; ?>
                            <?php if ($review['business_reply']): ?><div class="official-reply"><strong>Respuesta oficial de <?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?></strong><p><?= nl2br(htmlspecialchars($review['business_reply'], ENT_QUOTES, 'UTF-8')); ?></p><small><?= htmlspecialchars(date('d/m/Y', strtotime($review['business_replied_at'])), ENT_QUOTES, 'UTF-8'); ?></small></div><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="info-row">Aún no hay comentarios publicados. ¡Puedes ser la primera persona en compartir tu experiencia!</p>
                <?php endif; ?>
                </div>
                <?php if ($publishedBusiness['comments_enabled']): ?><p class="review-prompt">Tu comentario se publicará al enviarlo. No se permiten palabras ofensivas.</p>
                <form class="review-form" id="dejar-comentario" method="POST" <?= $showReviewForm ? '' : 'hidden'; ?>>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($reviewCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <label>Tu nombre<input name="reviewer_name" maxlength="120" autocomplete="name" required></label>
                    <label>Calificación<select name="rating" required><option value="">Selecciona una calificación</option><option value="5">★★★★★ - Excelente</option><option value="4">★★★★ - Muy bueno</option><option value="3">★★★ - Bueno</option><option value="2">★★ - Regular</option><option value="1">★ - Malo</option></select></label>
                    <label>Tu comentario<textarea name="comment" maxlength="2000" required></textarea></label>
                    <div class="website-field" aria-hidden="true"><label for="website">Sitio web</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>
                    <button type="submit">Publicar comentario</button>
                </form><?php endif; ?>
            </section>
        </div>
        <aside>
            <section class="section">
                <h2>Información práctica</h2>
                <div class="info-list">
                    <div class="info-row">● <span><b>Dirección</b><br><?= htmlspecialchars($publishedBusiness['address'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                    <?php if ($publishedBusiness['phone']): ?><div class="info-row">● <span><b>Teléfono</b><br><a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', $publishedBusiness['phone']), ENT_QUOTES, 'UTF-8'); ?>"><?= htmlspecialchars($publishedBusiness['phone'], ENT_QUOTES, 'UTF-8'); ?></a></span></div><?php endif; ?>
                    <?php if ($publishedHours): ?><div class="info-row">● <span><b>Horario</b><br><?php foreach ($publishedHours as $dayHours): ?><?= htmlspecialchars($dayHours['day'] ?? '', ENT_QUOTES, 'UTF-8'); ?>: <?= !empty($dayHours['closed']) ? 'Cerrado' : htmlspecialchars($formatBusinessTime($dayHours['open'] ?? '') . '–' . $formatBusinessTime($dayHours['close'] ?? ''), ENT_QUOTES, 'UTF-8'); ?><br><?php endforeach; ?></span></div><?php elseif (!empty($publishedBusiness['business_hours'])): ?><div class="info-row">● <span><b>Horario</b><br><?= nl2br(htmlspecialchars($publishedBusiness['business_hours'], ENT_QUOTES, 'UTF-8')); ?></span></div><?php endif; ?>
                </div>
                <?php $whatsappDigits = preg_replace('/\D+/', '', (string) ($publishedBusiness['whatsapp_phone'] ?? '')); ?>
                <div class="contact-actions"><?php if ($publishedBusiness['phone']): ?><a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', $publishedBusiness['phone']), ENT_QUOTES, 'UTF-8'); ?>">Llamar</a><?php endif; ?><a href="<?= htmlspecialchars($mapsLink, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Cómo llegar</a></div>
            </section>
            <section class="section" id="ubicacion">
                <h2>Ubicación</h2>
                <iframe class="map" title="Ubicación de <?= htmlspecialchars($publishedBusiness['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy" src="<?= htmlspecialchars($mapsUrl, ENT_QUOTES, 'UTF-8'); ?>"></iframe>
                <p class="location-address"><?= htmlspecialchars($publishedBusiness['address'] . ', ' . $publishedBusiness['municipality'], ENT_QUOTES, 'UTF-8'); ?></p>
            </section>
            <section class="section" id="anuncios">
                <h2>Anuncios y redes sociales</h2>
                <?php if ($publicAnnouncements): ?>
                    <?php foreach ($publicAnnouncements as $announcement): ?>
                        <article class="announcement-card">
                            <h3><?= htmlspecialchars($announcement['title'], ENT_QUOTES, 'UTF-8'); ?></h3>
                            <p><?= nl2br(htmlspecialchars($announcement['content'], ENT_QUOTES, 'UTF-8')); ?></p>
                            <small>Vigente hasta <?= htmlspecialchars(date('d/m/Y', strtotime($announcement['ends_at'])), ENT_QUOTES, 'UTF-8'); ?></small>
                        </article>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="info-row">Este negocio no tiene anuncios activos por el momento.</p>
                <?php endif; ?>
                <?php if (!empty($publishedBusiness['facebook_url']) || !empty($publishedBusiness['instagram_url']) || !empty($publishedBusiness['tiktok_url']) || strlen($whatsappDigits) >= 10): ?>
                    <nav class="social-links" aria-label="Redes sociales oficiales del negocio">
                        <?php if (!empty($publishedBusiness['facebook_url'])): ?><a class="facebook-link" href="<?= htmlspecialchars($publishedBusiness['facebook_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" aria-label="Facebook"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M13.5 21v-8.2h2.8l.4-3.2h-3.2V7.5c0-.9.3-1.6 1.6-1.6h1.7V3.1c-.3 0-1.4-.1-2.6-.1-2.7 0-4.5 1.7-4.5 4.7v1.9h-3v3.2h3V21h3.8Z"/></svg></a><?php endif; ?>
                        <?php if (!empty($publishedBusiness['instagram_url'])): ?><a class="instagram-link" href="<?= htmlspecialchars($publishedBusiness['instagram_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" aria-label="Instagram"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="17.5" cy="6.8" r="1.2" fill="currentColor"/></svg></a><?php endif; ?>
                        <?php if (!empty($publishedBusiness['tiktok_url'])): ?><a class="tiktok-link" href="<?= htmlspecialchars($publishedBusiness['tiktok_url'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" aria-label="TikTok"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M19.6 8.4a7.3 7.3 0 0 1-4.3-1.4v8.1a5.5 5.5 0 1 1-5.5-5.5c.4 0 .8 0 1.2.1v3a2.5 2.5 0 1 0 1.3 2.2V2.5h3a7.2 7.2 0 0 0 4.3 4.3v1.6Z"/></svg></a><?php endif; ?>
                        <?php if (strlen($whatsappDigits) >= 10): ?><a class="whatsapp-link" href="https://wa.me/<?= htmlspecialchars($whatsappDigits, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12 2a9.8 9.8 0 0 0-8.4 14.8L2.3 22l5.4-1.4A10 10 0 1 0 12 2Zm0 17.9a8 8 0 0 1-4.1-1.1l-.3-.2-3.2.8.9-3.1-.2-.3A8 8 0 1 1 12 19.9Zm4.4-6c-.2-.1-1.4-.7-1.6-.8-.2-.1-.4-.1-.5.1-.2.2-.6.8-.8.9-.1.2-.3.2-.5.1-.2-.1-1-.4-1.9-1.2-.7-.6-1.2-1.4-1.3-1.6-.1-.2 0-.4.1-.5l.4-.5c.1-.1.2-.3.2-.4.1-.2 0-.3 0-.5l-.7-1.7c-.2-.5-.4-.4-.5-.4h-.5c-.2 0-.5.1-.7.3-.2.2-.9.9-.9 2.1s.9 2.4 1 2.5c.1.2 1.8 2.8 4.4 3.9.6.3 1.1.4 1.4.5.6.2 1.2.2 1.6.1.5-.1 1.4-.6 1.6-1.1.2-.5.2-1 .2-1.1-.1-.1-.2-.2-.4-.3Z"/></svg></a><?php endif; ?>
                    </nav>
                <?php else: ?>
                    <p class="info-row">El negocio aún no ha registrado sus redes sociales.</p>
                <?php endif; ?>
            </section>
        </aside>
        </div>
        <dialog class="photo-viewer" aria-label="Galería de fotos del negocio"><button class="photo-close" type="button" aria-label="Cerrar foto">×</button><button class="photo-navigation photo-previous" type="button" aria-label="Ver foto anterior">‹</button><img alt="" draggable="false"><button class="photo-navigation photo-next" type="button" aria-label="Ver foto siguiente">›</button><span class="photo-position" aria-live="polite"></span></dialog>
    </main>
    <script>
        const reviewToggle = document.querySelector('.review-cta[aria-controls="dejar-comentario"]');
        const reviewForm = document.querySelector('#dejar-comentario');
        const reviewList = document.querySelector('#comentarios-publicos');
        const reviewListToggle = document.querySelector('.review-list-toggle');
        if (reviewToggle && reviewForm) reviewToggle.addEventListener('click', () => {
            const isOpening = reviewForm.hidden;
            reviewForm.hidden = !isOpening;
            reviewToggle.setAttribute('aria-expanded', String(isOpening));
            reviewToggle.textContent = isOpening ? 'Cerrar formulario' : 'Escribir comentario';
            if (isOpening) {
                reviewForm.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                reviewForm.querySelector('[name="reviewer_name"]').focus({ preventScroll: true });
            }
        });
        if (reviewList && reviewListToggle) {
            const reviewListStorageKey = `hidden-comments:${location.pathname}:${new URLSearchParams(location.search).get('id') || ''}`;
            const renderReviewList = (hidden) => {
                reviewList.hidden = hidden;
                reviewListToggle.setAttribute('aria-expanded', String(!hidden));
                reviewListToggle.textContent = hidden ? 'Mostrar comentarios' : 'Ocultar comentarios';
            };
            try {
                renderReviewList(localStorage.getItem(reviewListStorageKey) === '1');
            } catch (error) {
                renderReviewList(false);
            }
            const expandReviewForHash = () => {
                const target = location.hash ? document.getElementById(location.hash.slice(1)) : null;
                if (target && reviewList.contains(target) && reviewList.hidden) {
                    renderReviewList(false);
                    try {
                        localStorage.setItem(reviewListStorageKey, '0');
                    } catch (error) {
                        // El comentario sigue visible aunque no se pueda guardar la preferencia.
                    }
                }
            };
            reviewListToggle.addEventListener('click', () => {
                const hidden = !reviewList.hidden;
                renderReviewList(hidden);
                try {
                    localStorage.setItem(reviewListStorageKey, hidden ? '1' : '0');
                } catch (error) {
                    // El control sigue funcionando aunque no se pueda guardar la preferencia.
                }
            });
            window.addEventListener('hashchange', expandReviewForHash);
            expandReviewForHash();
        }
        const photoViewer = document.querySelector('.photo-viewer');
        const photoViewerImage = photoViewer.querySelector('img');
        const photoButtons = [...document.querySelectorAll('[data-photo]')];
        const businessGallery = document.querySelector('.business-gallery');
        const galleryMoreButton = document.querySelector('.gallery-more-button');
        if (galleryMoreButton && businessGallery) {
            galleryMoreButton.addEventListener('click', () => {
                const expanded = businessGallery.classList.toggle('expanded');
                galleryMoreButton.setAttribute('aria-expanded', String(expanded));
                galleryMoreButton.textContent = expanded
                    ? 'Ver menos fotos'
                    : `Ver más fotos (${photoButtons.length - 5})`;
            });
        }
        const photoPrevious = photoViewer.querySelector('.photo-previous');
        const photoNext = photoViewer.querySelector('.photo-next');
        const photoPosition = photoViewer.querySelector('.photo-position');
        let currentPhotoIndex = 0;
        const showPhoto = (index) => {
            currentPhotoIndex = (index + photoButtons.length) % photoButtons.length;
            const currentPhoto = photoButtons[currentPhotoIndex];
            photoViewerImage.src = currentPhoto.dataset.photo;
            photoViewerImage.alt = currentPhoto.querySelector('img').alt;
            photoPosition.textContent = `${currentPhotoIndex + 1} / ${photoButtons.length}`;
            photoPrevious.disabled = photoButtons.length < 2;
            photoNext.disabled = photoButtons.length < 2;
        };
        photoButtons.forEach((photoButton, index) => {
            photoButton.addEventListener('click', () => {
                showPhoto(index);
                photoViewer.showModal();
            });
        });
        photoPrevious.addEventListener('click', () => showPhoto(currentPhotoIndex - 1));
        photoNext.addEventListener('click', () => showPhoto(currentPhotoIndex + 1));
        photoViewer.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                showPhoto(currentPhotoIndex - 1);
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                showPhoto(currentPhotoIndex + 1);
            }
        });
        let swipeStart = null;
        photoViewerImage.addEventListener('pointerdown', (event) => {
            swipeStart = { x: event.clientX, y: event.clientY };
        });
        photoViewerImage.addEventListener('pointerup', (event) => {
            if (!swipeStart) return;
            const deltaX = event.clientX - swipeStart.x;
            const deltaY = event.clientY - swipeStart.y;
            swipeStart = null;
            if (Math.abs(deltaX) < 40 || Math.abs(deltaX) < Math.abs(deltaY)) return;
            showPhoto(currentPhotoIndex + (deltaX < 0 ? 1 : -1));
        });
        photoViewerImage.addEventListener('pointercancel', () => {
            swipeStart = null;
        });
        photoViewer.querySelector('.photo-close').addEventListener('click', () => photoViewer.close());
        photoViewer.addEventListener('click', (event) => {
            if (event.target === photoViewer) photoViewer.close();
        });
        document.querySelectorAll('.coupon').forEach((coupon) => {
            const couponButton = coupon.querySelector('[aria-haspopup="dialog"]');
            const couponDialog = coupon.querySelector('.coupon-dialog');
            if (!couponButton || !couponDialog) return;
            couponButton.addEventListener('click', () => couponDialog.showModal());
            couponDialog.querySelector('.coupon-dialog-close').addEventListener('click', () => couponDialog.close());
            couponDialog.addEventListener('click', (event) => {
                if (event.target === couponDialog) couponDialog.close();
            });
        });
    </script>
<?php else: ?>
    <header class="topbar"><div class="container nav">
        <a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a>
        <div class="site-search">⌕ &nbsp; Busca lugares, ciudades...</div>
        <nav class="nav-links"><a href="index.php">Inicio</a><a href="login.php">Acceso</a></nav>
        <span class="avatar">●</span>
    </div></header>
    <main class="container">
        <section class="verification"><div><strong>✓ ESTABLECIMIENTO VERIFICADO PRESENCIALMENTE</strong><span>Este negocio fue revisado por nuestro equipo.</span></div><button class="verified-button" type="button">Ver certificado oficial</button></section>
        <section class="heading">
            <div><div class="crumbs"><a href="index.php">Inicio</a> / Hidalgo / <?= htmlspecialchars($business['category'], ENT_QUOTES, 'UTF-8'); ?></div><h1><?= htmlspecialchars($business['name'], ENT_QUOTES, 'UTF-8'); ?></h1><p>● <?= htmlspecialchars($business['category'], ENT_QUOTES, 'UTF-8'); ?> · <?= htmlspecialchars($business['municipality'], ENT_QUOTES, 'UTF-8'); ?> · Verificado</p></div>
            <div class="rating"><strong><?= htmlspecialchars($business['rating'], ENT_QUOTES, 'UTF-8'); ?></strong><span>★★★★★ &nbsp; <?= htmlspecialchars($business['reviews'], ENT_QUOTES, 'UTF-8'); ?> reseñas</span></div>
        </section>
        <div class="action-row"><a class="primary" href="#cupones">Cupones disponibles</a><a href="#ubicacion">Cómo llegar</a><a href="index.php">← Volver a Hidalgo</a></div>
        <section class="gallery"><img class="cover" src="<?= htmlspecialchars($business['cover'], ENT_QUOTES, 'UTF-8'); ?>" alt="Imagen principal de <?= htmlspecialchars($business['name'], ENT_QUOTES, 'UTF-8'); ?>"><img src="<?= htmlspecialchars($business['gallery'][0], ENT_QUOTES, 'UTF-8'); ?>" alt="Galería de <?= htmlspecialchars($business['name'], ENT_QUOTES, 'UTF-8'); ?>"><img src="<?= htmlspecialchars($business['gallery'][1], ENT_QUOTES, 'UTF-8'); ?>" alt="Galería de <?= htmlspecialchars($business['name'], ENT_QUOTES, 'UTF-8'); ?>"><div class="gallery-more"><img src="<?= htmlspecialchars($business['gallery'][2], ENT_QUOTES, 'UTF-8'); ?>" alt="Galería adicional"><span>+6 fotos</span></div><img src="<?= htmlspecialchars($business['cover'], ENT_QUOTES, 'UTF-8'); ?>" alt="Galería adicional"></section>
        <nav class="tabs"><a href="#sobre">Información</a><a href="#anuncios">Anuncios y redes</a><a href="#cupones">Cupones y promociones</a><a href="#ubicacion">Ubicación</a><a href="#resenas">Reseñas</a></nav>
        <div class="page-grid">
            <div>
                <section class="section" id="sobre"><h2>Sobre el negocio</h2><p><?= htmlspecialchars($business['description'], ENT_QUOTES, 'UTF-8'); ?></p></section>
                <section class="section" id="cupones"><div class="section-head"><h2>Cupones y promociones exclusivas</h2><a href="#cupones">Ver todos</a></div><div class="coupon"><div class="coupon-value">15%<small>DESCUENTO</small></div><div><h3><?= htmlspecialchars($business['coupon'], ENT_QUOTES, 'UTF-8'); ?></h3><p>Válido para clientes de la guía. Presenta este cupón al visitar el establecimiento.</p></div><button type="button">Canjear cupón</button></div><div class="coupon"><div class="coupon-value">2x1<small>ESPECIAL</small></div><div><h3>Promoción para nuevos clientes</h3><p>Consulta disponibilidad directamente en el negocio.</p></div><button type="button">Canjear cupón</button></div></section>
                <section class="section"><div class="section-head"><h2>Horarios de atención comprobados</h2><span class="stars">✓ Verificado</span></div><div class="schedule-grid"><div class="schedule-day"><span>Lunes a Viernes</span><strong>9:00 - 21:00</strong></div><div class="schedule-day"><span>Sábado</span><strong>9:00 - 21:00</strong></div><div class="schedule-day"><span>Domingo</span><strong>9:00 - 18:00</strong></div><div class="schedule-day"><span>Estado</span><strong>Abierto hoy</strong></div></div></section>
                <section class="section"><h2>Políticas del establecimiento</h2><div class="policy">✓ Información revisada presencialmente por el equipo de Conoce Hidalgo.</div></section>
                <section class="section" id="resenas"><div class="section-head"><h2>Reseñas verificadas</h2><span class="stars">★★★★★</span></div><div class="review-summary"><div class="review-score"><strong><?= htmlspecialchars($business['rating'], ENT_QUOTES, 'UTF-8'); ?></strong><span class="stars">★★★★★</span><small><?= htmlspecialchars($business['reviews'], ENT_QUOTES, 'UTF-8'); ?> reseñas</small></div><div><div class="bar">5 <i></i> 80%</div><div class="bar">4 <i></i> 14%</div><div class="bar">3 <i></i> 4%</div><div class="bar">2 <i></i> 1%</div></div></div></section>
            </div>
            <aside>
                <section class="section"><h2>Información práctica</h2><div class="info-list"><div class="info-row">● <span><b>Horario</b><br><?= htmlspecialchars($business['schedule'], ENT_QUOTES, 'UTF-8'); ?></span></div><div class="info-row">● <span><b>Dirección</b><br><?= htmlspecialchars($business['address'], ENT_QUOTES, 'UTF-8'); ?></span></div><div class="info-row">● <span><b>Teléfono</b><br><?= htmlspecialchars($business['phone'], ENT_QUOTES, 'UTF-8'); ?></span></div></div></section>
                <section class="section" id="ubicacion"><h2>Ubicación comprobada</h2><iframe class="map" title="Ubicación de <?= htmlspecialchars($business['name'], ENT_QUOTES, 'UTF-8'); ?>" loading="lazy" src="<?= htmlspecialchars($mapsUrl, ENT_QUOTES, 'UTF-8'); ?>"></iframe><p class="info-row">● <?= htmlspecialchars($business['address'], ENT_QUOTES, 'UTF-8'); ?></p></section>
                <section class="section" id="anuncios"><h2>Anuncios y redes sociales</h2><article class="announcement-card"><h3><?= htmlspecialchars($business['coupon'], ENT_QUOTES, 'UTF-8'); ?></h3><p>Consulta con el establecimiento los detalles de esta promoción y sus próximas novedades.</p></article>                <p class="info-row">Aquí aparecerán los enlaces oficiales de Facebook, Instagram, TikTok y WhatsApp que registre el negocio.</p></section>
            </aside>
        </div>
    </main>
<?php endif; ?>
</body>
</html>
