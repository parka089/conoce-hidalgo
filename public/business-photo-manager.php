<?php
if (!defined('CONOCE_HIDALGO_BUSINESS_PAGE')) {
    http_response_code(404);
    exit;
}
?>
<section class="panel photo-manager" id="galeria">
    <div class="panel-heading">
        <div>
            <h2>Fotos de tu negocio</h2>
            <p>Elige la portada, cambia fotos y organiza el orden en que aparecen en tu ficha. Puedes guardar hasta 15.</p>
        </div>
        <span class="photo-manager-count"><?= count($businessPhotos); ?>/15 fotos</span>
    </div>
    <?php if ($businessPhotos): ?>
        <div class="photo-manager-grid">
            <?php foreach ($businessPhotos as $position => $photo): ?>
                <article class="photo-manager-card">
                    <img src="<?= $escape($photo['file_path']); ?>" alt="Foto <?= $position + 1; ?> de <?= $escape($business['name']); ?>" loading="lazy">
                    <?php if ($photo['is_cover']): ?><span class="photo-cover-badge">Foto de portada</span><?php endif; ?>
                    <div class="photo-manager-actions">
                        <?php if (!$photo['is_cover']): ?>
                            <form method="POST">
                                <input type="hidden" name="action" value="set_business_cover">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                                <input type="hidden" name="photo_id" value="<?= (int) $photo['id']; ?>">
                                <button class="button secondary" type="submit">Elegir portada</button>
                            </form>
                        <?php endif; ?>
                        <div class="photo-order-actions">
                            <form method="POST">
                                <input type="hidden" name="action" value="move_business_photo">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                                <input type="hidden" name="photo_id" value="<?= (int) $photo['id']; ?>">
                                <input type="hidden" name="direction" value="up">
                                <button class="button secondary" type="submit" aria-label="Mover foto <?= $position + 1; ?> antes" <?= $position === 0 ? 'disabled' : ''; ?>>↑</button>
                            </form>
                            <form method="POST">
                                <input type="hidden" name="action" value="move_business_photo">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                                <input type="hidden" name="photo_id" value="<?= (int) $photo['id']; ?>">
                                <input type="hidden" name="direction" value="down">
                                <button class="button secondary" type="submit" aria-label="Mover foto <?= $position + 1; ?> después" <?= $position === count($businessPhotos) - 1 ? 'disabled' : ''; ?>>↓</button>
                            </form>
                        </div>
                        <form class="photo-replace-form" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="replace_business_photo">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                            <input type="hidden" name="photo_id" value="<?= (int) $photo['id']; ?>">
                            <label>Reemplazar imagen<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required></label>
                            <button class="button" type="submit">Guardar nueva foto</button>
                        </form>
                        <form method="POST" onsubmit="return confirm('¿Eliminar esta foto de tu galería?');">
                            <input type="hidden" name="action" value="delete_business_photo">
                            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                            <input type="hidden" name="photo_id" value="<?= (int) $photo['id']; ?>">
                            <button class="button secondary" type="submit">Eliminar</button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="empty">Aún no has agregado fotos a tu negocio.</p>
    <?php endif; ?>
    <?php if (count($businessPhotos) < 15): ?>
        <form class="photo-add-form" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add_business_photos">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
            <label for="add-business-photos">Agregar fotos (JPG, PNG o WEBP; máximo 5 MB cada una)</label>
            <input id="add-business-photos" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>
            <button class="button" type="submit">Subir fotos</button>
        </form>
    <?php else: ?>
        <p class="photo-limit-notice">Ya tienes el máximo de 15 fotos. Elimina alguna para agregar otra.</p>
    <?php endif; ?>
    <?php if ($business['video_path']): ?>
        <div class="business-video-preview">
            <h3>Video del negocio</h3>
            <video controls preload="metadata" playsinline><source src="<?= $escape($business['video_path']); ?>">Tu navegador no puede reproducir este video.</video>
        </div>
    <?php endif; ?>
</section>
