<?php

declare(strict_types=1);

/** @var yii\web\View $this */

use yii\helpers\Html;

$this->title = 'API Tester';
$this->params['breadcrumbs'][] = $this->title;
?>

<style>
.api-tester { padding: 18px 0 32px; }
.api-tester .card { border-radius: 14px; box-shadow: 0 8px 24px rgba(0,0,0,.06); }
.api-tester textarea { font-family: Consolas, Monaco, 'Courier New', monospace; min-height: 220px; }
.api-tester pre { min-height: 260px; max-height: 560px; overflow: auto; background: #111827; color: #e5e7eb; padding: 16px; border-radius: 10px; }
.api-tester .method-badge { width: 78px; display: inline-block; text-align: center; }
.api-tester .small-muted { color: #6b7280; font-size: 13px; }
.api-tester .endpoint-list { max-height: 430px; overflow: auto; }
.api-tester .endpoint-item { cursor: pointer; }
.api-tester .endpoint-item:hover { background: #f3f4f6; }
.api-tester .endpoint-item.active { background: #e7f1ff; border-color: #86b7fe; }
.api-tester code { color: #0d6efd; }
</style>

<div class="api-tester">
    <div class="d-flex justify-content-between align-items-start mb-3">
        <div>
            <h1><?= Html::encode($this->title) ?></h1>
            <p class="text-muted mb-0">Trang test nhanh REST API nội bộ cho Quiz Platform.</p>
        </div>
        <div class="text-end small-muted">
            Backend base URL<br>
            <code id="base-url-label"></code>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header fw-semibold">Auth / Headers</div>
                <div class="card-body">
                    <label class="form-label">JWT Token</label>
                    <textarea id="jwt-token" class="form-control" style="min-height: 88px" placeholder="Dán token sau khi login. Tự lưu localStorage."></textarea>
                    <div class="form-text">Sẽ gửi header: <code>Authorization: Bearer &lt;token&gt;</code></div>

                    <label class="form-label mt-3">X-API-Key</label>
                    <input id="api-key" class="form-control" value="internal_api_key_change_in_production" />
                    <div class="form-text">Dùng khi test endpoint internal/admin nếu cần.</div>

                    <div class="d-flex gap-2 mt-3">
                        <button id="save-token" class="btn btn-outline-primary btn-sm">Lưu token</button>
                        <button id="clear-token" class="btn btn-outline-secondary btn-sm">Xóa token</button>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header fw-semibold">Endpoint mẫu</div>
                <div class="list-group list-group-flush endpoint-list" id="endpoint-list"></div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header fw-semibold">Request</div>
                <div class="card-body">
                    <div class="row g-2 mb-3">
                        <div class="col-md-2">
                            <label class="form-label">Method</label>
                            <select id="method" class="form-select">
                                <option>GET</option>
                                <option>POST</option>
                                <option>PUT</option>
                                <option>PATCH</option>
                                <option>DELETE</option>
                            </select>
                        </div>
                        <div class="col-md-10">
                            <label class="form-label">Path hoặc full URL</label>
                            <input id="path" class="form-control" placeholder="/quizzes" />
                        </div>
                    </div>

                    <label class="form-label">JSON Body</label>
                    <textarea id="body" class="form-control" spellcheck="false" placeholder='{"key":"value"}'></textarea>
                    <div class="form-text">GET/DELETE có thể để trống body.</div>

                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button id="send" class="btn btn-primary">Send Request</button>
                        <button id="format-json" class="btn btn-outline-secondary">Format JSON</button>
                        <button id="clear-body" class="btn btn-outline-secondary">Clear Body</button>
                        <button id="copy-response" class="btn btn-outline-secondary ms-auto">Copy Response</button>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold">Response</span>
                    <span id="status" class="badge bg-secondary">Idle</span>
                </div>
                <div class="card-body">
                    <div class="small-muted mb-2" id="meta">Chưa gửi request.</div>
                    <pre id="response">// Response sẽ hiển thị ở đây</pre>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const baseUrl = window.location.origin;
    document.getElementById('base-url-label').textContent = baseUrl;

    const endpoints = [
        { group: 'Auth', method: 'POST', path: '/auth/register', body: { username: 'teacher1', email: 'teacher1@example.com', password: '123456', role: 'teacher' } },
        { group: 'Auth', method: 'POST', path: '/auth/login', body: { username: 'teacher1', password: '123456' } },
        { group: 'Auth', method: 'GET', path: '/auth/me', body: null },
        { group: 'Quiz', method: 'GET', path: '/quizzes', body: null },
        { group: 'Quiz', method: 'POST', path: '/quizzes', body: { title: 'Demo Quiz', description: 'Quiz created from API Tester', duration: 600, passing_score: 50 } },
        { group: 'Quiz', method: 'GET', path: '/quizzes/1', body: null },
        { group: 'Quiz', method: 'PUT', path: '/quizzes/1', body: { title: 'Demo Quiz Updated', description: 'Updated from API Tester', duration: 900, passing_score: 60 } },
        { group: 'Quiz', method: 'POST', path: '/quizzes/1/publish', body: {} },
        { group: 'Question', method: 'POST', path: '/quizzes/1/questions', body: { content: '2 + 2 = ?', type: 'single', points: 10, options: [ { content: '3', is_correct: false }, { content: '4', is_correct: true }, { content: '5', is_correct: false } ] } },
        { group: 'Question', method: 'PUT', path: '/questions/1', body: { content: '2 + 2 equals?', type: 'single', points: 10, options: [ { id: 1, content: '3', is_correct: false }, { id: 2, content: '4', is_correct: true } ] } },
        { group: 'Session', method: 'POST', path: '/quizzes/1/sessions', body: { max_participants: 50 } },
        { group: 'Session', method: 'GET', path: '/sessions/SESSION_TOKEN_HERE', body: null },
        { group: 'Session', method: 'POST', path: '/sessions/SESSION_TOKEN_HERE/join', body: { user_id: 1 } },
        { group: 'Session', method: 'POST', path: '/sessions/SESSION_TOKEN_HERE/start', body: {} },
        { group: 'Session', method: 'POST', path: '/sessions/SESSION_TOKEN_HERE/end', body: {} },
        { group: 'Submission', method: 'POST', path: '/sessions/1/start-quiz', body: { user_id: 1 } },
        { group: 'Submission', method: 'POST', path: '/submissions/1/save-answer', body: { question_id: 1, option_ids: [2] } },
        { group: 'Submission', method: 'POST', path: '/submissions/1/submit', body: {} },
        { group: 'Submission', method: 'GET', path: '/submissions/1/result', body: null },
        { group: 'Logs', method: 'GET', path: '/admin/logs', body: null },
        { group: 'Logs', method: 'GET', path: '/admin/logs/stats', body: null },
        { group: 'WebSocket', method: 'GET', path: 'http://localhost:3001/health', body: null }
    ];

    const els = {
        token: document.getElementById('jwt-token'),
        apiKey: document.getElementById('api-key'),
        method: document.getElementById('method'),
        path: document.getElementById('path'),
        body: document.getElementById('body'),
        send: document.getElementById('send'),
        response: document.getElementById('response'),
        status: document.getElementById('status'),
        meta: document.getElementById('meta'),
        list: document.getElementById('endpoint-list')
    };

    els.token.value = localStorage.getItem('apiTester.jwt') || '';
    els.apiKey.value = localStorage.getItem('apiTester.apiKey') || els.apiKey.value;

    function pretty(value) {
        if (value === null || value === undefined || value === '') return '';
        if (typeof value === 'string') return value;
        return JSON.stringify(value, null, 2);
    }

    function setEndpoint(ep, item) {
        document.querySelectorAll('.endpoint-item').forEach(el => el.classList.remove('active'));
        if (item) item.classList.add('active');
        els.method.value = ep.method;
        els.path.value = ep.path;
        els.body.value = ep.body === null ? '' : pretty(ep.body);
    }

    function renderEndpoints() {
        let lastGroup = null;
        endpoints.forEach((ep) => {
            if (ep.group !== lastGroup) {
                const header = document.createElement('div');
                header.className = 'list-group-item bg-light fw-semibold';
                header.textContent = ep.group;
                els.list.appendChild(header);
                lastGroup = ep.group;
            }
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'list-group-item list-group-item-action endpoint-item';
            item.innerHTML = `<span class="badge text-bg-${badgeColor(ep.method)} method-badge">${ep.method}</span> <code>${escapeHtml(ep.path)}</code>`;
            item.addEventListener('click', () => setEndpoint(ep, item));
            els.list.appendChild(item);
        });
    }

    function badgeColor(method) {
        return { GET: 'success', POST: 'primary', PUT: 'warning', PATCH: 'info', DELETE: 'danger' }[method] || 'secondary';
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>'"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c]));
    }

    function buildUrl(path) {
        if (/^https?:\/\//i.test(path)) return path;
        return baseUrl + (path.startsWith('/') ? path : '/' + path);
    }

    function setStatus(text, color) {
        els.status.textContent = text;
        els.status.className = 'badge bg-' + color;
    }

    async function sendRequest() {
        const method = els.method.value;
        const url = buildUrl(els.path.value.trim());
        const headers = { 'Accept': 'application/json' };
        const token = els.token.value.trim();
        const apiKey = els.apiKey.value.trim();
        let payload = null;

        localStorage.setItem('apiTester.jwt', token);
        localStorage.setItem('apiTester.apiKey', apiKey);

        if (token) headers['Authorization'] = 'Bearer ' + token;
        if (apiKey) headers['X-API-Key'] = apiKey;

        const bodyText = els.body.value.trim();
        if (!['GET', 'DELETE'].includes(method) && bodyText) {
            try {
                payload = JSON.parse(bodyText);
                headers['Content-Type'] = 'application/json';
            } catch (e) {
                setStatus('Invalid JSON', 'danger');
                els.response.textContent = e.message;
                return;
            }
        }

        setStatus('Loading...', 'secondary');
        els.meta.textContent = `${method} ${url}`;
        const started = performance.now();

        try {
            const res = await fetch(url, {
                method,
                headers,
                body: payload === null ? undefined : JSON.stringify(payload)
            });
            const elapsed = Math.round(performance.now() - started);
            const contentType = res.headers.get('content-type') || '';
            const text = await res.text();
            let output = text;
            try { output = JSON.stringify(JSON.parse(text), null, 2); } catch (_) {}

            setStatus(String(res.status) + ' ' + res.statusText, res.ok ? 'success' : 'danger');
            els.meta.textContent = `${method} ${url} · ${elapsed}ms · ${contentType || 'unknown content-type'}`;
            els.response.textContent = output || '(empty response)';

            tryAutoCaptureToken(output);
        } catch (e) {
            setStatus('Network Error', 'danger');
            els.response.textContent = e.stack || e.message;
        }
    }

    function tryAutoCaptureToken(output) {
        try {
            const data = JSON.parse(output);
            const candidates = [
                data?.data?.token,
                data?.data?.access_token,
                data?.token,
                data?.access_token,
                data?.data?.jwt
            ].filter(Boolean);
            if (candidates.length && !els.token.value.trim()) {
                els.token.value = candidates[0];
                localStorage.setItem('apiTester.jwt', candidates[0]);
            }
        } catch (_) {}
    }

    document.getElementById('save-token').addEventListener('click', () => {
        localStorage.setItem('apiTester.jwt', els.token.value.trim());
        localStorage.setItem('apiTester.apiKey', els.apiKey.value.trim());
        setStatus('Saved', 'success');
    });
    document.getElementById('clear-token').addEventListener('click', () => {
        els.token.value = '';
        localStorage.removeItem('apiTester.jwt');
        setStatus('Token cleared', 'secondary');
    });
    document.getElementById('format-json').addEventListener('click', () => {
        if (!els.body.value.trim()) return;
        try { els.body.value = JSON.stringify(JSON.parse(els.body.value), null, 2); }
        catch (e) { setStatus('Invalid JSON', 'danger'); els.response.textContent = e.message; }
    });
    document.getElementById('clear-body').addEventListener('click', () => els.body.value = '');
    document.getElementById('copy-response').addEventListener('click', async () => {
        await navigator.clipboard.writeText(els.response.textContent);
        setStatus('Copied', 'success');
    });
    els.send.addEventListener('click', sendRequest);
    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') sendRequest();
    });

    renderEndpoints();
    setEndpoint(endpoints.find(e => e.path === '/quizzes'));
})();
</script>
