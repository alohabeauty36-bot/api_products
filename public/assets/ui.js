'use strict';
// Các thành phần giao diện dùng chung của trang quản trị.
// Mọi chữ lấy từ máy chủ đều đưa vào bằng text node, không ghép HTML.

const KEY = 'shoppe_admin_token';
let token = '';
try { token = sessionStorage.getItem(KEY) || ''; } catch { /* trình duyệt chặn: đăng nhập lại mỗi lần mở */ }

// ------------------------------------------------------------------ tạo phần tử
function h(tag, props = {}, ...children) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(props)) {
        if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
        else if (k in el && k !== 'list') el[k] = v;
        else el.setAttribute(k, v);
    }
    el.append(...clean(children));
    return el;
}
const clean = (nodes) => nodes.flat(3).filter((c) => c !== null && c !== undefined && c !== false);

const ICONS = {
    home: 'M4 11l8-7 8 7M6 9.5V20h12V9.5M10 20v-6h4v6', users: 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2.5 20a6.5 6.5 0 0 1 13 0M16 4.3a3.5 3.5 0 0 1 0 6.4M18 14.2a6.5 6.5 0 0 1 3.5 5.8',
    device: 'M4 5h16v11H4zM9 20h6M12 16v4', sliders: 'M4 6h9M17 6h3M15 4v4M4 12h3M11 12h9M9 10v4M4 18h11M19 18h1M17 16v4', plan: 'M3 8l4.5 4L12 5l4.5 7L21 8l-2 11H5z',
    box: 'M12 3l8 4.5v9L12 21l-8-4.5v-9zM4 7.5l8 4.5 8-4.5M12 12v9', layers: 'M12 4l9 5-9 5-9-5zM3 14l9 5 9-5', server: 'M4 4h16v7H4zM4 13h16v7H4zM8 7.5h.01M8 16.5h.01',
    search: 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM20 20l-4-4', shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6zM9 12l2 2 4-4', log: 'M5 4h14v16H5zM9 9h6M9 13h6M9 17h3', close: 'M6 6l12 12M18 6L6 18', menu: 'M4 7h16M4 12h16M4 17h16', plus: 'M12 5v14M5 12h14', logout: 'M10 4H5v16h5M15 8l4 4-4 4M19 12H9',
    globe: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM3 12h18M12 3c2.5 2.5 3.7 5.5 3.7 9S14.500 18.500 12 21c-2.500-2.500-3.700-5.500-3.700-9S9.500 5.500 12 3z', chat: 'M4 5h16v11H11l-5 4v-4H4zM8 9h8M8 12h5',
    upload: 'M12 16V4M7 9l5-5 5 5M4 15v5h16v-5', money: 'M3 6h18v12H3zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM6 9v.01M18 15v.01',
    eye: 'M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
};
function icon(name) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS(ns, 'path');
    path.setAttribute('d', ICONS[name]);
    svg.append(path);
    return svg;
}

// ------------------------------------------------------------------ hiển thị
const day = (iso) => (iso ? new Date(iso).toLocaleDateString('vi-VN') : '');
const time = (iso) => (iso ? new Date(iso).toLocaleString('vi-VN', { dateStyle: 'short', timeStyle: 'short' }) : 'chưa');
const isoDay = (iso) => (iso ? iso.slice(0, 10) : '');
const tag = (text, cls = '') => h('span', { className: `tag ${cls}` }, text);
const sub = (text) => text && h('div', { className: 'muted' }, text);
const num = (...content) => h('td', { className: 'num' }, content);
const slug = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/gi, 'd').toLowerCase().replace(/[^a-z0-9]+/g, '-');

let toastTimer;
const toastBox = document.getElementById('toast');
/** Đưa thông báo lên trên cả cửa sổ đang mở. */
function raiseToast() {
    toastBox.hidePopover();
    toastBox.showPopover();
}
function toast(text, bad = false) {
    toastBox.textContent = text;
    toastBox.classList.toggle('bad', bad);
    raiseToast();
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toastBox.hidePopover(), bad ? 8000 : 4000);
}

// ------------------------------------------------------------------ gọi máy chủ
function setToken(value) {
    token = value;
    try { value ? sessionStorage.setItem(KEY, value) : sessionStorage.removeItem(KEY); } catch { /* bỏ qua */ }
}

let running = 0;
async function api(method, path, body) {
    document.body.classList.toggle('loading', ++running > 0);
    try { return await send(method, path, body); } finally { document.body.classList.toggle('loading', --running > 0); }
}

/** Hỏi ngầm định kỳ: không hiện thanh tải, lỗi hay hết phiên thì thôi, để không làm mất chữ đang gõ. */
const quiet = (path) => fetch(`v1/admin${path}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } }).then((res) => (res.ok ? res.json() : null)).catch(() => null);

async function send(method, path, body) {
    // Nhiều hosting chặn PUT, PATCH, DELETE nên luôn gửi POST kèm header cho biết thao tác thật
    const real = method === 'GET' ? 'GET' : 'POST';
    const headers = { Accept: 'application/json', Authorization: `Bearer ${token}` };
    if (real !== method) headers['X-HTTP-Method-Override'] = method;
    if (body) headers['Content-Type'] = 'application/json';
    let res;
    try {
        res = await fetch(`v1/admin${path}`, { method: real, headers, body: body ? JSON.stringify(body) : undefined });
    } catch {
        throw new Error('Không kết nối được máy chủ. Kiểm tra mạng rồi thử lại.');
    }
    if (res.status === 204) return {};
    if (res.ok && res.headers.get('Content-Type') === 'application/zip') return res.blob();
    const data = await res.json().catch(() => null);
    if (!res.ok) {
        if (data?.error?.code === 'TOKEN_INVALID' && token) { setToken(''); document.querySelectorAll('dialog').forEach((d) => d.close()); showLogin(); }
        const err = new Error(data?.error?.message || `Máy chủ báo lỗi ${res.status}. Thử lại sau ít phút.`);
        err.fields = Object.keys(data?.error?.fields ?? {});
        err.code = data?.error?.code;
        throw err;
    }
    if (!data) throw new Error('Máy chủ trả dữ liệu không đúng định dạng.');
    return data;
}

// ------------------------------------------------------------------ hỏi lại, thay đổi chưa lưu
/** Hỏi trước khi làm. yes nói đúng việc sẽ xảy ra, ví dụ "Xóa tài khoản". */
function ask(title, text, yes, danger = false) {
    return new Promise((done) => {
        const d = h('dialog', { className: 'ask', onclose: () => { d.remove(); done(d.returnValue === 'yes'); } },
            h('h2', {}, title), h('p', {}, text), h('div', { className: 'bar end' },
                h('button', { type: 'button', autofocus: true, onclick: () => d.close() }, 'Quay lại'),
                h('button', { type: 'button', className: danger ? 'primary danger' : 'primary', onclick: () => d.close('yes') }, yes)));
        document.body.append(d);
        d.showModal();
    });
}
const askDiscard = () => ask('Bỏ thay đổi chưa lưu?', 'Các ô bạn vừa sửa sẽ trở về như cũ.', 'Bỏ thay đổi', true);

/** Đánh dấu khung có ô đang sửa dở, để hỏi trước khi rời đi. */
const DIRTY = '[data-dirty]';
function track(box) {
    box.addEventListener('input', () => { box.dataset.dirty = '1'; });
    return box;
}
async function leave(area, except = null) {
    const dirty = [...(area?.querySelectorAll(DIRTY) ?? [])].filter((x) => x !== except);
    if (dirty.length && !(await askDiscard())) return false;
    dirty.forEach((el) => delete el.dataset.dirty);
    return true;
}
const leavePage = () => leave(document.querySelector('main'));
addEventListener('beforeunload', (e) => { if (document.querySelector(DIRTY)) e.preventDefault(); });

/** Trong cửa sổ, lưu xong một phần là cửa sổ nạp lại: hỏi nếu phần khác đang sửa dở. */
const mayLeave = (el) => leave(el.closest('dialog'), el.closest(DIRTY));

// ------------------------------------------------------------------ nút, ô nhập, form
/** Nút bấm gọi việc bất đồng bộ: khóa nút khi đang chạy, lỗi thì báo. */
function button(text, run, cls = '') {
    return h('button', { type: 'button', className: cls, onclick: async (e) => {
        const b = e.currentTarget;
        if (!(await mayLeave(b))) return;
        b.disabled = true;
        try { await run(); } catch (err) { toast(err.message, true); } finally { b.disabled = false; }
    } }, text);
}

function field(label, name, value = '', opts = {}) {
    const { hint, type = 'text', options, ...rest } = opts;
    let input;
    if (options) {
        input = h('select', { name, ...rest }, options.map(([v, t]) => h('option', { value: v }, t)));
        input.value = value ?? '';
    } else if (type === 'textarea') {
        input = h('textarea', { name, value: value ?? '', ...rest });
    } else {
        input = h('input', { name, type, value: value ?? '', ...rest });
    }
    return h('label', {}, h('span', {}, label, rest.required && h('i', { title: 'Bắt buộc' }, ' *')), input, hint && h('small', {}, hint));
}

const checkbox = (label, name, checked, hint) => h('label', { className: 'check' }, h('input', { type: 'checkbox', name, checked }), h('span', {}, label, hint && h('small', {}, hint)));

/** Đưa một ô ra trước mắt, kể cả khi nó nằm trong tab khác. */
function reveal(input) {
    for (let el = input.closest('[data-tab]'); el; el = el.parentElement?.closest('[data-tab]')) el.reveal?.();
    input.focus();
}

/** Form có chỗ báo lỗi; submit nhận object các ô, ô trống thành null. */
function form(children, submitText, submit, extra = []) {
    const error = h('p', { className: 'notice error', role: 'alert', hidden: true });
    const save = h('button', { className: 'primary' }, submitText);
    // Tự kiểm tra thay cho trình duyệt: ô sai có thể nằm trong tab đang ẩn, trình duyệt sẽ im lặng không gửi
    const box = h('form', { noValidate: true, onsubmit: async (e) => {
        e.preventDefault();
        const bad = [...box.elements].find((el) => el.willValidate && !el.checkValidity());
        if (bad) { reveal(bad); bad.reportValidity(); return; }
        if (!(await mayLeave(save))) return;
        save.disabled = true;
        error.hidden = true;
        const data = {};
        for (const el of box.elements) {
            if (el.name) data[el.name] = el.type === 'checkbox' ? el.checked : (el.value === '' ? null : el.value);
        }
        try {
            await submit(data);
        } catch (err) {
            error.textContent = err.message;
            error.hidden = false;
            const input = err.input ?? [...box.elements].find((el) => el.name && err.fields?.some((f) => f === el.name || f === `plans.${el.name}`));
            if (input) reveal(input);
        }
        save.disabled = false;
    } }, children, h('div', { className: 'foot' }, error, h('div', { className: 'bar' }, extra, h('span', { className: 'unsaved' }, 'Có thay đổi chưa lưu'), save)));
    return track(box);
}

// ------------------------------------------------------------------ tab
/**
 * Thanh tab. Mỗi mục: { key, label, count, panel, part }. Nhiều tab dùng chung một panel (một form dài) thì
 * mỗi tab có part riêng trong panel đó. load: việc chạy khi mở tab lần đầu.
 */
function tabs(items, start, onchange) {
    items = clean(items);
    const buttons = items.map((it, i) => h('button', { type: 'button', role: 'tab', onclick: () => show(it.key),
        onkeydown: (e) => {
            const step = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
            if (!step) return;
            e.preventDefault();
            const next = (i + step + items.length) % items.length;
            show(items[next].key);
            buttons[next].focus();
        } }, it.label, h('b', { hidden: !it.count }, it.count ?? '')));
    const bar = h('div', { className: 'tabs', role: 'tablist' }, buttons);
    const self = { bar, current: null, show, count: (key, n) => {
        const b = buttons[items.findIndex((x) => x.key === key)].querySelector('b');
        b.textContent = n;
        b.hidden = !n;
    } };
    function show(key) {
        const now = items.find((it) => it.key === key) ?? items[0];
        items.forEach((it, i) => {
            const on = it === now;
            buttons[i].setAttribute('aria-selected', on);
            buttons[i].tabIndex = on ? 0 : -1;
            if (it.panel) it.panel.hidden = it.panel !== now.panel;
            if (it.part) it.part.hidden = !on;
        });
        const b = buttons[items.indexOf(now)];
        requestAnimationFrame(() => bar.scrollTo({ left: b.offsetLeft - 40 }));       // đợi thanh tab nằm trên trang mới đo được
        const changed = self.current !== null && self.current !== now.key;
        self.current = now.key;
        if (now.load) { now.load(); now.load = null; }      // chỉ tải khi mở tab lần đầu
        if (changed) onchange?.(now.key);
    }
    for (const it of items) {
        const el = it.part ?? it.panel;
        if (!el) continue;
        el.dataset.tab = it.key;
        el.reveal = () => show(it.key);
    }
    show(start);
    return self;
}

/** Phần đang mở của từng form dài, để lưu xong form vẽ lại vẫn đứng đúng chỗ. */
const openParts = {};
/** Chia form dài thành tab con, vẫn lưu chung một nút. groups: [[mã, nhãn, các ô]]. onchange: việc chạy khi đổi tab. */
function parts(name, groups, onchange) {
    const items = groups.map(([key, label, nodes]) => ({ key, label, part: h('div', {}, clean(nodes)) }));
    const view = tabs(items, openParts[name], (key) => { openParts[name] = key; onchange?.(key); });
    return [h('div', { className: 'sub-tabs parts' }, view.bar), ...items.map((it) => it.part)];
}

// ------------------------------------------------------------------ bảng, danh sách
/** rows: mảng ô, hoặc { cells, open } để bấm cả dòng. */
function table(heads, rows, empty) {
    return h('div', { className: 'table' }, h('table', {},
        h('thead', {}, h('tr', {}, heads.map((t) => h('th', {}, t)))),
        h('tbody', {}, rows.length ? rows.map((r) => {
            const { cells, open: run } = Array.isArray(r) ? { cells: r } : r;
            return h('tr', run ? { className: 'open', onclick: (e) => { if (!e.target.closest('button, a, input, label')) run(); } } : {},
                cells.map((c) => (c instanceof HTMLTableCellElement ? c : h('td', {}, c))));
        }) : h('tr', {}, h('td', { className: 'empty', colSpan: heads.length }, empty)))));
}
const link = (text, run) => h('button', { type: 'button', className: 'link', onclick: () => Promise.resolve(run()).catch((err) => toast(err.message, true)) }, text);

function pageHead(title, text, ...actions) {
    return h('div', { className: 'head' }, h('div', {}, h('h1', {}, title), text && h('p', { className: 'muted' }, text)), h('div', { className: 'bar' }, actions));
}

/**
 * Danh sách: tab lọc theo trạng thái có số đếm, ô tìm tự chạy khi gõ, bảng, phân trang.
 * o: { path, filter: {q, status...}, states: [[key, nhãn, tên số đếm]], search, heads, row(item, reload), empty, nested }
 * loaded(items, reload, data): chạy mỗi khi có trang mới, trước khi vẽ. tools: thanh nút giữa ô tìm và bảng.
 * picks: {name, label, options: [[giá trị, chữ]]} thêm một ô chọn cạnh ô tìm, ghi vào filter[name].
 */
async function listBox(o) {
    const box = h('div');
    let page = 1;
    let turn = 0;
    const load = async (to = page) => {
        const mine = ++turn;
        const data = await api('GET', `${o.path}?${new URLSearchParams({ ...o.filter, page: to })}`);
        if (mine !== turn) return;      // đã gõ tiếp, bỏ kết quả cũ
        page = data.page;
        o.states.forEach(([key, , count]) => filter.count(key, data.counts[count]));
        o.loaded?.(data.items, load, data);
        const searching = o.filter.q || o.filter.status || (o.picks && o.filter[o.picks.name]);
        box.replaceChildren(table(o.heads, data.items.map((item) => o.row(item, load)), searching ? 'Không có mục nào khớp. Thử bỏ bớt chữ tìm hoặc chọn tab khác.' : o.empty),
            ...(data.total_pages > 1 ? [h('div', { className: 'bar end' }, h('span', { className: 'muted' }, `Trang ${page} / ${data.total_pages}, ${data.total} mục`),
                page > 1 && button('Trang trước', () => load(page - 1)), page < data.total_pages && button('Trang sau', () => load(page + 1)))] : []));
    };
    const go = () => load(1).catch((err) => toast(err.message, true));
    const filter = tabs(o.states.map(([key, label]) => ({ key, label })), o.filter.status, (key) => { o.filter.status = key; go(); });
    let wait;
    const search = h('input', { type: 'search', value: o.filter.q, placeholder: o.search, ariaLabel: o.search,
        oninput: (e) => { e.stopPropagation(); o.filter.q = e.target.value; clearTimeout(wait); wait = setTimeout(go, 250); } });
    const pick = o.picks && h('select', { ariaLabel: o.picks.label, onchange: (e) => { e.stopPropagation(); o.filter[o.picks.name] = e.target.value; go(); } },
        o.picks.options.map(([value, text]) => h('option', { value, selected: o.filter[o.picks.name] === value }, text)));
    await load();
    return { load, page: () => page, nodes: [o.nested ? h('div', { className: 'sub-tabs' }, filter.bar) : filter.bar, ...(pick ? [h('div', { className: 'search-row' }, h('div', { className: 'search' }, icon('search'), search), pick)] : [h('div', { className: 'search' }, icon('search'), search)]), ...clean([o.tools]), box] };
}

/** Cả trang là một danh sách. Thêm title, text, actions(reload). */
async function listPage(main, o) {
    const list = await listBox(o);
    main.replaceChildren(pageHead(o.title, o.text, o.actions?.(list.load) ?? []), ...list.nodes);
}

// ------------------------------------------------------------------ cửa sổ
function dialog(title, { note = '', tall = false } = {}) {
    const body = h('div', { className: 'body' });
    const bar = h('div');
    const close = async () => { if (await leave(d)) d.close(); };
    const d = h('dialog', { className: tall ? 'tall' : '', onclose: () => d.remove(), oncancel: (e) => { e.preventDefault(); close(); } },
        h('div', { className: 'top' }, h('div', {}, h('h1', {}, title), note && h('p', { className: 'muted' }, note)),
            h('button', { type: 'button', className: 'icon', ariaLabel: 'Đóng', title: 'Đóng', onclick: close }, icon('close'))), bar, body);
    document.body.append(d);
    d.showModal();
    if (toastBox.matches(':popover-open')) raiseToast();
    return { body, close: () => d.close(),
        /** Chia cửa sổ thành tab. */
        tabs: (items, start) => {
            const t = tabs(items, start, () => { body.scrollTop = 0; });
            bar.replaceChildren(t.bar);
            body.append(...new Set(clean(items).map((it) => it.panel)));
            return t;
        } };
}
