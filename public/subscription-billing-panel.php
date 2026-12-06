<section class="panel subscription-panel" id="suscripcion">
    <div class="panel-heading"><div><h2>Membresía y facturación</h2><p>Consulta el tiempo de vigencia que el equipo asignó a tu negocio.</p></div></div>
    <?php if ($activeSubscription): ?>
        <div class="subscription-countdown">
            <?php if ($subscriptionEndTimestamp !== null): ?>
                <strong>Tu vigencia vence en</strong>
                <span data-subscription-countdown="<?= (int) $subscriptionEndTimestamp; ?>">Calculando...</span>
                <small>Vigente hasta <?= $escape(date('d/m/Y', strtotime($activeSubscription['end_date']))); ?></small>
            <?php else: ?>
                <strong>Vigencia activa</strong>
                <span>Sin fecha de vencimiento</span>
                <small>Contacta al equipo si necesitas revisar tu acceso.</small>
            <?php endif; ?>
        </div>
    <?php elseif ($subscriptionExpired && $subscriptionHistory): ?>
        <div class="subscription-countdown expired">
            <strong>Vigencia vencida</strong>
            <span>Tu ficha pública está pausada. Contacta al equipo para asignar meses nuevos.</span>
            <small>Venció el <?= $escape(date('d/m/Y', strtotime($subscriptionHistory[0]['end_date']))); ?></small>
        </div>
    <?php else: ?>
        <p class="notice">Aún no tienes meses de vigencia asignados.</p>
    <?php endif; ?>

    <h3 class="invoice-heading">Facturas CFDI 4.0 (opcional)</h3>
    <p class="invoice-description">Solicita una factura por cada pago confirmado. Los precios de suscripción incluyen IVA del 16%.</p>
    <?php if ($subscriptionHistory): ?>
        <div class="subscription-history">
            <?php foreach ($subscriptionHistory as $paidSubscription): ?>
                <?php
                    $isManualActivation = $paidSubscription['provider'] === 'manual';
                    $planName = $isManualActivation
                        ? 'Vigencia asignada por el equipo'
                        : ($config['billing']['plans'][$paidSubscription['plan_code']]['name'] ?? 'Suscripción');
                    $invoiceStatus = $paidSubscription['invoice_status'] ?? '';
                ?>
                <article class="subscription-history-item">
                    <div>
                        <strong><?= $escape($planName); ?></strong>
                        <small><?php if ($isManualActivation): ?>Desde <?= $escape(date('d/m/Y', strtotime($paidSubscription['start_date']))); ?> · Hasta <?= $escape(date('d/m/Y', strtotime($paidSubscription['end_date']))); ?><?php else: ?>$<?= number_format((float) $paidSubscription['amount'], 2); ?> MXN · Pago <?= $escape(date('d/m/Y', strtotime($paidSubscription['start_date']))); ?><?= $paidSubscription['is_test_payment'] ? ' · Pago de prueba' : ''; ?><?php endif; ?></small>
                    </div>
                    <?php if ($isManualActivation): ?>
                        <span class="invoice-status">El equipo asignó esta vigencia. No corresponde a un registro de pago ni genera un CFDI desde aquí.</span>
                    <?php elseif ($paidSubscription['is_test_payment']): ?>
                        <span class="invoice-status">Este pago se simuló en modo de pruebas; no corresponde a un cobro real y no se puede facturar fiscalmente.</span>
                    <?php elseif ($invoiceStatus === 'timbrada'): ?>
                        <div class="invoice-actions">
                            <span>CFDI timbrado<?= $paidSubscription['cfdi_uuid'] ? ' · ' . $escape($paidSubscription['cfdi_uuid']) : ''; ?></span>
                            <a class="button secondary" href="subscription-invoice-download.php?subscription_id=<?= (int) $paidSubscription['id']; ?>&amp;format=pdf">Descargar PDF</a>
                            <a class="button secondary" href="subscription-invoice-download.php?subscription_id=<?= (int) $paidSubscription['id']; ?>&amp;format=xml">Descargar XML</a>
                        </div>
                    <?php elseif ($invoiceStatus === 'generando'): ?>
                        <span class="invoice-status">Solicitud en proceso</span>
                    <?php elseif ($invoiceStatus === 'incierta'): ?>
                        <span class="invoice-status">No se confirmó el resultado. Contacta a soporte antes de volver a solicitarla.</span>
                    <?php elseif (!$facturamaReady): ?>
                        <span class="invoice-status">El pago está confirmado. Para solicitar el CFDI, el administrador debe configurar las credenciales y los datos fiscales del emisor en Facturama.</span>
                    <?php else: ?>
                        <details class="invoice-request">
                            <summary><?= $invoiceStatus === 'error' ? 'Corregir datos y volver a solicitar CFDI' : 'Solicitar factura CFDI'; ?></summary>
                            <form method="POST" class="invoice-form">
                                <input type="hidden" name="action" value="generate_subscription_invoice">
                                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                                <input type="hidden" name="subscription_id" value="<?= (int) $paidSubscription['id']; ?>">
                                <label>RFC<input name="receiver_rfc" maxlength="13" required pattern="[A-Za-z&amp;Ññ]{3,4}[0-9]{6}[A-Za-z0-9]{3}" autocomplete="off"></label>
                                <label>Razón social (igual a la Constancia de Situación Fiscal)<input name="receiver_name" maxlength="150" required autocomplete="organization"></label>
                                <label>Régimen fiscal
                                    <select name="receiver_regime" required>
                                        <option value="">Selecciona tu régimen</option>
                                        <option value="601">601 · General de Ley Personas Morales</option>
                                        <option value="603">603 · Personas Morales con Fines no Lucrativos</option>
                                        <option value="605">605 · Sueldos y Salarios</option>
                                        <option value="606">606 · Arrendamiento</option>
                                        <option value="607">607 · Enajenación o Adquisición de Bienes</option>
                                        <option value="608">608 · Demás ingresos</option>
                                        <option value="610">610 · Residentes en el Extranjero</option>
                                        <option value="611">611 · Ingresos por Dividendos</option>
                                        <option value="612">612 · Personas Físicas con Actividades Empresariales</option>
                                        <option value="614">614 · Ingresos por Intereses</option>
                                        <option value="615">615 · Obtención de Premios</option>
                                        <option value="616">616 · Sin Obligaciones Fiscales</option>
                                        <option value="620">620 · Sociedades Cooperativas</option>
                                        <option value="621">621 · Incorporación Fiscal</option>
                                        <option value="622">622 · Actividades Agrícolas, Ganaderas, Silvícolas y Pesqueras</option>
                                        <option value="623">623 · Opcional para Grupos de Sociedades</option>
                                        <option value="624">624 · Coordinados</option>
                                        <option value="625">625 · Plataformas Tecnológicas</option>
                                        <option value="626">626 · Régimen Simplificado de Confianza</option>
                                    </select>
                                </label>
                                <label>Código postal fiscal<input name="receiver_postal_code" inputmode="numeric" minlength="5" maxlength="5" pattern="[0-9]{5}" required autocomplete="postal-code"></label>
                                <label>Uso del CFDI
                                    <select name="receiver_cfdi_use" required>
                                        <option value="">Selecciona el uso</option>
                                        <option value="G01">G01 · Adquisición de mercancías</option>
                                        <option value="G02">G02 · Devoluciones, descuentos o bonificaciones</option>
                                        <option value="G03">G03 · Gastos en general</option>
                                        <option value="I01">I01 · Construcciones</option>
                                        <option value="I02">I02 · Mobiliario y equipo de oficina</option>
                                        <option value="I03">I03 · Equipo de transporte</option>
                                        <option value="I04">I04 · Equipo de cómputo y accesorios</option>
                                        <option value="I05">I05 · Dados, troqueles, moldes, matrices y herramental</option>
                                        <option value="I06">I06 · Comunicaciones telefónicas</option>
                                        <option value="I07">I07 · Comunicaciones satelitales</option>
                                        <option value="I08">I08 · Otra maquinaria y equipo</option>
                                        <option value="D01">D01 · Honorarios médicos, dentales y gastos hospitalarios</option>
                                        <option value="D02">D02 · Gastos médicos por incapacidad o discapacidad</option>
                                        <option value="D03">D03 · Gastos funerales</option>
                                        <option value="D04">D04 · Donativos</option>
                                        <option value="D05">D05 · Intereses reales efectivamente pagados</option>
                                        <option value="D06">D06 · Aportaciones voluntarias al SAR</option>
                                        <option value="D07">D07 · Primas por seguros de gastos médicos</option>
                                        <option value="D08">D08 · Gastos de transportación escolar</option>
                                        <option value="D09">D09 · Depósitos en cuentas para el ahorro</option>
                                        <option value="D10">D10 · Pagos por servicios educativos</option>
                                        <option value="S01">S01 · Sin efectos fiscales</option>
                                        <option value="CP01">CP01 · Pagos</option>
                                        <option value="CN01">CN01 · Nómina</option>
                                    </select>
                                </label>
                                <label>Correo para la factura<input name="receiver_email" type="email" maxlength="150" required autocomplete="email"></label>
                                <label>Forma de pago utilizada
                                    <select name="payment_form" required>
                                        <option value="">Selecciona cómo pagaste</option>
                                        <option value="01">01 · Efectivo</option>
                                        <option value="02">02 · Cheque nominativo</option>
                                        <option value="03">03 · Transferencia electrónica</option>
                                        <option value="04">04 · Tarjeta de crédito</option>
                                        <option value="28">28 · Tarjeta de débito</option>
                                    </select>
                                </label>
                                <p class="invoice-notice">Verifica los datos con tu Constancia de Situación Fiscal. El CFDI timbrado tiene efectos fiscales y no se puede modificar; cualquier corrección requiere cancelación y refacturación.</p>
                                <button class="button" type="submit"><?= $invoiceStatus === 'error' ? 'Reintentar solicitud' : 'Generar CFDI'; ?></button>
                            </form>
                        </details>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="invoice-status">Cuando tengas un pago confirmado, podrás solicitar opcionalmente su factura desde aquí.</p>
    <?php endif; ?>
</section>
