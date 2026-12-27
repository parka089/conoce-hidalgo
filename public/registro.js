(() => {
    const form = document.querySelector('.form-card form');
    const wrap = document.querySelector('.wrap');
    const intro = document.querySelector('.intro');
    const card = document.querySelector('.form-card');
    if (!form || !wrap || !intro || !card) return;
    const termsAcceptance = form.querySelector('.terms-acceptance');

    const labels = [
        ['Datos del Negocio', 'Identidad Comercial'],
        ['Ubicación Física para Auditoría', 'Dirección exacta para la visita'],
        ['Canales de Contacto Ciudadano', 'Datos para que te encuentren'],
        ['Material para tu Ficha', 'Agrega fotos, logo, video y menú'],
        ['Revisión Final', 'Confirma tus datos y crea tu cuenta'],
    ];
    const wrappers = new Map();
    form.querySelectorAll('.grid > div').forEach((wrapper) => {
        const control = wrapper.querySelector('input, select, textarea');
        if (control) wrappers.set(control.name, wrapper);
    });

    const submitButton = form.querySelector('button[type="submit"]');
    form.enctype = 'multipart/form-data';
    const layout = document.createElement('div');
    layout.className = 'registration-layout';
    wrap.appendChild(layout);
    intro.classList.add('registration-intro');
    layout.append(intro, card);
    const csrfTokenInput = form.querySelector('input[name="csrf_token"]');
    form.replaceChildren();
    const introBadge = intro.querySelector('.eyebrow');
    const introTitle = intro.querySelector('h1');
    const introDescription = intro.querySelector('p');
    const introHeading = document.createElement('div');
    introHeading.className = 'intro-heading';
    const introCopy = document.createElement('div');
    introCopy.append(introBadge, introTitle, introDescription);
    const folio = document.createElement('div');
    folio.className = 'provisional-folio';
    folio.id = 'folio';
    folio.innerHTML = 'FOLIO PROVISIONAL<strong>Se asignará al enviar</strong>';
    introHeading.append(introCopy, folio);
    intro.prepend(introHeading);

    const progress = document.createElement('nav');
    progress.className = 'wizard-progress';
    progress.setAttribute('aria-label', 'Pasos del registro');
    labels.forEach(([title, detail], index) => {
        const stepButton = document.createElement('button');
        stepButton.className = 'wizard-step-button';
        stepButton.type = 'button';
        stepButton.dataset.step = String(index);
        stepButton.innerHTML = `<span>${index + 1}</span><div><strong>PASO ${index + 1}</strong><small>${detail}</small></div>`;
        progress.appendChild(stepButton);
    });
    intro.appendChild(progress);

    const panels = labels.map(([title, detail], index) => {
        const panel = document.createElement('section');
        panel.className = 'wizard-panel';
        panel.dataset.panel = String(index);
        const heading = document.createElement('div');
        heading.className = 'wizard-panel-heading';
        heading.innerHTML = `<h2><span class="section-mark">${['▦', '◎', '▧', '▣', '✓'][index]}</span>${index + 1}. ${title}</h2><p>${detail}</p>`;
        const fields = document.createElement('div');
        fields.className = 'wizard-fields';
        panel.append(heading, fields);
        return panel;
    });

    const addExistingField = (name, step, full = false) => {
        const wrapper = wrappers.get(name);
        if (!wrapper) return null;
        wrapper.classList.toggle('full', full);
        wrapper.classList.add('wizard-control');
        panels[step].querySelector('.wizard-fields').appendChild(wrapper);
        return wrapper.querySelector('input, select, textarea');
    };
    const addField = (step, name, labelText, options = {}) => {
        const wrapper = document.createElement('div');
        wrapper.className = `wizard-control${options.full ? ' full' : ''}`;
        const label = document.createElement('label');
        label.htmlFor = name;
        label.textContent = labelText;
        const control = document.createElement(options.multiline ? 'textarea' : 'input');
        control.id = name;
        control.name = name;
        if (!options.multiline) control.type = options.type || 'text';
        if (options.placeholder) control.placeholder = options.placeholder;
        if (options.required) control.required = true;
        if (options.maxLength) control.maxLength = options.maxLength;
        if (options.autocomplete) control.autocomplete = options.autocomplete;
        wrapper.append(label, control);
        panels[step].querySelector('.wizard-fields').appendChild(wrapper);
        return control;
    };

    addExistingField('business_name', 0);
    addField(0, 'legal_name', 'Razón Social o RFC (Opcional / Para Factura)', {placeholder:'Ej. GHL850312XX3'});
    const categoryInput = addExistingField('category', 0);
    if (categoryInput) {
        categoryInput.required = true;
        categoryInput.closest('.wizard-control').querySelector('label').textContent = 'Categoría del negocio *';
    }
    addField(0, 'subcategory', 'Especialidad o Sub-etiqueta', {placeholder:'Ej. Comida tradicional hidalguense'});
    const descriptionInput = addExistingField('description', 0, true);
    if (descriptionInput) {
        descriptionInput.required = true;
        descriptionInput.maxLength = 350;
        descriptionInput.placeholder = 'Describe los productos y servicios que ofrece tu negocio';
        const descriptionLabel = descriptionInput.closest('.wizard-control').querySelector('label');
        descriptionLabel.textContent = 'Descripción para la Ficha Pública *';
        const descriptionCount = document.createElement('small');
        descriptionCount.className = 'field-hint description-count';
        descriptionCount.textContent = '0 / 350 caracteres';
        descriptionInput.after(descriptionCount);
        descriptionInput.addEventListener('input', () => {
            descriptionCount.textContent = `${descriptionInput.value.length} / 350 caracteres`;
        });
    }

    const municipalityInput = addExistingField('municipality', 1);
    if (municipalityInput) {
        municipalityInput.closest('.wizard-control').querySelector('label').textContent = 'Municipio *';
        const municipalitySelect = document.createElement('select');
        municipalitySelect.id = municipalityInput.id;
        municipalitySelect.name = municipalityInput.name;
        municipalitySelect.required = municipalityInput.required;
        municipalitySelect.innerHTML = '<option value="">Selecciona tu municipio</option>';
        const municipalities = ['Acatlán','Acaxochitlán','Actopan','Agua Blanca de Iturbide','Ajacuba','Alfajayucan','Almoloya','Apan','Atitalaquia','Atlapexco','Atotonilco de Tula','Atotonilco el Grande','Calnali','Cardonal','Chapantongo','Chapulhuacán','Chilcuautla','Cuautepec de Hinojosa','El Arenal','Eloxochitlán','Emiliano Zapata','Epazoyucan','Francisco I. Madero','Huasca de Ocampo','Huautla','Huazalingo','Huehuetla','Huejutla de Reyes','Huichapan','Ixmiquilpan','Jacala de Ledezma','Jaltocán','Juárez Hidalgo','La Misión','Lolotla','Metepec','San Agustín Metzquititlán','Metztitlán','Mineral del Chico','Mineral del Monte','Mineral de la Reforma','Mixquiahuala de Juárez','Molango de Escamilla','Nicolás Flores','Nopala de Villagrán','Omitlán de Juárez','Pachuca de Soto','Pacula','Pisaflores','Progreso de Obregón','San Agustín Tlaxiaca','San Bartolo Tutotepec','San Felipe Orizatlán','San Salvador','Santiago de Anaya','Santiago Tulantepec de Lugo Guerrero','Singuilucan','Tasquillo','Tecozautla','Tenango de Doria','Tepeapulco','Tepehuacán de Guerrero','Tepeji del Río de Ocampo','Tepetitlán','Tetepango','Tezontepec de Aldama','Tianguistengo','Tizayuca','Tlahuelilpan','Tlahuiltepa','Tlanalapa','Tlanchinol','Tlaxcoapan','Tolcayuca','Tula de Allende','Tulancingo de Bravo','Villa de Tezontepec','Xochicoatlán','Xochiatipan','Yahualica','Zacualtipán de Ángeles','Zapotlán de Juárez','Zempoala','Zimapán'];
        municipalities.forEach((municipality) => {
            const option = document.createElement('option');
            option.value = municipality;
            option.textContent = municipality;
            municipalitySelect.appendChild(option);
        });
        municipalityInput.replaceWith(municipalitySelect);
    }
    addExistingField('address', 1, true);
    addField(1, 'neighborhood', 'Colonia, Fraccionamiento o Barrio *', {required:true, placeholder:'Centro Histórico'});
    const postalCodeInput = addField(1, 'postal_code', 'Código Postal *', {required:true, placeholder:'42000', maxLength:5});
    if (postalCodeInput) {
        postalCodeInput.removeAttribute('maxlength');
        postalCodeInput.inputMode = 'numeric';
        postalCodeInput.pattern = '[0-9]{5}';
        postalCodeInput.title = 'Ingresa los 5 números del código postal.';
        postalCodeInput.addEventListener('input', () => {
            postalCodeInput.value = postalCodeInput.value.replace(/\D/g, '').slice(0, 5);
        });
    }
    const mapWrap = document.createElement('div');
    mapWrap.className = 'map-field full';
    mapWrap.innerHTML = '<div class="map-caption"><span>◎ Punto de referencia para Auditoría</span><span>● Ubicación aproximada</span></div><iframe class="audit-map" title="Mapa de ubicación del negocio" loading="lazy"></iframe>';
    panels[1].querySelector('.wizard-fields').appendChild(mapWrap);
    const locationMap = mapWrap.querySelector('iframe');

    addExistingField('name', 2);
    const emailInput = addExistingField('email', 2);
    const passwordInput = addExistingField('password', 2);
    if (passwordInput) {
        const passwordHint = passwordInput.closest('.wizard-control').querySelector('#password-requirements');
        const passwordRequirements = [
            ['al menos 8 caracteres', (value) => Array.from(value).length >= 8],
            ['una mayúscula', (value) => /\p{Lu}/u.test(value)],
            ['una minúscula', (value) => /\p{Ll}/u.test(value)],
            ['un número', (value) => /\p{N}/u.test(value)],
            ['un símbolo', (value) => /[^\p{L}\p{N}\s]/u.test(value)],
        ];
        const passwordError = 'La contraseña debe tener al menos 8 caracteres e incluir una mayúscula, una minúscula, un número y un símbolo.';
        passwordInput.minLength = 8;
        passwordInput.autocomplete = 'new-password';
        passwordInput.title = passwordError;
        passwordHint?.setAttribute('aria-live', 'polite');
        const updatePasswordValidity = () => {
            const missingRequirements = passwordRequirements
                .filter(([, isMet]) => !isMet(passwordInput.value))
                .map(([description]) => description);
            if (passwordHint) {
                passwordHint.textContent = missingRequirements.length === 0
                    ? 'Contraseña segura: cumple todos los requisitos.'
                    : `Aún falta: ${missingRequirements.join(', ')}.`;
            }
            passwordInput.setCustomValidity(passwordInput.value && missingRequirements.length > 0 ? passwordError : '');
        };
        passwordInput.addEventListener('input', updatePasswordValidity);
        updatePasswordValidity();
    }
    const phoneInput = addExistingField('phone', 2);
    if (phoneInput) {
        phoneInput.required = true;
        phoneInput.type = 'tel';
        phoneInput.inputMode = 'numeric';
        phoneInput.removeAttribute('maxlength');
        phoneInput.pattern = '[0-9]{10}';
        phoneInput.title = 'Ingresa un teléfono de 10 números, sin espacios ni letras.';
        phoneInput.setAttribute('aria-label', 'Teléfono de Atención o WhatsApp');
        phoneInput.closest('.wizard-control').querySelector('label').textContent = 'Teléfono de Atención / WhatsApp *';
        phoneInput.addEventListener('input', () => {
            phoneInput.value = phoneInput.value.replace(/\D/g, '').slice(0, 10);
        });
    }
    const notificationEmail = addField(2, 'contact_email', 'Correo Electrónico de Notificaciones *', {type:'email', required:true, placeholder:'contacto@tudominio.mx'});
    if (emailInput && notificationEmail) {
        notificationEmail.value = emailInput.value;
        emailInput.addEventListener('input', () => {
            if (!notificationEmail.dataset.edited) notificationEmail.value = emailInput.value;
        });
        notificationEmail.addEventListener('input', () => { notificationEmail.dataset.edited = 'true'; });
    }
    addField(2, 'facebook_url', 'Facebook (opcional)', {type:'url', placeholder:'https://www.facebook.com/tu-negocio', maxLength:255});
    addField(2, 'instagram_url', 'Instagram (opcional)', {type:'url', placeholder:'https://www.instagram.com/tu-negocio', maxLength:255});
    addField(2, 'tiktok_url', 'TikTok (opcional)', {type:'url', placeholder:'https://www.tiktok.com/@tu-negocio', maxLength:255});
    const whatsappInput = addField(2, 'whatsapp_phone', 'WhatsApp (opcional)', {type:'tel', placeholder:'10 dígitos o con código de país', maxLength:20});
    if (whatsappInput) whatsappInput.inputMode = 'tel';
    const scheduleWrapper = document.createElement('fieldset');
    scheduleWrapper.className = 'schedule-field full';
    scheduleWrapper.innerHTML = '<legend>Horario de atención por día *</legend>';
    const scheduleGrid = document.createElement('div');
    scheduleGrid.className = 'schedule-grid';
    const weekdays = [
        ['monday', 'Lunes'],
        ['tuesday', 'Martes'],
        ['wednesday', 'Miércoles'],
        ['thursday', 'Jueves'],
        ['friday', 'Viernes'],
        ['saturday', 'Sábado'],
        ['sunday', 'Domingo'],
    ];
    const createTimePicker = (dayKey, dayLabel, timeKey, timeLabel) => {
        const picker = document.createElement('div');
        picker.className = 'schedule-time-picker';
        const hourSelect = document.createElement('select');
        hourSelect.setAttribute('aria-label', `${dayLabel}: ${timeLabel}, hora`);
        hourSelect.dataset.draftKey = `schedule-picker[${dayKey}][${timeKey}][hour]`;
        hourSelect.required = true;
        const hourPlaceholder = new Option('Hora', '');
        hourSelect.add(hourPlaceholder);
        for (let hour = 1; hour <= 12; hour++) {
            hourSelect.add(new Option(String(hour).padStart(2, '0'), String(hour)));
        }

        const minuteSelect = document.createElement('select');
        minuteSelect.setAttribute('aria-label', `${dayLabel}: ${timeLabel}, minutos`);
        minuteSelect.dataset.draftKey = `schedule-picker[${dayKey}][${timeKey}][minute]`;
        minuteSelect.required = true;
        minuteSelect.add(new Option('Min', ''));
        for (let minute = 0; minute <= 59; minute++) {
            const value = String(minute).padStart(2, '0');
            minuteSelect.add(new Option(value, value));
        }

        const periodSelect = document.createElement('select');
        periodSelect.setAttribute('aria-label', `${dayLabel}: ${timeLabel}, AM o PM`);
        periodSelect.dataset.draftKey = `schedule-picker[${dayKey}][${timeKey}][period]`;
        periodSelect.required = true;
        periodSelect.add(new Option('AM/PM', ''));
        periodSelect.add(new Option('AM', 'AM'));
        periodSelect.add(new Option('PM', 'PM'));

        const storedTime = document.createElement('input');
        storedTime.type = 'hidden';
        storedTime.name = `schedule[${dayKey}][${timeKey}]`;
        const updateStoredTime = () => {
            if (!hourSelect.value || !minuteSelect.value || !periodSelect.value) {
                storedTime.value = '';
                return;
            }
            let hour = Number(hourSelect.value) % 12;
            if (periodSelect.value === 'PM') hour += 12;
            storedTime.value = `${String(hour).padStart(2, '0')}:${minuteSelect.value}`;
        };
        [hourSelect, minuteSelect, periodSelect].forEach((select) => select.addEventListener('change', updateStoredTime));
        picker.append(hourSelect, minuteSelect, periodSelect, storedTime);
        return {picker, inputs: [hourSelect, minuteSelect, periodSelect, storedTime]};
    };
    weekdays.forEach(([dayKey, dayLabel]) => {
        const dayRow = document.createElement('div');
        dayRow.className = 'schedule-day';
        const openingTime = createTimePicker(dayKey, dayLabel, 'open', 'apertura');
        const closingTime = createTimePicker(dayKey, dayLabel, 'close', 'cierre');
        dayRow.innerHTML = `<strong>${dayLabel}</strong>`;
        const openingLabel = document.createElement('label');
        openingLabel.setAttribute('aria-label', `${dayLabel}: hora de apertura`);
        openingLabel.appendChild(openingTime.picker);
        const closingLabel = document.createElement('label');
        closingLabel.setAttribute('aria-label', `${dayLabel}: hora de cierre`);
        closingLabel.appendChild(closingTime.picker);
        dayRow.append(openingLabel, closingLabel);
        dayRow.insertAdjacentHTML('beforeend', `<label class="schedule-closed"><input type="checkbox" name="schedule[${dayKey}][closed]" value="1"> Cerrado</label>`);
        const closedCheckbox = dayRow.querySelector('input[type="checkbox"]');
        const timeInputs = [...openingTime.inputs, ...closingTime.inputs];
        closedCheckbox.addEventListener('change', () => {
            timeInputs.forEach((timeInput) => {
                timeInput.disabled = closedCheckbox.checked;
                if (timeInput.tagName === 'SELECT') timeInput.required = !closedCheckbox.checked;
                if (closedCheckbox.checked) timeInput.value = '';
            });
        });
        scheduleGrid.appendChild(dayRow);
    });
    scheduleWrapper.appendChild(scheduleGrid);
    panels[2].querySelector('.wizard-fields').appendChild(scheduleWrapper);

    const mediaUploadList = document.createElement('div');
    mediaUploadList.className = 'media-upload-list full';
    panels[3].querySelector('.wizard-fields').appendChild(mediaUploadList);
    const addMediaInput = (name, labelText, helpText, accept, options = {}) => {
        const wrapper = document.createElement('div');
        wrapper.className = 'wizard-control media-upload-control';
        const labelRow = document.createElement('div');
        labelRow.className = 'media-upload-label-row';
        const label = document.createElement('label');
        const input = document.createElement('input');
        input.id = `media-${name.replace(/[^a-z0-9]+/gi, '-')}`;
        input.name = name;
        input.type = 'file';
        input.accept = accept;
        input.multiple = Boolean(options.multiple);
        label.htmlFor = input.id;
        label.textContent = labelText;
        labelRow.appendChild(label);
        const counter = options.multiple ? document.createElement('span') : null;
        if (counter) {
            counter.className = 'photo-manager-count';
            counter.textContent = '0/15 fotos';
            labelRow.appendChild(counter);
        }
        const help = document.createElement('small');
        help.className = 'field-hint';
        help.textContent = helpText;
        const selection = document.createElement('small');
        selection.className = 'field-hint upload-selection';
        selection.setAttribute('aria-live', 'polite');
        selection.hidden = true;
        wrapper.append(labelRow, input, help, selection);
        mediaUploadList.appendChild(wrapper);
        input.addEventListener('change', updateMediaSelection);
        return {input, selection, counter};
    };
    const photoUpload = addMediaInput('photos[]', 'Fotos del negocio (opcional)', 'Hasta 15 fotos JPG, PNG o WEBP; máximo 5 MB cada una. Las mayores se optimizan automáticamente.', 'image/jpeg,image/png,image/webp', {multiple:true});
    const logoUpload = addMediaInput('logo', 'Logo del negocio (opcional)', 'JPG, JPEG o PNG; máximo 5 MB.', 'image/jpeg,image/png');
    const videoUpload = addMediaInput('video', 'Video del negocio (opcional)', 'MP4 o WEBM; máximo 20 MB y 1 minuto.', 'video/mp4,video/webm');
    const menuUpload = addMediaInput('menu_pdf', 'Menú o catálogo PDF (opcional)', 'PDF; máximo 10 MB.', 'application/pdf');
    const mediaInputs = [
        {label:'Fotos', ...photoUpload, maxSize:5 * 1024 * 1024, multiple:true},
        {label:'Logo', ...logoUpload, maxSize:5 * 1024 * 1024},
        {label:'Video', ...videoUpload, maxSize:20 * 1024 * 1024},
        {label:'Menú PDF', ...menuUpload, maxSize:10 * 1024 * 1024},
    ];
    let videoValidationId = 0;
    let videoDurationMessage = '';
    let videoValidatedFile = null;
    function updateMediaSelection(event) {
        const changedInput = event.currentTarget;
        if (changedInput === videoUpload.input) {
            videoValidationId++;
            videoDurationMessage = '';
            videoValidatedFile = null;
        }
        mediaInputs.forEach(({input, selection, counter, label, maxSize, multiple}) => {
            const files = Array.from(input.files || []);
            input.setCustomValidity('');
            if (counter) counter.textContent = `${files.length}/15 fotos`;
            selection.hidden = files.length === 0;
            selection.textContent = files.length
                ? `${files.length} archivo(s): ${files.map((file) => file.name).join(', ')}`
                : '';
            if (multiple && files.length > 15) {
                input.setCustomValidity('Puedes seleccionar un máximo de 15 fotos.');
            } else if (input !== photoUpload.input && files.some((file) => file.size > maxSize)) {
                input.setCustomValidity(`${label}: el tamaño máximo permitido es ${Math.round(maxSize / 1024 / 1024)} MB por archivo.`);
            } else if (input === videoUpload.input && videoDurationMessage) {
                input.setCustomValidity(videoDurationMessage);
            }
        });
        updateRegistrationReview();
        const selectedVideo = videoUpload.input.files[0];
        if (selectedVideo && selectedVideo !== videoValidatedFile && videoUpload.input.validity.valid) {
            videoValidatedFile = selectedVideo;
            const validationId = ++videoValidationId;
            const videoUrl = URL.createObjectURL(selectedVideo);
            const videoProbe = document.createElement('video');
            videoDurationMessage = 'Comprobando la duración del video...';
            videoUpload.input.setCustomValidity('Comprobando la duración del video...');
            videoProbe.preload = 'metadata';
            videoProbe.onloadedmetadata = () => {
                URL.revokeObjectURL(videoUrl);
                if (validationId !== videoValidationId) return;
                videoDurationMessage = videoProbe.duration > 60
                    ? 'El video no debe durar más de 1 minuto.'
                    : '';
                videoUpload.input.setCustomValidity(videoDurationMessage);
            };
            videoProbe.onerror = () => {
                URL.revokeObjectURL(videoUrl);
                if (validationId !== videoValidationId) return;
                videoDurationMessage = 'No se pudo validar la duración del video. Selecciona un MP4 o WEBM válido.';
                videoUpload.input.setCustomValidity(videoDurationMessage);
            };
            videoProbe.src = videoUrl;
        }
    }
    const photoSizeLimit = 5 * 1024 * 1024;
    async function optimizePhotoFile(file) {
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            throw new Error(`La foto "${file.name}" debe estar en formato JPG, PNG o WEBP.`);
        }
        if (typeof createImageBitmap !== 'function') {
            throw new Error('Tu navegador no puede optimizar esta foto. Reduce el archivo a 5 MB o menos.');
        }
        let bitmap;
        try {
            bitmap = await createImageBitmap(file);
        } catch {
            throw new Error(`No se pudo leer la foto "${file.name}". Selecciona una imagen JPG, PNG o WEBP válida.`);
        }
        try {
            const maxDimension = 2560;
            let scale = Math.min(1, maxDimension / Math.max(bitmap.width, bitmap.height));
            const qualityLevels = [0.9, 0.82, 0.74, 0.66, 0.58, 0.5];
            for (let resizeAttempt = 0; resizeAttempt < 7; resizeAttempt++) {
                const canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                const context = canvas.getContext('2d');
                if (!context) throw new Error('No se pudo preparar la optimización de las fotos.');
                context.imageSmoothingQuality = 'high';
                context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                for (const quality of qualityLevels) {
                    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp', quality));
                    if (!blob) continue;
                    if (blob.size <= photoSizeLimit) {
                        const baseName = file.name.replace(/\.[^.]+$/, '') || 'foto';
                        const outputType = blob.type || 'image/webp';
                        const extension = outputType === 'image/webp' ? 'webp' : outputType === 'image/jpeg' ? 'jpg' : 'png';
                        return new File([blob], `${baseName}.${extension}`, {
                            type: outputType,
                            lastModified: file.lastModified,
                        });
                    }
                }
                scale *= 0.82;
            }
        } finally {
            bitmap.close();
        }
        throw new Error(`No se pudo reducir "${file.name}" a 5 MB. Prueba con otra imagen.`);
    }
    if (termsAcceptance) panels[4].appendChild(termsAcceptance);
    const registrationReview = document.createElement('section');
    registrationReview.className = 'registration-review full';
    registrationReview.innerHTML = '<h3>Verifica la información de tu ficha</h3><p>Confirma los datos y archivos seleccionados. Al crear tu cuenta se guardarán juntos; después podrás actualizarlos desde tu panel.</p>';
    const reviewDetails = document.createElement('dl');
    reviewDetails.className = 'registration-review-details';
    const reviewFields = [
        ['Negocio', 'business_name'],
        ['Categoría', 'category'],
        ['Descripción', 'description'],
        ['Municipio', 'municipality'],
        ['Dirección', 'address'],
        ['Colonia', 'neighborhood'],
        ['Código postal', 'postal_code'],
        ['Responsable', 'name'],
        ['Correo de acceso', 'email'],
        ['Teléfono', 'phone'],
        ['Correo de contacto', 'contact_email'],
        ['Facebook', 'facebook_url'],
        ['Instagram', 'instagram_url'],
        ['TikTok', 'tiktok_url'],
        ['WhatsApp', 'whatsapp_phone'],
    ];
    const reviewValues = new Map();
    reviewFields.forEach(([label, name]) => {
        const item = document.createElement('div');
        const term = document.createElement('dt');
        term.textContent = label;
        const value = document.createElement('dd');
        item.append(term, value);
        reviewDetails.appendChild(item);
        reviewValues.set(name, value);
    });
    const scheduleReview = document.createElement('div');
    const scheduleTerm = document.createElement('dt');
    scheduleTerm.textContent = 'Horario';
    const scheduleValue = document.createElement('dd');
    scheduleReview.append(scheduleTerm, scheduleValue);
    reviewDetails.appendChild(scheduleReview);
    const mediaReview = document.createElement('div');
    const mediaTerm = document.createElement('dt');
    mediaTerm.textContent = 'Archivos seleccionados';
    const mediaValue = document.createElement('dd');
    mediaReview.append(mediaTerm, mediaValue);
    reviewDetails.appendChild(mediaReview);
    registrationReview.appendChild(reviewDetails);
    panels[4].querySelector('.wizard-fields').appendChild(registrationReview);
    const updateRegistrationReview = () => {
        reviewFields.forEach(([label, name]) => {
            const control = form.querySelector(`[name="${CSS.escape(name)}"]`);
            const value = control && typeof control.value === 'string' ? control.value.trim() : '';
            reviewValues.get(name).textContent = value || 'Sin proporcionar';
        });
        const scheduleDays = [
            ['monday', 'Lunes'],
            ['tuesday', 'Martes'],
            ['wednesday', 'Miércoles'],
            ['thursday', 'Jueves'],
            ['friday', 'Viernes'],
            ['saturday', 'Sábado'],
            ['sunday', 'Domingo'],
        ];
        scheduleValue.textContent = scheduleDays.map(([dayKey, dayLabel]) => {
            const closed = form.querySelector(`[name="schedule[${dayKey}][closed]"]`)?.checked;
            if (closed) return `${dayLabel}: Cerrado`;
            const storedTime = (timeKey) => form.querySelector(`[name="schedule[${dayKey}][${timeKey}]"]`)?.value || '';
            const formatTime = (time) => {
                const match = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(time);
                if (!match) return '';
                const hour = Number(match[1]);
                return `${hour % 12 || 12}:${match[2]} ${hour < 12 ? 'AM' : 'PM'}`;
            };
            const opening = formatTime(storedTime('open'));
            const closing = formatTime(storedTime('close'));
            return `${dayLabel}: ${opening && closing ? `${opening} a ${closing}` : 'Sin definir'}`;
        }).join(' · ');
        mediaValue.textContent = mediaInputs.map(({label, input}) => {
            const files = Array.from(input.files || []);
            return `${label}: ${files.length ? files.map((file) => file.name).join(', ') : 'Sin archivo'}`;
        }).join(' · ');
    };
    updateRegistrationReview();
    form.addEventListener('input', updateRegistrationReview);
    form.addEventListener('change', updateRegistrationReview);
    const planInput = document.createElement('input');
    planInput.type = 'hidden';
    planInput.name = 'preferred_plan';
    planInput.value = 'inicial_6_meses';
    form.appendChild(planInput);

    const side = document.createElement('aside');
    side.className = 'enrollment-side';
    const membership = document.createElement('section');
    membership.className = 'side-panel';
    membership.innerHTML = '<span class="side-kicker">Cuenta y auditoría</span><h2>Entra desde el registro</h2><p>Tu cuenta queda disponible al enviar el formulario. El superadministrador revisará y verificará el negocio antes de publicarlo en el directorio.</p>';

    const auditPanel = document.createElement('section');
    auditPanel.className = 'side-panel';
    auditPanel.innerHTML = '<span class="side-kicker">Garantía institucional</span><h2>Auditoría presencial</h2><p>Si tu comercio no cumple los requisitos físicos o documentales en la auditoría, recibirás un dictamen claro con observaciones y 30 días para solventarlas sin costo adicional.</p><div class="audit-callout">La ficha solo será pública cuando el negocio sea aprobado. El pago no garantiza la aprobación de la auditoría.</div>';
    const helpPanel = document.createElement('section');
    helpPanel.className = 'side-panel help-panel';
    helpPanel.innerHTML = '<strong>¿Dudas con el registro?</strong><span>Llama a la Coordinación al 775 159 5198</span>';
    side.append(membership, auditPanel, helpPanel);
    layout.appendChild(side);
    panels.forEach((panel, index) => { panel.id = `registro-paso-${index + 1}`; });
    auditPanel.id = 'ayuda';
    mapWrap.id = 'requisitos';

    const ribbon = document.createElement('div');
    ribbon.className = 'notice-strip';
    ribbon.innerHTML = '<span>Convocatoria Abierta 2025: Afiliación y Acreditación de Comercios y Servicios de Hidalgo</span><span>◷ Validez en 48 hrs hábiles　 ◉ Inspección en sitio garantizada</span>';
    document.querySelector('.topbar')?.after(ribbon);
    const topNav = document.querySelector('.topbar .nav');
    if (topNav) {
        topNav.innerHTML = '<a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"><span class="brand-subtitle">Directorio Oficial de Comercios Auditados</span></a><nav class="portal-links" aria-label="Navegación principal"><a href="index.php">Registro Oficial de Negocios Locales</a><a class="current" href="#registro-paso-1">Alta de Negocio</a><a href="#requisitos">Requisitos y Criterios</a><a href="#folio">Consultar Folio</a><a href="#ayuda">Ayuda Ciudadana</a><a class="login-link" href="login.php">Iniciar Sesión</a><span class="portal-avatar" aria-hidden="true">●</span></nav>';
    }

    const navigation = document.createElement('div');
    navigation.className = 'wizard-nav';
    navigation.innerHTML = '<span>“Guardar Borrador” conserva el avance en este dispositivo, pero no crea la cuenta. La contraseña no se guarda.</span>';
    const draftButton = document.createElement('button');
    draftButton.className = 'draft-button';
    draftButton.type = 'button';
    draftButton.textContent = 'Guardar Borrador';
    navigation.appendChild(draftButton);
    if (submitButton) {
        submitButton.textContent = 'Crear cuenta';
        navigation.appendChild(submitButton);
    }
    form.append(...panels, navigation, planInput, csrfTokenInput);

    progress.addEventListener('click', (event) => {
        const button = event.target.closest('.wizard-step-button');
        const destination = Number(button?.dataset.step);
        if (Number.isInteger(destination) && panels[destination]) {
            panels[destination].scrollIntoView({behavior:'smooth', block:'start'});
        }
    });
    const draftKey = 'conoce-hidalgo-business-draft';
    const saveDraft = () => {
        const values = {};
        form.querySelectorAll('input, select, textarea').forEach((control) => {
            const key = control.name || control.dataset.draftKey;
            if (key && control.type !== 'password' && control.type !== 'file' && control.type !== 'radio') {
                values[key] = control.type === 'checkbox' ? control.checked : control.value;
            }
        });
        try {
            sessionStorage.setItem(draftKey, JSON.stringify(values));
        } catch {
            return;
        }
    };
    try {
        const draft = JSON.parse(sessionStorage.getItem(draftKey) || '{}');
        Object.entries(draft).forEach(([name, value]) => {
            const escapedName = CSS.escape(name);
            const control = form.querySelector(`[name="${escapedName}"], [data-draft-key="${escapedName}"]`);
            if (control && control.type !== 'password' && name !== 'preferred_plan') {
                if (control.type === 'checkbox') {
                    control.checked = value === true;
                    control.dispatchEvent(new Event('change'));
                } else {
                    control.value = value;
                }
            }
        });
    } catch {
        sessionStorage.removeItem(draftKey);
    }
    form.addEventListener('input', saveDraft);
    form.addEventListener('change', saveDraft);
    draftButton.addEventListener('click', () => {
        saveDraft();
        draftButton.textContent = 'Borrador Guardado';
    });
    let mediaFilesPrepared = false;
    let mediaCompressionInProgress = false;
    const getCombinedMediaSize = () => [photoUpload.input, videoUpload.input, menuUpload.input]
        .reduce((total, input) => total + Array.from(input.files || []).reduce((subtotal, file) => subtotal + file.size, 0), 0);
    const reportCombinedMediaLimit = () => {
        const targetInput = photoUpload.input.files.length
            ? photoUpload.input
            : videoUpload.input.files.length
                ? videoUpload.input
                : menuUpload.input;
        targetInput.setCustomValidity('El total combinado de fotos, video y menú no debe exceder 35 MB.');
        targetInput.reportValidity();
    };
    form.addEventListener('submit', async (event) => {
        if (mediaFilesPrepared) {
            sessionStorage.removeItem(draftKey);
            return;
        }
        const selectedPhotos = Array.from(photoUpload.input.files || []);
        const oversizedPhotos = selectedPhotos.filter((file) => file.size > photoSizeLimit);
        if (!oversizedPhotos.length) {
            if (getCombinedMediaSize() > 35 * 1024 * 1024) {
                event.preventDefault();
                reportCombinedMediaLimit();
                return;
            }
            if (!form.reportValidity()) {
                event.preventDefault();
                return;
            }
            sessionStorage.removeItem(draftKey);
            return;
        }
        event.preventDefault();
        if (mediaCompressionInProgress) return;
        mediaCompressionInProgress = true;
        const originalButtonText = submitButton?.textContent || 'Crear cuenta';
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Optimizando fotos...';
        }
        try {
            const optimizedPhotos = [];
            for (const photo of selectedPhotos) {
                optimizedPhotos.push(photo.size > photoSizeLimit ? await optimizePhotoFile(photo) : photo);
            }
            const transfer = new DataTransfer();
            optimizedPhotos.forEach((photo) => transfer.items.add(photo));
            photoUpload.input.files = transfer.files;
            photoUpload.input.dispatchEvent(new Event('change', {bubbles:true}));
            if (getCombinedMediaSize() > 35 * 1024 * 1024) {
                reportCombinedMediaLimit();
                return;
            }
            if (!form.reportValidity()) return;
            mediaFilesPrepared = true;
            sessionStorage.removeItem(draftKey);
            if (submitButton) {
                submitButton.disabled = false;
                submitButton.textContent = originalButtonText;
            }
            if (submitButton) form.requestSubmit(submitButton);
            else form.requestSubmit();
        } catch (error) {
            const message = error instanceof Error ? error.message : 'No se pudieron optimizar las fotos seleccionadas.';
            photoUpload.input.setCustomValidity(message);
            photoUpload.selection.hidden = false;
            photoUpload.selection.textContent = message;
            photoUpload.input.reportValidity();
        } finally {
            mediaCompressionInProgress = false;
            if (submitButton) {
                submitButton.disabled = false;
                submitButton.textContent = originalButtonText;
            }
        }
    });
    const updateLocationMap = () => {
        const address = form.querySelector('[name="address"]')?.value || '';
        const municipality = form.querySelector('[name="municipality"]')?.value || 'Pachuca, Hidalgo';
        const location = [address, municipality, 'Hidalgo'].filter(Boolean).join(', ');
        locationMap.src = `https://www.google.com/maps?q=${encodeURIComponent(location)}&z=16&output=embed`;
    };
    form.querySelectorAll('[name="address"], [name="municipality"]').forEach((control) => {
        control.addEventListener('change', updateLocationMap);
        control.addEventListener('blur', updateLocationMap);
    });
    updateLocationMap();
    progress.querySelectorAll('.wizard-step-button').forEach((button, index) => {
        if (index === 0) button.setAttribute('aria-current', 'step');
    });
    const updateActiveStep = () => {
        const active = panels.findIndex((panel) => panel.getBoundingClientRect().top > -120);
        const index = active < 0 ? panels.length - 1 : active;
        progress.querySelectorAll('.wizard-step-button').forEach((button, buttonIndex) => {
            if (buttonIndex === index) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
        });
    };
    document.addEventListener('scroll', updateActiveStep, {passive:true});

    const privacyNote = document.createElement('p');
    privacyNote.className = 'privacy-note';
    privacyNote.textContent = 'La información recopilada será utilizada exclusivamente para la validación del padrón comercial de Guía Hidalgo y se protegerá conforme a la legislación aplicable.';
    const footer = document.createElement('footer');
    footer.className = 'site-footer';
    footer.innerHTML = '<div><strong>⌂ Guía Hidalgo · Coordinación de Comercio Municipal</strong>Programa institucional de validación y formalización comercial.</div><div>◉ Auditoría Certificada　 ◉ Padrón Municipal Regulado</div>';
    wrap.after(privacyNote, footer);
})();