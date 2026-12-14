// Pop-up padrão do plugin, no lugar dos avisos do navegador.
window.AssignatureDialog = (function () {
    'use strict';

    function open(options) {
        return new Promise(function (resolve) {
            var previousFocus = document.activeElement;
            var layer = document.createElement('div');
            layer.className = 'as-dialog-layer' + (options.danger ? ' is-danger' : '');
            layer.innerHTML = '<div class="as-dialog-backdrop" data-dialog-cancel></div>'
                + '<div class="as-dialog" role="alertdialog" aria-modal="true" aria-labelledby="as-dialog-title" aria-describedby="as-dialog-message">'
                + '<div class="as-dialog-head"><span class="as-dialog-icon" aria-hidden="true"><i class="ti"></i></span>'
                + '<div class="as-dialog-copy"><h2 id="as-dialog-title"></h2><p id="as-dialog-message"></p></div></div>'
                + '<div class="as-dialog-actions">'
                + (options.single ? '' : '<button type="button" class="as-button as-button-light" data-dialog-cancel>Voltar</button>')
                + '<button type="button" class="as-button" data-dialog-confirm></button></div></div>';
            layer.querySelector('.ti').classList.add('ti-' + (options.icon || 'help'));
            layer.querySelector('h2').textContent = options.title;
            layer.querySelector('p').textContent = options.message || '';
            var confirmButton = layer.querySelector('[data-dialog-confirm]');
            confirmButton.textContent = options.confirmLabel || 'Confirmar';
            function finish(value) {
                document.removeEventListener('keydown', onKeydown, true);
                layer.remove();
                if (previousFocus && document.contains(previousFocus)) { previousFocus.focus(); }
                resolve(value);
            }
            function onKeydown(event) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    finish(false);
                } else if (event.key === 'Tab') {
                    var buttons = Array.prototype.slice.call(layer.querySelectorAll('button'));
                    var next = buttons.indexOf(document.activeElement) + (event.shiftKey ? -1 : 1);
                    event.preventDefault();
                    buttons[(next + buttons.length) % buttons.length].focus();
                }
            }
            layer.querySelectorAll('[data-dialog-cancel]').forEach(function (element) {
                element.addEventListener('click', function () { finish(false); });
            });
            confirmButton.addEventListener('click', function () { finish(true); });
            document.addEventListener('keydown', onKeydown, true);
            (document.querySelector('.as-page') || document.body).appendChild(layer);
            confirmButton.focus();
        });
    }

    // Formulários com data-confirm só são enviados depois da confirmação.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.matches || !form.matches('form[data-confirm]')) { return; }
        event.preventDefault();
        open({
            title: form.getAttribute('data-confirm'),
            message: form.getAttribute('data-confirm-message'),
            confirmLabel: form.getAttribute('data-confirm-ok'),
            icon: form.getAttribute('data-confirm-icon'),
            danger: form.hasAttribute('data-confirm-danger')
        }).then(function (confirmed) {
            if (!confirmed) { return; }
            form.querySelectorAll('button').forEach(function (button) { button.disabled = true; });
            form.submit();
        });
    });

    return {
        open: open,
        alert: function (message) {
            return open({ title: 'Atenção', message: message, confirmLabel: 'Entendi', icon: 'alert-triangle', single: true });
        }
    };
}());

(function () {
    'use strict';

    document.addEventListener('input', function (event) {
        var field = event.target;
        if (!field.matches || !field.matches('[data-uppercase]')) { return; }
        var start = field.selectionStart;
        var end = field.selectionEnd;
        field.value = field.value.toLocaleUpperCase('pt-BR');
        if (start !== null && end !== null) { field.setSelectionRange(start, end); }
    });

    var requestWatch = document.querySelector('[data-request-watch]');
    if (requestWatch) {
        var fingerprint = requestWatch.getAttribute('data-fingerprint');
        var checkingChanges = false;
        async function checkRequestChanges() {
            var batchSelection = document.querySelector('[data-batch-select]');
            if (checkingChanges || document.hidden || (batchSelection && !batchSelection.hidden)) { return; }
            checkingChanges = true;
            try {
                var url = new URL('changes.php', window.location.href);
                url.searchParams.set('source', requestWatch.getAttribute('data-source') || '0');
                var response = await fetch(url.toString(), {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });
                if (!response.ok || !(response.headers.get('content-type') || '').includes('application/json')) { return; }
                var data = await response.json();
                if (data.fingerprint && data.fingerprint !== fingerprint) {
                    window.location.reload();
                }
            } catch (error) {
                // Uma falha temporária não interrompe o uso da lista; a próxima consulta tenta novamente.
            } finally {
                checkingChanges = false;
            }
        }
        checkRequestChanges();
        window.setInterval(checkRequestChanges, 20000);
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) { checkRequestChanges(); }
        });
    }

    // Pesquisa da lista: filtra os cards a cada letra (sem acento e sem diferenciar maiúsculas).
    var searchInput = document.querySelector('[data-request-search]');
    if (searchInput) {
        var searchCards = Array.prototype.slice.call(document.querySelectorAll('.as-request'));
        var searchCount = document.querySelector('[data-request-search-count]');
        var searchEmpty = document.querySelector('[data-request-search-empty]');
        var searchKey = 'assignature-search';
        var normalize = function (value) {
            return String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
        };
        var searchTexts = searchCards.map(function (card) { return normalize(card.textContent).replace(/\s+/g, ' '); });
        var applySearch = function () {
            var terms = normalize(searchInput.value).split(/\s+/).filter(Boolean);
            var shown = 0;
            searchCards.forEach(function (card, index) {
                var match = terms.every(function (term) { return searchTexts[index].indexOf(term) !== -1; });
                card.hidden = !match;
                if (match) { shown++; }
            });
            searchCount.hidden = terms.length === 0;
            searchCount.textContent = shown + ' de ' + searchCards.length;
            if (searchEmpty) { searchEmpty.hidden = shown > 0; }
            try { window.sessionStorage.setItem(searchKey, searchInput.value); } catch (error) { /* sem armazenamento */ }
        };
        try { searchInput.value = window.sessionStorage.getItem(searchKey) || ''; } catch (error) { /* sem armazenamento */ }
        searchInput.addEventListener('input', applySearch);
        searchInput.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { searchInput.value = ''; applySearch(); }
        });
        applySearch();
    }

    var selection = document.querySelector('[data-batch-select]');
    if (selection) {
        var checks = Array.prototype.slice.call(document.querySelectorAll('[data-batch-check]'));
        var button = selection.querySelector('[data-batch-button]');
        var count = selection.querySelector('[data-selected-count]');
        var entry = document.querySelector('[data-batch-entry]');
        var start = document.querySelector('[data-batch-start]');
        var cancel = selection.querySelector('[data-batch-cancel]');
        var active = false;
        function updateSelection() {
            var total = checks.filter(function (check) { return check.checked; }).length;
            count.textContent = String(total);
            button.disabled = total === 0;
            checks.forEach(function (check) {
                var card = check.closest('.as-request');
                card.classList.toggle('is-selected', check.checked);
                check.parentElement.querySelector('[data-check-label]').textContent = check.checked ? 'Selecionado' : 'Selecionar';
            });
        }
        checks.forEach(function (check) { check.addEventListener('change', updateSelection); });
        function setBatchMode(enabled) {
            active = enabled;
            selection.hidden = !enabled;
            if (entry) { entry.hidden = enabled; }
            document.querySelectorAll('[data-batch-option]').forEach(function (option) { option.hidden = !enabled; });
            document.querySelectorAll('[data-single-action]').forEach(function (action) { action.hidden = enabled; });
            if (!enabled) {
                checks.forEach(function (check) { check.checked = false; });
                all.textContent = 'Selecionar todos';
            }
            updateSelection();
            if (enabled) { selection.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
        }
        if (start) { start.addEventListener('click', function () { setBatchMode(true); }); }
        cancel.addEventListener('click', function () { setBatchMode(false); });
        checks.forEach(function (check) {
            var cardLink = check.closest('.as-request').querySelector('.as-request-link');
            cardLink.addEventListener('click', function (event) {
                if (!active) { return; }
                event.preventDefault();
                check.checked = !check.checked;
                updateSelection();
            });
        });
        var all = selection.querySelector('[data-select-all]');
        all.addEventListener('click', function () {
            // Só os cards visíveis na pesquisa entram no "Selecionar todos".
            var visibleChecks = checks.filter(function (check) { return !check.closest('.as-request').hidden; });
            var shouldSelect = visibleChecks.some(function (check) { return !check.checked; });
            checks.forEach(function (check) { if (check.closest('.as-request').hidden) { check.checked = false; } });
            visibleChecks.forEach(function (check, index) { check.checked = shouldSelect && index < 100; });
            all.textContent = shouldSelect ? 'Limpar seleção' : 'Selecionar todos';
            updateSelection();
        });
        selection.addEventListener('submit', function (event) {
            if (checks.filter(function (check) { return check.checked; }).length > 100) {
                event.preventDefault();
                window.AssignatureDialog.alert('Selecione no máximo 100 pedidos por lote.');
            }
        });
    }

    function digits(value) { return value.replace(/\D/g, ''); }
    function validCpf(value) {
        var raw = digits(value);
        if (raw.length !== 11 || /^(.)\1+$/.test(raw)) { return false; }
        for (var len = 9; len <= 10; len++) {
            var sum = 0;
            for (var i = 0; i < len; i++) { sum += Number(raw[i]) * (len + 1 - i); }
            var digit = (sum * 10) % 11;
            if (digit === 10) { digit = 0; }
            if (Number(raw[len]) !== digit) { return false; }
        }
        return true;
    }
    function maskCpf(value) {
        var raw = digits(value).slice(0, 11);
        return raw.slice(0, 3) + (raw.length > 3 ? '.' + raw.slice(3, 6) : '')
            + (raw.length > 6 ? '.' + raw.slice(6, 9) : '')
            + (raw.length > 9 ? '-' + raw.slice(9, 11) : '');
    }
    function maskRg(value) {
        var raw = value.toUpperCase().replace(/[^0-9X]/g, '').slice(0, 10);
        if (raw.length <= 2) { return raw; }
        if (raw.length <= 5) { return raw.slice(0, 2) + '.' + raw.slice(2); }
        if (raw.length <= 8) { return raw.slice(0, 2) + '.' + raw.slice(2, 5) + '.' + raw.slice(5); }
        if (raw.length === 9) { return raw.slice(0, 2) + '.' + raw.slice(2, 5) + '.' + raw.slice(5, 8) + '-' + raw.slice(8); }
        return raw.slice(0, 3) + '.' + raw.slice(3, 6) + '.' + raw.slice(6, 9) + '-' + raw.slice(9);
    }
    function bindDocument(form) {
        var input = form.querySelector('[data-document-input]');
        if (!input) { return function () { return true; }; }
        function type() {
            var selected = form.querySelector('input[name="document_type"]:checked');
            var select = form.querySelector('select[name="document_type"]');
            return selected ? selected.value : (select ? select.value : 'CPF');
        }
        function refresh() {
            var isCpf = type() === 'CPF';
            var before = input.value;
            var start = input.selectionStart;
            var end = input.selectionEnd;
            var rawCharacters = function (value) {
                return isCpf ? digits(value) : value.toUpperCase().replace(/[^0-9X]/g, '');
            };
            var startCount = start === null ? null : rawCharacters(before.slice(0, start)).length;
            var endCount = end === null ? null : rawCharacters(before.slice(0, end)).length;
            input.value = isCpf ? maskCpf(input.value) : maskRg(input.value);
            function positionAfter(count) {
                if (count === null) { return input.value.length; }
                if (count === 0) { return 0; }
                var seen = 0;
                for (var index = 0; index < input.value.length; index++) {
                    if (/[0-9X]/.test(input.value[index])) { seen++; }
                    if (seen === count) {
                        var position = index + 1;
                        while (position < input.value.length && !/[0-9X]/.test(input.value[position])) { position++; }
                        return position;
                    }
                }
                return input.value.length;
            }
            if (document.activeElement === input && startCount !== null && endCount !== null) {
                input.setSelectionRange(positionAfter(startCount), positionAfter(endCount));
            }
            // Com o teclado do próprio site na tela, o do celular não deve abrir.
            input.setAttribute('inputmode', form.querySelector('[data-keypad]') ? 'none' : (isCpf ? 'numeric' : 'text'));
            input.setAttribute('maxlength', isCpf ? '14' : '13');
            input.setAttribute('placeholder', isCpf ? '000.000.000-00' : '00.000.000-0');
            var xKey = form.querySelector('[data-key="X"]');
            if (xKey) { xKey.hidden = isCpf; }
        }
        input.addEventListener('input', refresh);
        form.querySelectorAll('[name="document_type"]').forEach(function (field) { field.addEventListener('change', function () { input.value = ''; refresh(); }); });
        form.querySelectorAll('[data-key]').forEach(function (key) {
            key.addEventListener('click', function () {
                var char = key.getAttribute('data-key');
                var start = input.selectionStart === null ? input.value.length : input.selectionStart;
                var end = input.selectionEnd === null ? start : input.selectionEnd;
                input.focus();
                input.setSelectionRange(start, end);
                if (char === '⌫') {
                    if (start === end) {
                        while (start > 0 && !/[0-9X]/i.test(input.value[start - 1])) { start--; }
                        if (start > 0) { start--; }
                    }
                    input.setRangeText('', start, end, 'start');
                } else {
                    input.setRangeText(char, start, end, 'end');
                }
                refresh();
            });
        });
        refresh();
        return function () {
            if (type() === 'CPF') { return validCpf(input.value); }
            return /^[0-9]{7,9}[0-9X]?$/.test(input.value.toUpperCase().replace(/[^0-9X]/g, ''));
        };
    }
    var upload = document.querySelector('[data-paper-upload]');
    if (upload) {
        bindDocument(upload);
    }

    // Administração em guias: cada seção tem seus próprios formulários.
    var adminTabs = document.querySelector('[data-admin-tabs]');
    if (adminTabs) {
        var adminPanels = Array.prototype.slice.call(document.querySelectorAll('[data-admin-tab]'));
        var adminButtons = Array.prototype.slice.call(adminTabs.querySelectorAll('[data-admin-tab-button]'));
        var showAdminTab = function (tab) {
            adminPanels.forEach(function (panel) { panel.hidden = panel.getAttribute('data-admin-tab') !== tab; });
            adminButtons.forEach(function (button) {
                var active = button.getAttribute('data-admin-tab-button') === tab;
                button.classList.toggle('is-active', active);
                button.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            try { window.sessionStorage.setItem('assignature-admin-tab', tab); } catch (error) { /* só conveniência */ }
            document.dispatchEvent(new CustomEvent('assignature-admin-tab'));
        };
        var adminParams = new URLSearchParams(window.location.search);
        var adminHash = window.location.hash.length > 1 ? document.getElementById(window.location.hash.slice(1)) : null;
        var adminHashPanel = adminHash ? adminHash.closest('[data-admin-tab]') : null;
        var adminTab = adminHashPanel ? adminHashPanel.getAttribute('data-admin-tab')
            : (adminParams.has('technician') ? 'tecnicos'
                : (adminParams.has('user') ? 'acessos' : (adminParams.has('source') ? 'fontes' : '')));
        if (!adminTab) {
            try { adminTab = window.sessionStorage.getItem('assignature-admin-tab') || ''; } catch (error) { adminTab = ''; }
        }
        if (!adminTabs.querySelector('[data-admin-tab-button="' + adminTab + '"]')) {
            adminTab = adminButtons[0].getAttribute('data-admin-tab-button');
        }
        document.documentElement.classList.add('as-admin-tabbed');
        adminTabs.hidden = false;
        showAdminTab(adminTab);
        adminTabs.addEventListener('click', function (event) {
            var button = event.target.closest('[data-admin-tab-button]');
            if (button) { showAdminTab(button.getAttribute('data-admin-tab-button')); }
        });
    }

    var technicianForm = document.querySelector('[data-technician-form]');
    if (technicianForm) {
        var technicianCanvas = technicianForm.querySelector('[data-technician-canvas]');
        var technicianSignature = technicianForm.querySelector('[data-technician-signature]');
        var technicianContext = technicianCanvas.getContext('2d');
        var technicianSigned = false;
        var technicianDrawing = false;
        var technicianExisting = !!technicianForm.querySelector('.as-technician-preview');
        var technicianValidDocument = bindDocument(technicianForm);
        function sizeTechnicianCanvas() {
            var rect = technicianCanvas.getBoundingClientRect();
            var ratio = Math.max(1, Math.min(window.devicePixelRatio || 1, 3));
            technicianCanvas.width = Math.round(rect.width * ratio);
            technicianCanvas.height = Math.round(180 * ratio);
            technicianContext.scale(ratio, ratio);
            technicianContext.lineWidth = 2.6;
            technicianContext.lineCap = 'round';
            technicianContext.lineJoin = 'round';
            technicianContext.strokeStyle = '#17223b';
            technicianSigned = false;
        }
        sizeTechnicianCanvas();
        // Guia escondida ao carregar: o quadro de assinatura só tem tamanho quando ela abre.
        document.addEventListener('assignature-admin-tab', function () {
            if (technicianCanvas.width === 0 && technicianCanvas.getBoundingClientRect().width > 0) {
                sizeTechnicianCanvas();
            }
        });
        technicianCanvas.addEventListener('pointerdown', function (event) {
            event.preventDefault();
            technicianCanvas.setPointerCapture(event.pointerId);
            var rect = technicianCanvas.getBoundingClientRect();
            technicianContext.beginPath();
            technicianContext.moveTo(event.clientX - rect.left,
                (event.clientY - rect.top) * 180 / rect.height);
            technicianContext.lineTo(event.clientX - rect.left + 0.1,
                (event.clientY - rect.top) * 180 / rect.height + 0.1);
            technicianContext.stroke();
            technicianDrawing = true;
            technicianSigned = true;
        });
        technicianCanvas.addEventListener('pointermove', function (event) {
            if (!technicianDrawing) { return; }
            event.preventDefault();
            var rect = technicianCanvas.getBoundingClientRect();
            technicianContext.lineTo(event.clientX - rect.left,
                (event.clientY - rect.top) * 180 / rect.height);
            technicianContext.stroke();
        });
        technicianCanvas.addEventListener('pointerup', function () { technicianDrawing = false; });
        technicianCanvas.addEventListener('pointercancel', function () { technicianDrawing = false; });
        technicianForm.querySelector('[data-technician-clear]').addEventListener('click', function () {
            technicianContext.clearRect(0, 0, technicianCanvas.width, technicianCanvas.height);
            technicianSigned = false;
            technicianSignature.value = '';
        });
        technicianForm.addEventListener('submit', function (event) {
            var document = technicianForm.querySelector('[name="document"]');
            if (document.value && !technicianValidDocument()) {
                event.preventDefault();
                window.AssignatureDialog.alert('Confira o documento. O CPF precisa ser válido.');
                return;
            }
            if (!technicianSigned && !technicianExisting) {
                event.preventDefault();
                window.AssignatureDialog.alert('Desenhe a assinatura do técnico antes de salvar.');
                return;
            }
            if (technicianSigned) { technicianSignature.value = technicianCanvas.toDataURL('image/png'); }
        });
    }

    var form = document.querySelector('[data-batch-form]');
    if (!form) { return; }
    var flow = document.querySelector('[data-sign-flow]');
    var choices = document.querySelector('[data-sign-choices]');
    var steps = Array.prototype.slice.call(form.querySelectorAll('[data-step]'));
    var methodInput = form.querySelector('[data-method-value]');
    var next = form.querySelector('[data-step-next]');
    var back = form.querySelector('[data-step-back]');
    var submit = form.querySelector('[data-final-submit]');
    var error = form.querySelector('[data-signature-error]');
    var signer = form.querySelector('[name="signer_name"]');
    var documentInput = form.querySelector('[data-document-input]');
    var technicianSelect = form.querySelector('[name="technician_profiles_id"]');
    technicianSelect.addEventListener('change', function () {
        form.querySelectorAll('[data-technician-detail]').forEach(function (detail) {
            detail.hidden = detail.getAttribute('data-technician-detail') !== technicianSelect.value;
        });
    });
    var validDocument = bindDocument(form);
    var currentStep = 0;
    var signed = false;
    var canvasReady = false;
    var canvas = form.querySelector('[data-signature-canvas]');
    var signatureValue = form.querySelector('[data-signature-value]');
    var canvasContext, canvasWidth, drawing = false;

    function showError(message) {
        error.textContent = message;
        error.hidden = false;
    }
    function initCanvas() {
        if (canvasReady) { return; }
        canvasWidth = Math.max(300, Math.round(canvas.getBoundingClientRect().width));
        var ratio = Math.max(1, Math.min(window.devicePixelRatio || 1, 3));
        canvas.width = Math.round(canvasWidth * ratio);
        canvas.height = Math.round(180 * ratio);
        canvasContext = canvas.getContext('2d');
        canvasContext.scale(ratio, ratio);
        canvasContext.lineCap = 'round';
        canvasContext.lineJoin = 'round';
        canvasContext.lineWidth = 2.6;
        canvasContext.strokeStyle = '#17223b';
        canvasReady = true;
    }
    function point(event) {
        var rect = canvas.getBoundingClientRect();
        return { x: (event.clientX - rect.left) * canvasWidth / rect.width,
            y: (event.clientY - rect.top) * 180 / rect.height };
    }
    canvas.addEventListener('pointerdown', function (event) {
        if (methodInput.value !== 'digital') { return; }
        event.preventDefault();
        canvas.setPointerCapture(event.pointerId);
        var p = point(event);
        canvasContext.beginPath();
        canvasContext.moveTo(p.x, p.y);
        canvasContext.lineTo(p.x + 0.1, p.y + 0.1);
        canvasContext.stroke();
        drawing = true;
        signed = true;
        error.hidden = true;
    });
    canvas.addEventListener('pointermove', function (event) {
        if (!drawing) { return; }
        event.preventDefault();
        var p = point(event);
        canvasContext.lineTo(p.x, p.y);
        canvasContext.stroke();
    });
    function stop() { drawing = false; }
    canvas.addEventListener('pointerup', stop);
    canvas.addEventListener('pointercancel', stop);
    form.querySelector('[data-signature-clear]').addEventListener('click', function () {
        if (canvasReady) { canvasContext.clearRect(0, 0, canvasWidth, 180); }
        signed = false;
        signatureValue.value = '';
    });

    function showStep(index) {
        currentStep = index;
        steps.forEach(function (step, i) { step.hidden = i !== index; });
        back.hidden = index === 0;
        next.hidden = index === 4;
        submit.hidden = index !== 4;
        error.hidden = true;
        if (index === 4) { initCanvas(); }
    }
    // Só o campo do destino escolhido fica ativo e é enviado como signer_email.
    function syncRemoteEmail() {
        var remote = methodInput.value === 'appscript';
        var mode = form.querySelector('[name="signer_email_mode"]:checked');
        var useEntity = !!mode && mode.value === 'entity';
        var manual = form.querySelector('[data-remote-manual]');
        var entity = form.querySelector('[data-remote-entity]');
        form.querySelector('[data-remote-field]').hidden = !remote;
        manual.hidden = useEntity;
        manual.querySelector('input').disabled = !remote || useEntity;
        manual.querySelector('input').required = remote && !useEntity;
        if (entity) {
            entity.hidden = !useEntity;
            entity.querySelector('select').disabled = !remote || !useEntity;
            entity.querySelector('select').required = remote && useEntity;
        }
    }
    form.querySelectorAll('[name="signer_email_mode"]').forEach(function (field) {
        field.addEventListener('change', syncRemoteEmail);
    });
    function choose(method) {
        methodInput.value = method;
        choices.hidden = true;
        flow.hidden = false;
        flow.querySelector('[data-flow-title]').textContent = { digital: 'Assinar agora', paper: 'Assinar depois', appscript: 'Assinar por e-mail' }[method];
        syncRemoteEmail();
        signer.required = method === 'digital';
        documentInput.required = method === 'digital';
        form.querySelectorAll('[name="document_type"]').forEach(function (field) { field.required = method === 'digital'; });
        form.querySelector('[name="accepted"]').required = method === 'digital';
        showStep(0);
        if (method !== 'digital') {
            next.hidden = true;
            submit.hidden = false;
            submit.textContent = method === 'paper' ? 'Gerar termo e enviar à impressora' : 'Enviar link por e-mail';
        } else {
            submit.textContent = 'Concluir assinatura do lote';
        }
        flow.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    document.querySelectorAll('[data-choose-method]').forEach(function (button) {
        button.addEventListener('click', function () { choose(button.getAttribute('data-choose-method')); });
    });
    if (new URLSearchParams(window.location.search).get('method') === 'digital') {
        choose('digital');
    }
    document.querySelector('[data-back-choices]').addEventListener('click', function () {
        flow.hidden = true;
        choices.hidden = false;
        methodInput.value = '';
    });
    next.addEventListener('click', function () {
        var field = steps[currentStep].querySelector('input[required], select[required]');
        if (currentStep === 2) {
            field = steps[currentStep].querySelector('input[name="document_type"]:checked');
            if (!field) { showError('Escolha CPF ou RG.'); return; }
        } else if (field && !field.reportValidity()) { return; }
        if (currentStep === 1 && signer.value.trim().split(/\s+/).length < 2) {
            showError('Informe nome e sobrenome de quem retira.');
            return;
        }
        if (currentStep === 3 && !validDocument()) {
            showError('Confira o documento. O CPF precisa ser válido.');
            return;
        }
        showStep(currentStep + 1);
    });
    back.addEventListener('click', function () { showStep(Math.max(0, currentStep - 1)); });
    form.addEventListener('submit', function (event) {
        if (methodInput.value !== 'digital') { return; }
        if (signer.value.trim().split(/\s+/).length < 2 || !validDocument()) {
            event.preventDefault();
            showError('Confira o nome completo e o documento.');
            return;
        }
        if (!signed) {
            event.preventDefault();
            showError('Desenhe a assinatura antes de concluir.');
            return;
        }
        signatureValue.value = canvas.toDataURL('image/png');
        submit.disabled = true;
        submit.textContent = 'Registrando assinaturas...';
    });
}());

// Relatório das máquinas em tela cheia, para quem vai assinar conferir no tablet.
(function () {
    var modal = document.querySelector('[data-machine-report]');
    var opener = document.querySelector('[data-machine-report-open]');
    if (!modal || !opener) { return; }
    function close() {
        modal.hidden = true;
        document.body.classList.remove('as-report-locked');
        opener.focus();
    }
    opener.addEventListener('click', function () {
        modal.hidden = false;
        document.body.classList.add('as-report-locked');
        modal.querySelector('.as-report-body').scrollTop = 0;
        modal.querySelector('.as-report-close').focus();
    });
    modal.querySelectorAll('[data-machine-report-close]').forEach(function (button) {
        button.addEventListener('click', close);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden) { close(); }
    });
}());
