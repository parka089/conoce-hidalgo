<section class="panel" id="menu">
    <div class="panel-heading"><div><h2>Mi menú (opcional)</h2><p>Si lo necesitas, sube aquí el menú completo en PDF. Aparecerá en tu ficha pública cuando el negocio esté aprobado y publicado.</p></div></div>
    <?php if (!$menuPdfReady): ?>
        <div class="error" role="alert">La carga del menú PDF requiere aplicar la migración <code>database/migrations/021_business_menu_pdf.sql</code>.</div>
    <?php else: ?>
        <form method="POST" enctype="multipart/form-data" class="menu-pdf-form">
            <input type="hidden" name="action" value="upload_menu_pdf">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
            <div class="form-grid">
                <div class="field full"><label for="menu_pdf">Menú en PDF (opcional, máximo 10 MB)</label><input id="menu_pdf" name="menu_pdf" type="file" accept="application/pdf,.pdf" required></div>
                <div class="field"><button class="button" type="submit"><?= $businessMenuPdfPath !== null ? 'Actualizar menú PDF' : 'Subir menú PDF'; ?></button></div>
                <?php if ($businessMenuPdfPath !== null): ?>
                    <div class="field"><a class="button secondary" href="<?= $escape($businessMenuPdfPath); ?>" target="_blank" rel="noopener noreferrer">Abrir PDF actual</a></div>
                <?php endif; ?>
            </div>
        </form>
        <?php if ($businessMenuPdfPath !== null): ?>
            <form method="POST" class="menu-pdf-delete-form" onsubmit="return confirm('¿Eliminar el menú PDF?');">
                <input type="hidden" name="action" value="delete_menu_pdf">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                <button class="button secondary" type="submit">Eliminar PDF</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
