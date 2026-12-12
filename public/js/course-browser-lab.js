(() => {
    const root = document.querySelector('[data-course-lab]');
    if (!root) return;

    const configNode = document.getElementById('courseLabConfig');
    let config = {};
    try { config = JSON.parse(configNode?.textContent || '{}'); } catch (_) {}
    const startButton = document.getElementById('courseLabStart');
    const runButton = document.getElementById('courseLabRun');
    const submitButton = document.getElementById('courseLabSubmit');
    const editor = document.getElementById('courseLabEditor');
    const editorWrap = document.getElementById('courseLabEditorWrap');
    const output = document.getElementById('courseLabOutput');
    const status = document.getElementById('courseLabStatus');
    const timer = document.getElementById('courseLabTimer');
    const previewWrap = document.getElementById('courseLabPreviewWrap');
    const preview = document.getElementById('courseLabPreview');
    const simulation = document.getElementById('courseLabSimulation');
    let attemptId = null;
    let expiresAt = null;
    let worker = null;
    let workerRuntime = null;
    let runTimeout = null;
    let lastOutput = '';
    let currentNonce = null;
    let timerInterval = null;
    let simulationAnswers = {};

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const setStatus = (message) => { status.textContent = message; };
    const setOutput = (value) => { lastOutput = String(value || ''); output.textContent = lastOutput; };
    const post = async (url, payload) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(payload || {})
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok || !body.ok) throw new Error(body.message || 'درخواست آزمایشگاه انجام نشد.');
        return body;
    };

    function stopWorker() {
        if (runTimeout) clearTimeout(runTimeout);
        runTimeout = null;
        if (worker) worker.terminate();
        worker = null;
        workerRuntime = null;
    }

    function renderSimulation() {
        simulation.hidden = false;
        editorWrap.hidden = true;
        previewWrap.hidden = true;
        simulation.replaceChildren();
        const steps = Array.isArray(config.config?.steps) ? config.config.steps : [];
        if (!steps.length) {
            const note = document.createElement('p');
            note.textContent = 'مدرس هنوز مراحل تعاملی این شبیه‌سازی را پیکربندی نکرده است.';
            simulation.append(note);
            return;
        }
        steps.forEach((step, index) => {
            const wrapper = document.createElement('label');
            wrapper.className = 'course-lab-simulation-step';
            const title = document.createElement('span');
            title.textContent = step.title || step.prompt || ('مرحله ' + (index + 1));
            wrapper.append(title);
            const id = String(step.id || ('step_' + (index + 1)));
            if (step.type === 'choice') {
                const select = document.createElement('select');
                select.dataset.stepId = id;
                (Array.isArray(step.options) ? step.options : []).forEach(option => {
                    const item = document.createElement('option');
                    item.value = String(option.value ?? option);
                    item.textContent = String(option.label ?? option);
                    select.append(item);
                });
                wrapper.append(select);
            } else if (step.type === 'textarea') {
                const field = document.createElement('textarea');
                field.dataset.stepId = id;
                field.rows = 3;
                wrapper.append(field);
            } else if (step.type === 'checkbox') {
                const group = document.createElement('div');
                group.className = 'course-lab-check-options';
                (Array.isArray(step.options) ? step.options : []).forEach(option => {
                    const label = document.createElement('label');
                    const input = document.createElement('input');
                    input.type = 'checkbox';
                    input.value = String(option.value ?? option);
                    input.dataset.stepId = id;
                    const text = document.createElement('span');
                    text.textContent = String(option.label ?? option);
                    label.append(input, text);
                    group.append(label);
                });
                wrapper.append(group);
            } else {
                const field = document.createElement('input');
                field.type = 'text';
                field.dataset.stepId = id;
                wrapper.append(field);
            }
            simulation.append(wrapper);
        });
    }

    function collectSimulationAnswers() {
        const answers = {};
        const fields = simulation.querySelectorAll('[data-step-id]');
        fields.forEach(field => {
            const id = field.dataset.stepId;
            if (field.type === 'checkbox') {
                answers[id] = answers[id] || [];
                if (field.checked) answers[id].push(field.value);
            } else {
                answers[id] = field.value;
            }
        });
        return answers;
    }

    function runHtml() {
        previewWrap.hidden = false;
        simulation.hidden = true;
        editorWrap.hidden = false;
        const nonce = Math.random().toString(36).slice(2) + Date.now().toString(36);
        currentNonce = nonce;
        const csp = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; script-src \'unsafe-inline\'; style-src \'unsafe-inline\'; img-src data: blob:; font-src data:; connect-src \'none\'; form-action \'none\'; base-uri \'none\'; object-src \'none\'">';
        const bridge = '<script>(()=>{const n=' + JSON.stringify(nonce) + ';const send=(kind,args)=>parent.postMessage({__farastCourseLab:true,nonce:n,kind,args},"*");["log","info","warn","error"].forEach(k=>{const old=console[k];console[k]=(...args)=>{send(k,args.map(v=>{try{return typeof v==="string"?v:JSON.stringify(v)}catch(_){return String(v)}}).join(" ").slice(0,2000));if(old)old.apply(console,args)}})})()</script>';
        preview.setAttribute('sandbox', 'allow-scripts');
        preview.srcdoc = '<!doctype html><html><head><meta charset="utf-8">' + csp + bridge + '</head><body>' + editor.value + '</body></html>';
        setOutput('پیش‌نمایش در محیط ایزوله اجرا شد. خروجی console در صورت وجود در این بخش نمایش داده می‌شود.');
    }

    window.addEventListener('message', event => {
        if (event.source !== preview.contentWindow || !event.data || !event.data.__farastCourseLab || event.data.nonce !== currentNonce) return;
        setOutput(lastOutput + '\n' + String(event.data.kind || 'log') + ': ' + String(event.data.args || ''));
    });

    function runWorker(runtime, path, payload) {
        if (worker && workerRuntime !== runtime) stopWorker();
        if (!worker) {
            worker = new Worker(path);
            workerRuntime = runtime;
            worker.onmessage = event => {
                const data = event.data || {};
                if (data.type === 'loading') setStatus(data.message || 'در حال اجرا...');
                if (data.type === 'result') {
                    if (runTimeout) clearTimeout(runTimeout);
                    runTimeout = null;
                    setOutput(data.output || 'اجرا انجام شد؛ خروجی متنی تولید نشد.');
                    setStatus('اجرا به پایان رسید. می‌توانید دوباره اجرا یا پاسخ را ثبت کنید.');
                }
                if (data.type === 'error') {
                    if (runTimeout) clearTimeout(runTimeout);
                    runTimeout = null;
                    setOutput(data.message || 'خطای اجرا');
                    setStatus('اجرای کد با خطا متوقف شد.');
                }
            };
            worker.onerror = event => {
                if (runTimeout) clearTimeout(runTimeout);
                runTimeout = null;
                setOutput(event.message || 'خطا در موتور مرورگری');
                setStatus('موتور اجرا بارگذاری نشد؛ اتصال به CDN رایگان را بررسی کنید.');
                stopWorker();
            };
        }
        setOutput('در حال آماده‌سازی محیط اجرا...');
        setStatus('در حال اجرا؛ بارگذاری نخست موتور ممکن است کمی طول بکشد.');
        worker.postMessage({ type: 'run', ...payload });
        if (runTimeout) clearTimeout(runTimeout);
        runTimeout = setTimeout(() => {
            setOutput('اجرای کد از مهلت مجاز فراتر رفت و متوقف شد.');
            setStatus('برای جلوگیری از قفل‌شدن صفحه، محیط اجرا متوقف شد.');
            stopWorker();
        }, 45000);
    }

    function runCode() {
        const runtime = config.runtime || 'html';
        if (runtime === 'html') return runHtml();
        if (runtime === 'python') {
            previewWrap.hidden = true; simulation.hidden = true; editorWrap.hidden = false;
            return runWorker('python', '/js/course-lab-python-worker.js', { code: editor.value });
        }
        if (runtime === 'sql') {
            previewWrap.hidden = true; simulation.hidden = true; editorWrap.hidden = false;
            return runWorker('sql', '/js/course-lab-sql-worker.js', { code: editor.value, setupSql: config.config?.setup_sql || '' });
        }
        if (runtime === 'simulation') {
            if (!simulation.children.length) renderSimulation();
            const answers = collectSimulationAnswers();
            setOutput(JSON.stringify(answers, null, 2));
            setStatus('پاسخ‌های شبیه‌سازی آماده ثبت هستند.');
            return;
        }
        setStatus('نوع محیط تمرین پشتیبانی نمی‌شود.');
    }

    function updateTimer() {
        if (!expiresAt) { timer.textContent = ''; return; }
        const remaining = Math.max(0, Math.ceil((new Date(expiresAt).getTime() - Date.now()) / 1000));
        const minutes = Math.floor(remaining / 60);
        const seconds = remaining % 60;
        timer.textContent = 'زمان باقی‌مانده: ' + minutes + ':' + String(seconds).padStart(2, '0');
        if (remaining <= 0) {
            runButton.disabled = true;
            submitButton.disabled = true;
            setStatus('زمان این نوبت به پایان رسیده است.');
            if (timerInterval) clearInterval(timerInterval);
        }
    }

    startButton.addEventListener('click', async () => {
        startButton.disabled = true;
        setStatus('در حال ایجاد نوبت تمرین یا آزمون...');
        try {
            const data = await post(config.startUrl, {});
            attemptId = data.attempt_id;
            const snapshot = data.lab_config || {};
            config.runtime = snapshot.runtime || config.runtime;
            config.mode = snapshot.mode || config.mode;
            config.instructions = snapshot.instructions ?? config.instructions;
            config.starterCode = snapshot.starter_code ?? config.starterCode;
            config.config = snapshot.config || config.config || {};
            config.timeLimit = snapshot.time_limit_seconds ?? config.timeLimit;
            expiresAt = data.expires_at;
            const draftKey = 'farast-course-lab:' + attemptId;
            let draft = '';
            try { draft = sessionStorage.getItem(draftKey) || ''; } catch (_) {}
            editor.value = draft || config.starterCode || '';
            editor.disabled = config.runtime === 'simulation';
            runButton.disabled = false;
            submitButton.disabled = false;
            startButton.textContent = 'نوبت فعال شد';
            if (config.runtime === 'simulation') renderSimulation();
            if (expiresAt) {
                updateTimer();
                timerInterval = setInterval(updateTimer, 1000);
            }
            setStatus('محیط آماده است. می‌توانید چند بار اجرا کنید و سپس پاسخ را ثبت کنید.');
        } catch (error) {
            startButton.disabled = false;
            setStatus(error.message || 'شروع آزمایشگاه انجام نشد.');
        }
    });

    editor.addEventListener('input', () => {
        if (!attemptId) return;
        try { sessionStorage.setItem('farast-course-lab:' + attemptId, editor.value); } catch (_) {}
    });
    editor.addEventListener('keydown', event => {
        if (event.key === 'Tab') {
            event.preventDefault();
            const start = editor.selectionStart;
            const end = editor.selectionEnd;
            editor.setRangeText('    ', start, end, 'end');
            editor.dispatchEvent(new Event('input'));
        }
    });

    runButton.addEventListener('click', runCode);
    submitButton.addEventListener('click', async () => {
        if (!attemptId) return;
        submitButton.disabled = true;
        runButton.disabled = true;
        setStatus('در حال ثبت پاسخ...');
        const source = config.runtime === 'simulation'
            ? { answers: collectSimulationAnswers() }
            : { code: editor.value };
        const url = config.submitUrlTemplate.replace('__ATTEMPT__', String(attemptId));
        try {
            const data = await post(url, {
                source_snapshot: source,
                output_snapshot: lastOutput,
                runtime_metadata: { runtime: config.runtime, mode: config.mode }
            });
            try { sessionStorage.removeItem('farast-course-lab:' + attemptId); } catch (_) {}
            if (timerInterval) clearInterval(timerInterval);
            setStatus(data.message || 'پاسخ ثبت شد.');
            startButton.disabled = true;
            submitButton.disabled = true;
            runButton.disabled = true;
        } catch (error) {
            submitButton.disabled = false;
            runButton.disabled = false;
            setStatus(error.message || 'ثبت پاسخ انجام نشد.');
        }
    });
})();
