<?php
if (!defined('CONOCE_HIDALGO_BUSINESS_PAGE')) {
    http_response_code(404);
    exit;
}
?>
<div class="profile-editor">
    <h3>Ficha registrada</h3>
    <p>Esta es la información que capturaste al registrar tu negocio.</p>
    <dl class="business-details profile-readonly-details">
        <div><dt>Correo de contacto</dt><dd><?= $escape($business['contact_email'] ?: $user['email']); ?></dd></div>
        <div><dt>WhatsApp</dt><dd><?= $escape($business['whatsapp_phone'] ?: 'No registrado'); ?></dd></div>
        <div><dt>Facebook</dt><dd><?= $escape($business['facebook_url'] ?: 'No registrado'); ?></dd></div>
        <div><dt>Instagram</dt><dd><?= $escape($business['instagram_url'] ?: 'No registrado'); ?></dd></div>
        <div><dt>TikTok</dt><dd><?= $escape($business['tiktok_url'] ?? 'No registrado'); ?></dd></div>
        <div class="field full"><dt>Descripción</dt><dd><?= $escape($business['description'] ?: 'Sin descripción'); ?></dd></div>
    </dl>
    <?php if ($businessLogoPath !== null): ?>
        <img class="profile-logo-preview" src="<?= $escape($businessLogoPath); ?>" alt="Logo actual de <?= $escape($business['name']); ?>">
    <?php endif; ?>
    <details class="profile-edit-details">
        <summary>Editar información de la ficha (opcional)</summary>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="update_business_profile">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
            <div class="form-grid">
                <div class="field full">
                    <label for="profile_address">Dirección</label>
                    <input id="profile_address" name="address" maxlength="255" value="<?= $escape($business['address']); ?>" required>
                </div>
                <div class="field">
                    <label for="profile_facebook">Facebook</label>
                    <input id="profile_facebook" name="facebook_url" type="url" maxlength="255" placeholder="https://facebook.com/..." value="<?= $escape($business['facebook_url'] ?? ''); ?>">
                </div>
                <div class="field">
                    <label for="profile_instagram">Instagram</label>
                    <input id="profile_instagram" name="instagram_url" type="url" maxlength="255" placeholder="https://instagram.com/..." value="<?= $escape($business['instagram_url'] ?? ''); ?>">
                </div>
                <div class="field">
                    <label for="profile_tiktok">TikTok</label>
                    <input id="profile_tiktok" name="tiktok_url" type="url" maxlength="255" placeholder="https://www.tiktok.com/@tu-negocio" value="<?= $escape($business['tiktok_url'] ?? ''); ?>">
                    <?php if (!$tiktokColumnReady): ?><small>Aplica la migración 024 para guardar este enlace.</small><?php endif; ?>
                </div>
                <div class="field">
                    <label for="profile_whatsapp">WhatsApp</label>
                    <input id="profile_whatsapp" name="whatsapp_phone" type="tel" maxlength="25" placeholder="10 a 15 dígitos" value="<?= $escape($business['whatsapp_phone'] ?? ''); ?>">
                </div>
                <div class="field full">
                    <label for="profile_logo">Logo del negocio (JPG, JPEG o PNG, máximo 5 MB)</label>
                    <input id="profile_logo" name="logo" type="file" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
                </div>
                <div class="field full">
                    <button class="button" type="submit">Guardar cambios</button>
                </div>
            </div>
        </form>
        <?php if ($businessLogoPath !== null): ?>
            <form id="remove-business-logo" method="POST" onsubmit="return confirm('¿Eliminar el logo actual del negocio?');">
                <input type="hidden" name="action" value="remove_business_logo">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                <button class="button secondary" type="submit">Eliminar logo actual</button>
            </form>
        <?php endif; ?>
    </details>
</div>
